<?php
/**
 * A host with a 1 MB upload limit, and one that also lacks the image library: said clearly, refused safely.
 *
 * Needs PHP started with these limits, see run.sh.
 * Usage: wp --user=<administrator> eval-file tests/integration/limited-host.php <fixtures> small-upload|no-images
 *
 * @package PubliLeaf
 */

use PubliLeaf\Admin;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}
$fixtures  = rtrim( $args[0], '/' );
$no_images = 'no-images' === $args[1];
$made      = array();

function check_host( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
}

/** The refusal code of a step, or an empty string when it went through. */
function host_refusal( callable $step ): string {
	try {
		$step();
		return '';
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
}

/** Store a file as the edition of a new draft, as the upload handler does. */
function host_book( string $file, string $format ): int {
	$book              = Catalogue\save_draft( 0, 'Fixture ' . basename( $file ) );
	$GLOBALS['made'][] = $book;
	Import\with_edition_lock(
		$book,
		static function ( string $directory ) use ( $book, $file, $format ): void {
			$temporary = tempnam( $directory, 'publication-' );
			try {
				copy( $file, $temporary );
				Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), $format );
			} finally {
				if ( is_file( $temporary ) ) {
					unlink( $temporary );
				}
			}
		}
	);
	return $book;
}

/** Paths of all files below a directory. */
function host_files( string $directory ): array {
	$files = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		$files[] = $file->getPathname();
	}
	return $files;
}

check_host( 1048576 === wp_max_upload_size() && function_exists( 'imagettftext' ) !== $no_images, 'PHP was not started with the limits of this host' );
check_host( 1048576 === Import\max_upload_bytes(), 'the upload limit of the host is not the limit of the plugin' );
ob_start();
Admin\render_setup();
$screen = ob_get_clean();

if ( ! $no_images ) {
	/* translators: %s: A file size. */
	$said = sprintf( __( 'PHP has what PubliLeaf needs. The largest book file you can upload is %s.', 'publileaf' ), size_format( 1048576 ) );
	check_host( str_contains( $screen, esc_html( $said ) ), 'the setup does not say how large a book may be' );
	check_host( str_contains( $screen, 'publileaf_step=upload' ), 'a strict but able host is not invited to add a book' );
	WP_CLI::log( 'PASS setup names the upload limit of a strict host' );
	return;
}

// The setup screen says what is missing.
check_host( str_contains( $screen, 'data-publileaf-check="server" data-state="attention"' ) && str_contains( $screen, 'GD (FreeType)' ), 'the setup does not name the missing image library' );
check_host( ! str_contains( $screen, 'publileaf_step=upload' ), 'the setup invites to add a book although books cannot be handled' );
WP_CLI::log( 'PASS setup names the missing image library and does not invite to upload' );

$stored_before = host_files( PUBLILEAF_PRIVATE_DIR );

// A comic is nothing but images and is refused at once.
check_host( 'missing_image_extension' === host_refusal( static fn() => host_book( "$fixtures/comic.cbz", 'cbz' ) ), 'a comic was not refused' );

// Text can be kept, but nothing that needs images is offered as done.
$book    = host_book( "$fixtures/fixed-layout.epub", 'epub' );
$digest  = Import\edition( $book )['digest'];
$refused = array(
	'sample' => host_refusal( static fn() => Import\generate_sample( $book, $digest, array( 1 ) ) ),
	'cover'  => host_refusal( static fn() => Catalogue\approve_cover( $book, $digest, 'Fixture' ) ),
	'copy'   => host_refusal( static fn() => Import\watermarked_export( $book, $digest, 'Fixture' ) ),
);
check_host( array( 'missing_image_extension' ) === array_values( array_unique( $refused ) ), 'image steps were not refused as such: ' . wp_json_encode( $refused ) );
check_host( array() === Import\read_sample( $book, Import\edition( $book ) ), 'a sample was kept without its images' );
WP_CLI::log( 'PASS without the image library, books that need it are refused and nothing half-made is kept' );

check_host( ! preg_grep( '/\.(epub|cbz|pdf)\z/i', host_files( wp_upload_dir()['basedir'] ) ), 'a book file landed among the public uploads' );
// Each refused step had a working file of its own, some of them a whole copy of the book.
$left = preg_grep( '~/(sample|cover|approved-sample|watermarked|marked-image)-[^/]*\z~', array_diff( host_files( PUBLILEAF_PRIVATE_DIR ), $stored_before ) );
check_host( ! $left, 'a refused step left a file behind: ' . implode( ' ', array_map( 'basename', $left ) ) );
WP_CLI::log( 'PASS no book landed among the public uploads and the refused steps left no working files' );

foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
