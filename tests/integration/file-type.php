<?php
/**
 * A file keeps the type it came with, so that a reviewed file cannot come back as another one.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/file-type.php <fixtures>
 *
 * @package PubliLeaf
 */

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

$fixtures = $args[0];
$check    = static function ( bool $ok, string $what ): void {
	if ( ! $ok ) {
		WP_CLI::error( $what );
	}
};
$refusal  = static function ( callable $step ): string {
	try {
		$step();
		return '';
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
};
// Store bytes as an upload of this type would.
$store = static function ( int $book, string $bytes, string $format ) use ( $refusal ): string {
	return $refusal(
		static fn() => Import\with_edition_lock(
			$book,
			static function ( string $directory ) use ( $book, $bytes, $format ): void {
				$temporary = tempnam( $directory, 'publication-' );
				file_put_contents( $temporary, $bytes );
				try {
					Import\store_edition( $book, $directory, $temporary, hash( 'sha256', $bytes ), $format );
				} finally {
					if ( is_file( $temporary ) ) {
						unlink( $temporary );
					}
				}
			}
		)
	);
};

$comic = file_get_contents( "$fixtures/comic.cbz" );
$epub  = file_get_contents( "$fixtures/reflowable.epub" );
$book  = Catalogue\save_draft( 0, 'Fixture for file types' );

// A ZIP book starts as a ZIP file, so that it cannot be read as a second type as well.
$check( 'invalid_archive' === $store( $book, "junk before the archive\n" . $comic, 'cbz' ), 'a CBZ with something before the archive was stored' );
$check( 'invalid_archive' === $store( $book, "%PDF-1.4\n" . $epub, 'epub' ), 'an EPUB with something before the archive was stored' );
$check( '' === $store( $book, $comic, 'cbz' ), 'could not store the comic' );
$check( 'format_mismatch' === $store( $book, $comic, 'epub' ), 'the same bytes were taken under another type' );
$check( 'cbz' === Import\edition( $book )['format'], 'the type of the edition changed' );

$shown = Assistant\shown_revision( $book, 'content', array() );
$other = array( 'format' => 'epub' ) + Import\edition( $book );
Import\save_edition( $book, $other );
$check( Assistant\shown_revision( $book, 'content', array() ) !== $shown, 'a form shown for another file type still matches' );
Import\save_edition( $book, array( 'format' => 'cbz' ) + $other );
WP_CLI::log( 'PASS a file keeps the type it came with' );

// An earlier version could store the same bytes under two types. Nothing switches to either of them.
$directory = Import\edition_directory( $book );
$digest    = hash( 'sha256', $comic );
$twin      = "$directory/$digest.pdf";
copy( "$directory/$digest.cbz", $twin );
$check( '' === $store( $book, $epub, 'epub' ), 'could not store another edition' );
$restore = static fn(): string => $refusal( static fn() => Import\restore_previous_edition( $book, hash( 'sha256', $epub ), $digest ) );
$check( 'format_ambiguous' === $store( $book, $comic, 'cbz' ), 'an upload switched to bytes that are stored under two types' );
$check( 'format_ambiguous' === $restore(), 'a restore switched to bytes that are stored under two types' );
$check( 'epub' === Import\edition( $book )['format'], 'the refused steps changed the edition' );
unlink( $twin );
$check( '' === $restore(), 'could not restore the comic' );
// The selected file still repairs its damaged copy.
copy( "$directory/$digest.cbz", $twin );
file_put_contents( "$directory/$digest.cbz", 'damaged' );
$check( '' === $store( $book, $comic, 'cbz' ) && hash_file( 'sha256', "$directory/$digest.cbz" ) === $digest, 'the selected file did not repair its copy' );
WP_CLI::log( 'PASS bytes stored under two types are not switched to' );

// The selected edition keeps its type also while its file is missing.
unlink( "$directory/$digest.cbz" );
unlink( $twin );
$check( 'format_mismatch' === $store( $book, $comic, 'pdf' ) && 'cbz' === Import\edition( $book )['format'], 'a missing file let the type change' );
$check( '' === $store( $book, $comic, 'cbz' ) && hash_file( 'sha256', "$directory/$digest.cbz" ) === $digest, 'the missing file could not be uploaded again' );
$check( str_contains( (string) PubliLeaf\Admin\import_error_message( 'format_ambiguous' ), __( 'Create a separate draft even if I already uploaded this file', 'publileaf' ) ), 'the message does not name the box for a separate draft' );
// Also where the folder holds the same bytes under the other type, the wrong type is refused.
rename( "$directory/$digest.cbz", $twin );
$check( 'format_mismatch' === $store( $book, $comic, 'pdf' ), 'an upload of the other type was taken as done while the selected file is missing' );
copy( $twin, "$directory/$digest.cbz" );
$check( 'format_mismatch' === $store( $book, $comic, 'pdf' ), 'an upload of the other type was taken as done' );
$check( '' === $store( $book, $comic, 'cbz' ) && 'cbz' === Import\edition( $book )['format'], 'the selected file was not accepted beside the other type' );
unlink( $twin );
WP_CLI::log( 'PASS a missing file does not free the type of the selected edition' );
wp_delete_post( $book, true );
