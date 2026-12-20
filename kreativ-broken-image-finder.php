<?php
/**
 * Plugin Name:       Kreativ Broken Image Finder
 * Plugin URI:        https://kreativwp.com/plugins/kreativ-broken-image-finder/
 * Description:       Scan your site for broken images, then create preview-first repairs for missing or broken featured images.
 * Version:           1.3.3
 * Author:            Andrei Olaru
 * Author URI:        https://kreativwp.com/
 * Text Domain:       kreativ-broken-image-finder
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 *
 * @package Kreativ_Broken_Image_Finder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Kreativ_Broken_Image_Finder' ) ) :

class Kreativ_Broken_Image_Finder {

	const VERSION         = '1.3.3';
	const OPTION_REPORT   = 'kbif_report';
	const OPTION_LOCK     = 'kbif_scan_step_lock';
	const OPTION_RESULTS  = 'kbif_last_scan_results';
	const OPTION_STATS    = 'kbif_last_scan_stats';
	const OPTION_QUEUE    = 'kbif_scan_queue';
	const OPTION_PROGRESS = 'kbif_scan_progress';
	const OPTION_SETTINGS = 'kbif_settings';
	const OPTION_URL_CACHE = 'kbif_scan_url_cache';
	const META_PENDING_IMAGE_ID = '_kbif_pending_feature_image_id';
	const META_LAST_PROMPT      = '_kbif_last_feature_image_prompt';
	const META_GENERATION_STATE = '_kbif_feature_image_generation_in_progress';

	/** Only full scans restore this from their staged progress. */
	private $url_check_cache = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_kbif_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_kbif_export_csv', array( $this, 'handle_export_csv' ) );
		add_action( 'admin_post_kbif_recheck_post', array( $this, 'handle_recheck_post' ) );
		add_action( 'admin_post_kbif_ignore_result', array( $this, 'handle_ignore_result' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_feature_image_meta_box' ) );
		add_action( 'admin_footer', array( $this, 'render_feature_image_forms' ) );
		add_action( 'admin_post_kbif_generate_feature_image', array( $this, 'handle_generate_feature_image' ) );
		add_action( 'admin_post_kbif_accept_feature_image', array( $this, 'handle_accept_feature_image' ) );
		add_action( 'admin_post_kbif_discard_feature_image', array( $this, 'handle_discard_feature_image' ) );
		add_action( 'wp_ajax_kbif_scan_step', array( $this, 'ajax_scan_step' ) );
	}

	/**
	 * Register top level Kreativ Broken Image Finder menu.
	 */

	public function add_admin_menu() {

		add_menu_page(
			__( 'Kreativ Broken Image Finder', 'kreativ-broken-image-finder' ),
			__( 'Broken Image Finder', 'kreativ-broken-image-finder' ),
			'manage_options',
			'kreativ-broken-image-finder',
			array( $this, 'render_admin_page' ),
			'dashicons-format-image',
			81
		);
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {

		if ( 'toplevel_page_kreativ-broken-image-finder' !== $hook ) {
			return;
		}		

		wp_enqueue_style(
			'kbif-style',
			plugin_dir_url( __FILE__ ) . 'css/kbif.css',
			array(),
			self::VERSION
		);

		wp_enqueue_script(
			'kbif-scan',
			plugin_dir_url( __FILE__ ) . 'js/kbif-scan.js',
			array( 'jquery' ),
			self::VERSION,
			true
		);

		wp_localize_script(
			'kbif-scan',
			'KBIF_Ajax',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'kbif_scan_nonce' ),
			)
		);
	}

	/**
	 * Save plugin settings from the admin screen.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'kreativ-broken-image-finder' ) );
		}

		check_admin_referer( 'kbif_save_settings', 'kbif_settings_nonce' );

		$mode = isset( $_POST['kbif_missing_featured_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['kbif_missing_featured_mode'] ) ) : 'all';
		$mode = in_array( $mode, array( 'all', 'none', 'selected' ), true ) ? $mode : 'all';

		$post_types = isset( $_POST['kbif_missing_featured_post_types'] ) && is_array( $_POST['kbif_missing_featured_post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['kbif_missing_featured_post_types'] ) )
			: array();
		$post_types = array_values( array_intersect( $post_types, $this->get_scannable_post_types() ) );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_textarea_list() validates each URL with esc_url_raw().
		$ignored_urls    = $this->sanitize_textarea_list( isset( $_POST['kbif_ignored_urls'] ) ? wp_unslash( $_POST['kbif_ignored_urls'] ) : '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_domain_list() normalizes and validates each domain.
		$ignored_domains = $this->sanitize_domain_list( isset( $_POST['kbif_ignored_domains'] ) ? wp_unslash( $_POST['kbif_ignored_domains'] ) : '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_id_list() validates each ID with absint().
		$ignored_posts   = $this->sanitize_id_list( isset( $_POST['kbif_ignored_post_ids'] ) ? wp_unslash( $_POST['kbif_ignored_post_ids'] ) : '' );
		$feature_mode    = isset( $_POST['kbif_feature_generation_mode'] ) ? sanitize_key( wp_unslash( $_POST['kbif_feature_generation_mode'] ) ) : 'template';
		$feature_size    = isset( $_POST['kbif_feature_image_size'] ) ? sanitize_text_field( wp_unslash( $_POST['kbif_feature_image_size'] ) ) : '1536x1024';
		$feature_primary = isset( $_POST['kbif_feature_template_primary_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['kbif_feature_template_primary_color'] ) ) : '';
		$feature_accent  = isset( $_POST['kbif_feature_template_accent_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['kbif_feature_template_accent_color'] ) ) : '';

		update_option(
			self::OPTION_SETTINGS,
			array(
				'missing_featured_mode'       => $mode,
				'missing_featured_post_types' => $post_types,
				'ignored_urls'                => $ignored_urls,
				'ignored_domains'             => $ignored_domains,
				'ignored_post_ids'            => $ignored_posts,
				'feature_generation_mode'     => in_array( $feature_mode, array( 'wordpress_ai', 'template' ), true ) ? $feature_mode : 'template',
				'feature_image_size'          => in_array( $feature_size, array( '1024x1024', '1536x1024', '1024x1536' ), true ) ? $feature_size : '1536x1024',
				'feature_image_style'         => isset( $_POST['kbif_feature_image_style'] ) ? sanitize_text_field( wp_unslash( $_POST['kbif_feature_image_style'] ) ) : '',
				'feature_prompt_suffix'       => isset( $_POST['kbif_feature_prompt_suffix'] ) ? sanitize_textarea_field( wp_unslash( $_POST['kbif_feature_prompt_suffix'] ) ) : '',
				'feature_template_label'      => isset( $_POST['kbif_feature_template_label'] ) ? sanitize_text_field( wp_unslash( $_POST['kbif_feature_template_label'] ) ) : '',
				'feature_template_primary_color' => $feature_primary ? $feature_primary : '#102A43',
				'feature_template_accent_color'  => $feature_accent ? $feature_accent : '#00A6A6',
			)
		);

		$redirect_url = add_query_arg(
			array(
				'page'                  => 'kreativ-broken-image-finder',
				'kbif_settings_updated' => '1',
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Export the current filtered report as CSV.
	 */
	public function handle_export_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export these results.', 'kreativ-broken-image-finder' ) );
		}

		check_admin_referer( 'kbif_export_csv', 'kbif_export_nonce' );

		$results = $this->get_filtered_results_from_request();
		$filename = 'kreativ-broken-image-finder-' . gmdate( 'Y-m-d-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$output = fopen( 'php://output', 'w' );

		$this->write_csv_row(
			$output,
			array(
				'Post ID',
				'Post Title',
				'Post Type',
				'Edit URL',
				'Source',
				'Field',
				'Image URL',
				'Status Code',
				'Error',
				'Finding',
			)
		);

		foreach ( $results as $row ) {
			$this->write_csv_row(
				$output,
				array(
					isset( $row['post_id'] ) ? (int) $row['post_id'] : 0,
					isset( $row['post_title'] ) ? $row['post_title'] : '',
					isset( $row['post_type'] ) ? $row['post_type'] : '',
					! empty( $row['post_id'] ) ? get_edit_post_link( (int) $row['post_id'], 'raw' ) : '',
					isset( $row['source'] ) ? $row['source'] : '',
					isset( $row['field'] ) ? $row['field'] : '',
					isset( $row['image_url'] ) ? $row['image_url'] : '',
					isset( $row['status_code'] ) ? $row['status_code'] : '',
					isset( $row['error'] ) ? $row['error'] : '',
					$this->get_finding_label( $row ),
				)
			);
		}

		exit;
	}

	/** Quote formula-like cells as text even when the spreadsheet trims whitespace. */
	private function write_csv_row( $output, $cells ) {
		foreach ( $cells as &$cell ) {
			if ( is_string( $cell ) && preg_match( '/^(?:[\t\r\n]|[\s\x00-\x1f]*[=+@-])/', $cell ) ) {
				$cell = "'" . $cell;
			}
		}
		unset( $cell );
		fputcsv( $output, $cells, ',', '"', '' );
	}

	/**
	 * Recheck one post or media attachment and replace its saved results.
	 */
	public function handle_recheck_post() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to recheck these results.', 'kreativ-broken-image-finder' ) );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		check_admin_referer( 'kbif_recheck_post_' . $post_id, 'kbif_recheck_nonce' );

		$post = get_post( $post_id );
		if ( ! $post ) {
			$this->redirect_to_admin_page( array( 'kbif_rechecked' => '0' ) );
		}

		$saved = $this->refresh_findings_for_post( $post_id );
		if ( is_wp_error( $saved ) ) {
			wp_die( esc_html( $saved->get_error_message() ) );
		}

		$this->redirect_to_admin_page( array( 'kbif_rechecked' => '1' ) );
	}

	/**
	 * Add a URL, domain, or post to the ignore list and remove matching saved results.
	 */
	public function handle_ignore_result() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to ignore these results.', 'kreativ-broken-image-finder' ) );
		}

		check_admin_referer( 'kbif_ignore_result', 'kbif_ignore_nonce' );

		$type     = isset( $_POST['ignore_type'] ) ? sanitize_key( wp_unslash( $_POST['ignore_type'] ) ) : '';
		$value    = isset( $_POST['ignore_value'] ) ? sanitize_text_field( wp_unslash( $_POST['ignore_value'] ) ) : '';
		$settings = $this->get_settings();

		if ( 'url' === $type && '' !== $value ) {
			$settings['ignored_urls'][] = esc_url_raw( $value );
			$settings['ignored_urls']   = array_values( array_unique( array_filter( $settings['ignored_urls'] ) ) );
		}

		if ( 'domain' === $type && '' !== $value ) {
			$domain = $this->normalize_domain( $value );

			if ( '' !== $domain ) {
				$settings['ignored_domains'][] = $domain;
				$settings['ignored_domains']   = array_values( array_unique( array_filter( $settings['ignored_domains'] ) ) );
			}
		}

		if ( 'post' === $type ) {
			$post_id = absint( $value );

			if ( $post_id > 0 ) {
				$settings['ignored_post_ids'][] = $post_id;
				$settings['ignored_post_ids']   = array_values( array_unique( array_map( 'absint', $settings['ignored_post_ids'] ) ) );
			}
		}

		update_option( self::OPTION_SETTINGS, $settings );

		$results = $this->get_report()['results'];
		$results = array_values(
			array_filter(
				$results,
				function( $row ) {
					$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
					$url     = isset( $row['image_url'] ) ? $row['image_url'] : '';

					return ! $this->is_result_ignored( $post_id, $url );
				}
			)
		);

		$saved = $this->sync_result_counts_to_stats( $results );
		if ( is_wp_error( $saved ) ) {
			wp_die( esc_html( $saved->get_error_message() ) );
		}

		$this->redirect_to_admin_page( array( 'kbif_ignored' => '1' ) );
	}

	/**
	 * AJAX handler for multi-step scan.
	 */
	public function ajax_scan_step() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kreativ-broken-image-finder' ) );
		}

		check_ajax_referer( 'kbif_scan_nonce', 'nonce' );

		$step = isset( $_POST['step'] ) ? sanitize_text_field( wp_unslash( $_POST['step'] ) ) : '';

		$id      = isset( $_POST['scan_id'] ) ? sanitize_text_field( wp_unslash( $_POST['scan_id'] ) ) : '';
		$pointer = isset( $_POST['pointer'] ) ? absint( $_POST['pointer'] ) : 0;
		$result  = $this->scan_step( $step, $id, $pointer );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Add the feature-image repair tool to post editors.
	 */
	public function register_feature_image_meta_box() {
		foreach ( $this->get_scannable_post_types() as $post_type ) {
			if ( ! post_type_supports( $post_type, 'thumbnail' ) ) {
				continue;
			}

			add_meta_box(
				'kbif-feature-image-repair',
				__( 'Feature Image Repair', 'kreativ-broken-image-finder' ),
				array( $this, 'render_feature_image_meta_box' ),
				$post_type,
				'side',
				'high'
			);
		}
	}

	/**
	 * Render the feature-image repair controls.
	 *
	 * @param WP_Post $post Current post.
	 */
	public function render_feature_image_meta_box( $post ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings         = $this->get_settings();
		$is_template_mode = 'template' === $settings['feature_generation_mode'];
		$pending_image_id = (int) get_post_meta( $post->ID, self::META_PENDING_IMAGE_ID, true );
		$last_prompt      = get_post_meta( $post->ID, self::META_LAST_PROMPT, true );
		$notice_key       = 'kbif_notice_' . get_current_user_id() . '_' . $post->ID;
		$notice           = get_transient( $notice_key );
		delete_transient( $notice_key );
		?>
		<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
			<p role="status"><strong><?php echo esc_html( $notice['message'] ); ?></strong></p>
		<?php endif; ?>
		<p><?php echo esc_html( $is_template_mode ? __( 'Create a local title-card preview to repair or add a featured image. No AI or API key is used.', 'kreativ-broken-image-finder' ) : __( 'Create an AI artwork preview to repair or replace the featured image.', 'kreativ-broken-image-finder' ) ); ?></p>
		<p><?php esc_html_e( 'Previews may be publicly accessible. Discarding or regenerating keeps the old file in the Media Library so other uses are not broken. Only published posts can be used.', 'kreativ-broken-image-finder' ); ?></p>
		<?php if ( ! $is_template_mode ) : ?>
			<p><?php esc_html_e( 'Generating sends the post title, excerpt and up to 900 characters of content to the selected AI provider and may incur charges.', 'kreativ-broken-image-finder' ); ?></p>
		<?php endif; ?>
		<button type="submit" class="button button-primary" form="kbif-generate-form"><?php echo esc_html( $pending_image_id ? __( 'Regenerate Preview', 'kreativ-broken-image-finder' ) : ( $is_template_mode ? __( 'Generate Template Preview', 'kreativ-broken-image-finder' ) : __( 'Generate AI Preview', 'kreativ-broken-image-finder' ) ) ); ?></button>
		<?php if ( $pending_image_id ) : ?>
			<p><strong><?php esc_html_e( 'Pending preview', 'kreativ-broken-image-finder' ); ?></strong></p>
			<p>
				<?php
				$preview = wp_get_attachment_image( $pending_image_id, 'medium', false, array( 'style' => 'width:100%;height:auto;' ) );
				if ( $preview ) {
					echo wp_kses_post( $preview );
				} else {
					$preview_url = wp_get_attachment_url( $pending_image_id );
					if ( $preview_url ) {
						echo '<img src="' . esc_url( $preview_url ) . '" alt="" style="width:100%;height:auto;" />';
					}
				}
				?>
			</p>
			<div class="kbif-feature-preview-actions">
				<button type="submit" class="button button-primary" form="kbif-accept-form"><?php esc_html_e( 'Accept Preview', 'kreativ-broken-image-finder' ); ?></button>
				<button type="submit" class="button" form="kbif-discard-form"><?php esc_html_e( 'Discard Preview', 'kreativ-broken-image-finder' ); ?></button>
			</div>
		<?php endif; ?>
		<?php if ( $last_prompt ) : ?>
			<p><strong><?php esc_html_e( 'Last AI prompt:', 'kreativ-broken-image-finder' ); ?></strong></p>
			<p style="white-space:pre-wrap;"><?php echo esc_html( $last_prompt ); ?></p>
		<?php endif; ?>
		<?php
	}

	/** Render detached forms so the editor never contains nested forms. */
	public function render_feature_image_forms() {
		$screen = get_current_screen();
		$post = get_post();
		if ( ! $screen || 'post' !== $screen->base || ! $post || ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		foreach ( array( 'generate', 'accept', 'discard' ) as $operation ) {
			$action = 'kbif_' . $operation . '_feature_image';
			printf( '<form id="kbif-%1$s-form" method="post" action="%2$s"><input type="hidden" name="action" value="%3$s" /><input type="hidden" name="post_id" value="%4$d" />', esc_attr( $operation ), esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $action ), (int) $post->ID );
			printf( '<input type="hidden" name="preview_id" value="%d" />', (int) get_post_meta( $post->ID, self::META_PENDING_IMAGE_ID, true ) );
			wp_nonce_field( $action );
			echo '</form>';
		}
	}

	/**
	 * Generate a pending replacement image.
	 */
	public function handle_generate_feature_image() {
		check_admin_referer( 'kbif_generate_feature_image' );
		$post_id = $this->get_feature_post_id_from_request();

		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this post.', 'kreativ-broken-image-finder' ) );
		}

		$result = $this->generate_feature_image_preview( $post_id );
		$this->redirect_to_feature_post_editor( $post_id, $result, __( 'Preview image generated. Review it before accepting.', 'kreativ-broken-image-finder' ) );
	}

	/**
	 * Accept a pending replacement image.
	 */
	public function handle_accept_feature_image() {
		check_admin_referer( 'kbif_accept_feature_image' );
		$post_id = $this->get_feature_post_id_from_request();

		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this post.', 'kreativ-broken-image-finder' ) );
		}

		$pending_image_id = $this->get_current_preview( $post_id );
		$valid_preview    = $pending_image_id && wp_attachment_is_image( $pending_image_id ) && wp_get_attachment_image( $pending_image_id, 'thumbnail' );
		$result           = $valid_preview ? ( get_post_thumbnail_id( $post_id ) === $pending_image_id || set_post_thumbnail( $post_id, $pending_image_id ) ) : false;
		if ( ! $result ) {
			$result = new WP_Error( 'kbif_missing_preview', __( 'There is no pending preview to accept.', 'kreativ-broken-image-finder' ) );
		} else {
			delete_post_meta( $post_id, self::META_PENDING_IMAGE_ID, $pending_image_id );
			$saved = $this->refresh_findings_for_post( $post_id );
			if ( is_wp_error( $saved ) ) {
				$result = new WP_Error( 'kbif_refresh', __( 'Featured image set, but the report could not be refreshed. Please recheck.', 'kreativ-broken-image-finder' ) );
			}
		}

		$this->redirect_to_feature_post_editor( $post_id, $result, __( 'Preview accepted and set as featured image.', 'kreativ-broken-image-finder' ) );
	}

	/** Only act on the preview the administrator actually reviewed. */
	private function get_current_preview( $post_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Both callers verify the corresponding action nonce.
		$expected = isset( $_POST['preview_id'] ) ? absint( $_POST['preview_id'] ) : 0;
		return $expected === (int) get_post_meta( $post_id, self::META_PENDING_IMAGE_ID, true ) ? $expected : 0;
	}

	/**
	 * Detach a pending preview without deleting a potentially shared file.
	 */
	public function handle_discard_feature_image() {
		check_admin_referer( 'kbif_discard_feature_image' );
		$post_id = $this->get_feature_post_id_from_request();

		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this post.', 'kreativ-broken-image-finder' ) );
		}

		$pending_image_id = $this->get_current_preview( $post_id );
		$result = $pending_image_id && delete_post_meta( $post_id, self::META_PENDING_IMAGE_ID, $pending_image_id );
		if ( ! $result ) {
			$result = new WP_Error( 'kbif_missing_preview', __( 'There is no pending preview to discard.', 'kreativ-broken-image-finder' ) );
		}

		$this->redirect_to_feature_post_editor( $post_id, $result, __( 'Pending preview discarded.', 'kreativ-broken-image-finder' ) );
	}

	/**
	 * Generate a pending feature-image attachment.
	 *
	 * @param int $post_id Post ID.
	 * @return int|WP_Error
	 */
	private function generate_feature_image_preview( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'kbif_missing_post', __( 'Post not found.', 'kreativ-broken-image-finder' ) );
		}
		if ( 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return new WP_Error( 'kbif_unpublished_post', __( 'Only publicly published posts without a password can have a generated preview.', 'kreativ-broken-image-finder' ) );
		}
		if ( ! in_array( $post->post_type, $this->get_scannable_post_types(), true ) || ! post_type_supports( $post->post_type, 'thumbnail' ) ) {
			return new WP_Error( 'kbif_unsupported_post_type', __( 'This post type does not support featured-image repair.', 'kreativ-broken-image-finder' ) );
		}

		$settings         = $this->get_settings();
		$is_template_mode = 'template' === $settings['feature_generation_mode'];
		if ( $this->is_feature_generation_locked( $post_id ) || ! $this->lock_feature_generation( $post_id ) ) {
			return new WP_Error( 'kbif_generation_locked', __( 'Feature image generation is already in progress for this post. Please wait before trying again.', 'kreativ-broken-image-finder' ) );
		}

		try {
			if ( $is_template_mode ) {
				delete_post_meta( $post_id, self::META_LAST_PROMPT );
				$attachment_id = $this->create_feature_template_attachment( $post, $settings );
			} else {
				$prompt = $this->build_feature_prompt( $post, $settings );
				update_post_meta( $post_id, self::META_LAST_PROMPT, $prompt );
				$image_bytes = $this->request_feature_image_from_wordpress_ai( $prompt );
				$attachment_id = is_wp_error( $image_bytes ) ? $image_bytes : $this->create_feature_image_attachment( $image_bytes, $post_id, $post->post_title );
			}
			if ( is_wp_error( $attachment_id ) ) {
				return $attachment_id;
			}
			if ( ! update_post_meta( $post_id, self::META_PENDING_IMAGE_ID, $attachment_id ) ) {
				return new WP_Error( 'kbif_preview_save', __( 'The image is in the Media Library but could not be saved as the pending preview.', 'kreativ-broken-image-finder' ) );
			}
			return $attachment_id;
		} finally {
			$this->unlock_feature_generation( $post_id );
		}
	}

	/**
	 * Scan a single post for broken / missing images.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private function scan_single_post( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return array(
				'items'                    => array(),
				'images_found'             => 0,
				'broken_images'            => 0,
				'missing_featured_images'  => 0,
				'missing_attachment_files' => 0,
			);
		}

		$post_title = get_the_title( $post_id );
		$post_type  = get_post_type( $post_id );
		$post_url   = get_permalink( $post_id );
		$items      = array();

		$images_found            = 0;
		$broken_images           = 0;
		$missing_featured_images = 0;
		$missing_attachment_files = 0;

		if ( $this->is_result_ignored( $post_id, '' ) ) {
			return array(
				'items'                    => $items,
				'images_found'             => $images_found,
				'broken_images'            => $broken_images,
				'missing_featured_images'  => $missing_featured_images,
				'missing_attachment_files' => $missing_attachment_files,
			);
		}

		// Scan standard content fields before checking post meta.
		foreach (
			array(
				'content' => array(
					'field' => 'post_content',
					'value' => $post->post_content,
				),
				'excerpt' => array(
					'field' => 'post_excerpt',
					'value' => $post->post_excerpt,
				),
			) as $source => $field_data
		) {
			$field_scan = $this->scan_field_for_images(
				$post_id,
				$post_title,
				$post_type,
				$post_url,
				$field_data['value'],
				$source,
				$field_data['field'],
				false
			);

			$items        = array_merge( $items, $field_scan['items'] );
			$images_found += $field_scan['images_found'];
			$broken_images += $field_scan['broken_images'];
		}

		$meta_scan = $this->scan_post_meta_for_images( $post_id, $post_title, $post_type, $post_url );
		$items     = array_merge( $items, $meta_scan['items'] );
		$images_found += $meta_scan['images_found'];
		$broken_images += $meta_scan['broken_images'];

		// Featured image & missing featured.
		if ( has_post_thumbnail( $post_id ) ) {
			$thumb_id  = get_post_thumbnail_id( $post_id );
			$image_url = wp_get_attachment_image_url( $thumb_id, 'full' );

			if ( ! $image_url || ! wp_attachment_is_image( $thumb_id ) ) {
				$broken_images++;
				$items[] = array(
					'post_id'     => $post_id,
					'post_title'  => $post_title,
					'post_type'   => $post_type,
					'image_url'   => '',
					'source'      => 'featured',
					'field'       => '_thumbnail_id',
					'status_code' => '',
					/* translators: %d: media attachment ID. */
					'error'       => sprintf( __( 'Cannot resolve featured image attachment #%d.', 'kreativ-broken-image-finder' ), $thumb_id ),
				);
			} else {
				if ( ! $this->is_result_ignored( $post_id, $image_url ) ) {
					$images_found++;

					$check = $this->check_image_url( $image_url, $post_url );

					if ( $check['is_broken'] ) {
						$broken_images++;

						$items[] = array(
							'post_id'     => $post_id,
							'post_title'  => $post_title,
							'post_type'   => $post_type,
							'image_url'   => $image_url,
							'source'      => 'featured',
							'field'       => '_thumbnail_id',
							'status_code' => $check['status_code'],
							'error'       => $check['error_message'],
						);
					}
				}
			}
		} elseif ( $this->should_report_missing_featured_image( $post_type ) && ! $this->is_result_ignored( $post_id, '' ) ) {
			$missing_featured_images++;

			$items[] = array(
				'post_id'     => $post_id,
				'post_title'  => $post_title,
				'post_type'   => $post_type,
				'image_url'   => '',
				'source'      => 'missing_featured',
				'field'       => '_thumbnail_id',
				'status_code' => '',
				'error'       => __( 'No featured image set', 'kreativ-broken-image-finder' ),
			);
		}

		return array(
			'items'                   => $items,
			'images_found'            => $images_found,
			'broken_images'           => $broken_images,
			'missing_featured_images' => $missing_featured_images,
			'missing_attachment_files' => $missing_attachment_files,
		);
	}

	/**
	 * Scan a content field or custom field value for broken image references.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $post_title Post title.
	 * @param string $post_type Post type.
	 * @param string $post_url Post URL.
	 * @param mixed  $value Field value.
	 * @param string $source Result source.
	 * @param string $field Field name.
	 * @param bool   $resolve_attachment_ids Whether numeric values can be image attachment IDs.
	 * @return array
	 */
	private function scan_field_for_images( $post_id, $post_title, $post_type, $post_url, $value, $source, $field, $resolve_attachment_ids ) {
		$items         = array();
		$images_found  = 0;
		$broken_images = 0;
		$remaining     = 10000;
		$references    = $this->find_images_in_value( $value, $resolve_attachment_ids, 0, $remaining );
		$image_urls    = array();
		foreach ( $references as $reference ) {
			$url = $this->normalize_image_url( $reference, $post_url );
			if ( $url && ! $this->is_result_ignored( $post_id, $reference ) && ! $this->is_result_ignored( $post_id, $url ) ) {
				$image_urls[ $url ] = true;
			}
		}

		foreach ( array_keys( $image_urls ) as $image_url ) {
			$images_found++;
			$check = $this->check_image_url( $image_url, $post_url );

			if ( ! $check['is_broken'] ) {
				continue;
			}

			$broken_images++;
			$items[] = array(
				'post_id'     => $post_id,
				'post_title'  => $post_title,
				'post_type'   => $post_type,
				'image_url'   => $image_url,
				'source'      => $source,
				'field'       => $field,
				'status_code' => $check['status_code'],
				'error'       => $check['error_message'],
			);
		}

		return array(
			'items'         => $items,
			'images_found'  => $images_found,
			'broken_images' => $broken_images,
		);
	}

	/**
	 * Scan all post meta values while retaining the meta key in the report.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $post_title Post title.
	 * @param string $post_type Post type.
	 * @param string $post_url Post URL.
	 * @return array
	 */
	private function scan_post_meta_for_images( $post_id, $post_title, $post_type, $post_url ) {
		$items         = array();
		$images_found  = 0;
		$broken_images = 0;
		$all_meta      = get_post_meta( $post_id );

		foreach ( $all_meta as $meta_key => $meta_values ) {
			// Skip our own repair state; featured images have a separate check.
			if ( '_thumbnail_id' === $meta_key || 0 === strpos( $meta_key, '_kbif_' ) ) {
				continue;
			}

			$image_field = $this->is_image_field( $meta_key );
			if ( isset( $all_meta[ '_' . $meta_key ][0] ) && 0 === strpos( $all_meta[ '_' . $meta_key ][0], 'field_' ) && function_exists( 'acf_get_field' ) ) {
				$definition = acf_get_field( $all_meta[ '_' . $meta_key ][0] );
				if ( isset( $definition['type'] ) ) {
					$image_field = in_array( $definition['type'], array( 'image', 'gallery' ), true );
				}
			}

			foreach ( (array) $meta_values as $meta_value ) {
				$field_scan = $this->scan_field_for_images(
					$post_id,
					$post_title,
					$post_type,
					$post_url,
					$meta_value,
					'custom_field',
					$meta_key,
					$image_field
				);

				$items        = array_merge( $items, $field_scan['items'] );
				$images_found += $field_scan['images_found'];
				$broken_images += $field_scan['broken_images'];
			}
		}

		return array(
			'items'         => $items,
			'images_found'  => $images_found,
			'broken_images' => $broken_images,
		);
	}

	/**
	 * Scan one Media Library image attachment for missing local files.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array
	 */
	private function scan_media_attachment( $attachment_id ) {
		$items = array();

		if ( $this->is_result_ignored( $attachment_id, '' ) ) {
			return array(
				'items'                    => $items,
				'images_found'             => 0,
				'broken_images'            => 0,
				'missing_featured_images'  => 0,
				'missing_attachment_files' => 0,
			);
		}

		$post_title = get_the_title( $attachment_id );
		$mime_type  = get_post_mime_type( $attachment_id );

		if ( 0 !== strpos( (string) $mime_type, 'image/' ) ) {
			return array(
				'items'                    => $items,
				'images_found'             => 0,
				'broken_images'            => 0,
				'missing_featured_images'  => 0,
				'missing_attachment_files' => 0,
			);
		}

		$uploads                 = wp_get_upload_dir();
		$metadata                = wp_get_attachment_metadata( $attachment_id );
		$checks                  = array();
		$original_path           = get_attached_file( $attachment_id );
		$original_url            = wp_get_attachment_url( $attachment_id );
		$missing_attachment_files = 0;
		$checked_files           = 0;

		if ( $original_path ) {
			$checks[] = array(
				'path'  => $original_path,
				'url'   => $original_url,
				'label' => __( 'Original file is missing', 'kreativ-broken-image-finder' ),
			);
		}

		if ( ! empty( $metadata['original_image'] ) && function_exists( 'wp_get_original_image_path' ) && function_exists( 'wp_get_original_image_url' ) ) {
			$unscaled = wp_get_original_image_path( $attachment_id );
			if ( $unscaled && $unscaled !== $original_path ) {
				$checks[] = array(
					'path'  => $unscaled,
					'url'   => wp_get_original_image_url( $attachment_id ),
					'label' => __( 'Unscaled original file is missing', 'kreativ-broken-image-finder' ),
				);
			}
		}

		if ( ! empty( $metadata['file'] ) && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$relative_dir = trailingslashit( dirname( $metadata['file'] ) );
			$relative_dir = './' === $relative_dir ? '' : $relative_dir;

			foreach ( $metadata['sizes'] as $size_name => $size_data ) {
				if ( empty( $size_data['file'] ) ) {
					continue;
				}

				$relative_file = $relative_dir . $size_data['file'];
				$checks[]      = array(
					'path'  => trailingslashit( $uploads['basedir'] ) . $relative_file,
					'url'   => trailingslashit( $uploads['baseurl'] ) . $relative_file,
					'label' => sprintf(
						/* translators: %s: image size name. */
						__( 'Generated image size "%s" is missing', 'kreativ-broken-image-finder' ),
						$size_name
					),
				);
			}
		}

		foreach ( $checks as $check ) {
			if ( $this->is_result_ignored( $attachment_id, $check['url'] ) ) {
				continue;
			}

			$checked_files++;

			if ( ! file_exists( $check['path'] ) ) {
				$missing_attachment_files++;

				$items[] = array(
					'post_id'     => $attachment_id,
					'post_title'  => $post_title,
					'post_type'   => 'attachment',
					'image_url'   => $check['url'],
					'source'      => 'media_library',
					'status_code' => '',
					'error'       => $check['label'],
				);
			}
		}

		return array(
			'items'                    => $items,
			'images_found'             => $checked_files,
			'broken_images'            => 0,
			'missing_featured_images'  => 0,
			'missing_attachment_files' => $missing_attachment_files,
		);
	}

	/**
	 * Find all image URLs in post content.
	 *
	 * @param string $content Post content.
	 * @return array
	 */
	protected function find_images_in_content( $content ) {
		$urls = array();

		if ( empty( $content ) ) {
			return $urls;
		}

		if ( preg_match_all( '/<(?:img|source)\b[^>]*>/i', $content, $matches ) ) {
			foreach ( $matches[0] as $tag ) {
				$is_source = 0 === stripos( $tag, '<source' );
				foreach ( array( 'src', 'data-src', 'data-lazy-src', 'data-original', 'data-actualsrc', 'data-full-url' ) as $attribute ) {
					$url = $this->get_tag_attribute( $tag, $attribute );

					if ( $this->is_checkable_image_reference( $url ) && ( ! $is_source || $this->is_probable_image_url( $url ) ) ) {
						$urls[] = $url;
					}
				}

				foreach ( array( 'srcset', 'data-srcset', 'data-lazy-srcset' ) as $attribute ) {
					$srcset = $this->get_tag_attribute( $tag, $attribute );
					$urls   = array_merge( $urls, $this->extract_urls_from_srcset( $srcset ) );
				}
			}
		}

		if ( preg_match_all( '/url\(\s*([\'"]?)(.*?)\1\s*\)/i', $content, $matches ) ) {
			foreach ( $matches[2] as $url ) {
				if ( $this->is_probable_image_url( $url ) || ( $this->is_checkable_image_reference( $url ) && ! pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) ) ) {
					$urls[] = trim( $url );
				}
			}
		}

		if ( preg_match_all( '/(?<!\[)\[gallery\b([^\]]*)\]/i', $content, $galleries ) ) {
			foreach ( $galleries[1] as $attributes ) {
				$args = shortcode_parse_atts( $attributes );
				$ids  = $args['ids'] ?? $args['include'] ?? '';
				foreach ( wp_parse_id_list( $ids ) as $id ) {
					$url = $id ? wp_get_attachment_image_url( $id, 'full' ) : false;
					if ( $url ) {
						$urls[] = $url;
					}
				}
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/** Numbers are only attachment candidates in image-related fields. */
	private function is_image_field( $key ) {
		return (bool) preg_match( '/(?:^|[_-])(?:images?|imgs?|gallery|galleries|photos?|pictures?|thumbnail|banner|cover|logo|avatar|background|attachment)(?:[_-]?(?:ids?|\d+))?$/i', $key );
	}

	/** Bound decoding and traversal, including recursive serialized arrays. */
	private function find_images_in_value( $value, $resolve_attachment_ids = false, $depth = 0, &$remaining = 10000 ) {
		$urls = array();
		if ( $depth > 12 || --$remaining < 0 || null === $value || is_bool( $value ) ) {
			return $urls;
		}

		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( 0 === strpos( $value, 'a:' ) && is_serialized( $value ) ) {
				// Never instantiate objects from post metadata.
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- maybe_unserialize cannot disable object instantiation or limit depth.
				$decoded = @unserialize( $value, array( 'allowed_classes' => false, 'max_depth' => 16 ) );
				if ( is_array( $decoded ) ) {
					$value = $decoded;
				}
			} elseif ( isset( $value[0] ) && ( '{' === $value[0] || '[' === $value[0] ) ) {
				$decoded = json_decode( $value, true, 16 );
				if ( is_array( $decoded ) ) {
					$value = $decoded;
				}
			}
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $nested_value ) {
				if ( $remaining <= 0 ) {
					break;
				}
				$is_id = $this->is_image_field( $key ) || ( $resolve_attachment_ids && ( is_int( $key ) || in_array( strtolower( $key ), array( 'id', 'ids' ), true ) ) );
				foreach ( $this->find_images_in_value( $nested_value, $is_id, $depth + 1, $remaining ) as $url ) {
					$urls[ $url ] = true;
				}
			}
			return array_keys( $urls );
		}

		if ( $resolve_attachment_ids && is_string( $value ) && preg_match( '/^\d+(?:\s*,\s*\d+)+$/D', $value ) ) {
			return $this->find_images_in_value( explode( ',', $value ), true, $depth + 1, $remaining );
		}

		if ( $resolve_attachment_ids && is_numeric( $value ) && (int) $value > 0 && (string) (int) $value === (string) $value && wp_attachment_is_image( (int) $value ) ) {
			$image_url = wp_get_attachment_image_url( (int) $value, 'full' );

			return $image_url ? array( $image_url ) : array();
		}

		if ( ! is_string( $value ) ) {
			return $urls;
		}

		$urls = $this->find_images_in_content( $value );
		$value = trim( $value );

		if ( $this->is_probable_image_url( $value ) ) {
			$urls[] = $value;
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Determine whether a standalone field value appears to be an image URL.
	 *
	 * @param string $value Field value.
	 * @return bool
	 */
	private function is_probable_image_url( $value ) {
		if ( ! $this->is_checkable_image_reference( $value ) ) {
			return false;
		}

		return ! preg_match( '/[\s<>"\']/', $value ) && (bool) preg_match( '/\.(?:avif|bmp|gif|ico|jpe?g|png|svg|webp)(?:[?#].*)?$/iD', $value );
	}

	/**
	 * Get one HTML attribute from a tag-like string.
	 *
	 * @param string $tag HTML tag.
	 * @param string $attribute Attribute name.
	 * @return string
	 */
	private function get_tag_attribute( $tag, $attribute ) {
		$pattern = '/\s' . preg_quote( $attribute, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';

		if ( ! preg_match( $pattern, $tag, $matches ) ) {
			return '';
		}

		for ( $i = 1; $i <= 3; $i++ ) {
			if ( isset( $matches[ $i ] ) && '' !== $matches[ $i ] ) {
				return html_entity_decode( trim( $matches[ $i ] ), ENT_QUOTES, get_bloginfo( 'charset' ) );
			}
		}

		return '';
	}

	/**
	 * Extract URLs from an img/source srcset value.
	 *
	 * @param string $srcset Srcset attribute value.
	 * @return array
	 */
	private function extract_urls_from_srcset( $srcset ) {
		$urls = array();

		if ( '' === $srcset ) {
			return $urls;
		}

		// A comma inside a URL (e.g. a CDN transformation) is not a separator.
		$offset = 0;
		while ( preg_match( '/\G[\s,]*([^\s,]\S*)/', $srcset, $match, 0, $offset ) ) {
			$offset += strlen( $match[0] );
			$url     = rtrim( $match[1], ',' );
			if ( $this->is_checkable_image_reference( $url ) ) {
				$urls[] = $url;
			}
			if ( $url === $match[1] ) {
				$comma = strpos( $srcset, ',', $offset );
				if ( false === $comma ) {
					break;
				}
				$offset = $comma + 1;
			}
		}

		return $urls;
	}

	/**
	 * Determine if a discovered reference should be checked as an image.
	 *
	 * @param string $url Image reference.
	 * @return bool
	 */
	private function is_checkable_image_reference( $url ) {
		$url = trim( (string) $url );

		return '' !== $url && '#' !== $url[0] && ! preg_match( '/[\x00-\x1f<>]/', $url )
			&& ( ! preg_match( '/^[a-z][a-z0-9+.-]*:/i', $url ) || preg_match( '#^https?://#i', $url ) );
	}

	/**
	 * Check if a given image URL is broken.
	 *
	 * @param string $url Image URL.
	 * @return array
	 */
	protected function check_image_url( $url, $base_url = '' ) {
		$result = array(
			'is_broken'     => false,
			'status_code'   => 0,
			'error_message' => '',
		);

		$url = $this->normalize_image_url( $url, $base_url );

		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return $result;
		}

		if ( isset( $this->url_check_cache[ $url ] ) ) {
			return $this->url_check_cache[ $url ];
		}

		// Throttle actual requests, not repeated references to a cached image.
		usleep( 150000 );
		$response = wp_safe_remote_head( $url, $this->get_request_args() );

		if ( $this->should_retry_with_get( $response ) ) {
			$response = wp_safe_remote_get( $url, $this->get_request_args() );
		}

		if ( is_wp_error( $response ) ) {
			$result['is_broken']     = true;
			$result['status_code']   = 0;
			$result['error_message'] = $response->get_error_message();
			$this->url_check_cache[ $url ] = $result;
			return $result;
		}

		$status_code             = wp_remote_retrieve_response_code( $response );
		$result['status_code']   = (int) $status_code;

		$content_type = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
		if ( 204 === $status_code || ( 200 === $status_code && in_array( $content_type, array( 'text/html', 'application/xhtml+xml' ), true ) ) ) {
			$result['is_broken'] = true;
			$result['error_message'] = __( 'The server returned an empty response or an HTML page instead of an image.', 'kreativ-broken-image-finder' );
		} elseif ( $status_code >= 400 || $status_code < 200 ) {
			$result['is_broken']     = true;
			$result['error_message'] = sprintf(
				/* translators: %d: HTTP status code. */
				__( 'HTTP status %d', 'kreativ-broken-image-finder' ),
				$status_code
			);
		}

		$this->url_check_cache[ $url ] = $result;

		return $result;
	}

	/** Read pre-1.3.3 reports until the first successful replacement. */
	private function get_report() {
		$report = get_option( self::OPTION_REPORT, false );
		if ( false !== $report ) {
			return $report;
		}
		return array(
			'results' => get_option( self::OPTION_RESULTS, array() ),
			'stats'   => get_option( self::OPTION_STATS, array() ),
		);
	}

	/** Save rows and counts together. An unchanged option also returns false. */
	private function save_report( $results, $stats ) {
		$report = array( 'results' => $results, 'stats' => $stats );
		if ( ! update_option( self::OPTION_REPORT, $report, false ) && get_option( self::OPTION_REPORT ) !== $report ) {
			return new WP_Error( 'kbif_save', __( 'Could not save the report. Your previous report is unchanged.', 'kreativ-broken-image-finder' ) );
		}
		delete_option( self::OPTION_RESULTS );
		delete_option( self::OPTION_STATS );
		return true;
	}

	/** Serialize individual steps, not the lifetime of a browser tab. */
	private function scan_step( $step, $id = '', $pointer = 0, $batch_size = 5 ) {
		$lock = (int) get_option( self::OPTION_LOCK );
		if ( $lock && $lock < time() - 600 ) {
			delete_option( self::OPTION_LOCK );
		}
		if ( ! add_option( self::OPTION_LOCK, time(), '', false ) ) {
			return new WP_Error( 'kbif_busy', __( 'A scan step is already running. Please wait and try again.', 'kreativ-broken-image-finder' ) );
		}
		try {
			return $this->run_scan_step( $step, $id, $pointer, $batch_size );
		} finally {
			delete_option( self::OPTION_LOCK );
		}
	}

	private function run_scan_step( $step, $id, $pointer, $batch_size ) {
		if ( 'init' === $step ) {
			$progress = array(
				'id'         => wp_generate_uuid4(),
				'pointer'    => 0,
				'batch_size' => max( 1, (int) $batch_size ),
				'started_at' => microtime( true ),
				'results'    => array(),
				'urls'       => array(),
				'stats'      => array(
					'total_posts'              => $this->count_scannable_items(),
					'total_images_found'       => 0,
					'broken_images'            => 0,
					'missing_featured_images'  => 0,
					'missing_attachment_files' => 0,
					'scan_time'                => 0,
				),
			);
			delete_option( self::OPTION_QUEUE );
			delete_option( self::OPTION_URL_CACHE );
		} else {
			$progress = get_option( self::OPTION_PROGRESS, array() );
			if ( ! isset( $progress['id'] ) || $id !== $progress['id'] || $pointer !== $progress['pointer'] ) {
				return new WP_Error( 'kbif_stale', __( 'The scan changed or this batch was already processed. Start a new scan.', 'kreativ-broken-image-finder' ) );
			}
			$total = $progress['stats']['total_posts'];
			if ( 'finish' === $step && $pointer === $total ) {
				$progress['stats']['scan_time'] = round( microtime( true ) - $progress['started_at'], 2 );
				$saved = $this->save_report( $progress['results'], $progress['stats'] );
				if ( ! is_wp_error( $saved ) ) {
					delete_option( self::OPTION_PROGRESS );
				}
				return $saved;
			}
			if ( 'process' !== $step || $pointer >= $total ) {
				return new WP_Error( 'kbif_step', __( 'Invalid or incomplete scan.', 'kreativ-broken-image-finder' ) );
			}
			$posts = $this->get_scan_batch_items( $pointer, min( $progress['batch_size'], $total - $pointer ) );
			if ( empty( $posts ) ) {
				return new WP_Error( 'kbif_changed', __( 'The number of items changed. Please run the scan again.', 'kreativ-broken-image-finder' ) );
			}
			$this->url_check_cache = $progress['urls'];
			unset( $progress['urls'] );
			foreach ( $posts as $post_id ) {
				$data = 'attachment' === get_post_type( $post_id ) ? $this->scan_media_attachment( $post_id ) : $this->scan_single_post( $post_id );
				foreach ( $data['items'] as $row ) {
					$progress['results'][] = $row;
				}
				$progress['stats']['total_images_found'] += $data['images_found'];
				foreach ( array( 'broken_images', 'missing_featured_images', 'missing_attachment_files' ) as $counter ) {
					$progress['stats'][ $counter ] += $data[ $counter ];
				}
			}
			$progress['urls'] = $this->url_check_cache;
			$this->url_check_cache = array();
			$progress['pointer'] += count( $posts );
		}

		if ( ! update_option( self::OPTION_PROGRESS, $progress, false ) ) {
			return new WP_Error( 'kbif_progress', __( 'Could not save scan progress. Your previous report is unchanged.', 'kreativ-broken-image-finder' ) );
		}
		return array(
			'id'       => $progress['id'],
			'pointer'  => $progress['pointer'],
			'total'    => $progress['stats']['total_posts'],
			'finished' => $progress['pointer'] === $progress['stats']['total_posts'],
		);
	}

	/**
	 * Get plugin settings with defaults applied.
	 *
	 * @return array
	 */
	private function get_settings() {
		$defaults = array(
			'missing_featured_mode'       => 'all',
			'missing_featured_post_types' => array(),
			'ignored_urls'                => array(),
			'ignored_domains'             => array(),
			'ignored_post_ids'            => array(),
			'feature_generation_mode'     => 'template',
			'feature_image_size'          => '1536x1024',
			'feature_image_style'         => 'Editorial illustration, clean composition, modern magazine style',
			'feature_prompt_suffix'       => '',
			'feature_template_label'      => '',
			'feature_template_primary_color' => '#102A43',
			'feature_template_accent_color'  => '#00A6A6',
		);

		$settings = get_option( self::OPTION_SETTINGS, array() );
		$settings = wp_parse_args( $settings, $defaults );
		$settings['missing_featured_mode'] = in_array( $settings['missing_featured_mode'], array( 'all', 'none', 'selected' ), true ) ? $settings['missing_featured_mode'] : 'all';
		$settings['missing_featured_post_types'] = array_values(
			array_intersect(
				array_map( 'sanitize_key', (array) $settings['missing_featured_post_types'] ),
				$this->get_scannable_post_types()
			)
		);
		$settings['ignored_urls']       = array_values( array_unique( array_filter( array_map( 'esc_url_raw', (array) $settings['ignored_urls'] ) ) ) );
		$settings['ignored_domains']    = array_values( array_unique( array_filter( array_map( array( $this, 'normalize_domain' ), (array) $settings['ignored_domains'] ) ) ) );
		$settings['ignored_post_ids']   = array_values( array_unique( array_filter( array_map( 'absint', (array) $settings['ignored_post_ids'] ) ) ) );
		$settings['feature_generation_mode'] = in_array( $settings['feature_generation_mode'], array( 'wordpress_ai', 'template' ), true ) ? $settings['feature_generation_mode'] : 'template';
		$settings['feature_image_size'] = in_array( $settings['feature_image_size'], array( '1024x1024', '1536x1024', '1024x1536' ), true ) ? $settings['feature_image_size'] : '1536x1024';
		$settings['feature_template_primary_color'] = sanitize_hex_color( $settings['feature_template_primary_color'] ) ? sanitize_hex_color( $settings['feature_template_primary_color'] ) : '#102A43';
		$settings['feature_template_accent_color']  = sanitize_hex_color( $settings['feature_template_accent_color'] ) ? sanitize_hex_color( $settings['feature_template_accent_color'] ) : '#00A6A6';

		return $settings;
	}

	/** Generate an inline image through the configured WordPress AI provider. */
	private function request_feature_image_from_wordpress_ai( $prompt ) {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! class_exists( 'WordPress\\AiClient\\Files\\Enums\\FileTypeEnum' ) ) {
			return new WP_Error( 'kbif_wordpress_ai_unavailable', __( 'WordPress AI Client is unavailable. Use WordPress 7.0 or install a compatible AI Client.', 'kreativ-broken-image-finder' ) );
		}
		$timeout = function( $seconds ) {
			return max( 120, (int) $seconds );
		};
		add_filter( 'wp_ai_client_default_request_timeout', $timeout );
		try {
			$builder = wp_ai_client_prompt( $prompt )->as_output_file_type( \WordPress\AiClient\Files\Enums\FileTypeEnum::inline() );
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout );
		}
		$supported = $builder->is_supported_for_image_generation();
		if ( is_wp_error( $supported ) ) {
			return $supported;
		}
		if ( ! $supported ) {
			return new WP_Error( 'kbif_wordpress_ai_unsupported', __( 'Configure a WordPress AI provider that supports image generation.', 'kreativ-broken-image-finder' ) );
		}
		$file = $builder->generate_image();
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! is_object( $file ) || ! method_exists( $file, 'getBase64Data' ) || ! $file->getBase64Data() ) {
			return new WP_Error( 'kbif_missing_image_data', __( 'The AI provider did not return an inline image.', 'kreativ-broken-image-finder' ) );
		}
		$bytes = base64_decode( $file->getBase64Data(), true );
		return false === $bytes ? new WP_Error( 'kbif_invalid_image_data', __( 'Could not decode image data returned by the AI provider.', 'kreativ-broken-image-finder' ) ) : $bytes;
	}

	/**
	 * Create an attachment from image bytes.
	 *
	 * @param string $image_bytes Image bytes.
	 * @param int    $post_id Post ID.
	 * @param string $post_title Post title.
	 * @return int|WP_Error
	 */
	private function create_feature_image_attachment( $image_bytes, $post_id, $post_title ) {
		$info = is_string( $image_bytes ) && strlen( $image_bytes ) <= 20 * MB_IN_BYTES ? @getimagesizefromstring( $image_bytes ) : false;
		$extensions = array( 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp' );
		if ( ! $info || empty( $info['mime'] ) || ! isset( $extensions[ $info['mime'] ] ) || empty( $info[0] ) || empty( $info[1] ) || $info[0] > 4096 || $info[1] > 4096 ) {
			return new WP_Error( 'kbif_invalid_image_data', __( 'The generated file is not a supported image or exceeds the image limits.', 'kreativ-broken-image-finder' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$upload = wp_upload_bits( sanitize_title( $post_title ) . '-featured.' . $extensions[ $info['mime'] ], null, $image_bytes );
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'kbif_upload_failed', $upload['error'] );
		}
		$editor = wp_get_image_editor( $upload['file'] );
		if ( is_wp_error( $editor ) ) {
			wp_delete_file( $upload['file'] );
			return new WP_Error( 'kbif_invalid_image_data', __( 'The generated image could not be decoded.', 'kreativ-broken-image-finder' ) );
		}

		$filetype = wp_check_filetype( $upload['file'] );
		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $filetype['type'],
				'post_title'     => sanitize_text_field( $post_title . ' Featured Image' ),
				'post_status'    => 'inherit',
			),
			$upload['file'],
			$post_id,
			true
		);
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $upload['file'] );
			return $attachment_id;
		}

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );

		return $attachment_id;
	}

	/**
	 * Create a PNG title-card attachment without external generation.
	 *
	 * @param WP_Post $post Post to illustrate.
	 * @param array   $settings Plugin settings.
	 * @return int|WP_Error
	 */
	private function create_feature_template_attachment( $post, $settings ) {
		$bytes = $this->render_feature_template_png( $post, $settings );
		return is_wp_error( $bytes ) ? $bytes : $this->create_feature_image_attachment( $bytes, $post->ID, $post->post_title );
	}

	/** Render a local, readable title card without sending post data anywhere. */
	private function render_feature_template_png( $post, $settings ) {
		$font = __DIR__ . '/assets/fonts/Lato-Regular.ttf';
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagepng' ) || ! function_exists( 'imagettftext' ) || ! function_exists( 'imagettfbbox' ) || ! $this->feature_template_font_usable( $font ) ) {
			return new WP_Error( 'kbif_missing_gd', __( 'Local title cards require PHP GD with PNG and FreeType support and the bundled font.', 'kreativ-broken-image-finder' ) );
		}
		$size = $this->get_feature_template_dimensions( $settings['feature_image_size'] );
		$width = $size['width'];
		$height = $size['height'];
		$image = imagecreatetruecolor( $width, $height );
		if ( ! $image ) {
			return new WP_Error( 'kbif_image_creation_failed', __( 'Could not create the local title card.', 'kreativ-broken-image-finder' ) );
		}
		$primary = sscanf( $settings['feature_template_primary_color'], '#%02x%02x%02x' );
		$accent = sscanf( $settings['feature_template_accent_color'], '#%02x%02x%02x' );
		// Keep the background dark enough for readable white text, even for light brand colors.
		for ( $y = 0; $y < $height; $y++ ) {
			$shade = 0.34 + 0.16 * $y / $height;
			$background = imagecolorallocate( $image, (int) ( $primary[0] * $shade ), (int) ( $primary[1] * $shade ), (int) ( $primary[2] * $shade ) );
			imageline( $image, 0, $y, $width, $y, $background );
		}
		$highlight = imagecolorallocate( $image, $accent[0], $accent[1], $accent[2] );
		$white = imagecolorallocate( $image, 255, 255, 255 );
		$margin = (int) ( min( $width, $height ) * 0.08 );
		imagefilledrectangle( $image, $margin, (int) ( $height * 0.18 ), $margin + (int) ( $width * 0.13 ), (int) ( $height * 0.18 ) + 7, $highlight );
		$label = $this->get_feature_template_text( ! empty( $settings['feature_template_label'] ) ? $settings['feature_template_label'] : get_bloginfo( 'name' ), 60 );
		$label_lines = $this->wrap_feature_text_pixels( $label, 22, $font, $width - 2 * $margin );
		if ( ! empty( $label_lines[0] ) && ! $this->draw_feature_template_text( $image, 22, $margin, (int) ( $height * 0.14 ), $white, $font, $label_lines[0] ) ) {
			return new WP_Error( 'kbif_font_render_failed', __( 'Could not render text on the local title card. Check the server\'s GD and FreeType support.', 'kreativ-broken-image-finder' ) );
		}
		$title = $this->get_feature_template_text( $post->post_title, 140 );
		$title = $title ? $title : __( 'Untitled post', 'kreativ-broken-image-finder' );
		$font_size = 64;
		do {
			$lines = $this->wrap_feature_text_pixels( $title, $font_size, $font, $width - 2 * $margin );
			if ( count( $lines ) <= 4 ) {
				break;
			}
			$font_size -= 4;
		} while ( $font_size >= 32 );
		if ( count( $lines ) > 4 ) {
			$lines = array_slice( $lines, 0, 4 );
			$characters = preg_split( '//u', rtrim( $lines[3] ), -1, PREG_SPLIT_NO_EMPTY );
			do {
				$truncated = implode( '', $characters ) . '...';
				$box = imagettfbbox( $font_size, 0, $font, $truncated );
				if ( $box && $box[2] - $box[0] <= $width - 2 * $margin ) {
					break;
				}
				array_pop( $characters );
			} while ( $characters );
			$lines[3] = $truncated;
		}
		$line_height = (int) ( $font_size * 1.75 );
		$baseline = (int) ( $height * 0.34 );
		foreach ( $lines as $index => $line ) {
			if ( ! $this->draw_feature_template_text( $image, $font_size, $margin, $baseline + $index * $line_height, $white, $font, $line ) ) {
				return new WP_Error( 'kbif_font_render_failed', __( 'Could not render text on the local title card. Check the server\'s GD and FreeType support.', 'kreativ-broken-image-finder' ) );
			}
		}
		$excerpt = has_excerpt( $post ) ? $this->get_feature_template_text( $post->post_excerpt, 180 ) : '';
		$excerpt_y = $baseline + count( $lines ) * $line_height + 35;
		if ( $excerpt && $excerpt_y + 90 < $height - $margin ) {
			foreach ( array_slice( $this->wrap_feature_text_pixels( $excerpt, 24, $font, $width - 2 * $margin ), 0, 2 ) as $index => $line ) {
				if ( ! $this->draw_feature_template_text( $image, 24, $margin, $excerpt_y + 42 * $index, $white, $font, $line ) ) {
					return new WP_Error( 'kbif_font_render_failed', __( 'Could not render text on the local title card. Check the server\'s GD and FreeType support.', 'kreativ-broken-image-finder' ) );
				}
			}
		}
		imagefilledrectangle( $image, $margin, $height - $margin, $width - $margin, $height - $margin + 3, $highlight );
		ob_start();
		$ok = imagepng( $image );
		$bytes = ob_get_clean();
		if ( PHP_VERSION_ID < 80000 ) {
			imagedestroy( $image );
		}
		return $ok ? $bytes : new WP_Error( 'kbif_image_creation_failed', __( 'Could not encode the local title card.', 'kreativ-broken-image-finder' ) );
	}

	/** Check actual font support; some GD builds report FreeType but cannot use it. */
	private function feature_template_font_usable( $font ) {
		if ( ! is_readable( $font ) || ! function_exists( 'imagettfbbox' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- GD emits warnings for unusable fonts or missing FreeType.
		return false !== @imagettfbbox( 22, 0, $font, 'Test' );
	}

	/** Return failure rather than saving a card with missing text. */
	private function draw_feature_template_text( $image, $size, $x, $y, $color, $font, $text ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Convert GD warnings into an actionable error.
		return false !== @imagettftext( $image, $size, 0, $x, $y, $color, $font, $text );
	}

	/** Wrap by measured font width, including long words and multibyte characters. */
	private function wrap_feature_text_pixels( $text, $font_size, $font, $max_width ) {
		$characters = preg_split( '//u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $characters ) {
			return array( '' );
		}
		$lines = array();
		$line = '';
		foreach ( $characters as $character ) {
			$candidate = $line . $character;
			$box = imagettfbbox( $font_size, 0, $font, $candidate );
			if ( $box && $box[2] - $box[0] > $max_width && '' !== $line ) {
				$split = strrpos( $line, ' ' );
				if ( false !== $split ) {
					$lines[] = rtrim( substr( $line, 0, $split ) );
					$line = ltrim( substr( $line, $split + 1 ) ) . $character;
				} else {
					$lines[] = $line;
					$line = ltrim( $character );
				}
			} else {
				$line = $candidate;
			}
		}
		if ( '' !== $line || empty( $lines ) ) {
			$lines[] = $line;
		}
		return $lines;
	}

	private function get_feature_template_dimensions( $image_size ) {
		$dimensions = array(
			'1024x1024' => array( 'width' => 1024, 'height' => 1024 ),
			'1536x1024' => array( 'width' => 1536, 'height' => 1024 ),
			'1024x1536' => array( 'width' => 1024, 'height' => 1536 ),
		);

		return isset( $dimensions[ $image_size ] ) ? $dimensions[ $image_size ] : $dimensions['1536x1024'];
	}

	private function get_feature_template_text( $text, $limit ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( $text ) ) ) );
		preg_match_all( '/./us', $text, $characters );
		return implode( '', array_slice( $characters[0], 0, $limit ) );
	}

	private function build_feature_prompt( $post, $settings ) {
		$title   = $this->get_feature_template_text( $post->post_title, 200 );
		$excerpt = has_excerpt( $post ) ? $this->get_feature_template_text( $post->post_excerpt, 400 ) : '';
		$content = $this->get_feature_template_text( $post->post_content, 900 );
		$style   = ! empty( $settings['feature_image_style'] ) ? $settings['feature_image_style'] : 'Editorial illustration, clean composition, modern magazine style';
		$parts   = array(
			'Create a high-quality article featured image.',
			'Title: ' . $title . '.',
			'Style: ' . $style . '.',
			'Avoid text overlays, logos, watermarks, UI mockups, and split-screen layouts.',
			'Use a strong focal point and editorial composition.',
		);
		if ( $excerpt ) {
			$parts[] = 'Excerpt: ' . $excerpt . '.';
		}
		if ( $content ) {
			$parts[] = 'Article summary: ' . $content . '.';
		}
		if ( ! empty( $settings['feature_prompt_suffix'] ) ) {
			$parts[] = trim( $settings['feature_prompt_suffix'] );
		}

		return implode( ' ', $parts );
	}

	private function get_feature_post_id_from_request() {
		// Each caller verifies its action nonce before reading the post ID.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['post_id'] ) || is_array( $_POST['post_id'] ) ) {
			wp_die( esc_html__( 'Missing post ID.', 'kreativ-broken-image-finder' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return absint( wp_unslash( $_POST['post_id'] ) );
	}

	private function redirect_to_feature_post_editor( $post_id, $result, $success_message ) {
		set_transient( 'kbif_notice_' . get_current_user_id() . '_' . $post_id, array( 'message' => is_wp_error( $result ) ? $result->get_error_message() : $success_message ), 60 );
		$url = add_query_arg(
			array(
				'post'           => $post_id,
				'action'         => 'edit',
			),
			admin_url( 'post.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	private function lock_feature_generation( $post_id ) {
		return add_option( 'kbif_generation_lock_' . $post_id, time(), '', false );
	}

	private function unlock_feature_generation( $post_id ) {
		delete_option( 'kbif_generation_lock_' . $post_id );
	}

	private function is_feature_generation_locked( $post_id ) {
		$lock_time = (int) get_option( 'kbif_generation_lock_' . $post_id );
		if ( ! $lock_time ) {
			return false;
		}
		if ( $lock_time < ( time() - 300 ) ) {
			$this->unlock_feature_generation( $post_id );
			return false;
		}

		return true;
	}

	private function refresh_findings_for_post( $post_id ) {
		$this->url_check_cache = array();
		$scan_data = 'attachment' === get_post_type( $post_id ) ? $this->scan_media_attachment( $post_id ) : $this->scan_single_post( $post_id );
		$results = $this->get_report()['results'];
		$results = array_values(
			array_filter(
				$results,
				function( $row ) use ( $post_id ) {
					return empty( $row['post_id'] ) || (int) $row['post_id'] !== $post_id;
				}
			)
		);
		return $this->sync_result_counts_to_stats( array_merge( $results, $scan_data['items'] ) );
	}

	/**
	 * Determine whether a post type should be flagged for missing featured images.
	 *
	 * @param string $post_type Post type name.
	 * @return bool
	 */
	private function should_report_missing_featured_image( $post_type ) {
		$settings = $this->get_settings();

		if ( ! post_type_supports( $post_type, 'thumbnail' ) || 'none' === $settings['missing_featured_mode'] ) {
			return false;
		}

		if ( 'selected' === $settings['missing_featured_mode'] ) {
			return in_array( $post_type, $settings['missing_featured_post_types'], true );
		}

		return true;
	}

	/**
	 * Determine whether a potential result should be skipped.
	 *
	 * @param int    $post_id Post or attachment ID.
	 * @param string $url Image URL.
	 * @return bool
	 */
	private function is_result_ignored( $post_id, $url ) {
		$settings = $this->get_settings();
		$post_id  = absint( $post_id );
		$url      = trim( (string) $url );

		if ( $post_id > 0 && in_array( $post_id, $settings['ignored_post_ids'], true ) ) {
			return true;
		}

		if ( '' !== $url && in_array( $url, $settings['ignored_urls'], true ) ) {
			return true;
		}

		$domain = $this->normalize_domain( $url );

		return '' !== $domain && in_array( $domain, $settings['ignored_domains'], true );
	}

	/**
	 * Sanitize a newline or comma separated text list.
	 *
	 * @param string|array $value Raw value.
	 * @return array
	 */
	private function sanitize_textarea_list( $value ) {
		$items = is_array( $value ) ? $value : preg_split( '/[\r\n,]+/', (string) $value );
		$items = array_map( 'trim', (array) $items );
		$items = array_map( 'esc_url_raw', $items );

		return array_values( array_unique( array_filter( $items ) ) );
	}

	/**
	 * Sanitize a newline or comma separated domain list.
	 *
	 * @param string|array $value Raw value.
	 * @return array
	 */
	private function sanitize_domain_list( $value ) {
		$items = is_array( $value ) ? $value : preg_split( '/[\r\n,]+/', (string) $value );
		$items = array_map( array( $this, 'normalize_domain' ), (array) $items );

		return array_values( array_unique( array_filter( $items ) ) );
	}

	/**
	 * Sanitize a newline or comma separated ID list.
	 *
	 * @param string|array $value Raw value.
	 * @return array
	 */
	private function sanitize_id_list( $value ) {
		$items = is_array( $value ) ? $value : preg_split( '/[\r\n,]+/', (string) $value );
		$items = array_map( 'absint', (array) $items );

		return array_values( array_unique( array_filter( $items ) ) );
	}

	/**
	 * Normalize a URL or host into a lowercase domain.
	 *
	 * @param string $value URL or domain.
	 * @return string
	 */
	private function normalize_domain( $value ) {
		$value = trim( strtolower( (string) $value ) );

		if ( '' === $value ) {
			return '';
		}

		if ( ( 0 === strpos( $value, '/' ) && 0 !== strpos( $value, '//' ) ) || false !== strpos( $value, ' ' ) ) {
			return '';
		}

		if ( false === strpos( $value, '://' ) && 0 !== strpos( $value, '//' ) && false !== strpos( $value, '/' ) ) {
			return '';
		}

		if ( false === strpos( $value, '://' ) && 0 !== strpos( $value, '//' ) ) {
			$value = 'https://' . $value;
		}

		$host = wp_parse_url( $value, PHP_URL_HOST );

		if ( ! $host ) {
			return '';
		}

		return preg_replace( '/^www\./', '', strtolower( $host ) );
	}

	/** Run the same verified scan steps in WP-CLI. */
	public function run_cli_scan( $assoc_args = array() ) {
		$state = $this->scan_step( 'init', '', 0, $assoc_args['batch-size'] ?? 20 );
		while ( ! is_wp_error( $state ) && ! $state['finished'] ) {
			$state = $this->scan_step( 'process', $state['id'], $state['pointer'] );
		}
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$saved = $this->scan_step( 'finish', $state['id'], $state['pointer'] );
		return is_wp_error( $saved ) ? $saved : $this->get_report();
	}

	/**
	 * Get public post types that should be scanned.
	 *
	 * @return array
	 */
	private function get_scannable_post_types() {
		$post_types = get_post_types(
			array(
				'public' => true,
			),
			'names'
		);

		unset( $post_types['attachment'] );

		return array_values( $post_types );
	}

	/**
	 * Count all published posts that should be scanned.
	 *
	 * @return int
	 */
	private function count_scannable_posts() {
		$total = 0;

		foreach ( $this->get_scannable_post_types() as $post_type ) {
			$counts = wp_count_posts( $post_type );

			if ( isset( $counts->publish ) ) {
				$total += (int) $counts->publish;
			}
		}

		return $total;
	}

	/**
	 * Count content posts plus image attachments included in a full scan.
	 *
	 * @return int
	 */
	private function count_scannable_items() {
		return $this->count_scannable_posts() + $this->count_scannable_media_attachments();
	}

	/**
	 * Count image attachments in the Media Library.
	 *
	 * @return int
	 */
	private function count_scannable_media_attachments() {
		$query = new WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => 'image',
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Get one scan batch of content post and image attachment IDs.
	 *
	 * @param int $offset Batch offset.
	 * @param int $batch_size Batch size.
	 * @return array
	 */
	private function get_scan_batch_items( $offset, $batch_size ) {
		$content_total = $this->count_scannable_posts();
		$items         = array();

		if ( $offset < $content_total ) {
			$content_limit = min( $batch_size, $content_total - $offset );
			$items         = get_posts(
				array(
					'post_type'              => $this->get_scannable_post_types(),
					'post_status'            => 'publish',
					'fields'                 => 'ids',
					'posts_per_page'         => $content_limit,
					'offset'                 => $offset,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
		}

		$remaining = $batch_size - count( $items );

		if ( $remaining > 0 ) {
			$attachment_offset = max( 0, $offset - $content_total );
			$attachments       = get_posts(
				array(
					'post_type'              => 'attachment',
					'post_status'            => 'inherit',
					'post_mime_type'         => 'image',
					'fields'                 => 'ids',
					'posts_per_page'         => $remaining,
					'offset'                 => $attachment_offset,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			$items = array_merge( $items, $attachments );
		}

		return $items;
	}

	/**
	 * Build request arguments for image checks.
	 *
	 * @return array
	 */
	private function get_request_args() {
		return array(
			'timeout'             => 10,
			'redirection'         => 3,
			'limit_response_size' => 1024,
		);
	}

	/**
	 * Get saved results filtered by current request parameters.
	 *
	 * @return array
	 */
	private function get_filtered_results_from_request() {
		$results = $this->get_report()['results'];

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_type_filter = isset( $_GET['kbif_post_type'] ) ? sanitize_text_field( wp_unslash( $_GET['kbif_post_type'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$source_filter = isset( $_GET['kbif_source'] ) ? sanitize_text_field( wp_unslash( $_GET['kbif_source'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status_filter = isset( $_GET['kbif_status'] ) ? sanitize_text_field( wp_unslash( $_GET['kbif_status'] ) ) : '';

		return array_values(
			array_filter(
				$results,
				function( $row ) use ( $post_type_filter, $source_filter, $status_filter ) {
					$row_post_type = isset( $row['post_type'] ) ? $row['post_type'] : '';
					$row_source    = isset( $row['source'] ) ? $row['source'] : '';
					$row_status    = isset( $row['status_code'] ) ? $row['status_code'] : '';

					if ( $post_type_filter && $row_post_type !== $post_type_filter ) {
						return false;
					}
					if ( $source_filter && $row_source !== $source_filter ) {
						return false;
					}
					if ( '' !== $status_filter && '' !== $row_status && intval( $status_filter ) !== intval( $row_status ) ) {
						return false;
					}
					if ( '' !== $status_filter && '' === $row_status ) {
						return false;
					}
					return true;
				}
			)
		);
	}

	/**
	 * Keep result-derived summary counts current after recheck or ignore actions.
	 *
	 * @param array $results Saved results.
	 */
	private function sync_result_counts_to_stats( $results ) {
		$stats = $this->get_report()['stats'];

		$stats['broken_images']            = 0;
		$stats['missing_featured_images']  = 0;
		$stats['missing_attachment_files'] = 0;

		foreach ( $results as $row ) {
			$source = isset( $row['source'] ) ? $row['source'] : '';

			if ( 'missing_featured' === $source ) {
				$stats['missing_featured_images']++;
			} elseif ( 'media_library' === $source ) {
				$stats['missing_attachment_files']++;
			} else {
				$stats['broken_images']++;
			}
		}

		return $this->save_report( $results, $stats );
	}

	/**
	 * Redirect back to the admin report.
	 *
	 * @param array $args Query args to add.
	 */
	private function redirect_to_admin_page( $args = array() ) {
		$url = wp_get_referer();

		if ( ! $url ) {
			$url = add_query_arg(
				array(
					'page' => 'kreativ-broken-image-finder',
				),
				admin_url( 'admin.php' )
			);
		}

		wp_safe_redirect( add_query_arg( $args, $url ) );
		exit;
	}

	/**
	 * Human-readable source label for report rows.
	 *
	 * @param string $source Result source.
	 * @return string
	 */
	private function get_finding_type( $row ) {
		$source = isset( $row['source'] ) ? $row['source'] : '';
		if ( 'missing_featured' === $source ) {
			return 'missing_featured';
		}
		if ( 'media_library' === $source ) {
			return 'missing_file';
		}
		$status = isset( $row['status_code'] ) ? (int) $row['status_code'] : 0;
		return in_array( $status, array( 404, 410 ), true ) ? 'missing_url' : 'verify';
	}

	private function get_finding_label( $row ) {
		switch ( $this->get_finding_type( $row ) ) {
			case 'missing_featured':
				return __( 'No featured image', 'kreativ-broken-image-finder' );
			case 'missing_file':
				return __( 'Missing local file', 'kreativ-broken-image-finder' );
			case 'missing_url':
				return __( 'URL reported missing', 'kreativ-broken-image-finder' );
			default:
				return __( 'Needs verification', 'kreativ-broken-image-finder' );
		}
	}

	private function get_source_label( $source ) {
		if ( 'featured' === $source ) {
			return __( 'Featured image', 'kreativ-broken-image-finder' );
		}

		if ( 'missing_featured' === $source ) {
			return __( 'Missing featured image', 'kreativ-broken-image-finder' );
		}

		if ( 'media_library' === $source ) {
			return __( 'Media Library file', 'kreativ-broken-image-finder' );
		}

		if ( 'excerpt' === $source ) {
			return __( 'Excerpt', 'kreativ-broken-image-finder' );
		}

		if ( 'custom_field' === $source ) {
			return __( 'Custom field', 'kreativ-broken-image-finder' );
		}

		return __( 'Content', 'kreativ-broken-image-finder' );
	}

	/**
	 * Determine whether a HEAD response should be retried with GET.
	 *
	 * @param array|WP_Error $response HTTP response.
	 * @return bool
	 */
	private function should_retry_with_get( $response ) {
		if ( is_wp_error( $response ) ) {
			return true;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );

		return in_array( $status_code, array( 403, 405, 501 ), true );
	}

	/**
	 * Normalize an image URL into an absolute HTTP(S) URL when possible.
	 *
	 * @param string $url Image URL from content.
	 * @param string $base_url Base document URL.
	 * @return string
	 */
	private function normalize_image_url( $url, $base_url = '' ) {
		$url = trim( $url );

		if ( ! $this->is_checkable_image_reference( $url ) ) {
			return '';
		}

		$url = explode( '#', $url, 2 )[0];
		if ( 0 === strpos( $url, '//' ) ) {
			$scheme = wp_parse_url( $base_url, PHP_URL_SCHEME );
			return ( $scheme ? $scheme : ( is_ssl() ? 'https' : 'http' ) ) . ':' . $url;
		}

		if ( preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}

		if ( 0 === strpos( $url, '/' ) ) {
			$parts = wp_parse_url( $base_url ? $base_url : home_url() );
			if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				return '';
			}
			return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $url;
		}

		if ( '' === $base_url || ! preg_match( '#^https?://#i', $base_url ) ) {
			return '';
		}

		return $this->build_absolute_url_from_base( $base_url, $url );
	}

	/**
	 * Resolve a relative URL against a base document URL.
	 *
	 * @param string $base_url Base document URL.
	 * @param string $relative_url Relative image URL.
	 * @return string
	 */
	private function build_absolute_url_from_base( $base_url, $relative_url ) {
		$base_parts = wp_parse_url( $base_url );

		if ( empty( $base_parts['scheme'] ) || empty( $base_parts['host'] ) ) {
			return '';
		}

		$base_root = $base_parts['scheme'] . '://' . $base_parts['host'];

		if ( ! empty( $base_parts['port'] ) ) {
			$base_root .= ':' . $base_parts['port'];
		}

		$fragment = '';
		$query    = '';

		if ( false !== strpos( $relative_url, '#' ) ) {
			list( $relative_url, $fragment ) = explode( '#', $relative_url, 2 );
			$fragment = '#' . $fragment;
		}

		if ( false !== strpos( $relative_url, '?' ) ) {
			list( $relative_url, $query ) = explode( '?', $relative_url, 2 );
			$query = '?' . $query;
		}

		$base_path      = isset( $base_parts['path'] ) ? $base_parts['path'] : '/';
		$base_directory = $this->get_url_path_directory( $base_path );
		$segments       = explode( '/', trim( $base_directory . $relative_url, '/' ) );
		$resolved       = array();

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}

			if ( '..' === $segment ) {
				array_pop( $resolved );
				continue;
			}

			$resolved[] = $segment;
		}

		return $base_root . '/' . implode( '/', $resolved ) . $query . $fragment;
	}

	/**
	 * Get the directory portion of a URL path.
	 *
	 * @param string $path URL path.
	 * @return string
	 */
	private function get_url_path_directory( $path ) {
		$path = '' === $path ? '/' : $path;

		if ( '/' === substr( $path, -1 ) ) {
			return $path;
		}

		return trailingslashit( dirname( $path ) );
	}

	/**
	 * Render admin page with filters + pagination.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$report   = $this->get_report();
		$results  = $report['results'];
		$has_scan = isset( $report['stats']['scan_time'] );
		$finding_counts = array( 'missing_url' => 0, 'verify' => 0 );
		foreach ( $results as $result ) {
			$type = $this->get_finding_type( $result );
			if ( isset( $finding_counts[ $type ] ) ) {
				++$finding_counts[ $type ];
			}
		}
		$settings = $this->get_settings();
		$stats   = wp_parse_args(
			$report['stats'],
			array(
				'total_posts'             => 0,
				'total_images_found'      => 0,
				'broken_images'           => 0,
				'missing_featured_images' => 0,
				'missing_attachment_files' => 0,
				'scan_time'               => 0,
			)
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$scanned = isset( $_GET['kbif_scanned'] ) && '1' === $_GET['kbif_scanned'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$settings_updated = isset( $_GET['kbif_settings_updated'] ) && '1' === $_GET['kbif_settings_updated'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rechecked = isset( $_GET['kbif_rechecked'] ) && '1' === $_GET['kbif_rechecked'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ignored = isset( $_GET['kbif_ignored'] ) && '1' === $_GET['kbif_ignored'];

		// Filters.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post_type_filter = isset( $_GET['kbif_post_type'] ) ? sanitize_text_field( wp_unslash( $_GET['kbif_post_type'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$source_filter    = isset( $_GET['kbif_source'] ) ? sanitize_text_field( wp_unslash( $_GET['kbif_source'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status_filter    = isset( $_GET['kbif_status'] ) ? sanitize_text_field( wp_unslash( $_GET['kbif_status'] ) ) : '';

		// Distinct status codes.
		$distinct_status = array();
		foreach ( $results as $r ) {
			if ( '' === $r['status_code'] ) {
				continue;
			}
			if ( ! in_array( $r['status_code'], $distinct_status, true ) ) {
				$distinct_status[] = $r['status_code'];
			}
		}
		sort( $distinct_status );

		// Apply filters.
		$filtered_results = $this->get_filtered_results_from_request();

		// Pagination.
		$per_page    = 20;
		$total       = count( $filtered_results );
		$total_pages = max( 1, ceil( $total / $per_page ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended		
		$current_page = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
		$current_page = min( $current_page, $total_pages );

		$offset        = ( $current_page - 1 ) * $per_page;
		$paged_results = array_slice( $filtered_results, $offset, $per_page );

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Kreativ Broken Image Finder', 'kreativ-broken-image-finder' ); ?></h1>

			<p><?php esc_html_e( 'Keep this tab open while the scan runs. The previous report stays available until the new scan finishes.', 'kreativ-broken-image-finder' ); ?></p>
			<details class="kbif-guide" <?php echo $has_scan ? '' : 'open'; ?>>
				<summary><?php esc_html_e( 'How to scan and fix findings', 'kreativ-broken-image-finder' ); ?></summary>
				<ol>
					<li><?php esc_html_e( 'Choose your featured-image rule below, then run a full scan. Large sites can take longer; keep this page open until the scan finishes.', 'kreativ-broken-image-finder' ); ?></li>
					<li><?php esc_html_e( 'Review the source and field. A 404 or 410 means the server reported the URL missing; other errors can be temporary or caused by access restrictions.', 'kreativ-broken-image-finder' ); ?></li>
					<li><?php esc_html_e( 'Open the affected item to repair the image. For custom fields, find the named field in its editor or field plugin. Recheck the item after saving.', 'kreativ-broken-image-finder' ); ?></li>
				</ol>
				<p><?php esc_html_e( 'Scanning does not change your content. Only published items in public post types and image attachments are scanned; images generated solely by themes or external services may not be included.', 'kreativ-broken-image-finder' ); ?></p>
			</details>

			<?php if ( $scanned ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Scan completed. See the summary and report below.', 'kreativ-broken-image-finder' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $settings_updated ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Settings saved.', 'kreativ-broken-image-finder' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $rechecked ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Item rechecked and report updated.', 'kreativ-broken-image-finder' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $ignored ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Ignore rule added and matching results removed.', 'kreativ-broken-image-finder' ); ?></p>
				</div>
			<?php endif; ?>

			<p>
				<button id="kbif-start-scan" class="button button-primary">
					<?php esc_html_e( 'Run Full Scan', 'kreativ-broken-image-finder' ); ?>
				</button>
			</p>

			<div id="kbif-progress-wrapper">
				<div id="kbif-progress-container">
					<div id="kbif-progress-bar"></div>
				</div>
				<div id="kbif-progress-text">Starting...</div>
			</div>

			<h2 style="margin-top:2em;"><?php esc_html_e( 'Scan Settings', 'kreativ-broken-image-finder' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:700px;">
				<input type="hidden" name="action" value="kbif_save_settings">
				<?php wp_nonce_field( 'kbif_save_settings', 'kbif_settings_nonce' ); ?>

				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Missing featured image rule', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<fieldset>
									<label>
										<input type="radio" name="kbif_missing_featured_mode" value="all" <?php checked( $settings['missing_featured_mode'], 'all' ); ?>>
										<?php esc_html_e( 'Report missing featured images for all scanned post types', 'kreativ-broken-image-finder' ); ?>
									</label>
									<br>
									<label>
										<input type="radio" name="kbif_missing_featured_mode" value="none" <?php checked( $settings['missing_featured_mode'], 'none' ); ?>>
										<?php esc_html_e( 'Do not report missing featured images', 'kreativ-broken-image-finder' ); ?>
									</label>
									<br>
									<label>
										<input type="radio" name="kbif_missing_featured_mode" value="selected" <?php checked( $settings['missing_featured_mode'], 'selected' ); ?>>
										<?php esc_html_e( 'Report missing featured images only for selected post types', 'kreativ-broken-image-finder' ); ?>
									</label>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Post types for missing featured image reporting', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<fieldset>
									<?php foreach ( $this->get_scannable_post_types() as $post_type_name ) : ?>
										<label style="display:inline-block;min-width:160px;margin:0 12px 8px 0;">
											<input type="checkbox" name="kbif_missing_featured_post_types[]" value="<?php echo esc_attr( $post_type_name ); ?>" <?php checked( in_array( $post_type_name, $settings['missing_featured_post_types'], true ) ); ?>>
											<?php echo esc_html( $post_type_name ); ?>
										</label>
									<?php endforeach; ?>
								</fieldset>
								<p class="description"><?php esc_html_e( 'These selections apply only when "selected post types" is chosen above.', 'kreativ-broken-image-finder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Ignored image URLs', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<textarea name="kbif_ignored_urls" rows="4" class="large-text code"><?php echo esc_textarea( implode( "\n", $settings['ignored_urls'] ) ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One URL per line. Matching image URLs are skipped in future scans and hidden from the saved report.', 'kreativ-broken-image-finder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Ignored domains', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<textarea name="kbif_ignored_domains" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", $settings['ignored_domains'] ) ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One domain per line, such as cdn.example.com. The scanner skips image URLs from these domains.', 'kreativ-broken-image-finder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Ignored post or attachment IDs', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<textarea name="kbif_ignored_post_ids" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", $settings['ignored_post_ids'] ) ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One ID per line. Matching posts or media attachments are skipped.', 'kreativ-broken-image-finder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Featured-image repair mode', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<select name="kbif_feature_generation_mode">
									<option value="template" <?php selected( $settings['feature_generation_mode'], 'template' ); ?>><?php esc_html_e( 'Local title-card template (no AI)', 'kreativ-broken-image-finder' ); ?></option>
									<option value="wordpress_ai" <?php selected( $settings['feature_generation_mode'], 'wordpress_ai' ); ?>><?php esc_html_e( 'WordPress AI Client', 'kreativ-broken-image-finder' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Administrators can create previews for public, unprotected posts. WordPress AI requires a configured provider with image generation support. AI requests send post title, excerpt and content to that provider and may incur charges.', 'kreativ-broken-image-finder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Template label and colors', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<input type="text" class="regular-text" name="kbif_feature_template_label" value="<?php echo esc_attr( $settings['feature_template_label'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
								<p><label><?php esc_html_e( 'Primary', 'kreativ-broken-image-finder' ); ?> <input type="color" name="kbif_feature_template_primary_color" value="<?php echo esc_attr( $settings['feature_template_primary_color'] ); ?>" /></label>
								<label style="margin-left:16px;"><?php esc_html_e( 'Accent', 'kreativ-broken-image-finder' ); ?> <input type="color" name="kbif_feature_template_accent_color" value="<?php echo esc_attr( $settings['feature_template_accent_color'] ); ?>" /></label></p>
								<p class="description"><?php esc_html_e( 'Template mode creates a PNG locally using PHP GD with FreeType. It uses the post title and optional excerpt. Leave the label blank to use the site name.', 'kreativ-broken-image-finder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Image size', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<select name="kbif_feature_image_size">
									<?php foreach ( array( '1024x1024', '1536x1024', '1024x1536' ) as $image_size ) : ?>
										<option value="<?php echo esc_attr( $image_size ); ?>" <?php selected( $settings['feature_image_size'], $image_size ); ?>><?php echo esc_html( $image_size ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'WordPress AI art direction', 'kreativ-broken-image-finder' ); ?></th>
							<td>
								<p><input type="text" class="regular-text" name="kbif_feature_image_style" value="<?php echo esc_attr( $settings['feature_image_style'] ); ?>" /></p>
								<textarea class="large-text" rows="3" name="kbif_feature_prompt_suffix"><?php echo esc_textarea( $settings['feature_prompt_suffix'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Visual style and optional prompt suffix for WordPress AI. These settings are ignored in local template mode.', 'kreativ-broken-image-finder' ); ?></p>
							</td>
						</tr>
					</tbody>
				</table>

				<p>
					<input type="submit" class="button" value="<?php esc_attr_e( 'Save Settings', 'kreativ-broken-image-finder' ); ?>">
				</p>
			</form>

			<h2 style="margin-top:2em;"><?php esc_html_e( 'Last Scan Summary', 'kreativ-broken-image-finder' ); ?></h2>
			<table class="widefat striped" style="max-width: 700px;">
				<tbody>
					<tr>
						<th><?php esc_html_e( 'Total items scanned', 'kreativ-broken-image-finder' ); ?></th>
						<td><?php echo esc_html( (int) $stats['total_posts'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Images checked', 'kreativ-broken-image-finder' ); ?></th>
						<td><?php echo esc_html( (int) $stats['total_images_found'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'URL issues found (including unverified)', 'kreativ-broken-image-finder' ); ?></th>
						<td>
							<?php
							$broken = (int) $stats['broken_images'];
							if ( $broken > 0 ) {
								echo '<strong style="color:#d63638;">' . esc_html( $broken ) . '</strong>';
							} else {
								echo '<strong style="color:#1a7f37;">' . esc_html( $broken ) . '</strong>';
							}
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'URLs reported missing (404 or 410)', 'kreativ-broken-image-finder' ); ?></th>
						<td><?php echo esc_html( $finding_counts['missing_url'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'URL checks needing verification', 'kreativ-broken-image-finder' ); ?></th>
						<td><?php echo esc_html( $finding_counts['verify'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Posts without featured image', 'kreativ-broken-image-finder' ); ?></th>
						<td><?php echo esc_html( (int) $stats['missing_featured_images'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Missing Media Library files', 'kreativ-broken-image-finder' ); ?></th>
						<td><?php echo esc_html( isset( $stats['missing_attachment_files'] ) ? (int) $stats['missing_attachment_files'] : 0 ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Scan time (seconds)', 'kreativ-broken-image-finder' ); ?></th>
						<td><?php echo esc_html( $stats['scan_time'] ); ?></td>
					</tr>
				</tbody>
			</table>

			<h2 style="margin-top:2em;"><?php esc_html_e( 'Image Findings Report', 'kreativ-broken-image-finder' ); ?></h2>
			<p><?php esc_html_e( 'A missing URL is reported by its server, not independently confirmed. Needs verification includes blocked requests, timeouts and other errors: open the URL and recheck before changing content.', 'kreativ-broken-image-finder' ); ?></p>

			<!-- Filters -->
			<form method="get" style="margin: 1em 0;">
				<input type="hidden" name="page" value="kreativ-broken-image-finder">

				<select name="kbif_post_type">
					<option value=""><?php esc_html_e( 'All Post Types', 'kreativ-broken-image-finder' ); ?></option>
					<?php
					$post_types = get_post_types( array( 'public' => true ), 'names' );
					unset( $post_types['attachment'] );
					$post_types['attachment'] = 'attachment';
					foreach ( $post_types as $pt ) :
						?>
						<option value="<?php echo esc_attr( $pt ); ?>" <?php selected( $post_type_filter, $pt ); ?>>
							<?php echo esc_html( $pt ); ?>
						</option>
					<?php endforeach; ?>
				</select>

				<select name="kbif_source">
					<option value=""><?php esc_html_e( 'All Sources', 'kreativ-broken-image-finder' ); ?></option>
					<option value="content" <?php selected( $source_filter, 'content' ); ?>>
						<?php esc_html_e( 'Content Images', 'kreativ-broken-image-finder' ); ?>
					</option>
					<option value="excerpt" <?php selected( $source_filter, 'excerpt' ); ?>>
						<?php esc_html_e( 'Excerpt Images', 'kreativ-broken-image-finder' ); ?>
					</option>
					<option value="custom_field" <?php selected( $source_filter, 'custom_field' ); ?>>
						<?php esc_html_e( 'Custom Field Images', 'kreativ-broken-image-finder' ); ?>
					</option>
					<option value="featured" <?php selected( $source_filter, 'featured' ); ?>>
						<?php esc_html_e( 'Featured Images', 'kreativ-broken-image-finder' ); ?>
					</option>
					<option value="missing_featured" <?php selected( $source_filter, 'missing_featured' ); ?>>
						<?php esc_html_e( 'Missing Featured Image', 'kreativ-broken-image-finder' ); ?>
					</option>
					<option value="media_library" <?php selected( $source_filter, 'media_library' ); ?>>
						<?php esc_html_e( 'Media Library Files', 'kreativ-broken-image-finder' ); ?>
					</option>
				</select>

				<select name="kbif_status">
					<option value=""><?php esc_html_e( 'All Status Codes', 'kreativ-broken-image-finder' ); ?></option>
					<?php foreach ( $distinct_status as $code ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $status_filter, (string) $code ); ?>>
							<?php echo esc_html( $code ); ?>
						</option>
					<?php endforeach; ?>
				</select>

				<input type="submit" class="button" value="<?php esc_attr_e( 'Apply Filters', 'kreativ-broken-image-finder' ); ?>">
				<?php
				$export_url = wp_nonce_url(
					add_query_arg(
						array(
							'action'         => 'kbif_export_csv',
							'kbif_post_type' => $post_type_filter,
							'kbif_source'    => $source_filter,
							'kbif_status'    => $status_filter,
						),
						admin_url( 'admin-post.php' )
					),
					'kbif_export_csv',
					'kbif_export_nonce'
				);
				?>
				<a class="button" href="<?php echo esc_url( $export_url ); ?>"><?php esc_html_e( 'Export CSV', 'kreativ-broken-image-finder' ); ?></a>
			</form>

			<?php if ( empty( $paged_results ) ) : ?>
				<p><?php esc_html_e( 'No results found with current filters, or you have not run a scan yet.', 'kreativ-broken-image-finder' ); ?></p>
			<?php else : ?>
				<table class="widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Post', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Post type', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Source', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Field', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Image URL', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Status', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Error', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Finding', 'kreativ-broken-image-finder' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'kreativ-broken-image-finder' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $paged_results as $row ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( get_edit_post_link( $row['post_id'] ) ); ?>">
										<?php echo esc_html( $row['post_title'] ); ?>
									</a>
								</td>
								<td><?php echo esc_html( $row['post_type'] ); ?></td>
								<td><?php echo esc_html( $this->get_source_label( $row['source'] ) ); ?></td>
								<td><?php echo esc_html( isset( $row['field'] ) ? $row['field'] : '—' ); ?></td>
								<td style="word-break: break-all;">
									<?php if ( ! empty( $row['image_url'] ) ) : ?>
										<a href="<?php echo esc_url( $row['image_url'] ); ?>" target="_blank" rel="noopener noreferrer">
											<?php echo esc_html( $row['image_url'] ); ?>
										</a>
									<?php else : ?>
										<em><?php esc_html_e( '—', 'kreativ-broken-image-finder' ); ?></em>
									<?php endif; ?>
								</td>
								<td><?php echo '' === $row['status_code'] ? '—' : esc_html( (int) $row['status_code'] ); ?></td>
								<td><?php echo esc_html( $row['error'] ); ?></td>
								<td><?php echo esc_html( $this->get_finding_label( $row ) ); ?></td>
								<td>
									<div class="kbif-actions">
										<?php if ( in_array( $row['source'], array( 'featured', 'missing_featured' ), true ) && post_type_supports( $row['post_type'], 'thumbnail' ) ) : ?>
											<a class="button button-small" href="<?php echo esc_url( get_edit_post_link( (int) $row['post_id'] ) ); ?>">
												<?php esc_html_e( 'Repair featured image', 'kreativ-broken-image-finder' ); ?>
											</a>
										<?php endif; ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<input type="hidden" name="action" value="kbif_recheck_post">
											<input type="hidden" name="post_id" value="<?php echo esc_attr( (int) $row['post_id'] ); ?>">
											<?php wp_nonce_field( 'kbif_recheck_post_' . (int) $row['post_id'], 'kbif_recheck_nonce' ); ?>
											<button type="submit" class="button button-small"><?php esc_html_e( 'Recheck', 'kreativ-broken-image-finder' ); ?></button>
										</form>

										<?php if ( ! empty( $row['image_url'] ) ) : ?>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
												<input type="hidden" name="action" value="kbif_ignore_result">
												<input type="hidden" name="ignore_type" value="url">
												<input type="hidden" name="ignore_value" value="<?php echo esc_attr( $row['image_url'] ); ?>">
												<?php wp_nonce_field( 'kbif_ignore_result', 'kbif_ignore_nonce' ); ?>
												<button type="submit" class="button button-small"><?php esc_html_e( 'Ignore URL', 'kreativ-broken-image-finder' ); ?></button>
											</form>

											<?php $row_domain = $this->normalize_domain( $row['image_url'] ); ?>
											<?php if ( '' !== $row_domain ) : ?>
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
													<input type="hidden" name="action" value="kbif_ignore_result">
													<input type="hidden" name="ignore_type" value="domain">
													<input type="hidden" name="ignore_value" value="<?php echo esc_attr( $row_domain ); ?>">
													<?php wp_nonce_field( 'kbif_ignore_result', 'kbif_ignore_nonce' ); ?>
													<button type="submit" class="button button-small"><?php esc_html_e( 'Ignore Domain', 'kreativ-broken-image-finder' ); ?></button>
												</form>
											<?php endif; ?>
										<?php endif; ?>

										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<input type="hidden" name="action" value="kbif_ignore_result">
											<input type="hidden" name="ignore_type" value="post">
											<input type="hidden" name="ignore_value" value="<?php echo esc_attr( (int) $row['post_id'] ); ?>">
											<?php wp_nonce_field( 'kbif_ignore_result', 'kbif_ignore_nonce' ); ?>
											<button type="submit" class="button button-small"><?php esc_html_e( 'Ignore Item', 'kreativ-broken-image-finder' ); ?></button>
										</form>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<div class="tablenav bottom" style="margin-top:10px;">
					<div class="tablenav-pages">
						<span class="displaying-num">
							<?php echo esc_html( $total ); ?> <?php esc_html_e( 'items', 'kreativ-broken-image-finder' ); ?>
						</span>
						<span class="pagination-links">
							<?php
							$request_uri = isset( $_SERVER['REQUEST_URI'] )	? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )	: '';

							$base_url = esc_url_raw( remove_query_arg( array( 'paged' ), $request_uri ) );

							// Prev.
							if ( $current_page > 1 ) {
								$prev_url = add_query_arg( 'paged', $current_page - 1, $base_url );
								echo '<a class="prev-page" href="' . esc_url( $prev_url ) . '">&laquo;</a>';
							} else {
								echo '<span class="tablenav-pages-navspan">&laquo;</span>';
							}

							echo '<span class="paging-input">' . esc_html( $current_page ) . ' / ' . esc_html( $total_pages ) . '</span>';

							// Next.
							if ( $current_page < $total_pages ) {
								$next_url = add_query_arg( 'paged', $current_page + 1, $base_url );
								echo '<a class="next-page" href="' . esc_url( $next_url ) . '">&raquo;</a>';
							} else {
								echo '<span class="tablenav-pages-navspan">&raquo;</span>';
							}
							?>
						</span>
					</div>
				</div>
			<?php endif; ?>

			<p style="margin-top:2em;font-size:12px;color:#6c757d;">
				<?php esc_html_e( 'Made with KREATIV — helping you keep your content fresh and healthy.', 'kreativ-broken-image-finder' ); ?>
				<a href="https://wordpress.org/support/plugin/kreativ-broken-image-finder/reviews/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Share your feedback on WordPress.org', 'kreativ-broken-image-finder' ); ?></a>
			</p>
		</div>
		<?php
	}
}

endif;

$kreativ_broken_image_finder = new Kreativ_Broken_Image_Finder();

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'Kreativ_Broken_Image_Finder_CLI_Command' ) ) {
	/**
	 * WP-CLI commands for Kreativ Broken Image Finder.
	 */
	class Kreativ_Broken_Image_Finder_CLI_Command {

		/**
		 * Plugin instance.
		 *
		 * @var Kreativ_Broken_Image_Finder
		 */
		private $plugin;

		/**
		 * Constructor.
		 *
		 * @param Kreativ_Broken_Image_Finder $plugin Plugin instance.
		 */
		public function __construct( $plugin ) {
			$this->plugin = $plugin;
		}

		/**
		 * Run a full scan.
		 *
		 * ## OPTIONS
		 *
		 * [--batch-size=<number>]
		 * : Number of posts to scan per batch. Default: 20.
		 *
		 * ## EXAMPLES
		 *
		 *     wp kbif scan
		 *     wp kbif scan --batch-size=10
		 *
		 * @param array $args Positional args.
		 * @param array $assoc_args Associative args.
		 */
		public function scan( $args, $assoc_args ) {
			$result  = $this->plugin->run_cli_scan( $assoc_args );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}
			$stats   = isset( $result['stats'] ) ? $result['stats'] : array();
			$results = isset( $result['results'] ) ? $result['results'] : array();

			\WP_CLI::log( 'Scan complete.' );
			\WP_CLI\Utils\format_items(
				'table',
				array(
					array(
						'total_items'             => isset( $stats['total_posts'] ) ? (int) $stats['total_posts'] : 0,
						'total_images_found'      => isset( $stats['total_images_found'] ) ? (int) $stats['total_images_found'] : 0,
						'broken_images'           => isset( $stats['broken_images'] ) ? (int) $stats['broken_images'] : 0,
						'missing_featured_images' => isset( $stats['missing_featured_images'] ) ? (int) $stats['missing_featured_images'] : 0,
						'missing_attachment_files' => isset( $stats['missing_attachment_files'] ) ? (int) $stats['missing_attachment_files'] : 0,
						'scan_time'               => isset( $stats['scan_time'] ) ? $stats['scan_time'] : 0,
						'reported_items'          => count( $results ),
					),
				),
				array( 'total_items', 'total_images_found', 'broken_images', 'missing_featured_images', 'missing_attachment_files', 'scan_time', 'reported_items' )
			);
		}
	}

	\WP_CLI::add_command( 'kbif', new Kreativ_Broken_Image_Finder_CLI_Command( $kreativ_broken_image_finder ) );
}
