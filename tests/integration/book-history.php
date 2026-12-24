<?php
/**
 * The history of a book and the list of deleted books.
 *
 * Usage: wp eval-file tests/integration/book-history.php <reflowable.epub>
 * Needs private storage and the users that foundation.php creates.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Admin;
use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

function check_history( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

function history_events( int $book ): array {
	return array_column( Catalogue\book_history( $book ), 'event' );
}

function history_output( callable $render ): string {
	ob_start();
	$render();
	return (string) ob_get_clean();
}

$fixture = (string) $args[0];
$account = static fn( string $login ): int => get_user_by( 'login', $login )->ID;
$creator = $account( 'reader_one' );
$admin   = $account( 'admin_test' );

wp_set_current_user( $creator );
$book      = Catalogue\save_draft( 0, 'Fictional "book" & 1 < 2 history' );
$directory = Import\edition_directory( $book, true );
$digest    = hash_file( 'sha256', $fixture );
copy( $fixture, $directory . '/' . $digest . '.epub' );
chmod( $directory . '/' . $digest . '.epub', 0600 );
$record = array(
	'digest'   => $digest,
	'format'   => 'epub',
	'metadata' => Import\edition_inspector( 'epub' )::inspect( $directory . '/' . $digest . '.epub' ),
);
Import\save_edition( $book, $record );
$entries = Catalogue\book_history( $book );
check_history( array( 'file' ) === array_column( $entries, 'event' ) && $creator === $entries[0]['user'], 'a new file is noted with the account' );
check_history( substr( $digest, 0, 12 ) === $entries[0]['note'] && abs( time() - $entries[0]['time'] ) < 60, 'the note names the file and the time' );

$record['metadata']['checked_again'] = true;
Import\save_edition( $book, $record );
check_history( array( 'file' ) === history_events( $book ), 'reading the same file again is no new file' );

// Through the assistant: waiting for approval, then sent back.
$state = Assistant\book_state( $book );
Assistant\save_step( $book, 'details', $state['revision'], array( 'title' => 'Fictional "book" & 1 < 2 history', 'author' => 'Fictional creator', 'summary' => '', 'isbn' => '' ) );
Assistant\save_step( $book, 'skip', Assistant\book_state( $book )['revision'] );
Assistant\save_step( $book, 'request', Assistant\book_state( $book )['shown'] );
check_history( 'requested' === history_events( $book )[0], 'saving for approval is noted, newest first' );
wp_set_current_user( $admin );
Assistant\save_step( $book, 'return', Assistant\book_state( $book )['shown'], array( 'reason' => 'Fictional secret reason' ) );
$entries = Catalogue\book_history( $book );
check_history( 'returned' === $entries[0]['event'] && $admin === $entries[0]['user'], 'sending back is noted with the account that did it' );
check_history( ! str_contains( (string) wp_json_encode( $entries ), 'secret' ), 'the reason is not copied into the history' );

Catalogue\approve_listing( $book, 'Fictional book', 'Fictional creator', 'Synthetic summary' );
Catalogue\approve_cover( $book, $digest, 'Fictional cover' );
Catalogue\approve_listing( $book, 'Fictional book', 'Fictional creator', 'Another summary' );
Catalogue\approve_listing( $book, 'Fictional book', 'Fictional creator', 'Another summary' );
check_history( array( 'page_changed', 'cover_on', 'approved', 'page_on' ) === array_slice( history_events( $book ), 0, 4 ), 'approvals are noted once each, an unchanged one is not' );

// A corrected file whose public details stay the same.
$record['digest'] = str_repeat( 'b', 64 );
Import\save_edition( $book, $record );
Catalogue\approve_listing( $book, 'Fictional book', 'Fictional creator', 'Another summary' );
$entries = Catalogue\book_history( $book );
check_history( array( 'approved', 'file' ) === array_slice( array_column( $entries, 'event' ), 0, 2 ) && str_repeat( 'b', 12 ) === $entries[0]['note'] && $admin === $entries[0]['user'], 'approving a new file without another change is noted' );
$record['digest'] = $digest;
Import\save_edition( $book, $record );

// A book from before there was a history.
delete_post_meta( $book, Catalogue\HISTORY_META );
$record['metadata']['checked_again'] = 'later';
Import\save_edition( $book, $record );
check_history( array() === history_events( $book ), 'a repaired file of an older book is no new file' );
Catalogue\withdraw_cover( $book );
Catalogue\take_book_offline( $book );
check_history( array( 'page_off', 'cover_off' ) === array_slice( history_events( $book ), 0, 2 ), 'withdrawals are noted' );
Catalogue\archive_book( $book );
Catalogue\restore_book( $book );
check_history( array( 'restored', 'archived' ) === array_slice( history_events( $book ), 0, 2 ), 'archiving and bringing back are noted' );

// Who may read it.
wp_set_current_user( $account( 'reader_two' ) );
check_history( array() === Catalogue\book_history( $book ), 'another author reads no history' );
wp_set_current_user( $creator );
$page = history_output( static fn() => Admin\render_book_history( $book ) );
check_history( str_contains( $page, esc_html( get_userdata( $admin )->display_name ) ) && str_contains( $page, '<time' ), 'the author sees who did what and when' );

// A long life of a book does not grow without end.
for ( $round = 0; $round < Catalogue\HISTORY_LIMIT + 5; ++$round ) {
	Catalogue\note_history( $book, 'archived', (string) $round );
}
$entries = Catalogue\book_history( $book );
check_history( Catalogue\HISTORY_LIMIT === count( $entries ) && (string) ( Catalogue\HISTORY_LIMIT + 4 ) === $entries[0]['note'], 'only the latest entries are kept' );

// Deleting.
$name = Assistant\draft_name( get_post( $book ) );
Catalogue\delete_book( $book );
wp_set_current_user( $admin );
$deleted = Catalogue\deleted_books();
check_history( $name === $deleted[0]['title'] && $book === $deleted[0]['book'] && $creator === $deleted[0]['user'], 'a deleted book stays in the list with the account' );
global $wpdb;
check_history( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE post_id = %d", $book ) ), 'nothing of the deleted book is left behind' );
$page = history_output( static fn() => Admin\render_deleted_books() );
check_history( str_contains( $page, esc_html( $name ) ) && str_contains( $name, '"book" & 1' ), 'the list of deleted books is escaped' );
wp_set_current_user( $creator );
check_history( array() === Catalogue\deleted_books() && '' === history_output( static fn() => Admin\render_deleted_books() ), 'an author does not see what others deleted' );
$record = get_posts( array( 'post_type' => Catalogue\DELETION_TYPE, 'post_status' => 'any', 'posts_per_page' => 1 ) )[0];
$editor = wp_insert_user( array( 'user_login' => 'history_editor', 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
check_history( ! user_can( $editor, 'edit_post', $record->ID ) && ! user_can( $editor, 'delete_post', $record->ID ) && ! user_can( $editor, 'read_post', $record->ID ), 'an editor can neither read, change nor remove a note' );

// A number that PubliLeaf passed over was never a book of anybody.
$passed = Catalogue\save_draft( 0, 'Fictional passed number' );
Catalogue\drop_unused_draft( $passed );
wp_set_current_user( $admin );
check_history( null === get_post( $passed ) && $passed !== Catalogue\deleted_books()[0]['book'], 'an unused number is not listed as a deleted book' );
for ( $round = 0; $round < 3; ++$round ) {
	Catalogue\note_deletion( 900000 + $round, new WP_Post( (object) array( 'post_type' => Catalogue\BOOK_TYPE, 'post_title' => 'Fictional ' . $round ) ), 2 );
}
check_history( array( 900002, 900001 ) === array_column( Catalogue\deleted_books(), 'book' ), 'only the latest notes of deleted books are kept' );

// An account that is gone, also when its content went to somebody else.
$gone = wp_insert_user( array( 'user_login' => 'history_gone', 'user_pass' => wp_generate_password(), 'role' => 'publileaf_creator' ) );
wp_set_current_user( $gone );
Catalogue\delete_book( Catalogue\save_draft( 0, 'Fictional draft of a gone account' ) );
wp_set_current_user( $admin );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $gone, $admin );
$deleted = Catalogue\deleted_books();
check_history( 'Fictional draft of a gone account' === $deleted[0]['title'] && $gone === $deleted[0]['user'], 'the note is not handed to another account' );
check_history( ! str_contains( Admin\history_account( $gone ), 'history_gone' ), 'a deleted account is not named' );
