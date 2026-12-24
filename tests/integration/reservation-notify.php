<?php
/**
 * The message that a book is out: who may send it, once per person, in portions, after failures.
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Reservations;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress site.' );
}

function assert_notification( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

$mails  = array();
$broken = array();
add_filter(
	'pre_wp_mail',
	static function ( $sent, array $mail ) use ( &$mails, &$broken ): bool {
		if ( in_array( $mail['to'], $broken, true ) ) {
			return false;
		}
		$mails[] = $mail;
		return true;
	},
	10,
	2
);
add_filter( 'publileaf_reservation_batch', static fn(): int => 2 );
$admin  = get_current_user_id();
$author = wp_insert_user(
	array(
		'user_login' => 'notify_author',
		'user_pass'  => wp_generate_password(),
		'role'       => 'publileaf_creator',
	)
);
$add    = static function ( int $book, string $name, string $status, string $language = 'de_DE' ): void {
	global $wpdb;
	$email = $name . '@example.invalid';
	$wpdb->insert(
		Reservations\table(),
		array(
			'book_id'   => $book,
			'email'     => $email,
			'email_key' => Reservations\email_key( $email ),
			'status'    => $status,
			'language'  => $language,
			'consent'   => 'x',
			'created'   => gmdate( 'Y-m-d H:i:s' ),
		)
	);
};
$count  = static fn( int $book ): array => array_filter( Reservations\counts( array( $book ) )[ $book ] );

$book = Catalogue\save_draft( 0, 'Synthetic notified book' );
wp_update_post(
	array(
		'ID'          => $book,
		'post_author' => $author,
	)
);
assert_notification( '' === Reservations\save_settings( $book, true, '2030-01-02' ), 'The form could not be offered.' );
$add( $book, 'one', 'confirmed' );
assert_notification( 'not_public' === Reservations\start_notification( $book ) && array( 'confirmed' => 1 ) === $count( $book ), 'A book without a page was announced.' );
Catalogue\approve_listing( $book, 'Notified book', 'Fictional creator', 'Synthetic summary' );
foreach ( array( 'two', 'three', 'four' ) as $name ) {
	$add( $book, $name, 'confirmed', 'two' === $name ? 'fr_FR' : 'de_DE' );
}
$add( $book, 'waiting', 'pending' );
$add( $book, 'told', 'notified' );

// Authors see numbers, not addresses, and cannot send.
wp_set_current_user( $author );
assert_notification( ! current_user_can( Reservations\READ_ADDRESSES ) && array() === Reservations\entries( $book, 1, 50 ) && 'forbidden' === Reservations\start_notification( $book ), 'An author reads addresses or sends.' );
ob_start();
PubliLeaf\Admin\render_reservations_of_book( $book );
PubliLeaf\Admin\render_reservation_books();
$screen = ob_get_clean();
assert_notification( ! str_contains( $screen, '@example.invalid' ) && ! str_contains( $screen, 'publileaf_notify_readers' ) && str_contains( $screen, 'Synthetic notified book' ), 'The screen of an author shows too much or too little.' );
get_user_by( 'id', $author )->add_cap( Reservations\READ_ADDRESSES );
wp_set_current_user( 0 );
wp_set_current_user( $author );
assert_notification( 6 === count( Reservations\entries( $book, 1, 50 ) ) && 1 === count( Reservations\entries( $book, 2, 5 ) ), 'The capability does not show the addresses.' );
wp_set_current_user( $admin );
$other = Catalogue\save_draft( 0, 'Synthetic other book' );
$add( $other, 'other', 'confirmed' );
wp_set_current_user( $author );
ob_start();
PubliLeaf\Admin\render_reservation_books();
assert_notification( ! str_contains( ob_get_clean(), 'Synthetic other book' ) && array() === Reservations\entries( $other, 1, 50 ), 'An author sees the book of somebody else.' );
wp_set_current_user( $admin );
ob_start();
PubliLeaf\Admin\render_reservations_of_book( $book );
$screen = ob_get_clean();
assert_notification( str_contains( $screen, 'publileaf_notify_readers' ) && str_contains( $screen, 'one@example.invalid' ) && array() === $mails, 'The preview is incomplete, or something was sent before the click.' );

// One click, one mail per person, in portions.
$broken = array( 'three@example.invalid' );
assert_notification( 4 === Reservations\start_notification( $book ) && 'nobody' === Reservations\start_notification( $book ), 'A second click starts again.' );
assert_notification( ! Reservations\settings( $book )['offered'] && '2030-01-02' === Reservations\settings( $book )['release'], 'The form stays open, or the day is lost.' );
assert_notification( false !== wp_next_scheduled( Reservations\SEND_HOOK, array( $book ) ) && array() === $mails, 'The sending is not planned.' );
Reservations\send_portion( $book );
assert_notification( 2 === count( $mails ) && 2 === $count( $book )['queued'], 'The first portion has the wrong size.' );
Reservations\send_portion( $book );
Reservations\send_portion( $book );
$to = array_column( $mails, 'to' );
sort( $to );
assert_notification( array( 'four@example.invalid', 'one@example.invalid', 'two@example.invalid' ) === $to, 'Somebody got two messages, none, or one without asking.' );
assert_notification( str_contains( $mails[0]['message'], Catalogue\book_page_url( $book ) ) && str_contains( $mails[0]['message'], 'publileaf_notify=unsubscribe' ) && $mails[0]['subject'] !== $mails[1]['subject'], 'The message lacks a link or the language.' );
assert_notification( array( 'pending' => 1, 'failed' => 1, 'notified' => 4 ) === $count( $book ), 'The numbers are wrong.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

// What failed goes out with the next click, and only that.
$broken = array();
assert_notification( 1 === Reservations\start_notification( $book ), 'The failed message cannot be sent again.' );
Reservations\send_portion( $book );
assert_notification( 4 === count( $mails ) && 'three@example.invalid' === $mails[3]['to'], 'The failed message was not sent again.' );

// A lost task is planned again, and a withdrawn book is not announced.
$add( $book, 'late', 'queued' );
wp_unschedule_hook( Reservations\SEND_HOOK );
Reservations\purge();
assert_notification( false !== wp_next_scheduled( Reservations\SEND_HOOK, array( $book ) ), 'A lost task stays lost.' );
// A program that stops in the middle of a mail leaves one unclear entry. Only a decision sends it again.
global $wpdb;
$unclear = (int) $wpdb->get_var( 'SELECT MIN(id) FROM ' . Reservations\table() . " WHERE status = 'notified'" );
$wpdb->update( Reservations\table(), array( 'status' => 'sending' ), array( 'id' => $unclear ) );
$before = $count( $book );
$wpdb->update( Reservations\table(), array( 'notified' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ), array( 'id' => $unclear ) );
assert_notification( 2 === ( $before['queued'] ?? 0 ) && 1 === ( $count( $book )['unclear'] ?? 0 ), 'A mail that was cut off is not shown as unclear.' );
Reservations\start_notification( $book );
assert_notification( 1 === ( $count( $book )['unclear'] ?? 0 ), 'An unclear message was sent again without a decision.' );
$sent = count( $mails );
$wpdb->query( 'UPDATE ' . Reservations\table() . " SET status = 'confirmed' WHERE status = 'queued'" );
$waiting = $count( $book )['confirmed'] ?? 0;
Reservations\start_notification( $book, true );
assert_notification( 1 + $waiting === $count( $book )['queued'], 'The decision to send again was ignored.' );
$wpdb->update( Reservations\table(), array( 'status' => 'notified' ), array( 'id' => $unclear ) );
$wpdb->query( 'UPDATE ' . Reservations\table() . " SET status = 'queued' WHERE status = 'confirmed'" );
assert_notification( $sent === count( $mails ) && Reservations\was_announced( $book ), 'The book does not count as announced.' );
// Whoever confirms now is told the truth about the address.
$asked = (int) $wpdb->get_var( 'SELECT MIN(id) FROM ' . Reservations\table() . " WHERE status = 'queued'" );
assert_notification( ! Reservations\forget_latecomer( $unclear ) && ! Reservations\forget_latecomer( $asked ) && Reservations\entry( $asked ), 'An address counts as deleted although the message is on its way.' );
$wpdb->update( Reservations\table(), array( 'status' => 'confirmed' ), array( 'id' => $asked ) );
$row = (array) Reservations\entry( $asked );
assert_notification( Reservations\forget_latecomer( $asked ) && ! Reservations\entry( $asked ), 'The address of somebody who is too late stays.' );
$wpdb->insert( Reservations\table(), array( 'status' => 'queued' ) + array_filter( $row, static fn( $value ): bool => null !== $value ) );
Catalogue\withdraw_listing( $book );
Reservations\send_portion( $book );
assert_notification( 4 === count( $mails ) && 1 === $count( $book )['confirmed'], 'A withdrawn book was announced.' );

// Somebody who was told can ask again when the form is offered again.
Catalogue\approve_listing( $book, 'Notified book', 'Fictional creator', 'Synthetic summary' );
Reservations\save_settings( $book, true, '' );
assert_notification( 'sent' === Reservations\reserve( $book, 'one@example.invalid' ) && 2 === $count( $book )['pending'] && str_contains( end( $mails )['message'], 'publileaf_notify=confirm' ), 'Asking again does not start again.' );
global $wpdb;
$again = $wpdb->get_row( 'SELECT * FROM ' . Reservations\table() . " WHERE email = 'one@example.invalid'" );
assert_notification( null === $again->notified && null === $again->confirmed, 'The old times stay.' );

wp_unschedule_hook( Reservations\SEND_HOOK );
Catalogue\delete_book( $book );
Catalogue\delete_book( $other );
$wpdb->query( 'DELETE FROM ' . Reservations\limits_table() );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $author );
ob_start();
PubliLeaf\Admin\render_reservation_page();
assert_notification( str_contains( ob_get_clean(), 'publileaf-choose-book' ) || ! get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'draft' ) ), 'No book can be chosen.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
echo "PASS the message goes out after one click, once per person\n";
