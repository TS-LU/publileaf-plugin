<?php
/**
 * A copy that did not arrive stays noted on its book; one that was sent does not.
 *
 * Usage: wp --user=<editor> eval-file tests/integration/export-note.php <book>
 *
 * @package PubliLeaf
 */

use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

$check = static function ( bool $passed, string $message ): void {
	if ( ! $passed ) {
		WP_CLI::error( $message );
	}
};

$book      = (int) $args[0];
$record    = Import\edition( $book );
$digest    = (string) ( $record['digest'] ?? '' );
$directory = Import\edition_directory( $book, true );
$other     = dirname( $directory ) . '/site-' . get_current_blog_id() . '-book-999999';
delete_post_meta( $book, Import\EXPORT_NOTE_META );
// Null if nothing is reported, the reason if there is one, '' for a copy that ended without one.
$missed = static function ( array $selected ) use ( $book ): ?string {
	$note = Import\export_missed( $book, $selected );
	return null === $note ? null : (string) ( $note['error'] ?? '' );
};
$check( '' !== $digest && null === $missed( $record ), 'a book without a note reports a lost copy' );

$first = Import\note_export( $book, $directory, $digest );
$check( is_array( $first ) && null === $missed( $record ), 'a copy still being made or sent was reported' );
fclose( $first['lock'] );
$check( '' === $missed( $record ), 'a copy whose request ended without sending it was not reported' );
$check( null === $missed( array( 'digest' => str_repeat( '0', 64 ) ) + $record ), 'the note of another file was reported' );
unlink( $directory . '/' . Import\EXPORT_LOCK_FILE );
$check( '' === $missed( $record ) && ! file_exists( $directory . '/' . Import\EXPORT_LOCK_FILE ), 'looking at the book made a file' );

// Two downloads at once: the older one arriving or failing says nothing about the later one.
$older = Import\note_export( $book, $directory, $digest );
$later = Import\note_export( $book, $directory, $digest );
Import\settle_export( $book, $older );
$check( null === $missed( $record ), 'a later copy still on its way was reported' );
Import\fail_export( $book, $older, 'export_failed' );
fclose( $later['lock'] );
$check( '' === $missed( $record ), 'an older download changed the note of a later one' );
Import\settle_export( $book, $later );
$check( null === $missed( $record ) && ! metadata_exists( 'post', $book, Import\EXPORT_NOTE_META ), 'a sent copy left its note' );

// A copy that could not be made keeps its reason, and its request counts as finished.
Import\fail_export( $book, Import\note_export( $book, $directory, $digest ), 'export_failed' );
$check( 'export_failed' === $missed( $record ), 'the reason of a failed copy was not kept' );
delete_post_meta( $book, Import\EXPORT_NOTE_META );

// A reason is final, also while an older copy is still being sent.
$older = Import\note_export( $book, $directory, $digest );
Import\fail_export( $book, Import\note_export( $book, $directory, $digest ), 'export_failed' );
$check( 'export_failed' === $missed( $record ), 'a reason waited for an older download' );
fclose( $older['lock'] );
delete_post_meta( $book, Import\EXPORT_NOTE_META );

// The page may have loaded the note before the copy was sent.
global $wpdb;
$sent = Import\note_export( $book, $directory, $digest );
get_post_meta( $book, Import\EXPORT_NOTE_META, true );
$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $book, 'meta_key' => Import\EXPORT_NOTE_META ) );
fclose( $sent['lock'] );
$check( null === $missed( $record ), 'a note that had been removed since the post was loaded was reported' );

// Only a request that holds the lock of the book, and whose checks pass, writes a note.
$called  = 0;
$started = static function () use ( &$called ): void {
	++$called;
};
$refused = static function ( string $expected ) use ( $book, $started ): string {
	try {
		Import\watermarked_export( $book, $expected, 'x', null, $started );
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
};
$lock    = fopen( $directory . '/.lock', 'c' );
flock( $lock, LOCK_EX );
file_put_contents( $directory . '/marked-image-running', 'x' );
$check( 'upload_busy' === $refused( $digest ) && 0 === $called, 'a second request while one is running started a copy' );
$check( file_exists( $directory . '/marked-image-running' ), 'pictures of a running export were removed' );
fclose( $lock );
$check( 'edition_changed' === $refused( str_repeat( '0', 64 ) ) && 0 === $called, 'a copy of another file was started' );
$check( ! file_exists( $directory . '/marked-image-running' ), 'pictures a stopped export left behind stayed' );

// Pictures of another book are not this export's to remove.
$check( is_dir( $other ) || mkdir( $other, 0700 ), 'could not make a second book folder' );
file_put_contents( $other . '/marked-image-left', 'x' );
file_put_contents( $directory . '/marked-image-left', 'x' );
$copy = Import\watermarked_export( $book, $digest, 'x', null, $started );
$check( 1 === $called && is_file( $copy ), 'the copy was not started exactly once' );
$check( ! file_exists( $directory . '/marked-image-left' ), 'a new export kept the pictures of a stopped one' );
$check( file_exists( $other . '/marked-image-left' ), 'the pictures of another book were removed' );
unlink( $copy );
unlink( $other . '/marked-image-left' );
rmdir( $other );

WP_CLI::success( 'a lost copy is noted until one is sent, and leftovers of the book go with the next export' );
