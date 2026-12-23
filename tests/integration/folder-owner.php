<?php
/**
 * A private folder serves only the book it was made for.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Use a disposable local WordPress site.' );
}

function check_owner( bool $passed, string $label ): void {
	if ( ! $passed ) {
		WP_CLI::error( "folder owner: $label" );
	}
	WP_CLI::log( "PASS folder owner: $label" );
}

function folder_code( callable $work ): string {
	try {
		$work();
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

function new_owner_book(): int {
	return (int) wp_insert_post( array( 'post_type' => 'publileaf_book', 'post_title' => 'Borrowed number', 'post_status' => 'draft' ), true );
}

function stored_edition( int $book_id, string $text ): string {
	$digest = hash( 'sha256', $text );
	file_put_contents( Import\edition_directory( $book_id, true ) . "/$digest.epub", $text );
	update_post_meta( $book_id, Import\EDITION_META, array( 'digest' => $digest, 'format' => 'epub' ) );
	return $digest;
}

// A database from before the book existed gives a new book the same number.
$first  = new_owner_book();
$digest = stored_edition( $first, 'the first author\'s original' );
$folder = Import\edition_directory( $first );
$mark   = get_post_meta( $first, Import\FOLDER_META, true );
check_owner( '' !== $mark && file_get_contents( "$folder/.owner" ) === $mark, 'a book and its folder share a mark' );

wp_delete_post( $first, true );
$second = (int) wp_insert_post( array( 'import_id' => $first, 'post_type' => 'publileaf_book', 'post_title' => 'Borrowed number', 'post_status' => 'draft' ), true );
check_owner( $second === $first && '' === get_post_meta( $second, Import\FOLDER_META, true ), 'a new book can get the number of a lost one' );
check_owner( 'storage_foreign' === folder_code( static fn() => Import\edition_directory( $second ) ), 'the new book cannot read the folder' );
check_owner( 'storage_foreign' === folder_code( static fn() => Import\edition_directory( $second, true ) ), 'nor write into it' );
check_owner( array() === Import\edition_inventory( $second ), 'the earlier file is not offered' );
check_owner(
	'storage_foreign' === folder_code( static fn() => Import\restore_previous_edition( $second, '', $digest ) ),
	'and cannot be restored'
);

// A mark of its own does not help either.
add_post_meta( $second, Import\FOLDER_META, str_repeat( 'b', 32 ), true );
check_owner( 'storage_foreign' === folder_code( static fn() => Import\edition_directory( $second ) ), 'another mark stays locked out' );

Catalogue\delete_book( $second );
check_owner( ! get_post( $second ) && is_file( "$folder/$digest.epub" ) && file_get_contents( "$folder/.owner" ) === $mark, 'deleting the new draft keeps the earlier files' );

// A folder from before there were marks, as every book has it at the update.
$old    = new_owner_book();
$digest = stored_edition( $old, 'stored by the earlier version' );
$folder = Import\edition_directory( $old );
delete_post_meta( $old, Import\FOLDER_META );
unlink( "$folder/.owner" );
check_owner(
	folder_code( static fn() => Import\edition_directory( $old ) ) === '' && isset( Import\edition_inventory( $old )[ $digest ] )
		&& ! file_exists( "$folder/.owner" ) && '' === get_post_meta( $old, Import\FOLDER_META, true ),
	'an existing book stays readable and reading changes nothing'
);
Import\with_edition_lock( $old, static fn() => null );
check_owner(
	file_get_contents( "$folder/.owner" ) === get_post_meta( $old, Import\FOLDER_META, true ) && 0600 === ( fileperms( "$folder/.owner" ) & 0777 ),
	'the next change gives it a private mark'
);
// The database is restored to before that first visit.
delete_post_meta( $old, Import\FOLDER_META );
check_owner(
	folder_code( static fn() => Import\edition_directory( $old, true ) ) === '' && '' !== get_post_meta( $old, Import\FOLDER_META, true ),
	'a restored database without the mark is recognised by the selected file'
);

// A folder of an earlier version without a matching book.
$stranger = new_owner_book();
delete_post_meta( $old, Import\FOLDER_META );
unlink( "$folder/.owner" );
delete_post_meta( $old, Import\EDITION_META );
check_owner( 'storage_foreign' === folder_code( static fn() => Import\edition_directory( $old ) ), 'unmarked files without a matching record are not given away' );
check_owner( '' === folder_code( static fn() => Catalogue\take_book_offline( $old ) ), 'a book with such a folder can still be taken offline' );

// The same book with a record of a file that is gone can be deleted; the other files stay.
update_post_meta( $old, Import\EDITION_META, array( 'digest' => str_repeat( 'c', 64 ), 'format' => 'epub' ) );
$left = wp_insert_post( array( 'post_type' => 'publileaf_book', 'post_title' => 'Borrowed number', 'post_status' => 'draft' ), true );

// A new upload passes over numbers whose folders are taken.
$root  = dirname( $folder );
$probe = new_owner_book();
$taken = array();
for ( $number = $probe + 1; $number <= $probe + 3; $number++ ) {
	$path = $root . '/site-' . get_current_blog_id() . '-book-' . $number;
	mkdir( $path, 0700 );
	file_put_contents( $path . '/' . str_repeat( 'd', 64 ) . '.epub', 'somebody else' );
	$taken[] = $path;
}
$fresh = Import\new_upload_draft( 'Borrowed number' );
check_owner(
	$fresh > $probe + 3 && ! get_post( $probe + 1 ) && ! get_post( $probe + 3 )
		&& count( glob( '{' . implode( ',', $taken ) . '}/*.epub', GLOB_BRACE ) ) === 3,
	'a new upload skips taken numbers and leaves their files'
);
Catalogue\delete_book( $fresh );
wp_delete_post( $probe, true );
foreach ( $taken as $path ) {
	array_map( 'unlink', glob( "$path/*" ) );
	rmdir( $path );
}

$empty = Import\edition_directory( $stranger, true );
check_owner( is_file( "$empty/.owner" ), 'an empty folder is claimed by the first book that writes' );
Catalogue\delete_book( $stranger );
check_owner( ! is_dir( $empty ), 'deleting a book removes its folder with the mark' );
check_owner(
	'storage_foreign' === folder_code( static fn() => Catalogue\delete_book( $old ) ) && get_post( $old ) && is_file( "$folder/$digest.epub" ),
	'a book that had a file is not deleted while older files lie unmatched'
);
delete_post_meta( $old, Import\EDITION_META );
Catalogue\delete_book( $old );
check_owner( ! get_post( $old ) && is_file( "$folder/$digest.epub" ), 'a draft without a file goes and leaves them' );

// Where the mark cannot be written, as on a full disk, a book with its file still works and can go.
$full = new_owner_book();
stored_edition( $full, 'no room left' );
$path = Import\edition_directory( $full );
Import\edition_directory( $full, true );
check_owner( 1 === count( get_post_meta( $full, Import\FOLDER_META ) ), 'a book gets one mark only' );
delete_post_meta( $full, Import\FOLDER_META );
unlink( "$path/.owner" );
mkdir( "$path/.owner" );
check_owner( '' === folder_code( static fn() => Import\edition_directory( $full, true ) ), 'a mark that cannot be written keeps no book from its own file' );
Catalogue\delete_book( $full );
check_owner( ! get_post( $full ), 'nor from being deleted' );
if ( is_dir( "$path/.owner" ) ) {
	rmdir( "$path/.owner" );
	rmdir( $path );
}
wp_delete_post( $left, true );
array_map( 'unlink', glob( "$folder/*" ) );
