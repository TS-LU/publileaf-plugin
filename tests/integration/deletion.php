<?php
/**
 * Deleting a book: who may, what disappears, and what stays for everybody else.
 *
 * Usage: wp eval-file tests/integration/deletion.php <reflowable.epub>
 * Needs private storage and the users that foundation.php creates.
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

function check_deletion( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

function deletion_refusal( int $book ): string {
	try {
		Catalogue\delete_book( $book );
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

function offline_refusal( int $book ): string {
	try {
		Catalogue\take_book_offline( $book );
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

$fixture = (string) $args[0];
$account = static fn( string $login ): int => get_user_by( 'login', $login )->ID;

$seed = static function ( string $title ) use ( $fixture ): array {
	$book      = Catalogue\save_draft( 0, $title );
	$directory = Import\edition_directory( $book, true );
	$digest    = hash_file( 'sha256', $fixture );
	copy( $fixture, $directory . '/' . $digest . '.epub' );
	chmod( $directory . '/' . $digest . '.epub', 0600 );
	Import\save_edition( $book, array( 'digest' => $digest, 'format' => 'epub', 'metadata' => Import\edition_inspector( 'epub' )::inspect( $directory . '/' . $digest . '.epub' ) ) );
	return array( $book, $digest, $directory );
};

wp_set_current_user( $account( 'reader_one' ) );
list( $book, $digest, $directory ) = $seed( 'Fictional book to delete' );
list( $kept, , $kept_directory )   = $seed( 'Fictional book to keep' );

wp_set_current_user( $account( 'reader_two' ) );
check_deletion( 'forbidden' === deletion_refusal( $book ) && is_dir( $directory ), 'another author cannot delete a book' );
wp_set_current_user( $account( 'subscriber_test' ) );
check_deletion( 'forbidden' === deletion_refusal( $book ) && is_dir( $directory ), 'a subscriber cannot delete a book' );

wp_set_current_user( $account( 'admin_test' ) );
Catalogue\approve_cover( $book, $digest, 'Fictional cover' );
check_deletion( Catalogue\approve_listing( $book, 'Fictional book to delete', 'Fictional creator', 'Synthetic summary' ), 'the book to delete is online' );
wp_set_current_user( $account( 'reader_one' ) );
check_deletion( 'publish_right' === deletion_refusal( $book ) && null !== Catalogue\public_listing( $book ), 'an online book needs the right to publish' );

wp_set_current_user( $account( 'admin_test' ) );
update_post_meta( $book, PubliLeaf\Assistant\PROGRESS_META, array( 'requested' => 'synthetic' ) );
$copies = array( "$directory/$digest." . str_repeat( 'a', 64 ) . '.cover-240.jpg', "$directory/$digest.sample-1.jpg" );
array_map( 'touch', $copies );
Catalogue\take_book_offline( $book );
check_deletion( ! array_filter( $copies, 'file_exists' ), 'the pictures made for visitors go with the approval' );
$progress = PubliLeaf\Assistant\progress( $book );
check_deletion( null === Catalogue\public_listing( $book ) && null === Catalogue\public_cover( $book ) && ! isset( $progress['requested'] )
	&& array() === array_diff( array( 'page', 'cover', 'sample' ), array_keys( $progress['declined'] ?? array() ) ), 'a book taken offline is not offered again with one click' );
Catalogue\approve_cover( $book, $digest, 'Fictional cover' );
Catalogue\approve_listing( $book, 'Fictional book to delete', 'Fictional creator', 'Synthetic summary' );
// Another request holds the book and lets go in a moment.
$holder = proc_open( array( 'flock', "$directory/.lock", 'sleep', '2' ), array(), $pipes );
usleep( 500000 );
$started = microtime( true );
check_deletion(
	'' === offline_refusal( $book ) && microtime( true ) - $started > 1 && null === Catalogue\public_listing( $book ),
	'taking a book offline waits for what is working on it'
);
proc_close( $holder );

// It stays busy: the book leaves the website at once, but nobody is told that it will stay away.
Catalogue\approve_listing( $book, 'Fictional book to delete', 'Fictional creator', 'Synthetic summary' );
$handle = fopen( "$directory/.lock", 'c' );
flock( $handle, LOCK_EX );
check_deletion(
	'offline_unconfirmed' === offline_refusal( $book ) && null === Catalogue\public_listing( $book ),
	'a book that stays busy leaves the website and the person is asked to try again'
);
fclose( $handle );

// The note that the assistant holds older entries survives the wait.
Catalogue\approve_listing( $book, 'Fictional book to delete', 'Fictional creator', 'Synthetic summary' );
update_post_meta( $book, PubliLeaf\Assistant\PROGRESS_META, array( 'details' => array( 'title' => 'Fictional older title', 'author' => '', 'summary' => '' ) ) );
$handle = fopen( "$directory/.lock", 'c' );
flock( $handle, LOCK_EX );
check_deletion(
	'offline_unconfirmed' === offline_refusal( $book ) && PubliLeaf\Assistant\is_outdated_copy( $book ),
	'a busy book keeps the warning about older entries'
);
// Something published meanwhile that cannot be taken back is reported, not called offline.
$calls = 0;
$stuck = static function ( $check, int $post_id, string $key ) use ( $book, &$calls ) {
	if ( $post_id !== $book || Catalogue\PUBLIC_LISTING_META !== $key || ++$calls < 2 ) {
		return $check;
	}
	update_post_meta( $book, $key, array( 'title' => 'Synthetic', 'author' => '', 'summary' => '' ) );
	return true;
};
Catalogue\approve_listing( $book, 'Fictional book to delete', 'Fictional creator', 'Synthetic summary' );
add_filter( 'delete_post_metadata', $stuck, 10, 3 );
check_deletion( 'still_public' === offline_refusal( $book ), 'what stays public is not reported as taken off the website' );
remove_filter( 'delete_post_metadata', $stuck, 10 );
fclose( $handle );

// What another request saves while this one waits is not written back over with an older copy.
// The row is changed past the meta cache, as another request would leave it. Nothing is public,
// so no deletion empties that cache before the lock is given up.
$entered = static fn( string $title ): array => array( 'details' => array( 'title' => $title, 'author' => '', 'summary' => '' ) );
delete_post_meta( $book, Catalogue\PUBLIC_LISTING_META );
update_post_meta( $book, PubliLeaf\Assistant\PROGRESS_META, $entered( 'Fictional title before the wait' ) );
$handle = fopen( "$directory/.lock", 'c' );
flock( $handle, LOCK_EX );
get_post_meta( $book, PubliLeaf\Assistant\PROGRESS_META, true );
global $wpdb;
$wpdb->update(
	$wpdb->postmeta,
	array( 'meta_value' => maybe_serialize( $entered( 'Fictional title saved meanwhile' ) ) ),
	array(
		'post_id'  => $book,
		'meta_key' => PubliLeaf\Assistant\PROGRESS_META,
	)
);
$refusal = offline_refusal( $book );
fclose( $handle );
wp_cache_delete( $book, 'post_meta' );
check_deletion(
	'offline_unconfirmed' === $refusal
	&& 'Fictional title saved meanwhile' === ( PubliLeaf\Assistant\progress( $book )['details']['title'] ?? '' ),
	'what was saved during the wait survives a book that stays busy'
);

// A product that still sells a file of a busy book is named together with the warning.
$handle = fopen( "$directory/.lock", 'c' );
flock( $handle, LOCK_EX );
$seller = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Fictional other product' ) );
update_post_meta( $seller, '_downloadable_files', array( array( 'file' => "$directory/fictional.epub" ) ) );
check_deletion( 'offline_unconfirmed_on_sale' === offline_refusal( $book ), 'a busy book with a product on sale says both' );
wp_delete_post( $seller, true );
fclose( $handle );

// What a publication wrote just before the lock was free does not stay.
$late = static function ( int $post_id ) use ( $book, &$late ): void {
	if ( $post_id === $book ) {
		remove_action( 'clean_post_cache', $late );
		update_post_meta( $book, PubliLeaf\Assistant\PROGRESS_META, array( 'requested' => 'synthetic' ) );
	}
};
add_action( 'clean_post_cache', $late );
Catalogue\take_book_offline( $book );
$progress = PubliLeaf\Assistant\progress( $book );
check_deletion(
	! isset( $progress['requested'] ) && isset( $progress['declined']['page'] ),
	'a publication that ended meanwhile does not bring back one-click publishing'
);
Catalogue\approve_listing( $book, 'Fictional book to delete', 'Fictional creator', 'Synthetic summary' );
// A link inside the folder must go without taking what it points at.
$outside = tempnam( sys_get_temp_dir(), 'publileaf-outside-' );
symlink( $outside, $directory . '/linked' );
check_deletion( '' === deletion_refusal( $book ), 'an administrator deletes a book with its approvals' );
clearstatcache();
check_deletion( null === get_post( $book ) && ! file_exists( $directory ) && array() === get_post_meta( $book )
	&& null === Catalogue\public_listing( $book ) && null === Catalogue\public_cover( $book ), 'draft, files and public entries are gone' );
check_deletion( is_file( $outside ) && is_dir( $kept_directory ) && null !== get_post( $kept ), 'linked and unrelated files stay' );
unlink( $outside );

wp_set_current_user( $account( 'reader_one' ) );
check_deletion( '' === deletion_refusal( $kept ) && ! file_exists( $kept_directory ), 'an author deletes their own private book' );
$empty = Catalogue\save_draft( 0, 'Fictional title only' );
check_deletion( '' === deletion_refusal( $empty ) && null === get_post( $empty ), 'a draft without a file can be deleted' );
