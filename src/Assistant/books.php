<?php
/**
 * The books a screen can show and what the host accepts for new ones.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Assistant;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * File types and size this host accepts for a book.
 *
 * @return array{extensions: string[], max_bytes: int}
 */
function accepted_files(): array {
	// PDF works on every host: without a renderer the author's browser prepares the pages,
	// so upload forms also need pdf_form_attributes() and pdf_form_status().
	return array(
		'extensions' => array( 'epub', 'cbz', 'pdf' ),
		'max_bytes'  => Import\max_upload_bytes(),
	);
}

/**
 * One page of the books the current user may work on, latest work first.
 *
 * @param int    $page   Page number.
 * @param string $show   'online', 'offline', 'archived' or anything else for all but the archived.
 * @param string $search Words to look for in title and author.
 * @return array{books: array[], pages: int}
 */
function book_list( int $page = 1, string $show = '', string $search = '' ): array {
	$query = Catalogue\query_drafts( $page, $show, $search );
	return array(
		// A user without access gets a query that never ran.
		'books' => array_map( __NAMESPACE__ . '\\book_summary', $query->posts ?? array() ),
		'pages' => (int) $query->max_num_pages,
	);
}

/**
 * What the list shows about one book.
 *
 * 'hint' says what readers can see, or what happens next. 'next' is the same as a full
 * sentence while the book is not online. 'ready' means only publishing or checking is left
 * for the current user, 'waiting' that the current version waits for approval.
 *
 * @param \WP_Post $book Draft the current user may edit, for example from book_list().
 * @return array{id: int, title: string, author: string, online: bool, step: string, hint: string, next: string, ready: bool, waiting: bool, others: bool, cover: string}
 */
function book_summary( \WP_Post $book ): array {
	$listing = Catalogue\public_listing( $book->ID );
	// The private state is only needed where something may be left to do.
	$state = ! $listing || isset( progress( $book->ID )['requested'] ) ? read_state( $book->ID ) : null;
	$may   = current_user_can( Catalogue\PUBLISH_BOOKS );
	// Whoever may publish does not wait for anybody to publish their own book.
	$waiting = $state && is_waiting( $state ) && ! ( $may && get_current_user_id() === (int) $book->post_author );
	$step    = '';

	if ( $listing ) {
		$edition = $state['edition'] ?? Import\edition( $book->ID );
		$details = $listing;
		$hint    = $waiting ? __( 'Waiting for approval', 'publileaf' ) : visible_summary( $book->ID, $edition );
	} else {
		$edition = $state['edition'];
		$details = $state['progress']['details'] ?? array();
		$step    = $state['step'];
		$hint    = next_step_hint( $step, $waiting );
	}

	$others = get_current_user_id() !== (int) $book->post_author;
	// Only somebody else's book can wait for a person who may publish.
	if ( $waiting && $may ) {
		$hint = submitted_hint( (int) $book->post_author );
	} elseif ( $others && ! $waiting && ! $listing ) {
		$hint = draft_hint( (int) $book->post_author, $hint );
	}

	if ( ! $waiting && ! $others && isset( progress( $book->ID )['returned'] ) ) {
		$hint = __( 'Sent back to you: open the book to read why', 'publileaf' );
	}

	return array(
		'id'      => $book->ID,
		'title'   => $details['title'] ?? $book->post_title,
		'author'  => $details['author'] ?? implode( ', ', $edition['metadata']['authors'] ?? array() ),
		'online'  => null !== $listing,
		'step'    => $step,
		'hint'    => $hint,
		'next'    => $step ? next_step_sentence( $step, $waiting ) : '',
		// A draft of somebody else that was not submitted is not there to be checked.
		'ready'   => $waiting ? $may : ! $others && 'publish' === $step,
		'waiting' => $waiting,
		'others'  => $others,
		'cover'   => cover_url( $book->ID, $edition ),
	);
}

/**
 * Tell whoever can approve a book who saved it for approval.
 *
 * @param int $author_id Account the book belongs to.
 */
function submitted_hint( int $author_id ): string {
	$author = get_userdata( $author_id );
	if ( ! $author ) {
		return __( 'Waiting for approval', 'publileaf' );
	}
	/* translators: %s: Name of the account that saved the book for approval. */
	return sprintf( __( 'Submitted by %s, waiting for your approval', 'publileaf' ), $author->display_name );
}

/**
 * Say whose unfinished book this is, so that nobody takes it for their own.
 *
 * @param int    $author_id Account the book belongs to.
 * @param string $fallback  What to say if the account is gone.
 */
function draft_hint( int $author_id, string $fallback ): string {
	$author = get_userdata( $author_id );
	if ( ! $author ) {
		return $fallback;
	}
	/* translators: %s: Name of the account that owns the draft. */
	return sprintf( __( 'Draft by %s, not submitted for approval', 'publileaf' ), $author->display_name );
}

/**
 * Whether the version a book is in now was saved for approval.
 *
 * @param array $state State from read_state().
 */
function is_waiting( array $state ): bool {
	return ( $state['progress']['requested'] ?? null ) === $state['revision'];
}

/**
 * How many books wait for the approval of the current user.
 */
function waiting_count(): int {
	// Only somebody who may publish the books of others can be waited for.
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) || ! current_user_can( Catalogue\PUBLISH_BOOKS )
		|| ! current_user_can( Catalogue\EDIT_OTHERS_BOOKS ) ) {
		return 0;
	}
	$waits = static fn( int $book_id ): bool => is_waiting( read_state( $book_id ) );
	$query = array(
		'author__not_in' => array( get_current_user_id() ),
		'post_type'      => Catalogue\BOOK_TYPE,
		'post_status'    => 'draft',
		'posts_per_page' => 100,
		'fields'         => 'ids',
		// Narrows the books whose files have to be read.
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		'meta_query'     => array(
			array(
				'key'     => Catalogue\ARCHIVED_META,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => PROGRESS_META,
				'value'   => '"requested"',
				'compare' => 'LIKE',
			),
		),
	);

	return count( array_filter( get_posts( $query ), $waits ) );
}

/**
 * What readers can see of an online book besides its page.
 *
 * @param int   $book_id Draft.
 * @param array $edition Current edition record.
 */
function visible_summary( int $book_id, array $edition ): string {
	// The same check as the public reader: an approval without its file shows nothing.
	$count = count( Catalogue\approved_sample( $book_id ) );
	if ( ! $count ) {
		$parts = array( __( 'No reading sample', 'publileaf' ) );
	} elseif ( 'reflowable' === ( $edition['metadata']['profile'] ?? '' ) ) {
		/* translators: %d: Number of sections. */
		$parts = array( sprintf( _n( 'Reading sample: %d section', 'Reading sample: %d sections', $count, 'publileaf' ), $count ) );
	} else {
		/* translators: %d: Number of pages. */
		$parts = array( sprintf( _n( 'Reading sample: %d page', 'Reading sample: %d pages', $count, 'publileaf' ), $count ) );
	}
	$price = \PubliLeaf\Commerce\shop_price( $book_id );
	if ( $price ) {
		/* translators: %s: Price of the book in the shop. */
		$parts[] = sprintf( __( 'in the shop: %s', 'publileaf' ), $price );
	}
	return implode( ' · ', $parts );
}

/**
 * Say what happens next with a book that is not online yet.
 *
 * @param string $step    Step the assistant would resume at.
 * @param bool   $waiting Whether the current version waits for approval.
 */
function next_step_hint( string $step, bool $waiting ): string {
	if ( $waiting ) {
		return __( 'Waiting for approval', 'publileaf' );
	}
	if ( 'publish' === $step ) {
		return current_user_can( Catalogue\PUBLISH_BOOKS )
			? __( 'Almost done: only publishing is left', 'publileaf' )
			: __( 'Almost done: save it for approval', 'publileaf' );
	}
	return match ( $step ) {
		'upload'  => __( 'Next: choose the book file', 'publileaf' ),
		'details' => __( 'Next: check the book details', 'publileaf' ),
		default   => __( 'Next: choose the reading sample', 'publileaf' ),
	};
}

/**
 * The next step as one sentence, with the time it takes.
 *
 * @param string $step    Step the assistant would resume at.
 * @param bool   $waiting Whether the current version waits for approval.
 */
function next_step_sentence( string $step, bool $waiting ): string {
	$may = current_user_can( Catalogue\PUBLISH_BOOKS );
	if ( $waiting && ! $may ) {
		return __( 'Waiting for approval', 'publileaf' );
	}
	return match ( $step ) {
		'upload'  => __( 'Next you choose the book file. That takes about 1 minute.', 'publileaf' ),
		'details' => __( 'Next you check the title and description. That takes about 2 minutes.', 'publileaf' ),
		'sample'  => __( 'Next you choose the reading sample. That takes about 2 minutes.', 'publileaf' ),
		default   => $may
			? __( 'Only publishing is left. That takes about 1 minute.', 'publileaf' )
			: __( 'Only saving it for approval is left. That takes about 1 minute.', 'publileaf' ),
	};
}

/**
 * Address of the picture for a book, or an empty string when there is none.
 *
 * The approved cover is shown as readers see it; before that, the private preview.
 *
 * @param int   $book_id Draft.
 * @param array $edition Current edition record.
 */
function cover_url( int $book_id, array $edition ): string {
	if ( Catalogue\public_cover( $book_id ) ) {
		$query = array(
			'action'  => 'publileaf_cover_image',
			'book_id' => $book_id,
		);
		return add_query_arg( $query, admin_url( 'admin-post.php' ) );
	}
	return private_preview_url( $book_id, $edition );
}

/**
 * The picture the publish step shows: the page that will be public, or the one that stays online.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $state   State from read_state().
 */
function publish_preview_url( int $book_id, array $state ): string {
	$source = cover_source( $book_id, $state );
	if ( 'online' === $source ) {
		return cover_url( $book_id, $state['edition'] );
	}
	if ( '' === $source ) {
		return '';
	}
	$public = Catalogue\public_cover( $book_id );
	$page   = $public && $public['digest'] === $state['digest'] ? (int) ( $public['page'] ?? 1 ) : 1;
	return private_preview_url( $book_id, $state['edition'], $page );
}

/**
 * Address of the private preview of the cover in the current file, or an empty string.
 *
 * @param int   $book_id Draft.
 * @param array $edition Current edition record.
 * @param int   $page    Page of a comic or PDF.
 */
function private_preview_url( int $book_id, array $edition, int $page = 1 ): string {
	if ( null === Storage\verified_directory() || ! Catalogue\has_cover_picture( $book_id, $edition ) ) {
		return '';
	}
	// Without a renderer on the host only the cover the browser supplied exists.
	if ( 'pdf' === Import\edition_format( $edition ) && \PubliLeaf\Admin\pdf_renders_in_browser()
		&& ( 1 !== $page || ! Import\Browser_Pdf::knows( $book_id, $edition['digest'] ) ) ) {
		return '';
	}
	return \PubliLeaf\Admin\private_cover_url( $book_id, Catalogue\cover_digest( $book_id, $edition ), $page );
}
