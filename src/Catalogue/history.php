<?php
/**
 * Who approved, withdrew, archived or deleted a book, and when.
 *
 * The notes are made where the stored values change, so every way of changing them is covered.
 * They name an account by its number only; its name is looked up when somebody reads them.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Assistant;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

const HISTORY_META  = '_publileaf_history';
const HISTORY_LIMIT = 100;
const DELETION_TYPE = 'publileaf_deletion';

// Notes of deleted books that are kept.
const DELETION_LIMIT = 200;

/**
 * The notes about deleted books. Nobody can open or change them through WordPress.
 */
function register_deletion_type(): void {
	register_post_type(
		DELETION_TYPE,
		array(
			'public'           => false,
			'rewrite'          => false,
			'query_var'        => false,
			'can_export'       => false,
			'delete_with_user' => false,
			'supports'         => false,
			'capability_type'  => array( DELETION_TYPE, 'publileaf_deletions' ),
			'map_meta_cap'     => true,
		)
	);
}

/**
 * Add a note to a book. Each is a row of its own, so two at the same moment both stay.
 *
 * @param int    $book_id Book.
 * @param string $event   One of the events that Admin\history_event() names.
 * @param string $note    Short technical addition, such as the fingerprint of a file.
 */
function note_history( int $book_id, string $event, string $note = '' ): void {
	add_post_meta(
		$book_id,
		HISTORY_META,
		array(
			'time'  => time(),
			'user'  => get_current_user_id(),
			'event' => $event,
			'note'  => wp_slash( $note ),
		)
	);
	$entries = get_post_meta( $book_id, HISTORY_META, false );
	foreach ( array_slice( $entries, 0, max( 0, count( $entries ) - HISTORY_LIMIT ) ) as $oldest ) {
		delete_post_meta( $book_id, HISTORY_META, wp_slash( $oldest ) );
	}
}

/**
 * Note a change of what is public or archived.
 *
 * @param int|int[] $meta_id  Unused.
 * @param int       $book_id  Post the value belongs to.
 * @param string    $meta_key Changed key.
 */
function note_book_change( $meta_id, $book_id, $meta_key ): void {
	$added   = 'added_post_meta' === current_action();
	$removed = 'deleted_post_meta' === current_action();
	$parts   = array(
		PUBLIC_LISTING_META => 'page',
		PUBLIC_COVER_META   => 'cover',
		PUBLIC_SAMPLE_META  => 'sample',
	);
	$book_id = (int) $book_id;
	// The values of a book that is being deleted go with it.
	if ( ( ! isset( $parts[ $meta_key ] ) && ARCHIVED_META !== $meta_key )
		|| BOOK_TYPE !== get_post_type( $book_id ) || isset( books_in_deletion()[ $book_id ] ) ) {
		return;
	}
	if ( isset( $parts[ $meta_key ] ) ) {
		note_history( $book_id, $parts[ $meta_key ] . ( $removed ? '_off' : ( $added ? '_on' : '_changed' ) ) );
	} else {
		note_history( $book_id, $removed ? 'restored' : 'archived' );
	}
}

/**
 * Note another file of a book, and the file that an approval covers.
 *
 * Runs before a value is replaced, because reading or approving the same file again is nothing new.
 *
 * @param int    $book_id  Post the value belongs to.
 * @param string $meta_key Changed key.
 * @param mixed  $value    New value.
 * @param mixed  $before   Value until now, or null.
 */
function note_file_change( int $book_id, string $meta_key, mixed $value, mixed $before ): void {
	if ( ! in_array( $meta_key, array( Import\EDITION_META, REVIEWED_FILES_META ), true ) || BOOK_TYPE !== get_post_type( $book_id ) ) {
		return;
	}
	$file   = static function ( mixed $stored ) use ( $meta_key ): string {
		$stored = (array) $stored;
		// Approved files are listed with their format, the latest one at the end.
		return Import\EDITION_META === $meta_key ? (string) ( $stored['digest'] ?? '' ) : (string) substr( strrchr( ':' . end( $stored ), ':' ), 1 );
	};
	$digest = $file( $value );
	if ( '' !== $digest && $digest !== $file( $before ) ) {
		note_history( $book_id, Import\EDITION_META === $meta_key ? 'file' : 'approved', substr( $digest, 0, 12 ) );
	}
}

/**
 * The first file of a book, or the first approved one.
 *
 * @param int    $meta_id  Unused.
 * @param int    $book_id  Post the value belongs to.
 * @param string $meta_key Added key.
 * @param mixed  $value    Its value.
 */
function note_first_file( $meta_id, $book_id, $meta_key, $value ): void {
	note_file_change( (int) $book_id, (string) $meta_key, $value, null );
}

/**
 * The next file of a book, or the next approved one.
 *
 * @param int    $meta_id  Unused.
 * @param int    $book_id  Post the value belongs to.
 * @param string $meta_key Key about to change.
 * @param mixed  $value    Its new value.
 */
function note_next_file( $meta_id, $book_id, $meta_key, $value ): void {
	note_file_change( (int) $book_id, (string) $meta_key, $value, get_post_meta( (int) $book_id, (string) $meta_key, true ) );
}

/**
 * The history of a book, newest first, for whoever may edit it.
 *
 * @param int $book_id Book.
 * @return array<int, array{time: int, user: int, event: string, note: string}>
 */
function book_history( int $book_id ): array {
	return editable_draft( $book_id ) ? array_reverse( get_post_meta( $book_id, HISTORY_META, false ) ) : array();
}

/**
 * The names of the books that this request is deleting, by number.
 *
 * @param int    $book_id Book to add, or 0.
 * @param string $title   Its name.
 * @return string[]
 */
function books_in_deletion( int $book_id = 0, string $title = '' ): array {
	static $books = array();
	if ( $book_id ) {
		$books[ $book_id ] = $title;
	}
	return $books;
}

/**
 * Remember the name of a book before its values are gone.
 *
 * @param int      $post_id Post.
 * @param \WP_Post $post    The post.
 */
function begin_deletion( $post_id, $post ): void {
	if ( BOOK_TYPE === $post->post_type ) {
		books_in_deletion( (int) $post_id, Assistant\draft_name( $post ) );
	}
}

/**
 * Note that a book was deleted, whichever way.
 *
 * @param int      $post_id Post.
 * @param \WP_Post $post    The post as it was.
 * @param int      $keep    Most notes to keep.
 */
function note_deletion( $post_id, $post, int $keep = DELETION_LIMIT ): void {
	if ( BOOK_TYPE !== $post->post_type ) {
		return;
	}
	// The account stands in the text and not as the author: WordPress hands posts of a deleted
	// account to another one, which would then seem to have deleted the book.
	wp_insert_post(
		array(
			'post_type'    => DELETION_TYPE,
			'post_status'  => 'private',
			'post_author'  => 0,
			// Written so that WordPress finds no markup to clean in it.
			'post_content' => wp_slash(
				(string) wp_json_encode(
					array(
						'book'  => (int) $post_id,
						'user'  => get_current_user_id(),
						'title' => books_in_deletion()[ (int) $post_id ] ?? $post->post_title,
					),
					JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
				)
			),
		)
	);
	$oldest = get_posts(
		array(
			'post_type'      => DELETION_TYPE,
			'post_status'    => 'private',
			'posts_per_page' => 50,
			'offset'         => $keep,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'fields'         => 'ids',
		)
	);
	foreach ( $oldest as $id ) {
		wp_delete_post( $id, true );
	}
}

/**
 * Remove a draft that never became a book, without a note.
 *
 * @param int $book_id Draft that this request has just made.
 */
function drop_unused_draft( int $book_id ): void {
	remove_action( 'after_delete_post', __NAMESPACE__ . '\\note_deletion' );
	wp_delete_post( $book_id, true );
	add_action( 'after_delete_post', __NAMESPACE__ . '\\note_deletion', 10, 2 );
}

/**
 * The books deleted last, newest first, for whoever may edit every book.
 *
 * @param int $limit Most entries.
 * @return array<int, array{time: int, user: int, book: int, title: string}>
 */
function deleted_books( int $limit = 50 ): array {
	if ( ! current_user_can( EDIT_BOOKS ) || ! current_user_can( EDIT_OTHERS_BOOKS ) ) {
		return array();
	}
	$notes = get_posts(
		array(
			'post_type'      => DELETION_TYPE,
			'post_status'    => 'private',
			'posts_per_page' => $limit,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		)
	);
	return array_map(
		static function ( \WP_Post $note ): array {
			$data = (array) json_decode( $note->post_content, true );
			return array(
				'time'  => (int) get_post_timestamp( $note ),
				'user'  => is_int( $data['user'] ?? null ) ? max( 0, $data['user'] ) : 0,
				'book'  => is_int( $data['book'] ?? null ) ? max( 0, $data['book'] ) : 0,
				'title' => is_string( $data['title'] ?? null ) ? sanitize_text_field( $data['title'] ) : '',
			);
		},
		$notes
	);
}
