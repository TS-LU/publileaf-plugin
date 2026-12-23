<?php
/**
 * Operator-only, read-only publication inspection through WP-CLI.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;
defined( 'WP_CLI' ) && WP_CLI || exit;

/**
 * Inspect a local EPUB 3 file and print its profile and metadata as JSON.
 *
 * ## OPTIONS
 *
 * <file>
 * : The path to a local synthetic EPUB during the private pilot.
 */
function inspect_epub_command( array $args ): void {
	try {
		$result = Epub_Inspector::inspect( $args[0] );
	} catch ( Epub_Error $error ) {
		/* translators: %s: A machine-readable reason code. */
		\WP_CLI::error( sprintf( __( 'EPUB inspection failed (%s).', 'publileaf' ), $error->getMessage() ) );
	}

	\WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
}

/**
 * Inspect a local CBZ and print its metadata and natural page order as JSON.
 *
 * ## OPTIONS
 *
 * <file>
 * : The path to a local synthetic CBZ during the private pilot.
 */
function inspect_cbz_command( array $args ): void {
	try {
		$result = Cbz_Inspector::inspect( $args[0] );
	} catch ( Epub_Error $error ) {
		/* translators: %s: A machine-readable reason code. */
		\WP_CLI::error( sprintf( __( 'CBZ inspection failed (%s).', 'publileaf' ), $error->getMessage() ) );
	}

	\WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
}

/**
 * Inspect a local PDF and report its metadata and numbered pages as JSON.
 *
 * ## OPTIONS
 *
 * <file>
 * : The path to a local synthetic PDF during the private pilot.
 */
function inspect_pdf_command( array $args ): void {
	try {
		$result = Pdf_Inspector::inspect( $args[0] );
	} catch ( Epub_Error $error ) {
		/* translators: %s: A machine-readable reason code. */
		\WP_CLI::error( sprintf( __( 'PDF inspection failed (%s).', 'publileaf' ), $error->getMessage() ) );
	}

	\WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
}

\WP_CLI::add_command( 'publileaf inspect-epub', __NAMESPACE__ . '\\inspect_epub_command' );
\WP_CLI::add_command( 'publileaf inspect-cbz', __NAMESPACE__ . '\\inspect_cbz_command' );
\WP_CLI::add_command( 'publileaf inspect-pdf', __NAMESPACE__ . '\\inspect_pdf_command' );
