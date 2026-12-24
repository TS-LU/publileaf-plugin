<?php
/**
 * A disk that runs full: refused in good time, and without leftovers where it still happens.
 * Called by hosts.sh with the private folder on a very small disk.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/full-disk.php FIXTURES
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}
$source = $args[0] . '/reflowable.epub';
$folder = Storage\verified_directory();

function check_disk( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}
/** The refusal code of a step, or an empty string when it went through. Any other failure ends the test. */
function disk_refusal( callable $step ): string {
	try {
		$step();
		return '';
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
}
/** Every file in the folder with its checksum, without locks. */
function disk_state( string $folder ): array {
	$files = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( $file->isFile() && 'ballast' !== $file->getFilename() && ! str_ends_with( $file->getFilename(), '.lock' ) ) {
			$files[ $file->getPathname() ] = hash_file( 'sha256', $file->getPathname() );
		}
	}
	ksort( $files );
	return $files;
}
function stored_book( string $source, int $book = 0 ): int {
	$book = $book ? $book : Catalogue\save_draft( 0, 'Synthetic full disk book' );
	Import\with_edition_lock(
		$book,
		static function ( string $directory ) use ( $book, $source ): void {
			$file = tempnam( $directory, 'publication-' );
			try {
				if ( ! @copy( $source, $file ) || filesize( $file ) !== filesize( $source ) ) {
					throw new Import\Epub_Error( 'storage_failed' );
				}
				Import\store_edition( $book, $directory, $file, hash_file( 'sha256', $file ), 'epub' );
			} finally {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		}
	);
	return $book;
}

check_disk( disk_total_space( $folder ) < Storage\DISK_RESERVE, 'the folder lies on a very small disk' );
check_disk( 'disk_full' === disk_refusal( static fn() => Storage\require_disk_space( 1 ) ), 'a file is refused before the disk is full' );

add_filter( 'publileaf_disk_reserve', '__return_zero' );
$book  = stored_book( $source );
$state = disk_state( $folder );
check_disk( 1 === count( preg_grep( '/\.epub\z/', array_keys( $state ) ) ), 'with a smaller reserve the book is stored' );

// Fill the disk to the last byte.
$ballast = fopen( $folder . '/ballast', 'wb' );
while ( @fwrite( $ballast, str_repeat( 'x', 4096 ) ) ) {
	continue;
}
fclose( $ballast );
check_disk( disk_free_space( $folder ) < 4096, 'the disk is full' );

$refused = disk_refusal( static fn() => Import\generate_sample( $book, hash_file( 'sha256', $source ), array( 1 ) ) );
check_disk( '' !== $refused, 'a reading sample is refused with a reason (' . $refused . ')' );
check_disk( array() === glob( Import\edition_directory( $book ) . '/*sample*' ), 'and no half sample is there' );
check_disk( disk_state( $folder ) === $state, 'the stored book is untouched and nothing is left over' );
check_disk( Storage\verified_directory() === $folder && Import\edition( $book )['digest'] === hash_file( 'sha256', $source ), 'the book stays readable' );

unlink( $folder . '/ballast' );
check_disk( '' === disk_refusal( static fn() => Import\generate_sample( $book, hash_file( 'sha256', $source ), array( 1 ) ) ), 'with space again the sample can be made' );
WP_CLI::success( 'Full disk checks passed.' );
