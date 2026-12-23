<?php
/**
 * Test helper, copied into mu-plugins: record and stop every request that PubliLeaf code starts through the WordPress HTTP API.
 *
 * @package PubliLeaf
 */

add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		// The check of the private folder asks this website for its own test files, one of them among
		// the uploads. WordPress may add a slash to an address without an ending. Everything else is
		// stopped.
		$own = wp_parse_url( home_url( '/' ) );
		$to  = wp_parse_url( $url );
		if ( ( $to['host'] ?? '' ) === ( $own['host'] ?? '' ) && ( $to['port'] ?? null ) === ( $own['port'] ?? null )
			&& preg_match( '#/publileaf-probe-[a-f0-9]{16}(\.(jpg|pdf|epub|cbz|json|gif)|/)?\z#', $to['path'] ?? '' ) ) {
			return $response;
		}
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			if ( str_contains( $frame['file'] ?? '', '/plugins/publileaf/' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( WP_CONTENT_DIR . '/publileaf-test-outbound.log', "$url\n", FILE_APPEND );
				return new WP_Error( 'publileaf_test_outbound', 'Stopped by the test guard.' );
			}
		}
		return $response;
	},
	0,
	3
);
