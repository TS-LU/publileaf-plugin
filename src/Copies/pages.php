<?php
/**
 * The page behind a link to a copy: what it is, and a button for each file.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Copies;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Localization;
use PubliLeaf\Reservations;

defined( 'ABSPATH' ) || exit;

const PAGE_VAR = 'publileaf_copy';

/**
 * Answer the address of a link. Opening it changes nothing, because programs that check messages
 * open every link. Only the button takes a download.
 */
function handle_page(): void {
	// The link carries its own secret.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! isset( $_GET[ PAGE_VAR ] ) ) {
		return;
	}
	if ( ! in_use() ) {
		show_ended();
	}
	$id   = Reservations\request_value( PAGE_VAR );
	$link = find( ctype_digit( $id ) && strlen( $id ) < 19 ? (int) $id : 0, Reservations\request_value( 't' ) );
	// A real link has its own counter, so that wrong requests from the same network do not block it.
	if ( ! Reservations\within_limit( $link ? 'link|' . $link->id : 'copy|' . Reservations\visitor_address(), VISITOR_LIMIT, VISITOR_WINDOW ) ) {
		show_page( __( 'Please wait a moment', 'publileaf' ), '<p>' . esc_html__( 'This page was opened very often. Try again in 15 minutes.', 'publileaf' ) . '</p>', 429 );
	}
	if ( ! $link || 'open' !== state( $link ) || Catalogue\BOOK_TYPE !== get_post_type( (int) $link->book_id ) ) {
		show_ended();
	}
	$message = '';
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$message = send_file( $link, Reservations\request_value( 'format' ) );
	}
	show_link( $link, $message );
}

/**
 * Say that a link does not work, without a word about why or about the book.
 */
function show_ended(): never {
	show_page( __( 'This link does not work any more', 'publileaf' ), '<p>' . esc_html__( 'Open the link in the message you got once more. If it still does not work, it has ended or was not copied completely. Then ask the person who sent it to you for a new one.', 'publileaf' ) . '</p>', 404 );
}

/**
 * Show what the link gives.
 *
 * @param object $link    Row of the table.
 * @param string $message Why a download did not start, or an empty string.
 */
function show_link( object $link, string $message ): never {
	$book_id = (int) $link->book_id;
	$listing = Catalogue\public_listing( $book_id );
	$title   = $listing['title'] ?? get_post( $book_id )->post_title;
	$content = '<p>' . esc_html(
		'review' === $link->kind
			? __( 'This is your review copy. It is for you alone, please do not pass it on.', 'publileaf' )
			: __( 'This book is a gift for you. It is for you alone, please do not pass it on.', 'publileaf' )
	) . '</p>';
	if ( '' !== $message ) {
		$content .= '<p class="publileaf-notify-error" role="alert">' . esc_html( $message ) . '</p>';
	}
	foreach ( array_keys( link_files( $link ) ) as $format ) {
		$left = download_limit() - (int) $link->{ $format . '_downloads' };
		if ( $left < 1 ) {
			/* translators: %s: File format, such as EPUB. */
			$content .= '<p>' . esc_html( sprintf( __( '%s: downloaded as often as this link allows. Ask the person who sent it to you for a new one.', 'publileaf' ), strtoupper( $format ) ) ) . '</p>';
			continue;
		}
		$content .= '<form method="post" action="' . esc_url( add_query_arg( PAGE_VAR, $link->id, home_url( '/' ) ) ) . '">'
			. '<input type="hidden" name="t" value="' . esc_attr( Reservations\request_value( 't' ) ) . '"><input type="hidden" name="format" value="' . esc_attr( $format ) . '">'
			/* translators: %s: File format, such as EPUB. */
			. '<p><button type="submit" class="wp-element-button">' . esc_html( sprintf( __( 'Download %s', 'publileaf' ), strtoupper( $format ) ) ) . '</button><br>'
			/* translators: %s: Number of downloads. */
			. esc_html( sprintf( _n( '%s download left', '%s downloads left', $left, 'publileaf' ), number_format_i18n( $left ) ) ) . '</p></form>';
	}
	$content .= '<p>' . esc_html(
		sprintf(
			/* translators: %s: Date. */
			__( 'The link works until %s.', 'publileaf' ),
			get_date_from_gmt( $link->expires, get_option( 'date_format' ) )
		)
	) . '</p>';
	// The cover is shown only when it was approved for everybody.
	show_page( $title, Catalogue\cover_markup( $book_id, true ) . $content );
}

/**
 * Send one file. Returns only when it could not.
 *
 * @param object $link   Row of the table.
 * @param string $format Wanted format.
 * @return string What to tell the reader.
 */
function send_file( object $link, string $format ): string {
	if ( ! isset( link_files( $link )[ $format ] ) ) {
		return __( 'This link has no such file.', 'publileaf' );
	}
	// Copies of one file are made one after another, and the link allows only a few in all.
	$lock = 'link_' . $link->id . '_' . $format;
	if ( ! Commerce\lock_copy( $lock ) ) {
		return __( 'This file is being prepared already. Wait a moment, then try again.', 'publileaf' );
	}
	if ( ! take_download( $link, $format ) ) {
		return __( 'This file was downloaded as often as the link allows, or the link has just ended. Ask the person who sent it to you for a new one.', 'publileaf' );
	}
	if ( function_exists( 'ignore_user_abort' ) ) {
		ignore_user_abort( true );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Large comics on slow connections.
	}
	try {
		$file = prepare_file( $link, $format );
	} catch ( \Throwable ) {
		return_download( $link, $format );
		return __( 'The file could not be prepared. Your download was not counted. Try again later, or tell the person who sent you the link.', 'publileaf' );
	}
	// The download is counted and the copy is made, so no request waits for this transfer.
	Commerce\database_unlock( Commerce\download_lock_name( $lock ) );
	$name = sanitize_file_name( remove_accents( Catalogue\public_listing( (int) $link->book_id )['title'] ?? get_post( (int) $link->book_id )->post_title ) );
	$name = trim( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $name ), '.-' );
	$mime = array(
		'epub' => 'application/epub+zip',
		'cbz'  => 'application/vnd.comicbook+zip',
		'pdf'  => 'application/pdf',
	);
	nocache_headers();
	header( 'Content-Type: ' . $mime[ $format ] );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Referrer-Policy: no-referrer' );
	header( 'Content-Disposition: attachment; filename="' . ( '' === $name ? 'book' : $name ) . '.' . $format . '"' );
	header( 'Content-Length: ' . filesize( $file ) );
	// An output buffer would hold the whole file in memory.
	for ( $level = ob_get_level(); $level > 0; --$level ) {
		ob_end_clean();
	}
	// A marked copy is removed when the request ends.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a checked private file.
	readfile( $file );
	exit;
}

/**
 * Show one page in the design of the website.
 *
 * @param string $title   Title.
 * @param string $content Escaped markup.
 * @param int    $status  HTTP status.
 */
function show_page( string $title, string $content, int $status = 200 ): never {
	// The secret leaves the address bar before other scripts of the website can read it. The form keeps it.
	add_action(
		'wp_head',
		static function (): void {
			wp_register_script( 'publileaf-copy-address', false, array(), \PubliLeaf\VERSION, false );
			wp_enqueue_script( 'publileaf-copy-address' );
			wp_add_inline_script( 'publileaf-copy-address', "history.replaceState( null, '', location.pathname );", 'before' );
			wp_scripts()->do_items( array( 'publileaf-copy-address' ) );
		},
		PHP_INT_MIN
	);
	Catalogue\show_private_page(
		$title,
		'<div class="publileaf-notice-page"' . Localization\ui_language_attribute() . '><h1 class="wp-block-post-title" dir="auto">' . esc_html( $title ) . '</h1>' . $content . '</div>',
		$status
	);
}
