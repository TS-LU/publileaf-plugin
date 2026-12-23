<?php
/**
 * Test helper, copied into mu-plugins: a shortcode that records that it ran, and a harmless second one.
 *
 * @package PubliLeaf
 */

add_shortcode(
	'publileaf_canary',
	static function ( $attributes ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( WP_CONTENT_DIR . '/publileaf-test-canary.log', wp_json_encode( $attributes ) . "\n", FILE_APPEND );
		return 'canary-ran';
	}
);
// With another shortcode on the page, WordPress turns &#91; back into a bracket.
add_shortcode( 'publileaf_other', static fn(): string => 'other-shortcode' );
