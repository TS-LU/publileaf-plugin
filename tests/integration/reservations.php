<?php
/**
 * Readers ask for a message about a book: rules, tokens, limits, deletion. Prints what the HTTP check needs.
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Reservations;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress site.' );
}

function assert_reservation( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $sent, array $mail ) use ( &$mails ): bool {
		$mails[] = $mail;
		return true;
	},
	10,
	2
);
$links = static function ( array $mail ): array {
	preg_match_all( '~\S+publileaf_notify=(confirm|unsubscribe)&r=(\d+)&t=([a-f0-9]{64})~', $mail['message'], $found, PREG_SET_ORDER );
	$links = array();
	foreach ( $found as $link ) {
		$links[ $link[1] ] = array( (int) $link[2], $link[3] );
	}
	return $links;
};
$rows  = static function (): array {
	global $wpdb;
	return $wpdb->get_results( 'SELECT * FROM ' . Reservations\table() . ' ORDER BY id' );
};
$age   = static function ( int $id, string $column, string $ago ): void {
	global $wpdb;
	$wpdb->update( Reservations\table(), array( $column => gmdate( 'Y-m-d H:i:s', strtotime( $ago ) ) ), array( 'id' => $id ) );
};

// A book needs a public page for this, but no file.
$book = Catalogue\save_draft( 0, 'Synthetic coming book' );
assert_reservation( ! Reservations\in_use() && '' === Reservations\form_markup( $book ), 'The form exists before anybody offered it.' );
assert_reservation( array() === Reservations\export_personal_data( 'reader@example.invalid' )['data'], 'The export needs a table that is not there.' );
assert_reservation( 'invalid_day' === Reservations\save_settings( $book, true, '2030-02-31' ), 'A day that does not exist was saved.' );
assert_reservation( '' === Reservations\save_settings( $book, true, '2030-12-31' ) && Reservations\in_use(), 'The form could not be offered.' );
assert_reservation( ! Reservations\open( $book ) && 'closed' === Reservations\reserve( $book, 'reader@example.invalid' ), 'A book without a public page takes addresses.' );
Catalogue\approve_listing( $book, 'Coming “book” [gallery]', 'Fictional creator', 'Synthetic summary' );
$form = Reservations\form_markup( $book );
assert_reservation( str_contains( $form, 'publileaf_email' ) && str_contains( $form, '2030' ), 'The form or the day is missing.' );
assert_reservation( ! str_contains( Reservations\form_shortcode( array( 'id' => (string) $book ) ), '[' ), 'A bracket could start a shortcode.' );
$admin = get_current_user_id();
wp_set_current_user( 0 );
assert_reservation( 'forbidden' === Reservations\save_settings( $book, false, '' ), 'A visitor changed the choice.' );

// Only an address with a confirmed link counts, and every answer is the same.
foreach ( array( '', 'nobody', "a@example.invalid\nBcc: b@example.invalid", str_repeat( 'a', 250 ) . '@example.invalid' ) as $wrong ) {
	assert_reservation( 'invalid_email' === Reservations\reserve( $book, $wrong ), 'A wrong address was taken in.' );
}
assert_reservation( array() === $mails && array() === $rows(), 'A wrong address left something behind.' );
assert_reservation( 'sent' === Reservations\reserve( $book, 'Reader@example.invalid' ) && 1 === count( $mails ), 'No confirmation was sent.' );
$first = $links( $mails[0] );
assert_reservation( isset( $first['confirm'], $first['unsubscribe'] ) && ! str_contains( $rows()[0]->token, $first['confirm'][1] ), 'The mail lacks a link, or the token is stored as it is.' );
assert_reservation( in_array( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', $mails[0]['headers'], true ), 'The header to unsubscribe is missing.' );
assert_reservation( 'sent' === Reservations\reserve( $book, 'reader@EXAMPLE.invalid' ) && 1 === count( $rows() ), 'Capital letters made a second entry.' );
$second = $links( $mails[1] );
assert_reservation( ! Reservations\confirm( ...$first['confirm'] ), 'An older link still confirms.' );
assert_reservation( ! Reservations\confirm( $second['confirm'][0], $second['unsubscribe'][1] ) && ! Reservations\unsubscribe( ...$second['confirm'] ), 'One link does the work of the other.' );
assert_reservation( ! Reservations\confirm( $second['confirm'][0] + 1, $second['confirm'][1] ), 'A link confirms another entry.' );
assert_reservation( 'pending' === $rows()[0]->status && Reservations\confirm( ...$second['confirm'] ) && Reservations\confirm( ...$second['confirm'] ) && 'confirmed' === $rows()[0]->status, 'The address was not confirmed.' );
assert_reservation( '' !== $rows()[0]->consent, 'What the reader agreed to is not stored.' );
assert_reservation( 'sent' === Reservations\reserve( $book, 'reader@example.invalid' ) && ! isset( $links( $mails[2] )['confirm'] ) && 'confirmed' === $rows()[0]->status, 'A confirmed address was asked again.' );
assert_reservation( 'sent' === Reservations\reserve( $book, 'reader@example.invalid' ) && 3 === count( $mails ), 'An address gets any number of mails.' );
assert_reservation( 'victim@example.invalid' === Reservations\mailbox( 'Victim+1@example.invalid' ) && 'victim@gmail.com' === Reservations\mailbox( 'vic.tim+x@googlemail.com' ), 'One mailbox is counted as several.' );
foreach ( array( 1, 2, 3, 4 ) as $number ) {
	Reservations\reserve( $book, "victim+$number@example.invalid" );
}
assert_reservation( 6 === count( $mails ), 'Another spelling of an address gets more mails.' );
Reservations\remove_entries( 'email LIKE %s', array( 'victim%' ) );
echo "PASS an address counts once it is confirmed\n";

// Limits count per name and start again after their time.
assert_reservation( Reservations\within_limit( 'test', 2, 60 ) && Reservations\within_limit( 'test', 2, 60 ) && ! Reservations\within_limit( 'test', 2, 60 ), 'The limit does not hold.' );
$GLOBALS['wpdb']->query( 'UPDATE ' . Reservations\limits_table() . ' SET ends = 1' );
assert_reservation( Reservations\within_limit( 'test', 2, 60 ), 'The limit does not end.' );
$one = static fn( string $address ): string => ( static function () use ( $address ): string {
	$_SERVER['REMOTE_ADDR'] = $address;
	return Reservations\visitor_address();
} )();
assert_reservation(
	$one( '2001:db8:1:2::1' ) === $one( '2001:db8:1:2:ffff::9' ) && $one( '2001:db8:1:3::1' ) !== $one( '2001:db8:1:2::1' )
	&& $one( '::ffff:192.0.2.1' ) !== $one( '::ffff:192.0.2.2' ) && '192.0.2.1' === $one( '192.0.2.1' ),
	'Addresses are counted in the wrong groups.'
);
unset( $_SERVER['REMOTE_ADDR'] );
assert_reservation(
	! Reservations\form_token_valid( $book, Reservations\form_token( $book, time() - DAY_IN_SECONDS - 1 ) ) && ! Reservations\form_token_valid( $book + 1, Reservations\form_token( $book ) )
	&& ! Reservations\form_token_valid( $book, Reservations\form_token( $book, time() + 60 ) ) && Reservations\form_token_valid( $book, Reservations\form_token( $book ) ),
	'The form token is not checked.'
);
echo "PASS limits and form tokens\n";

// The mails speak the language of the page.
add_filter( 'pre_option_' . PubliLeaf\Localization\LANGUAGE_OPTION, static fn(): string => 'lb_LU' );
Reservations\reserve( $book, 'lb@example.invalid' );
remove_all_filters( 'pre_option_' . PubliLeaf\Localization\LANGUAGE_OPTION );
$before = count( $mails );
Reservations\reserve( $book, 'de@example.invalid' );
assert_reservation( 'lb_LU' === $rows()[1]->language && $mails[ $before - 1 ]['subject'] !== $mails[ $before ]['subject'], 'The mail ignores the language of the page.' );

// What the database refuses does not reach the PHP log with the address.
$log    = wp_tempnam();
$target = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet
$break  = static fn( string $query ): string => str_contains( $query, 'refused@example.invalid' ) ? 'BROKEN ' . $query : $query;
add_filter( 'query', $break );
ob_start();
$answer = Reservations\reserve( $book, 'refused@example.invalid' );
$GLOBALS['wpdb']->query( 'BROKEN control query' );
$shown = ob_get_clean() . file_get_contents( $log );
remove_filter( 'query', $break );
ini_set( 'error_log', (string) $target ); // phpcs:ignore WordPress.PHP.IniSet
unlink( $log );
assert_reservation( 'try_later' === $answer && str_contains( $shown, 'control query' ) && ! str_contains( $shown, 'refused@' ), 'A refused address reaches the log.' );

// Entries end by themselves.
$waiting = $links( $mails[ $before ] );
$age( $waiting['confirm'][0], 'created', '-8 days' );
assert_reservation( ! Reservations\confirm( ...$waiting['confirm'] ), 'A link works longer than promised.' );
Reservations\purge();
assert_reservation( 2 === count( $rows() ), 'A waiting entry was kept.' );
$age( (int) $rows()[0]->id, 'notified', '-31 days' );
$age( (int) $rows()[1]->id, 'created', '-6 days' );
Reservations\purge();
assert_reservation( 1 === count( $rows() ) && 'lb@example.invalid' === $rows()[0]->email, 'The wrong entry was deleted.' );
$GLOBALS['wpdb']->update( Reservations\table(), array( 'status' => 'confirmed' ), array( 'id' => $rows()[0]->id ) );
$age( (int) $rows()[0]->id, 'created', '-23 months' );
Reservations\purge();
assert_reservation( 1 === count( $rows() ), 'A confirmed entry was deleted too early.' );
$age( (int) $rows()[0]->id, 'created', '-25 months' );
Reservations\purge();
assert_reservation( array() === $rows(), 'An old entry was kept.' );
$GLOBALS['wpdb']->insert(
	Reservations\table(),
	array(
		'book_id'   => 999999,
		'email'     => 'left@example.invalid',
		'email_key' => Reservations\email_key( 'left@example.invalid' ),
		'consent'   => 'x',
		'created'   => gmdate( 'Y-m-d H:i:s' ),
	)
);
Reservations\purge();
assert_reservation( array() === $rows(), 'An address without a book was kept.' );
echo "PASS entries are deleted on time\n";

// The address for the button of the mail program arrives whole or not at all.
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
foreach ( array(
	'smtp' => true,
	'mail' => false,
) as $way => $whole ) {
	$mailer         = new PHPMailer\PHPMailer\PHPMailer( true );
	$mailer->Mailer = $way; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	$mailer->addCustomHeader( 'List-Unsubscribe', '<' . home_url( '/?publileaf_notify=unsubscribe&r=1&t=' . str_repeat( 'a', 64 ) ) . '>' );
	$mailer->addCustomHeader( 'List-Unsubscribe-Post', 'List-Unsubscribe=One-Click' );
	$mailer->addCustomHeader( 'X-Other', 'kept' );
	Reservations\drop_broken_header( $mailer );
	assert_reservation( ( $whole ? 3 : 1 ) === count( $mailer->getCustomHeaders() ), "The header to unsubscribe is wrong with $way." );
}

// Leaving, export and erasure.
Reservations\purge_limits();
$GLOBALS['wpdb']->query( 'DELETE FROM ' . Reservations\limits_table() );
Reservations\reserve( $book, 'reader@example.invalid' );
$leave = $links( end( $mails ) )['unsubscribe'];
assert_reservation( Reservations\unsubscribe( ...$leave ) && array() === $rows() && ! Reservations\unsubscribe( ...$leave ), 'Unsubscribing does not delete the address.' );
Reservations\reserve( $book, 'reader@example.invalid' );
Reservations\reserve( $book, 'other@example.invalid' );
$export = Reservations\export_personal_data( 'READER@example.invalid' );
assert_reservation( 1 === count( $export['data'] ) && in_array( 'reader@example.invalid', array_column( $export['data'][0]['data'], 'value' ), true ), 'The export is incomplete.' );
$erased = Reservations\erase_personal_data( 'READER@example.invalid' );
assert_reservation( true === $erased['items_removed'] && 1 === count( $rows() ) && 'other@example.invalid' === $rows()[0]->email, 'The erasure removed the wrong entry.' );
wp_set_current_user( $admin );
Catalogue\withdraw_listing( $book );
Catalogue\save_draft( $book, 'Synthetic secret title' );
assert_reservation( ! str_contains( (string) wp_json_encode( Reservations\export_personal_data( 'other@example.invalid' ) ), 'secret' ), 'The export tells the title of a withdrawn book.' );
assert_reservation( 'closed' === Reservations\reserve( $book, 'late@example.invalid' ), 'A withdrawn book takes addresses.' );
Catalogue\delete_book( $book );
assert_reservation( array() === $rows(), 'The addresses outlive their book.' );
$GLOBALS['wpdb']->query( 'DROP TABLE ' . Reservations\limits_table() );
assert_reservation( Reservations\install(), 'A lost table is not made again.' );
echo "PASS leaving, export, erasure and deletion\n";

$book = Catalogue\save_draft( 0, 'Synthetic coming book' );
Catalogue\approve_listing( $book, 'Coming book', 'Fictional creator', 'Synthetic summary' );
Reservations\save_settings( $book, true, '' );
echo 'BOOK ' . $book . "\n";
