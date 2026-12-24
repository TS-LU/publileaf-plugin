<?php
/**
 * Tell everybody who asked that a book is out: only after a click, once per person, in small portions.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Reservations;

use PubliLeaf\Catalogue;
use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

// Who may read the addresses. Administrators may, and whoever gets this capability from them.
const READ_ADDRESSES = 'publileaf_read_reservations';
// A mail that began this long ago and reported nothing back was cut off. Nobody knows whether it left.
const UNCLEAR_AFTER = 10 * MINUTE_IN_SECONDS;
const SEND_HOOK     = 'publileaf_send_notifications';
const BATCH         = 40;
const BATCH_SECONDS = 20;

/**
 * Let administrators read the addresses, unless a site owner decided otherwise for an account or role.
 *
 * @param bool[] $allcaps Capabilities of the checked user.
 * @return bool[]
 */
function grant_addresses_to_administrators( array $allcaps ): array {
	if ( ! empty( $allcaps['manage_options'] ) && ! isset( $allcaps[ READ_ADDRESSES ] ) ) {
		$allcaps[ READ_ADDRESSES ] = true;
	}
	return $allcaps;
}

/**
 * How many entries each book has in each state.
 *
 * @param int[] $book_ids Books.
 * @return array<int, array{pending: int, confirmed: int, queued: int, failed: int, unclear: int, notified: int}>
 */
function counts( array $book_ids ): array {
	global $wpdb;
	$none   = array_fill_keys( array( 'pending', 'confirmed', 'queued', 'failed', 'unclear', 'notified' ), 0 );
	$counts = array_fill_keys( $book_ids, $none );
	if ( ! $counts || ! in_use() ) {
		return $counts;
	}
	$table = table();
	$state = shown_state();
	$marks = implode( ',', array_fill( 0, count( $counts ), '%d' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed text of this plugin.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT book_id, $state AS state, COUNT(*) AS entries FROM %i WHERE book_id IN ($marks) GROUP BY book_id, state", array( $table, ...array_keys( $counts ) ) ) );
	foreach ( $rows as $row ) {
		$counts[ (int) $row->book_id ][ $row->state ] = (int) $row->entries;
	}
	return $counts;
}

/**
 * The state as people see it: a mail that is leaving counts as being sent, one that was cut off as unclear.
 *
 * @return string SQL.
 */
function shown_state(): string {
	return "CASE WHEN status <> 'sending' THEN status WHEN notified > '" . gmdate( 'Y-m-d H:i:s', time() - UNCLEAR_AFTER ) . "' THEN 'queued' ELSE 'unclear' END";
}

/**
 * One page of the entries of a book, newest first.
 *
 * @param int $book_id Book.
 * @param int $page    Page, from 1.
 * @param int $size    Entries on a page.
 * @return object[]
 */
function entries( int $book_id, int $page, int $size ): array {
	global $wpdb;
	if ( ! in_use() || ! current_user_can( READ_ADDRESSES ) || ! Catalogue\editable_draft( $book_id ) ) {
		return array();
	}
	$table = table();
	$state = shown_state();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed text of this plugin.
	return $wpdb->get_results( $wpdb->prepare( "SELECT id, email, $state AS status, language, created, notified FROM %i WHERE book_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", $table, $book_id, $size, ( max( 1, $page ) - 1 ) * $size ) );
}

/**
 * Subject and text of the message in one language. The preview and the mail use the same words.
 *
 * @param int    $book_id  Book.
 * @param string $language Locale.
 * @return string[] Subject and text.
 */
function release_message( int $book_id, string $language ): array {
	return Localization\in_locale(
		$language,
		static function () use ( $book_id ): array {
			$title = Catalogue\public_listing( $book_id )['title'] ?? '';
			return array(
				/* translators: %s: Book title. */
				sprintf( __( '“%s” is out', 'publileaf' ), $title ),
				/* translators: %s: Book title. */
				sprintf( __( 'You asked for a message about the book “%s”. It is out now, and you find it here:', 'publileaf' ), $title )
					. "\n" . Catalogue\book_page_url( $book_id ) . "\n\n"
					. __( 'This is the only message about it. Your address is deleted in 30 days.', 'publileaf' ),
			);
		}
	);
}

/**
 * Line everybody up who confirmed an address and has not been told yet, and close the form.
 *
 * @param int  $book_id Book.
 * @param bool $unclear Also everybody whose mail was cut off. Some of them may get a second one.
 * @return int|string Number of people, or 'forbidden', 'not_public', 'nobody' or 'failed'.
 */
function start_notification( int $book_id, bool $unclear = false ): int|string {
	global $wpdb;
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ! Catalogue\editable_draft( $book_id ) ) {
		return 'forbidden';
	}
	if ( '' === Catalogue\book_page_url( $book_id ) || ! Catalogue\public_listing( $book_id ) ) {
		return 'not_public';
	}
	if ( ! in_use() ) {
		return 'nobody';
	}
	$table = table();
	// A second click finds nobody left in these states.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	$people = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'queued' WHERE book_id = %d AND status IN ('confirmed', 'failed')", $table, $book_id ) );
	if ( false === $people ) {
		return 'failed';
	}
	if ( $unclear ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$people += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'queued', notified = NULL WHERE book_id = %d AND status = 'sending' AND notified <= %s", $table, $book_id, gmdate( 'Y-m-d H:i:s', time() - UNCLEAR_AFTER ) ) );
	}
	if ( 0 === $people ) {
		return 'nobody';
	}
	save_settings( $book_id, false, settings( $book_id )['release'] );
	plan_sending( $book_id );
	return $people;
}

/**
 * Plan the next portion, unless one is planned.
 *
 * @param int $book_id Book.
 * @param int $wait    Seconds until then.
 */
function plan_sending( int $book_id, int $wait = 0 ): void {
	if ( ! wp_next_scheduled( SEND_HOOK, array( $book_id ) ) ) {
		wp_schedule_single_event( time() + $wait, SEND_HOOK, array( $book_id ) );
	}
}

/**
 * Send one portion and plan the next.
 *
 * @param int $book_id Book.
 */
function send_portion( int $book_id ): void {
	global $wpdb;
	if ( ! in_use() ) {
		return;
	}
	$table = table();
	// A book that was taken off the website in the meantime is not announced. Its readers keep their place.
	if ( '' === Catalogue\book_page_url( $book_id ) || ! Catalogue\public_listing( $book_id ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'confirmed' WHERE book_id = %d AND status = 'queued'", $table, $book_id ) );
		return;
	}
	/**
	 * How many messages go out in one portion, about one portion a minute.
	 *
	 * @param int $size Messages.
	 */
	$size = max( 1, (int) apply_filters( 'publileaf_reservation_batch', BATCH ) );
	$end  = microtime( true ) + BATCH_SECONDS;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE book_id = %d AND status = 'queued' ORDER BY id LIMIT %d", $table, $book_id, $size ) );
	// Planned before the first mail, so that a portion that breaks off is followed by the next.
	if ( $rows ) {
		plan_sending( $book_id, MINUTE_IN_SECONDS );
	}
	foreach ( $rows as $row ) {
		// Marked before the mail leaves: after a crash nobody gets a second one without somebody deciding it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		if ( 1 !== $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'sending', notified = %s WHERE id = %d AND status = 'queued'", $table, gmdate( 'Y-m-d H:i:s' ), $row->id ) ) ) {
			continue;
		}
		$sent = send_release_mail( $row );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, notified = IF(%d, notified, NULL) WHERE id = %d AND status = 'sending'", $table, $sent ? 'notified' : 'failed', $sent ? 1 : 0, $row->id ) );
		if ( microtime( true ) > $end ) {
			break;
		}
	}
}

/**
 * Write to one reader that the book is out.
 *
 * @param object $entry Row of the table.
 */
function send_release_mail( object $entry ): bool {
	try {
		list( $subject, $text ) = release_message( (int) $entry->book_id, (string) $entry->language );
		return deliver_mail( $entry, 'release', $subject, $text, unsubscribe_url( $entry ) );
	} catch ( \Throwable $error ) {
		return false;
	}
}

/**
 * Whether the message about a book went out and the form was closed with it.
 *
 * @param int $book_id Book.
 */
function was_announced( int $book_id ): bool {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return ! settings( $book_id )['offered'] && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE book_id = %d AND status IN ('queued', 'sending', 'notified') LIMIT 1", table(), $book_id ) );
}

/**
 * Delete the address of somebody who confirms when the message about the book went out already.
 *
 * @param int $id Entry.
 * @return bool Whether it is gone. An address that is written to, or was, stays for its time.
 */
function forget_latecomer( int $id ): bool {
	return remove_entries( "id = %d AND status IN ('confirmed', 'failed')", array( $id ) ) > 0;
}

/**
 * Continue what stopped, for example because planned tasks were lost.
 */
function resume_sending(): void {
	global $wpdb;
	if ( ! in_use() ) {
		return;
	}
	$table = table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT book_id FROM %i WHERE status = 'queued'", $table ) ) as $book_id ) {
		plan_sending( (int) $book_id );
	}
}
