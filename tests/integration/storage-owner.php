<?php
/**
 * Only the installation noted in the private folder changes what is in it.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/storage-owner.php <fixtures>
 *
 * @package PubliLeaf
 */

use PubliLeaf\Admin;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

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
$book  = Catalogue\save_draft( 0, 'Fixture for the folder owner' );
$check( '' === $store( $book, $comic, 'cbz' ), 'could not store the comic' );

$private = realpath( PUBLILEAF_PRIVATE_DIR );
$note    = $private . '/' . Storage\OWNER_FILE;
$digest  = Import\edition( $book )['digest'];
$master  = Import\edition_directory( $book ) . "/$digest.cbz";
$check( 'mine' === Storage\owner_state( $private ) && 0600 === ( fileperms( $note ) & 0777 ), 'the folder does not carry a private note of this installation' );
$own = file_get_contents( $note );

// Neither the scheme nor "www." makes it another website.
$spelled = static fn( string $home ): string => preg_replace( '#^http://#', 'https://www.', $home );
add_filter( 'option_home', $spelled );
$check( 'mine' === Storage\owner_state( $private ), 'another spelling of the address locks the folder' );
remove_filter( 'option_home', $spelled );

// A copy of the website under its own address changes nothing in the folder.
$check( Catalogue\approve_listing( $book, 'Fixture for the folder owner', 'Fictional creator', 'Synthetic summary' ), 'could not approve the entry' );
$copy = static fn(): string => 'http://copy.invalid';
add_filter( 'option_home', $copy );
$check( 'foreign' === Storage\owner_state( $private ), 'a copy of the website takes the folder for its own' );
$check( 'foreign' === Storage\configured_directory_status() && null === Storage\upload_directory(), 'the copy accepts new files' );
$mark = Import\edition_directory( $book ) . '/.owner';
unlink( $mark );
Import\edition_directory( $book );
$check( ! file_exists( $mark ), 'the copy wrote into a book folder while reading it' );
$check( 'storage_elsewhere' === $store( $book, $epub, 'epub' ), 'the copy stored a file' );
$check( 'storage_elsewhere' === $refusal( static fn() => Catalogue\delete_book( $book ) ), 'the copy deleted a book' );
$check( is_file( $master ) && null !== get_post( $book ), 'the copy removed the file of the original' );
Catalogue\take_book_offline( $book );
Catalogue\withdraw_cover( $book );
Catalogue\withdraw_sample( $book );
$check( is_file( $master ) && ! Catalogue\public_listing( $book ), 'the copy could not take its own book offline' );
ob_start();
Admin\render_foreign_folder();
$screen = ob_get_clean();
$check( str_contains( $screen, 'name="storage_mine"' ) && str_contains( $screen, 'publileaf_claim_storage' ) && str_contains( $screen, 'PUBLILEAF_PRIVATE_DIR' ), 'the setup does not offer both ways out' );
remove_filter( 'option_home', $copy );

// The same address with another database is a copy that still has the old address.
$values = json_decode( $own, true );
file_put_contents( $note, wp_json_encode( array( 'database' => str_repeat( '0', 64 ) ) + $values ) );
$check( 'foreign' === Storage\owner_state( $private ), 'a copy with its own database takes the folder for its own' );
file_put_contents( $note, '{' );
$check( 'foreign' === Storage\owner_state( $private ) && null === Storage\writable_directory(), 'a damaged note opens the folder' );
// A first claim never replaces a note; taking over does.
Storage\write_owner( $private, false );
$check( '{' === file_get_contents( $note ), 'a first claim replaced a note' );
$check( Storage\write_owner( $private, true ) && file_get_contents( $note ) === $own, 'the folder could not be taken over' );

// Books from before the note: they are read and added to, but none is removed until someone says
// that no other website uses the folder. A copy made before the update looks just the same.
unlink( $note );
$check( 'unconfirmed' === Storage\owner_state( $private ), 'a folder with books and no note is claimed' );
Storage\claim_storage();
$check( ! file_exists( $note ), 'a visit to the admin area claimed a folder that holds books' );
$check( Storage\upload_directory() === $private && '' === $store( $book, $epub, 'epub' ), 'books cannot be added before the confirmation' );
foreach ( array( false, $copy ) as $address ) {
	if ( $address ) {
		add_filter( 'option_home', $address );
	}
	$check( 'storage_unconfirmed' === $refusal( static fn() => Catalogue\delete_book( $book ) ), 'a book was deleted before anyone confirmed the folder' );
	$check( is_file( $master ) && null !== get_post( $book ), 'the refused deletion removed something' );
}
remove_filter( 'option_home', $copy );
$check( ! file_exists( $note ), 'adding a book or trying to delete one claimed the folder' );
ob_start();
Admin\render_unconfirmed_folder();
$check( str_contains( ob_get_clean(), 'name="storage_mine"' ), 'the setup does not ask for the confirmation' );
$check( Storage\write_owner( $private, true ) && 'mine' === Storage\owner_state( $private ) && file_get_contents( $note ) === $own, 'the folder could not be confirmed' );

// A folder without books becomes the website's own by itself.
$empty = sys_get_temp_dir() . '/publileaf-owner-' . bin2hex( random_bytes( 6 ) );
mkdir( $empty, 0700 );
$check( 'unclaimed' === Storage\owner_state( $empty ) && Storage\accepts_files( $empty ) && 'mine' === Storage\owner_state( $empty ), 'an empty folder was not noted' );
unlink( $empty . '/' . Storage\OWNER_FILE );
rmdir( $empty );
$check( Admin\is_dedicated_folder( $private ), 'the note makes the folder look shared' );

// Spelling the database server of this machine differently does not lock the folder.
foreach ( array( 'localhost', 'LOCALHOST', 'localhost:3306', '127.0.0.1', '127.0.0.1:3306', '::1', '[::1]:3306', 'p:localhost' ) as $spelling ) {
	$check( 'localhost' === Storage\database_host( $spelling ), "another spelling of the local database counts as another server: $spelling" );
}
$check( 'db.invalid' === Storage\database_host( 'db.invalid:3306' ) && 'localhost:3307' === Storage\database_host( '127.0.0.1:3307' ), 'two database servers count as one' );
$check( Storage\database_host( ':/run/one.sock' ) !== Storage\database_host( ':/run/two.sock' ) && 'localhost:/run/One.sock' === Storage\database_host( '127.0.0.1:/run/One.sock' ), 'two sockets count as one database server' );

// The selected file repairs a damaged copy, even where the folder holds the same bytes under another
// type, as an earlier version could leave it.
$selected = Import\edition( $book )['digest'];
$stored   = Import\edition_directory( $book ) . "/$selected.epub";
file_put_contents( Import\edition_directory( $book ) . "/$selected.cbz", 'damaged' );
file_put_contents( $stored, 'damaged' );
$check( 'format_mismatch' === $store( $book, $epub, 'cbz' ), 'the other type took the place of the selected file' );
$check( '' === $store( $book, $epub, 'epub' ) && hash_file( 'sha256', $stored ) === $selected, 'the damaged file could not be repaired' );
unlink( Import\edition_directory( $book ) . "/$selected.cbz" );

Catalogue\delete_book( $book );
$check( null === get_post( $book ) && ! file_exists( $master ), 'the owner could not delete its book' );
WP_CLI::log( 'PASS only the installation noted in the private folder changes it' );
