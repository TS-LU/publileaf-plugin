<?php
/**
 * Books that are variants of one another, such as one title in several languages.
 *
 * Every variant stays a book of its own, with its file, sample, cover and day. What they share is
 * one mark, so the model also holds variants that differ in something else than the language.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

// The same value on all variants of a book.
const WORK_META = '_publileaf_work';
// The language of a variant where its creator chose one.
const VARIANT_LANGUAGE_META = '_publileaf_language';
const MAX_VARIANTS          = 20;

/**
 * The language of a book as a code of book_languages(), or an empty string.
 *
 * What the creator chose comes first, then the public entry, then the file.
 *
 * @param int $book_id Book.
 */
function variant_language( int $book_id ): string {
	$chosen = (string) get_post_meta( $book_id, VARIANT_LANGUAGE_META, true );
	if ( isset( book_languages()[ $chosen ] ) ) {
		return $chosen;
	}
	$listing = public_listing( $book_id );
	$stated  = (string) ( $listing['language'] ?? '' );
	if ( '' === $stated ) {
		$stated = (string) ( Import\edition( $book_id )['metadata']['language'] ?? '' );
	}
	$code = strtolower( (string) strtok( str_replace( '_', '-', trim( $stated ) ), '-' ) );
	return isset( book_languages()[ $code ] ) ? $code : '';
}

/**
 * Keep the chosen language of a book, or forget it with an empty value.
 *
 * @param int    $book_id  Book.
 * @param string $language Code of book_languages() or an empty string.
 */
function set_variant_language( int $book_id, string $language ): bool {
	if ( ! editable_draft( $book_id ) || ( '' !== $language && ! isset( book_languages()[ $language ] ) ) ) {
		return false;
	}
	if ( '' === $language ) {
		delete_post_meta( $book_id, VARIANT_LANGUAGE_META );
	} else {
		update_post_meta( $book_id, VARIANT_LANGUAGE_META, $language );
	}
	return true;
}

/**
 * All variants of a book, the book itself included, the oldest first.
 *
 * @param int $book_id Book.
 * @return int[]
 */
function variant_books( int $book_id ): array {
	$work = (string) get_post_meta( $book_id, WORK_META, true );
	if ( '' === $work ) {
		return array( $book_id );
	}
	$ids = get_posts(
		array(
			'post_type'      => BOOK_TYPE,
			'post_status'    => 'draft',
			'posts_per_page' => MAX_VARIANTS,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_key'       => WORK_META,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'     => $work,
		)
	);
	return array_values( array_unique( array_merge( array( $book_id ), array_map( 'intval', $ids ) ) ) );
}

/**
 * Make a book a variant of another one. Both have to be books the current user may edit.
 *
 * @param int $book_id Book whose variants are managed.
 * @param int $other   Book that joins them.
 * @return string Empty when saved, otherwise 'forbidden', 'joined_elsewhere' or 'too_many'.
 */
function join_variants( int $book_id, int $other ): string {
	if ( $book_id === $other || ! editable_draft( $book_id ) || ! editable_draft( $other ) ) {
		return 'forbidden';
	}
	$work  = (string) get_post_meta( $book_id, WORK_META, true );
	$there = (string) get_post_meta( $other, WORK_META, true );
	if ( '' !== $there && $there !== $work ) {
		return 'joined_elsewhere';
	}
	if ( count( variant_books( $book_id ) ) >= MAX_VARIANTS ) {
		return 'too_many';
	}
	if ( '' === $work ) {
		$work = wp_generate_uuid4();
		update_post_meta( $book_id, WORK_META, $work );
	}
	if ( '' === $there && \PubliLeaf\Commerce\available() && \PubliLeaf\Commerce\work_product( $book_id ) ) {
		delete_post_meta( $other, \PubliLeaf\Commerce\WORK_PRODUCT_META );
	}
	update_post_meta( $other, WORK_META, $work );
	return '';
}

/**
 * Take a book out of its variants. Its file, its product and what was sold stay as they are.
 *
 * @param int $book_id Book.
 */
function leave_variants( int $book_id ): bool {
	if ( ! editable_draft( $book_id ) ) {
		return false;
	}
	delete_post_meta( $book_id, WORK_META );
	// The product belongs to the variants that stay.
	delete_post_meta( $book_id, \PubliLeaf\Commerce\WORK_PRODUCT_META );
	return true;
}

/**
 * Start a further variant of a book: a new draft with the same title and the given language.
 *
 * @param int    $book_id  Book.
 * @param string $language Code of book_languages().
 * @return int The new book, or 0.
 */
function add_variant( int $book_id, string $language ): int {
	$book = editable_draft( $book_id );
	if ( ! $book || ! isset( book_languages()[ $language ] ) || count( variant_books( $book_id ) ) >= MAX_VARIANTS ) {
		return 0;
	}
	$new = save_draft( 0, $book->post_title );
	if ( is_wp_error( $new ) || '' !== join_variants( $book_id, $new ) ) {
		return 0;
	}
	set_variant_language( $new, $language );
	return $new;
}
