<?php
/**
 * KBIF_DISPOSABLE_SITE=1 wp eval-file tests/wordpress-test.php --user=1
 * Only run on a disposable localhost site with GD, FreeType and a running HTTP server.
 * Creates fixtures and replaces saved scan data.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'KBIF_DISPOSABLE_SITE' ) ||
	! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	throw new RuntimeException( 'This test requires an explicitly disposable local site.' );
}

$plugin = new Kreativ_Broken_Image_Finder();
$call = static function ( $method, ...$args ) use ( &$plugin ) {
	$reflection = new ReflectionMethod( $plugin, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$reflection->setAccessible( true );
	}
	return $reflection->invokeArgs( $plugin, $args );
};
$assert = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	WP_CLI::log( 'PASS: ' . $message );
};
$new_post = static function ( $title, $content = '', $excerpt = '' ) {
	return wp_insert_post( wp_slash( array(
		'post_title'   => $title,
		'post_status'  => 'publish',
		'post_content' => $content,
		'post_excerpt' => $excerpt,
	) ) );
};

delete_option( 'kbif_settings' );
delete_option( 'kbif_report' );
update_option( 'kbif_last_scan_results', array( array( 'post_id' => 99999 ) ) );
update_option( 'kbif_last_scan_stats', array( 'total_posts' => 1 ) );
$before = $call( 'get_report' );
$assert( 99999 === $before['results'][0]['post_id'], 'Read legacy report' );
$owner = $new_post( 'Local card: travel guide' );
$shared = $new_post( 'Another article' );
$first = $call( 'generate_feature_image_preview', $owner );
$assert( is_int( $first ) && is_file( get_attached_file( $first ) ), 'Create local preview in the Media Library' );
set_post_thumbnail( $shared, $first );
$second = $call( 'generate_feature_image_preview', $owner );
$assert( is_int( $second ) && $second !== $first && is_file( get_attached_file( $first ) ) && $first === get_post_thumbnail_id( $shared ), 'Regeneration preserves reused preview' );
$_POST['preview_id'] = $first;
$assert( 0 === $call( 'get_current_preview', $owner ), 'Reject a stale preview action' );
$_POST['preview_id'] = $second;
$assert( $second === $call( 'get_current_preview', $owner ), 'Accept current preview ID' );
// Stop at the redirect so the actual admin handlers can run without exiting WP-CLI.
$redirect = static function () { throw new RuntimeException( 'kbif-test-redirect' ); };
$action = static function ( $operation, $preview ) use ( $owner, $plugin, $redirect ) {
	$name = 'kbif_' . $operation . '_feature_image';
	$_REQUEST['_wpnonce'] = wp_create_nonce( $name );
	$_POST['post_id'] = $owner;
	$_POST['preview_id'] = $preview;
	add_filter( 'wp_redirect', $redirect, -100 );
	try {
		$plugin->{ 'handle_' . $operation . '_feature_image' }();
	} catch ( RuntimeException $e ) {
		if ( 'kbif-test-redirect' !== $e->getMessage() ) {
			throw $e;
		}
	} finally {
		remove_filter( 'wp_redirect', $redirect, -100 );
	}
};
$action( 'discard', $first );
$assert( $second === (int) get_post_meta( $owner, '_kbif_pending_feature_image_id', true ), 'Stale discard preserves newer pending preview' );
$action( 'accept', $second );
$assert( $second === get_post_thumbnail_id( $owner ) && ! get_post_meta( $owner, '_kbif_pending_feature_image_id', true ), 'Accept sets thumbnail and clears pending state' );
update_post_meta( $owner, '_kbif_pending_feature_image_id', $first );
$action( 'discard', $first );
$assert( ! get_post_meta( $owner, '_kbif_pending_feature_image_id', true ) && is_file( get_attached_file( $first ) ) && $first === get_post_thumbnail_id( $shared ), 'Discard leaves shared attachment intact' );
delete_option( 'kbif_report' );
update_option( 'kbif_last_scan_results', $before['results'] );
update_option( 'kbif_last_scan_stats', $before['stats'] );
$meta = wp_get_attachment_metadata( $first );
$meta['original_image'] = 'kbif-missing-original.jpg';
wp_update_attachment_metadata( $first, $meta );
$media = $call( 'scan_media_attachment', $first );
$assert( 1 === $media['missing_attachment_files'] && false !== strpos( $media['items'][0]['image_url'], 'kbif-missing-original.jpg' ), 'Detect missing unscaled original' );

$base = 'https://example.test/blog/story/';
$assert( 'https://example.test/assets/a.png' === $call( 'normalize_image_url', '/assets/a.png', $base ), 'Root-relative paths ignore WordPress subdirectory' );
$assert( 'https://example.test/blog/a.jpg' === $call( 'normalize_image_url', '../a.jpg', $base ), 'Document-relative paths' );
$assert( array( 'https://example.test/w_100,h_200/x.jpg', '/large.jpg' ) === $call( 'extract_urls_from_srcset', 'https://example.test/w_100,h_200/x.jpg 1x, /large.jpg 2x' ), 'Preserve CDN commas' );
$assert( array() === $call( 'find_images_in_content', '<video><source src="intro.mp4"></video><style>@font-face{src:url(type.woff2)}</style>' ), 'Skip fonts and video sources' );
$assert( array( '/hero.webp?ver=1' ) === $call( 'find_images_in_value', '<p>Text</p><img src="/hero.webp?ver=1"><p>Body</p>' ), 'Do not interpret surrounding HTML as a URL' );
$assert( array() === $call( 'find_images_in_value', 'See our photo example.jpg' ), 'Reject prose ending in a filename' );
$assert( array( wp_get_attachment_image_url( $first, 'full' ) ) === $call( 'find_images_in_content', '[gallery ids="' . $first . '"]' ), 'Resolve shortcode gallery attachment IDs' );

$url = wp_get_upload_dir()['baseurl'] . '/kbif-absent.jpg';
$missing = $call( 'check_image_url', $url );
$assert( 404 === $missing['status_code'], 'Real HTTP 404 via safe request: ' . wp_json_encode( $missing ) );
$live = $call( 'check_image_url', wp_get_attachment_url( $first ) );
$assert( ! $live['is_broken'] && 200 === $live['status_code'], 'Real HTTP 200 image' );
$html = $call( 'check_image_url', home_url( '/' ) );
$assert( $html['is_broken'] && 200 === $html['status_code'], 'Real HTTP 200 HTML needs verification' );

$post = $new_post( 'Metadata checks', '<img src="/main.jpg?ver=1">', '<img src="/excerpt.jpg">' );
update_post_meta( $post, 'legacy_content', '<img src="/legacy.png">' );
update_post_meta( $post, 'short_description', '/short.jpg' );
update_post_meta( $post, 'gallery', array( array( 'id' => $second, 'url' => '/nested.jpg' ) ) );
update_post_meta( $post, 'builder', wp_slash( wp_json_encode( array( 'rows' => array( array( 'image' => $second, 'url' => '/json.jpg' ) ) ) ) ) );
update_post_meta( $post, 'image_id', $second );
update_post_meta( $post, 'price', $second );
update_post_meta( $post, 'image_width', $second );
update_post_meta( $post, 'gallery_count', $second );
update_post_meta( $post, '_thumbnail_id', 99999999 );
$code = 404;
$requests = array();
$mock = static function ( $response, $args, $url ) use ( &$code, &$requests ) {
	if ( false === strpos( $url, 'localhost' ) && false === strpos( $url, '127.0.0.1' ) ) {
		return $response;
	}
	if ( empty( $args['reject_unsafe_urls'] ) ) {
		throw new RuntimeException( 'Missing URL validation' );
	}
	$requests[] = $url;
	return array( 'response' => array( 'code' => $code ), 'headers' => array( 'content-type' => 'image/png' ) );
};
add_filter( 'pre_http_request', $mock, 10, 3 );
$plugin = new Kreativ_Broken_Image_Finder();
$scan = $call( 'scan_single_post', $post );
$fields = array_count_values( array_column( $scan['items'], 'field' ) );
foreach ( array( 'post_content', 'post_excerpt', 'legacy_content', 'short_description', 'image_id', '_thumbnail_id' ) as $field ) {
	$assert( 1 === ( $fields[ $field ] ?? 0 ), 'Correct finding for ' . $field );
}
$assert( 2 === ( $fields['gallery'] ?? 0 ) && 2 === ( $fields['builder'] ?? 0 ), 'Serialized and JSON fields each resolve nested IDs and URLs' );
$assert( ! array_intersect( array_keys( $fields ), array( 'price', 'image_width', 'gallery_count' ) ) && 7 === count( $requests ), 'No false numeric findings; same URL requested only once' );
$assert( in_array( $call( 'normalize_image_url', '/main.jpg?ver=1', get_permalink( $post ) ), array_column( $scan['items'], 'image_url' ), true ), 'Report stores resolved image URL' );

$step = static function ( ...$args ) use ( $call ) {
	return $call( 'scan_step', ...$args );
};
$old = $step( 'init' );
$state = $step( 'init', '', 0, 2 );
$id = $state['id'];
$assert( is_wp_error( $step( 'process', $old['id'], 0 ) ), 'Reject superseded scan' );
$assert( is_wp_error( $step( 'finish', $id, 0 ) ), 'Reject premature finish' );
$reject = static function ( $new, $previous ) { return $previous; };
add_filter( 'pre_update_option_kbif_scan_progress', $reject, 10, 2 );
$assert( is_wp_error( $step( 'process', $id, 0 ) ) && 0 === get_option( 'kbif_scan_progress' )['pointer'], 'Failed batch write does not advance pointer' );
remove_filter( 'pre_update_option_kbif_scan_progress', $reject );
do {
	$state = $step( 'process', $id, $state['pointer'] );
	if ( is_wp_error( $state ) ) {
		throw new RuntimeException( $state->get_error_message() );
	}
} while ( ! $state['finished'] );
$assert( is_wp_error( $step( 'process', $id, 0 ) ), 'Reject replayed batch' );
$assert( $before === $call( 'get_report' ), 'Interrupted scan leaves last report intact' );
add_filter( 'pre_update_option_kbif_report', $reject, 10, 2 );
$assert( is_wp_error( $step( 'finish', $id, $state['pointer'] ) ) && $before === $call( 'get_report' ), 'Rejected report write preserves previous results' );
remove_filter( 'pre_update_option_kbif_report', $reject );
$assert( true === $step( 'finish', $id, $state['pointer'] ) && false === get_option( 'kbif_scan_progress' ), 'Retry publishes report and clears progress' );
$assert( ! empty( get_option( 'kbif_report' )['results'] ) && false === get_option( 'kbif_last_scan_results' ), 'Migrate legacy storage after successful finish' );

$state = $step( 'init', '', 0, 500 );
$step( 'process', $state['id'], 0 );
$code = 200;
$requests = array();
$call( 'refresh_findings_for_post', $post );
$rows = wp_list_filter( $call( 'get_report' )['results'], array( 'post_id' => $post ) );
$assert( 7 === count( $requests ) && array( '_thumbnail_id' ) === array_column( $rows, 'field' ), 'Recheck bypasses interrupted scan cache and removes repaired findings' );
$die = static function () {
	return static function () { throw new RuntimeException( 'kbif-test-ajax' ); };
};
$ajax = static function ( $step, $state = array() ) use ( $plugin, $die ) {
	$_POST = array(
		'step'    => $step,
		'scan_id' => $state['id'] ?? '',
		'pointer' => $state['pointer'] ?? 0,
	);
	$_REQUEST['nonce'] = wp_create_nonce( 'kbif_scan_nonce' );
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die );
	ob_start();
	try {
		$plugin->ajax_scan_step();
	} catch ( RuntimeException $e ) {
		if ( 'kbif-test-ajax' !== $e->getMessage() ) {
			throw $e;
		}
	} finally {
		$data = json_decode( ob_get_clean(), true );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die );
	}
	if ( empty( $data['success'] ) ) {
		throw new RuntimeException( 'Unexpected AJAX response: ' . wp_json_encode( $data ) );
	}
	return $data['data'] ?? true;
};
$state = $ajax( 'init' );
while ( ! $state['finished'] ) {
	$state = $ajax( 'process', $state );
}
$assert( true === $ajax( 'finish', $state ) && $state['pointer'] === get_option( 'kbif_report' )['stats']['total_posts'], 'AJAX nonce, batches and finish' );
remove_filter( 'pre_http_request', $mock );

$stream = fopen( 'php://temp', 'w+' );
$call( 'write_csv_row', $stream, array( '=1+2', ' @test', '+123', '-123', 'Ordinary, title' ) );
rewind( $stream );
$assert( array( "'=1+2", "' @test", "'+123", "'-123", 'Ordinary, title' ) === fgetcsv( $stream, 0, ',', '"', '' ), 'Spreadsheet-safe CSV output' );
fclose( $stream );
WP_CLI::success( 'WordPress integration checks passed.' );
