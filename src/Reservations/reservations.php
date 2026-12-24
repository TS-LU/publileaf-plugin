<?php
/**
 * Readers leave their address to hear once when a book is out.
 *
 * An address counts only after its owner confirmed it. It is kept in a table of its own, never
 * in the book, so that nothing public or exported can carry it along.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Reservations;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;

defined( 'ABSPATH' ) || exit;

// On the book: whether the form is offered, and the day the book comes out.
const OFFER_META     = '_publileaf_reservations';
const TABLE_OPTION   = 'publileaf_reservations_table';
const KEY_OPTION     = 'publileaf_reservations_key';
const CONSENT_OPTION = 'publileaf_reservation_consent';
const PURGE_HOOK     = 'publileaf_purge_reservations';

const PENDING_DAYS  = 7;
const NOTIFIED_DAYS = 30;
const MOST_MONTHS   = 24;

// How often the form may be sent: per visitor, per address and for the whole website.
const VISITOR_LIMIT  = 20;
const VISITOR_WINDOW = 15 * MINUTE_IN_SECONDS;
const ADDRESS_LIMIT  = 3;
const ADDRESS_DAILY  = 5;
const SITE_LIMIT     = 200;

/**
 * Name of the table with the addresses.
 */
function table(): string {
	global $wpdb;
	return $wpdb->prefix . 'publileaf_reservations';
}

/**
 * Whether the table exists. A website that never offered the form has none.
 */
function in_use(): bool {
	return '1' === (string) get_option( TABLE_OPTION );
}

/**
 * Prepare the tables when the form is offered for the first time.
 */
function install(): bool {
	return install_limits() && install_table(
		TABLE_OPTION,
		table(),
		"id bigint unsigned NOT NULL AUTO_INCREMENT,
		book_id bigint unsigned NOT NULL,
		email varchar(254) NOT NULL,
		email_key char(64) NOT NULL,
		status varchar(12) NOT NULL DEFAULT 'pending',
		token char(64) NOT NULL DEFAULT '',
		language varchar(20) NOT NULL DEFAULT '',
		consent text NOT NULL,
		created datetime NOT NULL,
		confirmed datetime DEFAULT NULL,
		notified datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY book_email (book_id, email_key),
		KEY email_key (email_key),
		KEY status_created (status, created)"
	);
}

/**
 * Keep the daily clean-up planned while there is a table to clean. Links to copies count visitors too.
 */
function schedule_purge(): void {
	if ( ( in_use() || '1' === (string) get_option( LIMITS_TABLE_OPTION ) ) && ! wp_next_scheduled( PURGE_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', PURGE_HOOK );
	}
}

/**
 * Remove the tables together with a website of a network.
 *
 * @param string[] $tables Tables WordPress drops.
 */
function drop_with_site( array $tables ): array {
	$tables[] = table();
	$tables[] = limits_table();
	return $tables;
}

/**
 * What the owner chose for a book.
 *
 * @param int $book_id Book.
 * @return array{offered: bool, release: string} The day is Y-m-d or an empty string.
 */
function settings( int $book_id ): array {
	$saved = get_post_meta( $book_id, OFFER_META, true );
	return array(
		'offered' => is_array( $saved ) && ! empty( $saved['offered'] ),
		'release' => is_array( $saved ) ? (string) read_day( $saved['release'] ?? '' ) : '',
	);
}

/**
 * A day as Y-m-d, an empty string for none, or null when it is no day.
 *
 * @param mixed $typed Entered day.
 */
function read_day( mixed $typed ): ?string {
	$typed = is_string( $typed ) ? trim( $typed ) : '';
	if ( '' === $typed ) {
		return '';
	}
	return preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $typed, $part ) && checkdate( (int) $part[2], (int) $part[3], (int) $part[1] )
		&& (int) $part[1] >= 2000 ? $typed : null;
}

/**
 * Save the choice for a book.
 *
 * @param int    $book_id Book.
 * @param bool   $offered Offer the form.
 * @param string $release Day the book comes out, or an empty string.
 * @return string Empty when saved, otherwise 'forbidden', 'invalid_day', 'preorder_day' or 'failed'.
 */
function save_settings( int $book_id, bool $offered, string $release ): string {
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ! Catalogue\editable_draft( $book_id ) ) {
		return 'forbidden';
	}
	$release = read_day( $release );
	if ( null === $release ) {
		return 'invalid_day';
	}
	if ( '' === $release && Commerce\preorder_book( $book_id ) ) {
		return 'preorder_day';
	}
	if ( $offered && ! install() ) {
		return 'failed';
	}
	Commerce\end_preorder_when_out( $book_id );
	$value = compact( 'offered', 'release' );
	update_post_meta( $book_id, OFFER_META, $value );
	return get_post_meta( $book_id, OFFER_META, true ) === $value ? '' : 'failed';
}

/**
 * Whether readers can leave their address for this book now: it has a public page, the owner
 * offers it, and the book cannot be bought yet.
 *
 * @param int $book_id Book.
 */
function open( int $book_id ): bool {
	if ( ! in_use() || ! Catalogue\public_listing( $book_id ) || ! settings( $book_id )['offered'] ) {
		return false;
	}
	$product = Commerce\sale_product( $book_id );
	// WooCommerce calls products that lead to another shop, or to a group, not purchasable.
	return ! $product || ! ( $product->is_purchasable() || $product->is_type( array( 'external', 'grouped' ) ) );
}

/**
 * The public title of a book. A withdrawn book keeps its private title to itself.
 *
 * @param int $book_id Book.
 */
function public_title( int $book_id ): string {
	return Catalogue\public_listing( $book_id )['title'] ?? __( 'this book', 'publileaf' );
}

/**
 * The day a book comes out in the words of the website, or an empty string once it has passed.
 *
 * @param int $book_id Book.
 */
function coming_day( int $book_id ): string {
	$release = settings( $book_id )['release'];
	if ( '' === $release || $release <= wp_date( 'Y-m-d' ) ) {
		return '';
	}
	return (string) wp_date( get_option( 'date_format' ), ( new \DateTimeImmutable( $release . ' 12:00', wp_timezone() ) )->getTimestamp() );
}

/**
 * What a reader agrees to with the form.
 */
function consent_text(): string {
	$own = trim( (string) get_option( CONSENT_OPTION, '' ) );
	return '' !== $own ? $own : __( 'By choosing “Notify me” you agree that this website stores your email address and sends you one email when this book is out. Before that you get an email to confirm your address. You can withdraw your consent at any time with the link in every email. Your address is then deleted.', 'publileaf' );
}

/**
 * The key this website signs its links with. Links stay valid when the salts of WordPress change.
 *
 * @throws \RuntimeException When the key cannot be stored.
 */
function signing_key(): string {
	global $wpdb;
	$key = get_option( KEY_OPTION );
	if ( is_string( $key ) && '' !== $key ) {
		return $key;
	}
	// The first of two parallel requests decides; the other reads what it wrote.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", KEY_OPTION, bin2hex( random_bytes( 32 ) ) ) );
	$key = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", KEY_OPTION ) );
	// phpcs:enable
	wp_cache_delete( KEY_OPTION, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	if ( '' === $key ) {
		throw new \RuntimeException( 'signing_key_missing' );
	}
	return $key;
}

/**
 * How an address is found again: the same for every way of writing capitals.
 *
 * @param string $email Address.
 */
function email_key( string $email ): string {
	return hash_hmac( 'sha256', 'email|' . strtolower( trim( $email ) ), signing_key() );
}

/**
 * The mailbox behind an address, for counting only: name+anything@ reaches the same person as name@.
 *
 * @param string $email Address.
 */
function mailbox( string $email ): string {
	list( $name, $domain ) = explode( '@', strtolower( trim( $email ) ), 2 ) + array( '', '' );
	$name                  = explode( '+', $name, 2 )[0];
	// Gmail ignores dots as well.
	return ( in_array( $domain, array( 'gmail.com', 'googlemail.com' ), true ) ? str_replace( '.', '', $name ) . '@gmail.com' : $name . '@' . $domain );
}

/**
 * The token of the link that removes an entry. It needs no place in the table.
 *
 * @param object $entry Row of the table.
 */
function unsubscribe_token( object $entry ): string {
	return hash_hmac( 'sha256', "unsubscribe|$entry->id|$entry->book_id|$entry->email_key", signing_key() );
}

/**
 * One entry, or null.
 *
 * @param int $id Entry.
 */
function entry( int $id ): ?object {
	global $wpdb;
	if ( $id < 1 || ! in_use() ) {
		return null;
	}
	$table = table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
}

/**
 * Write personal data. If the database refuses the query, WordPress would copy it to the PHP log, with the data.
 *
 * @param string $query Prepared query.
 * @return int|false Rows, or false after an error.
 */
function write_unlogged( string $query ): int|false {
	global $wpdb;
	$before = $wpdb->suppress_errors();
	try {
		return $wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the caller.
	} finally {
		$wpdb->suppress_errors( $before );
	}
}

/**
 * Take an address in and write to it. Whoever sends the form learns nothing about the address:
 * the result is the same for a new, a waiting and a confirmed one.
 *
 * @param int    $book_id Book.
 * @param string $email   Typed address.
 * @return string 'sent', 'closed', 'invalid_email' or 'try_later'.
 */
function reserve( int $book_id, string $email ): string {
	global $wpdb;
	if ( ! open( $book_id ) ) {
		return 'closed';
	}
	$email = trim( $email );
	if ( strlen( $email ) > 254 || ! is_email( $email ) || sanitize_email( $email ) !== $email ) {
		return 'invalid_email';
	}
	$key = email_key( $email );
	// Nobody can fill the mailbox of somebody else.
	$mailbox = mailbox( $email );
	if ( ! within_limit( 'address|' . $mailbox, ADDRESS_LIMIT, HOUR_IN_SECONDS ) || ! within_limit( 'address-day|' . $mailbox, ADDRESS_DAILY, DAY_IN_SECONDS ) ) {
		return 'sent';
	}
	if ( ! within_limit( 'site', (int) apply_filters( 'publileaf_reservation_mails_per_hour', SITE_LIMIT ), HOUR_IN_SECONDS ) ) {
		return 'try_later';
	}

	$table    = table();
	$token    = bin2hex( random_bytes( 32 ) );
	$now      = gmdate( 'Y-m-d H:i:s' );
	$language = \PubliLeaf\Localization\interface_language();
	$language = '' === $language ? determine_locale() : $language;
	// A waiting entry starts again with a new link, and so does one that was told already. A confirmed one stays as it is.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	$saved = write_unlogged(
		$wpdb->prepare(
			"INSERT INTO %i (book_id, email, email_key, status, token, language, consent, created) VALUES (%d, %s, %s, 'pending', %s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE
			token = IF(status IN ('pending', 'sending', 'notified'), VALUES(token), token), language = IF(status IN ('pending', 'sending', 'notified'), VALUES(language), language),
			consent = IF(status IN ('pending', 'sending', 'notified'), VALUES(consent), consent), created = IF(status IN ('pending', 'sending', 'notified'), VALUES(created), created),
			confirmed = IF(status IN ('sending', 'notified'), NULL, confirmed), notified = NULL, status = IF(status IN ('sending', 'notified'), 'pending', status)",
			$table,
			$book_id,
			$email,
			$key,
			hash( 'sha256', $token ),
			$language,
			consent_text(),
			$now
		)
	);
	$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE book_id = %d AND email_key = %s', $table, $book_id, $key ) );
	// phpcs:enable
	if ( false === $saved || ! $entry ) {
		return 'try_later';
	}
	// A mail goes out either way, so that the time an answer takes gives nothing away.
	send_entry_mail( $entry, 'pending' === $entry->status ? 'confirm' : 'known', $token );
	return 'sent';
}

/**
 * The entry a link belongs to, or null.
 *
 * @param string $purpose 'confirm' or 'unsubscribe'.
 * @param int    $id      Entry.
 * @param string $token   Token from the link.
 */
function linked_entry( string $purpose, int $id, string $token ): ?object {
	$entry = preg_match( '/\A[a-f0-9]{64}\z/', $token ) ? entry( $id ) : null;
	if ( ! $entry ) {
		return null;
	}
	$fits = 'confirm' === $purpose
		? '' !== $entry->token && hash_equals( $entry->token, hash( 'sha256', $token ) )
		: hash_equals( unsubscribe_token( $entry ), $token );
	// The daily clean-up may be late.
	$expired = 'pending' === $entry->status && strtotime( $entry->created . ' UTC' ) < time() - PENDING_DAYS * DAY_IN_SECONDS;
	return $fits && ! ( 'confirm' === $purpose && $expired ) ? $entry : null;
}

/**
 * Confirm an address with the token from its mail. Confirming twice is no mistake.
 *
 * @param int    $id    Entry.
 * @param string $token Token from the link.
 */
function confirm( int $id, string $token ): bool {
	global $wpdb;
	$entry = linked_entry( 'confirm', $id, $token );
	if ( ! $entry ) {
		return false;
	}
	if ( 'pending' === $entry->status ) {
		$table = table();
		// The token is part of the condition: a newer mail makes the older link invalid.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$done = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'confirmed', confirmed = %s WHERE id = %d AND token = %s AND status = 'pending'", $table, gmdate( 'Y-m-d H:i:s' ), $id, $entry->token ) );
		return 1 === $done || 'pending' !== ( entry( $id )->status ?? 'pending' );
	}
	return true;
}

/**
 * Remove an entry with the token from one of its mails.
 *
 * @param int    $id    Entry.
 * @param string $token Token from the link.
 */
function unsubscribe( int $id, string $token ): bool {
	return linked_entry( 'unsubscribe', $id, $token ) && remove_entries( 'id = %d', array( $id ) ) > 0;
}

/**
 * Delete rows.
 *
 * @param string $where  Condition with placeholders, written in this plugin.
 * @param array  $values Values of the placeholders.
 * @return int Deleted rows.
 */
function remove_entries( string $where, array $values ): int {
	global $wpdb;
	if ( ! in_use() ) {
		return 0;
	}
	$table = table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed text of this plugin.
	return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE $where", array( $table, ...$values ) ) );
}

/**
 * Delete what is no longer needed.
 */
function purge(): void {
	global $wpdb;
	$before = static fn( string $ago ): string => gmdate( 'Y-m-d H:i:s', strtotime( $ago ) );
	remove_entries( "status = 'pending' AND created < %s", array( $before( '-' . PENDING_DAYS . ' days' ) ) );
	remove_entries( 'notified < %s', array( $before( '-' . NOTIFIED_DAYS . ' days' ) ) );
	remove_entries( 'created < %s', array( $before( '-' . MOST_MONTHS . ' months' ) ) );
	// Books that were deleted while PubliLeaf was switched off, or in the moment somebody sent the form.
	remove_entries( "book_id NOT IN (SELECT ID FROM $wpdb->posts WHERE post_type = %s)", array( Catalogue\BOOK_TYPE ) );
	purge_limits();
	resume_sending();
}

/**
 * The addresses for a book go with the book.
 *
 * @param int      $post_id Post.
 * @param \WP_Post $post    The deleted post.
 */
function forget_book( int $post_id, \WP_Post $post ): void {
	if ( Catalogue\BOOK_TYPE === $post->post_type ) {
		remove_entries( 'book_id = %d', array( $post_id ) );
	}
}

/**
 * Add the entries of an address to WordPress' export of personal data.
 *
 * @param array $exporters Registered exporters.
 */
function register_exporter( array $exporters ): array {
	$exporters['publileaf-reservations'] = array(
		'exporter_friendly_name' => __( 'PubliLeaf notifications about books', 'publileaf' ),
		'callback'               => __NAMESPACE__ . '\\export_personal_data',
	);
	return $exporters;
}

/**
 * Add them to WordPress' eraser of personal data.
 *
 * @param array $erasers Registered erasers.
 */
function register_eraser( array $erasers ): array {
	$erasers['publileaf-reservations'] = array(
		'eraser_friendly_name' => __( 'PubliLeaf notifications about books', 'publileaf' ),
		'callback'             => __NAMESPACE__ . '\\erase_personal_data',
	);
	return $erasers;
}

/**
 * Everything stored about one address.
 *
 * @param string $email Address.
 */
function export_personal_data( string $email ): array {
	global $wpdb;
	$items = array();
	if ( in_use() ) {
		$table = table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email_key = %s ORDER BY id', $table, email_key( $email ) ) );
		foreach ( $rows as $row ) {
			$data    = array(
				__( 'Book', 'publileaf' )               => public_title( (int) $row->book_id ),
				__( 'Email address', 'publileaf' )      => $row->email,
				__( 'Asked for on (UTC)', 'publileaf' ) => $row->created,
				__( 'Confirmed on (UTC)', 'publileaf' ) => (string) $row->confirmed,
				__( 'Notified on (UTC)', 'publileaf' )  => (string) $row->notified,
				__( 'Agreed to', 'publileaf' )          => $row->consent,
			);
			$items[] = array(
				'group_id'    => 'publileaf-reservations',
				'group_label' => __( 'PubliLeaf notifications about books', 'publileaf' ),
				'item_id'     => 'publileaf-reservation-' . $row->id,
				'data'        => array_map(
					static fn( string $name, string $value ): array => array(
						'name'  => $name,
						'value' => $value,
					),
					array_keys( $data ),
					array_values( $data )
				),
			);
		}
	}
	return array(
		'data' => $items,
		'done' => true,
	);
}

/**
 * Remove everything stored about one address.
 *
 * @param string $email Address.
 */
function erase_personal_data( string $email ): array {
	return array(
		'items_removed'  => in_use() && remove_entries( 'email_key = %s', array( email_key( $email ) ) ) > 0,
		'items_retained' => false,
		'messages'       => array(),
		'done'           => true,
	);
}
