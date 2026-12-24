<?php
/**
 * Emails about approval: to whoever can approve a waiting book, and to its author about the answer.
 *
 * They are sent by the forms of the assistant after the result is saved. A mail that cannot be
 * sent changes nothing: the list of books and the book itself say the same.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Assistant;

use PubliLeaf\Catalogue;
use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

/** Most accounts asked about one book. Each gets a mail of its own. */
const MOST_REVIEWERS = 10;

/** Most requests of one author that are written about in an hour. The list of books shows them all. */
const MOST_REQUESTS = 10;

/**
 * A stored name or text as a plain text mail shows it. WordPress stores some characters as HTML.
 *
 * @param string $text Stored text.
 */
function mail_text( string $text ): string {
	return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * Send the mails for what a form of the assistant did.
 *
 * @param int    $book_id Draft.
 * @param string $event   'requested', 'approved', 'returned' or an empty string, see save_step().
 * @param string $url     Address of the last step of the book, on the page the form came from.
 */
function send_mails( int $book_id, string $event, string $url ): void {
	if ( '' === $event ) {
		return;
	}
	$author = get_userdata( (int) get_post_field( 'post_author', $book_id ) );
	// It stands in the subject, so it stays on one line.
	$title = trim( (string) preg_replace( '/\s+/u', ' ', mail_text( progress( $book_id )['details']['title'] ?? get_the_title( $book_id ) ) ) );
	$asked = 'publileaf_asked_' . $book_id;

	if ( 'requested' === $event ) {
		// Saving a small correction again soon after does not write to everybody once more.
		if ( ! $author || get_transient( $asked ) ) {
			return;
		}
		$hour     = 'publileaf_asks_' . $author->ID . '_' . gmdate( 'YmdH' );
		$requests = (int) get_transient( $hour );
		if ( $requests >= MOST_REQUESTS ) {
			return;
		}
		set_transient( $hour, $requests + 1, HOUR_IN_SECONDS );
		set_transient( $asked, 1, 10 * MINUTE_IN_SECONDS );
		$name = mail_text( $author->display_name );
		foreach ( reviewers( $book_id ) as $reviewer ) {
			send_mail(
				$reviewer,
				$book_id,
				$event,
				static fn(): array => array(
					/* translators: %s: Book title. */
					sprintf( __( '“%s” is waiting for your approval', 'publileaf' ), $title ),
					/* translators: 1: Name of an account, 2: Book title. */
					sprintf( __( '%1$s saved the book “%2$s” for approval.', 'publileaf' ), $name, $title )
						. "\n\n" . __( 'Check it here:', 'publileaf' ) . "\n" . $url,
				)
			);
		}
		return;
	}

	// After an answer the next request is a new one.
	delete_transient( $asked );
	if ( ! $author || get_current_user_id() === $author->ID ) {
		return;
	}
	if ( 'approved' === $event ) {
		$page = Catalogue\book_page_url( $book_id );
		send_mail(
			$author,
			$book_id,
			$event,
			static fn(): array => array(
				/* translators: %s: Book title. */
				sprintf( __( '“%s” is approved', 'publileaf' ), $title ),
				/* translators: %s: Book title. */
				sprintf( __( 'Your book “%s” was checked and is online:', 'publileaf' ), $title ) . "\n" . $page,
			)
		);
	} elseif ( 'returned' === $event ) {
		$reason = mail_text( (string) ( progress( $book_id )['returned']['reason'] ?? '' ) );
		send_mail(
			$author,
			$book_id,
			$event,
			static fn(): array => array(
				/* translators: %s: Book title. */
				sprintf( __( '“%s” was sent back to you', 'publileaf' ), $title ),
				/* translators: %s: Book title. */
				sprintf( __( 'Your book “%s” was checked. Before it is approved, please change this:', 'publileaf' ), $title )
					. "\n\n" . $reason . "\n\n" . __( 'Open the book, change it and save it for approval again:', 'publileaf' ) . "\n" . $url,
			)
		);
	}
}

/**
 * The accounts that can approve a book of somebody else.
 *
 * @param int $book_id Draft.
 * @return \WP_User[]
 */
function reviewers( int $book_id ): array {
	// Administrators may publish without holding the permission itself.
	$users = get_users(
		array(
			'capability__in' => array( 'manage_options', Catalogue\PUBLISH_BOOKS ),
			'orderby'        => 'ID',
			'number'         => 100,
			'exclude'        => array( (int) get_post_field( 'post_author', $book_id ), get_current_user_id() ),
		)
	);
	$may   = static fn( \WP_User $user ): bool => user_can( $user, Catalogue\EDIT_BOOKS )
		&& user_can( $user, Catalogue\PUBLISH_BOOKS ) && user_can( $user, Catalogue\EDIT_OTHERS_BOOKS );
	return array_slice( array_values( array_filter( $users, $may ) ), 0, MOST_REVIEWERS );
}

/**
 * Send one mail as plain text, in the language of the account that gets it.
 *
 * @param \WP_User $user    Recipient.
 * @param int      $book_id Draft.
 * @param string   $event   See send_mails().
 * @param \Closure $write   Returns subject and text.
 */
function send_mail( \WP_User $user, int $book_id, string $event, \Closure $write ): void {
	if ( ! is_email( $user->user_email ) ) {
		return;
	}
	list( $subject, $text ) = Localization\in_language_of( $user->ID, $write );

	$mail = array(
		'to'      => $user->user_email,
		'subject' => sprintf( '[%s] %s', wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ), $subject ),
		'message' => $text . "\n",
	);
	/**
	 * A mail about approval. Return false to send none.
	 *
	 * @param array|false $mail    Keys to, subject and message.
	 * @param string      $event   'requested', 'approved' or 'returned'.
	 * @param int         $book_id Draft.
	 * @param \WP_User    $user    Account that gets the mail.
	 */
	$mail = apply_filters( 'publileaf_approval_mail', $mail, $event, $book_id, $user );
	if ( is_array( $mail ) && isset( $mail['to'], $mail['subject'], $mail['message'] ) ) {
		wp_mail( $mail['to'], $mail['subject'], $mail['message'] );
	}
}
