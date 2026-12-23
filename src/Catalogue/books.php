<?php
/**
 * Draft storage and site-scoped book permissions.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

const BOOK_TYPE         = 'publileaf_book';
const EDIT_BOOKS        = 'edit_publileaf_books';
const EDIT_OTHERS_BOOKS = 'edit_others_publileaf_books';
const PUBLISH_BOOKS     = 'publileaf_publish_books';

const ARCHIVED_META = '_publileaf_archived';
// The library searches at most this many books, latest work first.
const LIBRARY_SEARCH_LIMIT = 2000;

function activate( bool $network_wide ): void {
	if ( $network_wide ) {
		wp_die( esc_html__( 'Activate PubliLeaf separately on each site.', 'publileaf' ), '', array( 'back_link' => true ) );
	}

	// Stored in English. translate_role_name() shows it in the language of the person looking.
	add_role( 'publileaf_creator', 'PubliLeaf creator', array( 'read' => true ) );
	get_role( 'publileaf_creator' )?->add_cap( EDIT_BOOKS );

	$administrator = get_role( 'administrator' );
	$administrator?->add_cap( EDIT_BOOKS );
	$administrator?->add_cap( EDIT_OTHERS_BOOKS );
}

/**
 * WordPress translates role names with its own catalogue, which does not know this one.
 *
 * @param string $translation What WordPress would show.
 * @param string $text        Text to translate.
 * @param string $context     Context of the text.
 */
function translate_role_name( string $translation, string $text, string $context ): string {
	return 'User role' === $context && 'PubliLeaf creator' === $text ? __( 'PubliLeaf creator', 'publileaf' ) : $translation;
}

/**
 * Let administrators publish books, unless a site owner decided otherwise for an account or role.
 *
 * Granted when permissions are checked, so it also reaches sites that updated without a new activation.
 *
 * @param bool[] $allcaps Capabilities of the checked user.
 * @return bool[]
 */
function grant_publishing_to_administrators( array $allcaps ): array {
	if ( ! empty( $allcaps['manage_options'] ) && ! isset( $allcaps[ PUBLISH_BOOKS ] ) ) {
		$allcaps[ PUBLISH_BOOKS ] = true;
	}
	return $allcaps;
}

function register_book_type(): void {
	register_post_type(
		BOOK_TYPE,
		array(
			'label'               => __( 'My books', 'publileaf' ),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_ui'             => false,
			'show_in_rest'        => false,
			'rewrite'             => false,
			'query_var'           => false,
			'can_export'          => false,
			'supports'            => array( 'title' ),
			'capability_type'     => array( BOOK_TYPE, 'publileaf_books' ),
			'map_meta_cap'        => true,
			'capabilities'        => array(
				'publish_posts' => 'do_not_allow',
			),
		)
	);
}

function keep_draft_status( array $data ): array {
	// Books have no trash, where PubliLeaf could not show them; delete_book() removes them for good.
	if ( BOOK_TYPE === $data['post_type'] ) {
		$data['post_status'] = 'draft';
	}

	return $data;
}

function map_book_access( array $caps, string $cap, int $user_id, array $args ): array {
	if ( 'read_post' !== $cap || empty( $args[0] ) ) {
		return $caps;
	}

	$book = get_post( (int) $args[0] );
	if ( ! $book || BOOK_TYPE !== $book->post_type ) {
		return $caps;
	}

	$required_cap = $user_id === (int) $book->post_author ? EDIT_BOOKS : EDIT_OTHERS_BOOKS;

	return EDIT_BOOKS === $required_cap ? array( EDIT_BOOKS ) : array( EDIT_BOOKS, $required_cap );
}

function editable_draft( int $book_id ): ?\WP_Post {
	$book = get_post( $book_id );
	if ( ! $book || BOOK_TYPE !== $book->post_type || 'draft' !== $book->post_status
		|| ! current_user_can( EDIT_BOOKS ) || ! current_user_can( 'edit_post', $book_id ) ) {
		return null;
	}

	return $book;
}

/**
 * Store a title for a new or existing draft under the current user's authority.
 *
 * @return int|\WP_Error Book ID or a non-sensitive error.
 */
function save_draft( int $book_id, string $title ): int|\WP_Error {
	if ( ! current_user_can( EDIT_BOOKS ) || ( $book_id && ! editable_draft( $book_id ) ) ) {
		return new \WP_Error( 'forbidden' );
	}

	$title = sanitize_text_field( $title );
	if ( 1 !== preg_match( '/\A.{1,200}\z/us', $title ) ) {
		return new \WP_Error( 'invalid_title' );
	}

	if ( $book_id ) {
		return wp_update_post( array( 'ID' => $book_id, 'post_title' => wp_slash( $title ) ), true );
	}

	return wp_insert_post(
		array(
			'post_type'   => BOOK_TYPE,
			'post_status' => 'draft',
			'post_author' => get_current_user_id(),
			'post_title'  => wp_slash( $title ),
		),
		true
	);
}

/**
 * Set the time of the last edit of a book to now.
 *
 * WordPress only moves that time when the post itself changes, and most work on a
 * book is saved next to the post.
 *
 * @param int $book_id Book that was worked on.
 */
function mark_edited( int $book_id ): void {
	global $wpdb;
	if ( $book_id < 1 || BOOK_TYPE !== get_post_type( $book_id ) ) {
		return;
	}
	// Only the time changes. wp_update_post() would filter the title and content again.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->update(
		$wpdb->posts,
		array(
			'post_modified'     => current_time( 'mysql' ),
			'post_modified_gmt' => current_time( 'mysql', true ),
		),
		array( 'ID' => $book_id )
	);
	clean_post_cache( $book_id );
}

/**
 * Put a book away. Nothing is deleted, and only a book nobody can see or buy can be archived.
 *
 * @param int $book_id Book.
 * @return string Empty when archived, otherwise 'forbidden', 'public' or 'on_sale'.
 */
function archive_book( int $book_id ): string {
	if ( ! editable_draft( $book_id ) ) {
		return 'forbidden';
	}
	if ( book_is_public( $book_id ) ) {
		return 'public';
	}
	$products = book_products( $book_id );
	if ( on_sale( array_merge( $products['own'], $products['other'] ) ) ) {
		return 'on_sale';
	}
	update_post_meta( $book_id, ARCHIVED_META, 1 );
	// An approval that arrived in the meantime wins.
	if ( book_is_public( $book_id ) ) {
		delete_post_meta( $book_id, ARCHIVED_META );
		return 'public';
	}
	return '';
}

/**
 * Bring an archived book back into the list.
 *
 * @param int $book_id Book.
 */
function restore_book( int $book_id ): void {
	if ( editable_draft( $book_id ) ) {
		delete_post_meta( $book_id, ARCHIVED_META );
	}
}

/**
 * Work on a book brings it back: a new file, a saved step or anything published.
 *
 * @param int|int[] $meta_id  Unused.
 * @param int       $book_id  Post the value belongs to.
 * @param string    $meta_key Saved key.
 */
function restore_worked_book( $meta_id, $book_id, $meta_key ): void {
	$work = array(
		PUBLIC_LISTING_META,
		PUBLIC_COVER_META,
		PUBLIC_SAMPLE_META,
		\PubliLeaf\Assistant\PROGRESS_META,
		\PubliLeaf\Import\EDITION_META,
	);
	if ( in_array( $meta_key, $work, true ) ) {
		delete_post_meta( (int) $book_id, ARCHIVED_META );
	}
}

/**
 * The books among the given ones whose title or author contains every word of a search.
 *
 * @param int[]  $ids    Candidates.
 * @param string $search Words.
 * @return int[]
 */
function matching_books( array $ids, string $search ): array {
	$words = array_filter( (array) preg_split( '/\s+/u', $search ), 'strlen' );
	_prime_post_caches( $ids, false, true );
	return array_values(
		array_filter(
			$ids,
			static function ( int $id ) use ( $words ): bool {
				// The names a book goes by: its draft, what the creator entered, what is public and what the file says.
				$listing  = (array) get_post_meta( $id, PUBLIC_LISTING_META, true );
				$progress = (array) get_post_meta( $id, \PubliLeaf\Assistant\PROGRESS_META, true );
				$edition  = (array) get_post_meta( $id, \PubliLeaf\Import\EDITION_META, true );
				$details  = (array) ( $progress['details'] ?? array() );
				$text     = implode(
					"\n",
					array_filter(
						array_merge(
							array( get_post( $id )->post_title ?? '', $listing['title'] ?? '', $listing['author'] ?? '', $details['title'] ?? '', $details['author'] ?? '' ),
							(array) ( $edition['metadata']['authors'] ?? array() )
						),
						'is_string'
					)
				);
				foreach ( $words as $word ) {
					if ( ! preg_match( '/' . preg_quote( $word, '/' ) . '/iu', $text ) ) {
						return false;
					}
				}
				return true;
			}
		)
	);
}

/**
 * One page of the drafts the current user may see.
 *
 * @param int    $page   Page number.
 * @param string $show   'online' for listed books, 'offline' for the others, 'archived' for the books put away,
 *                       anything else for all books that are not archived.
 * @param string $search Words to look for in title and author.
 * @param bool   $own    Leave out the books of others, also for somebody who may edit them.
 */
function query_drafts( int $page, string $show = '', string $search = '', bool $own = false ): \WP_Query {
	$args = array(
		'post_type'      => BOOK_TYPE,
		'post_status'    => 'draft',
		'posts_per_page' => 20,
		'paged'          => $page,
		'orderby'        => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
	);

	if ( ! current_user_can( EDIT_BOOKS ) ) {
		return new \WP_Query();
	}

	if ( $own || ! current_user_can( EDIT_OTHERS_BOOKS ) ) {
		$args['author'] = get_current_user_id();
	}

	$meta = array(
		array(
			'key'     => ARCHIVED_META,
			'compare' => 'archived' === $show ? 'EXISTS' : 'NOT EXISTS',
		),
	);
	if ( 'online' === $show || 'offline' === $show ) {
		// A book is online while it has an approved catalogue entry.
		$meta[] = array(
			'key'     => PUBLIC_LISTING_META,
			'compare' => 'online' === $show ? 'EXISTS' : 'NOT EXISTS',
		);
	}
	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	$args['meta_query'] = $meta;

	if ( '' !== $search ) {
		$candidates       = get_posts(
			array(
				'posts_per_page' => LIBRARY_SEARCH_LIMIT,
				'fields'         => 'ids',
				'paged'          => 1,
			) + $args
		);
		$found            = matching_books( $candidates, $search );
		$args['post__in'] = $found ? $found : array( 0 );
	}

	return new \WP_Query( $args );
}
