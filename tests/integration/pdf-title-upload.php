<?php
/**
 * Temporary HTTP receiver for the browser-PDF title regression in assistant.php.
 *
 * @package PubliLeaf
 */

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || true !== PUBLILEAF_INTEGRATION_TEST
	|| 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	return;
}
add_action(
	'admin_post_publileaf_test_pdf_title',
	static function (): void {
		$book = (int) ( $_POST['book_id'] ?? 0 );
		if ( ! PubliLeaf\Catalogue\editable_draft( $book ) ) {
			wp_die( 'Forbidden', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'publileaf_test_pdf_title_' . $book );
		$upload = $_FILES['epub'];
		if ( UPLOAD_ERR_OK !== $upload['error'] || ! is_uploaded_file( $upload['tmp_name'] ) ) {
			wp_die( 'Expected a real PDF upload.' );
		}
		// Use browser inspection even on a test host that also has Poppler installed.
		$metadata = PubliLeaf\Import\Browser_Pdf::inspect( $upload['tmp_name'] );
		PubliLeaf\Import\with_edition_lock(
			$book,
			static function ( string $directory ) use ( $book, $upload, $metadata ): void {
				$temporary = tempnam( $directory, 'publication-' );
				try {
					if ( ! move_uploaded_file( $upload['tmp_name'], $temporary ) ) {
						throw new RuntimeException( 'Could not receive the test PDF.' );
					}
					PubliLeaf\Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'pdf', $metadata );
				} finally {
					if ( is_file( $temporary ) ) {
						unlink( $temporary );
					}
				}
			}
		);
		wp_send_json_success( PubliLeaf\Import\edition( $book )['metadata'] );
	}
);
