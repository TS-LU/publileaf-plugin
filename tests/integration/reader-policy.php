<?php
/**
 * The content policy of the sample reader allows exactly the styles of the page.
 *
 * Usage: wp eval-file tests/integration/reader-policy.php
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

function check_policy( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

$hash = static fn( string $css ): string => "'sha256-" . base64_encode( hash( 'sha256', $css, true ) ) . "'";

check_policy( "style-src 'none'" === Catalogue\style_policy( '<title>No style</title>' ), 'a page without styles allows none' );
check_policy( 'style-src ' . $hash( 'a{}' ) . ' ' . $hash( "\n b { }\n" ) === Catalogue\style_policy( "<style>a{}</style><STYLE class='x' id=\"y\">\n b { }\n</STYLE><style>a{}</style>" ), 'every style is allowed once, by its content' );
check_policy( 'style-src ' . $hash( "a{}\nb{}" ) === Catalogue\style_policy( "<style>a{}\r\nb{}</style>" ), 'line breaks count the way a browser reads them' );

check_policy( 'style-src ' . $hash( 'a{}' ) . ' ' . $hash( 'b{}' ) === Catalogue\style_policy( '<style>a{}</style ><style>b{}</style>' ), 'a closing tag with a space ends the style' );
$large = str_repeat( 'a{color:red}', 300000 );
check_policy( 'style-src ' . $hash( $large ) === Catalogue\style_policy( "<style>$large</style>" ), 'a very large style is named too' );

ob_start();
Catalogue\reader_style();
Catalogue\reader_theme_style();
wp_print_styles( array( 'publileaf-reader-settings', 'publileaf-reader-variables', 'publileaf-reader-theme', 'publileaf-reader-paper' ) );
$head   = (string) ob_get_clean();
$policy = Catalogue\style_policy( $head );
check_policy( substr_count( $head, '<style' ) >= 3 && ! str_contains( $policy, 'unsafe-inline' ) && substr_count( $policy, 'sha256-' ) >= 3, 'the styles of the reader are named one by one' );
WP_CLI::success( 'Reader policy checks passed.' );
