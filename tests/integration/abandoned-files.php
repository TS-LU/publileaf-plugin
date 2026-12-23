<?php
/**
 * An error with one left-behind working file does not keep the others from being removed.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/abandoned-files.php
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

$book      = Catalogue\save_draft( 0, 'Fixture for left-behind files' );
$directory = '';
Import\with_edition_lock(
	$book,
	static function ( string $private ) use ( &$directory ): void {
		$directory = $private;
	}
);
foreach ( array( 'publication-one', 'sample-two', 'cover-three' ) as $name ) {
	file_put_contents( "$directory/$name", 'x' );
	touch( "$directory/$name", time() - 2 * DAY_IN_SECONDS );
}
$left = static fn(): array => preg_grep( '/\A(publication|sample|cover)-/', scandir( $directory ) );

// Whichever file comes first raises an error, as a filter of another plugin could.
$seen = 0;
$fail = static function ( $path ) use ( &$seen ) {
	if ( 1 === ++$seen ) {
		throw new RuntimeException( 'simulated error' );
	}
	return $path;
};
add_filter( 'wp_delete_file', $fail );
Import\with_edition_lock( $book, static fn() => null );
remove_filter( 'wp_delete_file', $fail );

if ( 1 !== count( $left() ) ) {
	WP_CLI::error( 'an error with one file kept ' . count( $left() ) . ' of 3 files' );
}
Import\with_edition_lock( $book, static fn() => null );
if ( $left() ) {
	WP_CLI::error( 'the next request did not remove the file that had raised the error' );
}
WP_CLI::log( 'PASS an error with one left-behind file does not keep the others' );

// Other things may lie in the private root; only the working file of a first upload goes.
$root  = dirname( $directory );
$names = array( 'publication-Ab12Cd', 'cover-final.psd', 'publication-list.txt', 'sample-Ab12Cd' );
foreach ( $names as $name ) {
	file_put_contents( "$root/$name", 'x' );
	touch( "$root/$name", time() - 2 * DAY_IN_SECONDS );
}
Import\remove_root_leftovers( $root );
$kept = array_values( array_filter( $names, static fn( string $name ): bool => file_exists( "$root/$name" ) ) );
foreach ( $kept as $name ) {
	unlink( "$root/$name" );
}
if ( array_slice( $names, 1 ) !== $kept ) {
	WP_CLI::error( 'in the private root these files were left: ' . implode( ', ', $kept ) );
}
WP_CLI::log( 'PASS only the working file of a first upload is removed from the private root' );
wp_delete_post( $book, true );

// A book can be deleted while a request waits for it. Its folder goes, also after a copy was made in it.
$gone   = Catalogue\save_draft( 0, 'Fixture for a book deleted meanwhile' );
$folder = '';
Import\with_edition_lock(
	$gone,
	static function ( string $private ) use ( &$folder ): void {
		$folder = $private;
	}
);
touch( "$folder/.export" );
if ( PubliLeaf\Storage\holds_files( $folder ) ) {
	WP_CLI::error( 'the lock of the copies counts as a file of the book' );
}
$delete = static function ( $id ) use ( $gone ): void {
	global $wpdb;
	if ( (int) $id === $gone ) {
		$wpdb->delete( $wpdb->posts, array( 'ID' => $gone ) );
		wp_cache_delete( $gone, 'posts' );
	}
};
// The lock function reads the book again once it holds the lock.
add_action( 'clean_post_cache', $delete );
$refused = false;
try {
	Import\with_edition_lock( $gone, static fn() => null );
} catch ( Import\Epub_Error ) {
	$refused = true;
}
remove_action( 'clean_post_cache', $delete );
clearstatcache();
if ( ! $refused || is_dir( $folder ) ) {
	WP_CLI::error( 'a book deleted meanwhile left its folder behind' );
}
WP_CLI::log( 'PASS a book deleted meanwhile leaves no folder behind' );
