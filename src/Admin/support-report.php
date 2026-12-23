<?php
/**
 * A support report that can be passed on without giving anything away.
 *
 * It is built from a fixed list of values that PubliLeaf chooses itself: state codes, version
 * numbers and counts. No text from books, settings, users or orders goes into it, and no path.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * A version number cut to its digits and suffix, so that nothing else travels with it.
 *
 * @param string $version Version as reported by the software.
 */
function report_version( string $version ): string {
	return preg_match( '/^\d+(\.\d+){0,3}(-[A-Za-z]+[.0-9]*)?/', $version, $match ) ? $match[0] : 'unknown';
}

/**
 * The report as plain text, in English so that support can read it.
 */
function support_report(): string {
	$method = Commerce\available() ? (string) get_option( 'woocommerce_file_download_method', 'force' ) : 'not active';
	if ( ! in_array( $method, array( 'force', 'xsendfile', 'redirect', 'not active' ), true ) ) {
		$method = 'other';
	}
	$books  = wp_count_posts( Catalogue\BOOK_TYPE );
	$values = array(
		'publileaf'        => report_version( (string) get_file_data( dirname( __DIR__, 2 ) . '/publileaf.php', array( 'version' => 'Version' ) )['version'] ),
		'wordpress'        => report_version( get_bloginfo( 'version' ) ),
		'php'              => report_version( PHP_VERSION ),
		'woocommerce'      => defined( 'WC_VERSION' ) ? report_version( WC_VERSION ) : 'not active',
		'multisite'        => is_multisite() ? 'yes' : 'no',
		'https'            => wp_is_using_https() ? 'yes' : 'no',
		'private storage'  => Storage\configured_directory_status(),
		'missing in php'   => missing_php_features() ? implode( ', ', missing_php_features() ) : 'nothing',
		'pdf tools'        => Import\Pdf_Process::available() ? 'available' : 'not available',
		'selling books'    => store_check()[0],
		'download method'  => $method,
		'largest upload'   => (string) min( Import\Book_Archive::MAX_ARCHIVE_BYTES, wp_max_upload_size() ),
		'php memory limit' => (string) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ),
		'php time limit'   => (string) (int) ini_get( 'max_execution_time' ),
		'book drafts'      => (string) (int) ( $books->draft ?? 0 ),
	);
	$report = "PubliLeaf support report\n" . gmdate( 'Y-m-d' ) . "\n\n";
	foreach ( $values as $name => $value ) {
		$report .= $name . ': ' . $value . "\n";
	}
	return $report;
}

/**
 * Offer the report on the setup screen.
 */
function render_support_report(): void {
	?>
	<h2><?php esc_html_e( 'Support report', 'publileaf' ); ?></h2>
	<p><?php esc_html_e( 'A short text file with versions and check results, to attach to a support request. It contains no book text, titles, passwords, buyer data or folder names. Nothing is sent anywhere.', 'publileaf' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_support_report">
		<?php wp_nonce_field( 'publileaf_support_report' ); ?>
		<?php submit_button( __( 'Download support report', 'publileaf' ), 'secondary', 'submit', false ); ?>
	</form>
	<?php
}

/**
 * Send the report as a file.
 */
function download_support_report(): never {
	if ( ! can_run_setup() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_support_report' );

	// The file holds the report and nothing else: a PHP warning could name a path.
	// phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed, Squiz.PHP.DiscouragedFunctions.Discouraged, PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors
	ini_set( 'display_errors', '0' );
	$report = support_report();
	while ( ob_get_level() && ob_end_clean() ) {
		continue;
	}
	nocache_headers();
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="publileaf-support-report.txt"' );
	header( 'X-Content-Type-Options: nosniff' );
	// Output added after this request's end is cut off by the length.
	header( 'Content-Length: ' . strlen( $report ) );
	// Plain text for download, built from the fixed values above.
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo $report;
	exit;
}
