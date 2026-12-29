<?php
/**
 * Links that give one person a copy of a book, for a review or as a gift.
 *
 * The owner sends the link. PubliLeaf keeps a checksum of it, never the link itself, and no address.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Copies;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Localization;
use PubliLeaf\Reservations;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const TABLE_OPTION   = 'publileaf_copy_links_table';
const KINDS          = array( 'review', 'gift' );
const FORMATS        = array( 'epub', 'cbz', 'pdf' );
const VALID_DAYS     = array( 7, 30, 90 );
const DEFAULT_DAYS   = 30;
const MOST_DOWNLOADS = 5;

const DOWNLOAD_LIMIT_OPTION = 'publileaf_copy_link_downloads';
// How often one visitor may ask for a file or a page, so that nobody keeps the server busy.
const VISITOR_LIMIT  = 60;
const VISITOR_WINDOW = 15 * MINUTE_IN_SECONDS;

/**
 * Normalize the per-format allowance to the range supported by the counters.
 *
 * @param mixed $value Setting value.
 */
function normalize_download_limit( mixed $value ): int {
	$limit = is_string( $value ) || is_int( $value ) ? filter_var( $value, FILTER_VALIDATE_INT ) : false;
	return false !== $limit && $limit >= 1 && $limit <= 255 ? $limit : MOST_DOWNLOADS;
}

/**
 * Current site allowance, applied to existing and new review and gift links.
 */
function download_limit(): int {
	return normalize_download_limit( get_option( DOWNLOAD_LIMIT_OPTION, MOST_DOWNLOADS ) );
}

/**
 * Name of the table with the links.
 */
function table(): string {
	global $wpdb;
	return $wpdb->prefix . 'publileaf_copy_links';
}

/**
 * Whether the table exists. A website that never made a link has none.
 */
function in_use(): bool {
	return '1' === (string) get_option( TABLE_OPTION );
}

/**
 * Prepare the tables for the first link.
 */
function install(): bool {
	return Reservations\install_limits() && Reservations\install_table(
		TABLE_OPTION,
		table(),
		"id bigint unsigned NOT NULL AUTO_INCREMENT,
		book_id bigint unsigned NOT NULL,
		request char(36) NOT NULL,
		kind varchar(10) NOT NULL,
		label varchar(100) NOT NULL DEFAULT '',
		token char(64) NOT NULL,
		code varchar(20) NOT NULL,
		files text NOT NULL,
		epub_downloads tinyint unsigned NOT NULL DEFAULT 0,
		cbz_downloads tinyint unsigned NOT NULL DEFAULT 0,
		pdf_downloads tinyint unsigned NOT NULL DEFAULT 0,
		created datetime NOT NULL,
		created_by bigint unsigned NOT NULL,
		expires datetime NOT NULL,
		revoked datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY request (request),
		KEY book_id (book_id)"
	);
}

/**
 * Remove the table together with a website of a network.
 *
 * @param string[] $tables Tables WordPress drops.
 */
function drop_with_site( array $tables ): array {
	$tables[] = table();
	return $tables;
}

/**
 * Whether this account may give copies of a book away.
 *
 * @param int $book_id Book.
 */
function may_give( int $book_id ): bool {
	return current_user_can( Catalogue\PUBLISH_BOOKS ) && null !== Catalogue\editable_draft( $book_id );
}

/**
 * Make one link.
 *
 * @param int    $book_id    Book.
 * @param string $request    UUID of the form, so that sending it twice makes one link.
 * @param string $kind       'review' or 'gift'.
 * @param string $label      Note for the owner.
 * @param int    $days       How long it works.
 * @param string $expected   Digest of the current file the form showed.
 * @param array  $additional Further files as format to digest.
 * @return string[] The link under 'url', or a reason under 'error'.
 */
function create( int $book_id, string $request, string $kind, string $label, int $days, string $expected, array $additional = array() ): array {
	global $wpdb;
	if ( ! may_give( $book_id ) ) {
		return array( 'error' => 'forbidden' );
	}
	$label = sanitize_text_field( $label );
	if ( ! wp_is_uuid( $request, 4 ) || ! in_array( $kind, KINDS, true ) || ! in_array( $days, VALID_DAYS, true ) || mb_strlen( $label ) > 100 ) {
		return array( 'error' => 'failed' );
	}
	$edition = Import\edition( $book_id );
	if ( ! $edition || ( $edition['digest'] ?? '' ) !== $expected ) {
		return array( 'error' => 'edition_changed' );
	}
	try {
		$files = Commerce\selected_release( $book_id, $edition, $additional );
		foreach ( $files as $format => $digest ) {
			file_path( $book_id, $format, $digest );
		}
	} catch ( \RuntimeException ) {
		return array( 'error' => 'file_missing' );
	}
	if ( ! install() ) {
		return array( 'error' => 'failed' );
	}
	$token = bin2hex( random_bytes( 32 ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$there = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE request = %s', table(), $request ) );
	if ( $there ) {
		return array( 'error' => 'shown_before' );
	}
	// The note may name a person. If the database refuses the query, WordPress would copy it to the PHP log.
	$logged = $wpdb->suppress_errors();
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$saved = $wpdb->insert(
			table(),
			array(
				'book_id'    => $book_id,
				'request'    => $request,
				'kind'       => $kind,
				'label'      => $label,
				'token'      => hash( 'sha256', $token ),
				// Random, so that it says nothing about the person.
				'code'       => strtoupper( implode( '-', str_split( bin2hex( random_bytes( 6 ) ), 4 ) ) ),
				'files'      => wp_json_encode( $files ),
				'created'    => gmdate( 'Y-m-d H:i:s' ),
				'created_by' => get_current_user_id(),
				'expires'    => gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ),
			)
		);
	} finally {
		$wpdb->suppress_errors( $logged );
	}
	if ( $saved ) {
		return array( 'url' => link_url( (int) $wpdb->insert_id, $token ) );
	}
	// The same form sent twice at once: the other request was faster.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$there = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE request = %s', table(), $request ) );
	return array( 'error' => $there ? 'shown_before' : 'failed' );
}

/**
 * Address of the page behind a link.
 *
 * @param int    $id    Link.
 * @param string $token Its secret part.
 */
function link_url( int $id, string $token ): string {
	return add_query_arg(
		array(
			PAGE_VAR => $id,
			't'      => $token,
		),
		home_url( '/' )
	);
}

/**
 * The file of a link, checked against its checksum when it is sent.
 *
 * @param int    $book_id Book.
 * @param string $format  'epub', 'cbz' or 'pdf'.
 * @param string $digest  Checksum of the file.
 * @param bool   $verify  Compare the checksum too.
 * @throws Import\Epub_Error When the file is not what the link promised.
 */
function file_path( int $book_id, string $format, string $digest, bool $verify = false ): string {
	if ( ! in_array( $format, FORMATS, true ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $digest ) ) {
		throw new Import\Epub_Error( 'edition_missing' );
	}
	$path = Import\edition_directory( $book_id ) . '/' . $digest . '.' . $format;
	if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path )
		|| ( $verify && ! Storage\has_checksum( $path, $digest, true ) ) ) {
		throw new Import\Epub_Error( 'edition_missing' );
	}
	return $path;
}

/**
 * The files of a link as format to digest.
 *
 * @param object $link Row of the table.
 * @return array<string, string>
 */
function link_files( object $link ): array {
	$files = json_decode( (string) $link->files, true );
	return is_array( $files ) ? array_filter(
		array_intersect_key( $files, array_flip( FORMATS ) ),
		static fn( mixed $digest ): bool => is_string( $digest ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $digest )
	) : array();
}

/**
 * Whether a link still works: 'open', 'expired' or 'revoked'.
 *
 * @param object $link Row of the table.
 */
function state( object $link ): string {
	if ( null !== $link->revoked ) {
		return 'revoked';
	}
	return strtotime( $link->expires . ' UTC' ) <= time() ? 'expired' : 'open';
}

/**
 * How many links to a book there are.
 *
 * @param int  $book_id Book.
 * @param bool $working Count only those that still work.
 */
function count_links( int $book_id, bool $working ): int {
	global $wpdb;
	if ( ! in_use() ) {
		return 0;
	}
	// Links that have ended or are over count only as entries of the list.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE book_id = %d AND ( 0 = %d OR ( revoked IS NULL AND expires > %s ) )', table(), $book_id, (int) $working, gmdate( 'Y-m-d H:i:s' ) ) );
}

/**
 * The link somebody opened, or null. Its secret part decides, never the number alone.
 *
 * @param int    $id    Link.
 * @param string $token Secret part.
 */
function find( int $id, string $token ): ?object {
	global $wpdb;
	if ( $id < 1 || ! in_use() || ! preg_match( '/\A[a-f0-9]{64}\z/', $token ) ) {
		return null;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$link = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', table(), $id ) );
	return $link && hash_equals( $link->token, hash( 'sha256', $token ) ) ? $link : null;
}

/**
 * Take one download of a file, unless the link has ended or the file was fetched often enough.
 *
 * @param object $link   Row of the table.
 * @param string $format Format.
 */
function take_download( object $link, string $format ): bool {
	global $wpdb;
	if ( ! isset( link_files( $link )[ $format ] ) ) {
		return false;
	}
	// One statement decides, so that requests sent together cannot all pass.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %i + 1 WHERE id = %d AND %i < %d AND revoked IS NULL AND expires > %s', table(), $format . '_downloads', $format . '_downloads', $link->id, $format . '_downloads', download_limit(), gmdate( 'Y-m-d H:i:s' ) ) );
}

/**
 * Give a download back when no file could be sent.
 *
 * @param object $link   Row of the table.
 * @param string $format Format.
 */
function return_download( object $link, string $format ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %i - 1 WHERE id = %d AND %i > 0', table(), $format . '_downloads', $format . '_downloads', $link->id, $format . '_downloads' ) );
}

/**
 * The file to send: a marked copy that lives as long as the request, or the PDF as it is.
 *
 * @param object $link   Row of the table.
 * @param string $format Format.
 * @throws Import\Epub_Error When there is no file; an unmarked one is then not sent instead.
 */
function prepare_file( object $link, string $format ): string {
	$path = file_path( (int) $link->book_id, $format, link_files( $link )[ $format ] ?? '', true );
	if ( ! in_array( $format, Commerce\MARKED_FORMATS, true ) ) {
		return $path;
	}
	$review   = 'review' === $link->kind;
	$heading  = $review ? __( 'Review copy', 'publileaf' ) : __( 'A gift for you', 'publileaf' );
	$notice   = $review
		? __( 'This copy was made for one review and carries the code below. Please do not pass it on or sell it.', 'publileaf' )
		: __( 'This copy was made as a gift for one person and carries the code below. Please do not pass it on.', 'publileaf' );
	$language = Localization\interface_language();
	return Import\marked_copy( $path, $format, (string) $link->code, $heading, $notice, str_replace( '_', '-', '' === $language ? determine_locale() : $language ) );
}

/**
 * End a link at once.
 *
 * @param int $id Link.
 */
function revoke( int $id ): bool {
	global $wpdb;
	$link = managed( $id );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $link && ( null !== $link->revoked || 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked = %s WHERE id = %d AND revoked IS NULL', table(), gmdate( 'Y-m-d H:i:s' ), $id ) ) );
}

/**
 * Remove a link that has ended, with its note and code.
 *
 * @param int $id Link.
 */
function forget( int $id ): bool {
	global $wpdb;
	$link = managed( $id );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $link && 'open' !== state( $link ) && 1 === $wpdb->delete( table(), array( 'id' => $id ) );
}

/**
 * A link this account may manage, or null.
 *
 * @param int $id Link.
 */
function managed( int $id ): ?object {
	global $wpdb;
	if ( ! in_use() ) {
		return null;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$link = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', table(), $id ) );
	return $link && may_give( (int) $link->book_id ) ? $link : null;
}

/**
 * The links go with their book.
 *
 * @param int      $post_id Post.
 * @param \WP_Post $post    The deleted post.
 */
function forget_book( int $post_id, \WP_Post $post ): void {
	global $wpdb;
	if ( Catalogue\BOOK_TYPE === $post->post_type && in_use() ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( table(), array( 'book_id' => $post_id ) );
	}
}
