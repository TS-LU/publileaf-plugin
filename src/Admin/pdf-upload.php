<?php
/**
 * Connect an upload or sample form to the PDF renderer in the browser.
 *
 * Any form can use it: add the attributes and the place for messages. For samples the script
 * fetches the stored edition again, so the file is chosen only once. It needs no inline code
 * and runs under a same-origin Content Security Policy.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Whether PDF pages have to come from the author's browser.
 */
function pdf_renders_in_browser(): bool {
	return ! Import\Pdf_Process::available();
}

/**
 * Address of the module that serves the marked forms.
 */
function pdf_script_url(): string {
	return plugins_url( 'pdf-upload.js', __FILE__ );
}

/**
 * Print the attributes and load the module. Nothing happens on hosts that render themselves.
 *
 * @param string $mode   'upload' for a form with the book file, 'sample' for the page selection.
 * @param string $digest  Digest of the stored edition, for samples.
 * @param int    $book_id Book of that edition, for samples.
 */
function pdf_form_attributes( string $mode, string $digest = '', int $book_id = 0 ): void {
	if ( ! pdf_renders_in_browser() ) {
		return;
	}
	wp_enqueue_script_module( 'publileaf-pdf-upload', pdf_script_url(), array(), \PubliLeaf\VERSION );
	$messages = array(
		'working'               => __( 'Preparing the PDF pages in your browser. This can take a moment.', 'publileaf' ),
		'load_failed'           => __( 'The PDF could not be loaded from this website. Reload the page and try again.', 'publileaf' ),
		'protected_pdf'         => __( 'Protected PDFs cannot be used to generate reading samples.', 'publileaf' ),
		'pdf_page_limit'        => __( 'This PDF has too many pages. The limit is 400.', 'publileaf' ),
		'invalid_pdf'           => __( 'This PDF cannot be read.', 'publileaf' ),
		'pdf_processing_failed' => __( 'The PDF pages could not be prepared in this browser.', 'publileaf' ),
	);
	printf(
		' data-publileaf-pdf="%1$s" data-publileaf-pdf-digest="%2$s" data-publileaf-pdf-messages="%3$s"',
		esc_attr( $mode ),
		esc_attr( $digest ),
		esc_attr( (string) wp_json_encode( $messages ) )
	);
	if ( 'sample' === $mode ) {
		$source = add_query_arg(
			array(
				'action'   => 'publileaf_pdf_source',
				'book_id'  => $book_id,
				'edition'  => $digest,
				'_wpnonce' => wp_create_nonce( 'publileaf_pdf_source_' . $book_id ),
			),
			admin_url( 'admin-post.php' )
		);
		$batch  = add_query_arg(
			array(
				'action'   => 'publileaf_pdf_batch',
				'book_id'  => $book_id,
				'edition'  => $digest,
				'_wpnonce' => wp_create_nonce( 'publileaf_pdf_batch_' . $book_id ),
			),
			admin_url( 'admin-post.php' )
		);
		printf( ' data-publileaf-pdf-batch="%s" data-publileaf-pdf-batch-bytes="%d"', esc_url( $batch ), (int) max( 0, Import\max_upload_bytes() - 16384 ) );
		printf( ' data-publileaf-pdf-source="%s"', esc_url( $source ) );
		printf( ' data-publileaf-pdf-bytes="%d"', (int) stored_pdf_bytes( $book_id, $digest ) );
	}
}

/**
 * Size of the stored PDF, so that the browser can decide whether to load it unasked. 0 if unknown.
 *
 * @param int    $book_id Draft.
 * @param string $digest  Digest of its stored edition.
 */
function stored_pdf_bytes( int $book_id, string $digest ): int {
	try {
		$path = Import\edition_directory( $book_id ) . '/' . $digest . '.pdf';
	} catch ( Import\Epub_Error ) {
		return 0;
	}
	return is_file( $path ) && ! is_link( $path ) ? (int) filesize( $path ) : 0;
}

/**
 * Print the place for progress messages.
 */
function pdf_form_status(): void {
	if ( pdf_renders_in_browser() ) {
		echo '<p role="status" data-publileaf-pdf-status></p>';
	}
}

/**
 * Give the stored PDF of a draft back to someone who may edit it, so that their browser can
 * prepare sample pages from it. Only where the server cannot do that itself.
 */
function send_pdf_source(): never {
	$book_id = filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_pdf_source_' . $book_id );

	$record = Import\edition( $book_id );
	$digest = $record['digest'] ?? '';
	$path   = '';
	if ( pdf_renders_in_browser() && $digest && 'pdf' === Import\edition_format( $record )
		&& \PubliLeaf\request_string( INPUT_GET, 'edition', 'sanitize_text_field' ) === $digest ) {
		try {
			$path = Import\edition_directory( $book_id ) . '/' . $digest . '.pdf';
		} catch ( Import\Epub_Error ) {
			$path = '';
		}
	}
	nocache_headers();
	header( 'Cache-Control: no-store, private' );
	if ( ! $path || is_link( $path ) || ! is_file( $path ) || ! Storage\has_checksum( $path, $digest, true ) ) {
		status_header( 404 );
		exit;
	}
	header( 'Content-Type: application/pdf' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: attachment; filename="edition.pdf"' );
	header( 'Content-Length: ' . filesize( $path ) );
	// A large file must not be collected in an output buffer first.
	// Bounded: a buffer that another plugin made unremovable must not keep the loop going.
	for ( $level = ob_get_level(); $level > 0; --$level ) {
		if ( ! ob_end_clean() ) {
			break;
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- A checked private file.
	readfile( $path );
	exit;
}


/**
 * Stage a bounded page batch for one editable PDF edition.
 *
 * @throws Import\Epub_Error Caught and returned as a neutral JSON error.
 */
function receive_pdf_batch(): never {
	$book_id = filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_pdf_batch_' . $book_id );
	try {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The upload envelope and frames are checked by stage_batch().
		$upload = $_FILES[ Import\Browser_Pdf::BUNDLE_FIELD ] ?? null;
		if ( ! is_array( $upload ) ) {
			throw new Import\Epub_Error( 'pdf_pages_missing' );
		}
		Import\Browser_Pdf::stage_batch(
			$book_id,
			(string) \PubliLeaf\request_string( INPUT_GET, 'edition', 'sanitize_key' ),
			(string) \PubliLeaf\request_string( INPUT_POST, 'batch_token', 'sanitize_key' ),
			filter_input( INPUT_POST, 'batch_number', FILTER_VALIDATE_INT ),
			$upload
		);
		wp_send_json_success();
	} catch ( Import\Epub_Error $error ) {
		wp_send_json_error( array( 'code' => $error->getMessage() ), 400 );
	}
}
