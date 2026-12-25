<?php
/**
 * Keep private book files private inside a shop.
 *
 * A shop manager may edit every product, so nothing stored on a product proves that
 * it may sell a private file. The proof is kept on the book: PubliLeaf writes it
 * when it creates the product, and no shop screen or shop interface can write it.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const SALE_META             = '_publileaf_sale_';
const SALE_KEY_OPTION       = 'publileaf_sale_key';
const SALES_RECORDED_OPTION = 'publileaf_sales_recorded';
// What was decided about a product, kept on the book for the same reason as the sale proof:
// someone chose to sell its files although nobody checked them, or it has been on sale.
const ACCEPTED_META         = '_publileaf_accepted_';
const LISTED_META           = '_publileaf_listed_';
const MARKS_RECORDED_OPTION = 'publileaf_marks_recorded';
const SALES_LEFT_OPTION     = 'publileaf_sales_left';
const HIDDEN_FILE           = 'publileaf-private-file';

/**
 * Whether a text names a book file as PubliLeaf stores it.
 *
 * @param string $text Any text.
 */
function names_release_file( string $text ): bool {
	return 1 === preg_match( '#site-\d+-book-\d+/.*[a-f0-9]{64}\.(?:epub|cbz|pdf)#is', str_replace( '\\', '/', $text ) );
}

/**
 * Whether WooCommerce would read a download from private storage, however the path is written.
 *
 * @param string $file Stored download path or address.
 */
function private_file( string $file ): bool {
	if ( ! class_exists( 'WC_Download_Handler' ) ) {
		return names_release_file( $file );
	}
	$path = str_replace( "\0", '', (string) \WC_Download_Handler::parse_file_path( $file )['file_path'] );
	if ( '' === $path || preg_match( '#\A(?:https?|ftp)://#', $path ) ) {
		return false;
	}
	// A book's folder in the name also gives away a PHP stream such as compress.zlib://, which
	// realpath() cannot follow, and covers its samples and covers.
	if ( preg_match( '#site-\d+-book-\d+[/\\\\]#i', $path ) ) {
		return true;
	}
	$root = '' !== Storage\configured_folder() ? realpath( Storage\configured_folder() ) : false;
	$real = false === $root ? false : realpath( $path );
	return false !== $real && str_starts_with( wp_normalize_path( $real ), rtrim( wp_normalize_path( $root ), '/' ) . '/' );
}

/**
 * Whether one of the downloads of a product is a private file.
 *
 * @param \WC_Product $product Product.
 */
function sells_private_files( \WC_Product $product ): bool {
	foreach ( $product->get_downloads() as $download ) {
		if ( private_file( (string) $download->get_file() ) ) {
			return true;
		}
	}
	return false;
}

/**
 * The proof that one product may sell one set of files of one book.
 *
 * Signed with a key only this site knows, so that writing book data alone, as an
 * import can, does not create a proof.
 *
 * @param int   $book_id    Book.
 * @param int   $product_id Product.
 * @param array $files      Files of the release, each with digest and format.
 */
function sale_proof( int $book_id, int $product_id, array $files ): string {
	$assets = array();
	foreach ( $files as $file ) {
		$assets[] = wp_json_encode( array( $file['digest'], $file['format'] ) );
	}
	sort( $assets );
	return hash_hmac( 'sha256', get_current_blog_id() . "|$book_id|$product_id|" . implode( ',', $assets ), sale_key() );
}

/**
 * The key of this site's proofs, created on first use.
 *
 * The WordPress function add_option() would replace a key that a parallel request wrote a
 * moment before, and with it every proof that request signed. INSERT IGNORE keeps the first
 * key, and the row is read past the options cache.
 *
 * @throws Import\Epub_Error When there is no key: anyone could write a proof signed with nothing.
 */
function sale_key(): string {
	global $wpdb;
	$key = get_option( SALE_KEY_OPTION );
	if ( is_string( $key ) && '' !== $key ) {
		return $key;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", SALE_KEY_OPTION, bin2hex( random_bytes( 32 ) ) ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$key = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", SALE_KEY_OPTION ) );
	wp_cache_delete( SALE_KEY_OPTION, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	if ( '' === $key ) {
		throw new Import\Epub_Error( 'signing_key_missing' );
	}
	return $key;
}

/**
 * What a release names, to compare two states of a product by.
 *
 * @param mixed $record Release stored on a product.
 */
function release_fingerprint( $record ): string {
	try {
		$files = is_array( $record ) ? release_files( $record ) : array();
	} catch ( Import\Epub_Error ) {
		$files = array();
	}
	$assets = array();
	foreach ( $files as $file ) {
		$assets[] = wp_json_encode( array( $file['digest'], $file['format'] ) );
	}
	sort( $assets );
	return hash( 'sha256', wp_json_encode( array( $record['book'] ?? null, $assets ) ) );
}

/**
 * Write that proof on the book.
 *
 * @param int   $book_id    Book.
 * @param int   $product_id Product.
 * @param array $files      Files of the release.
 */
function record_sale( int $book_id, int $product_id, array $files ): void {
	update_post_meta( $book_id, SALE_META . $product_id, sale_proof( $book_id, $product_id, $files ) );
}

/**
 * Whether the book says this product may sell what its release names.
 *
 * @param int   $product_id Product.
 * @param array $record     Release stored on the product.
 */
function sale_recorded( int $product_id, array $record ): bool {
	$book_id = $record['book'] ?? null;
	if ( ! is_int( $book_id ) ) {
		return false;
	}
	$proof = get_post_meta( $book_id, SALE_META . $product_id, true );
	try {
		return is_string( $proof ) && hash_equals( sale_proof( $book_id, $product_id, release_files( $record ) ), $proof );
	} catch ( Import\Epub_Error ) {
		return false;
	}
}

/**
 * Whether a book holds a sale proof of this product, whatever the product says now.
 *
 * @param int $product_id Product.
 */
function sale_proven( int $product_id ): bool {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT m.meta_id FROM $wpdb->postmeta m INNER JOIN $wpdb->posts p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s LIMIT 1", SALE_META . $product_id, Catalogue\BOOK_TYPE ) );
}

/**
 * Whether a book waits with this product for its file, whatever the product says now.
 *
 * @param int $product_id Product.
 */
function waiting_noted( int $product_id ): bool {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT m.meta_id FROM $wpdb->postmeta m INNER JOIN $wpdb->posts p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s LIMIT 1", WAITING_META . $product_id, Catalogue\BOOK_TYPE ) );
}

/**
 * Products a book waits with or was sold with, whatever the products say now.
 *
 * @param int $book_id Book.
 * @return int[]
 */
function noted_products( int $book_id ): array {
	$ids = array();
	foreach ( array_keys( (array) get_post_meta( $book_id ) ) as $key ) {
		foreach ( array( WAITING_META, SALE_META ) as $note ) {
			if ( str_starts_with( (string) $key, $note ) ) {
				$ids[] = (int) substr( (string) $key, strlen( $note ) );
			}
		}
	}
	return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * The products that books name in their notes.
 *
 * Asked for every product in a list of the shop, so all of them are read at once.
 *
 * @return array<int, true> Named products.
 */
function product_notes(): array {
	global $wpdb;
	$key   = 'publileaf_named_products_' . wp_cache_get_last_changed( 'posts' );
	$notes = wp_cache_get( $key, 'publileaf' );
	if ( is_array( $notes ) ) {
		return $notes;
	}
	$notes = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached below.
	$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.meta_key FROM $wpdb->postmeta m INNER JOIN $wpdb->posts p ON p.ID = m.post_id WHERE ( m.meta_key LIKE %s OR m.meta_key LIKE %s ) AND p.post_type = %s", $wpdb->esc_like( WAITING_META ) . '%', $wpdb->esc_like( SALE_META ) . '%', Catalogue\BOOK_TYPE ) );
	$read = '' === $wpdb->last_error;
	foreach ( $keys as $name ) {
		$notes[ (int) substr( $name, strlen( str_starts_with( $name, WAITING_META ) ? WAITING_META : SALE_META ) ) ] = true;
	}
	// An answer the database refused must not count until the next change.
	if ( $read ) {
		wp_cache_set( $key, $notes, 'publileaf', HOUR_IN_SECONDS );
	}
	return $notes;
}

/**
 * Whether a product no longer names its book although the book still names it.
 *
 * A shop may sell variations of its own beside the book, such as a paperback. They stay on sale
 * unless the product is not in order or was taken over, or they promise a download and have no
 * file. While the book takes preorders, only what is shipped stays on sale.
 *
 * @param \WC_Product $product Product.
 */
function lost_its_book( \WC_Product $product ): bool {
	$parent = $product->is_type( 'variation' ) ? $product->get_parent_id() : 0;
	if ( is_array( $product->get_meta( RELEASE_META ) ) ) {
		// Its files are checked by purchasable().
		return false;
	}
	// Converted while it waited for its file, then made simple by hand: nothing to deliver.
	if ( $product->is_type( 'simple' ) && ( $product->is_virtual() || $product->is_downloadable() ) && $product->meta_exists( CONVERTED_META ) && ! $product->get_downloads() ) {
		return true;
	}
	$notes = product_notes();
	if ( isset( $notes[ $product->get_id() ] ) ) {
		return true;
	}
	if ( ! $parent || ! isset( $notes[ $parent ] ) ) {
		return false;
	}
	$record = get_post_meta( $parent, RELEASE_META, true );
	return ! is_array( $record ) || ! sale_recorded( $parent, $record ) || ( ! empty( $record['adopted'] ) && ! metadata_exists( 'post', $parent, CONVERTED_META ) )
		|| ( preorder_book( $record['book'] ) && ( $product->is_virtual() || $product->is_downloadable() || 'variable' !== \WC_Product_Factory::get_product_type( $parent ) ) ) || ( $product->is_downloadable() && ! $product->get_downloads() );
}

/**
 * Whether the product no longer names what PubliLeaf made it for: the sale proof on the book
 * does not fit it, or it changed since the update left it without a proof.
 *
 * @param int $product_id Product.
 */
function release_changed( int $product_id ): bool {
	$record = get_post_meta( $product_id, RELEASE_META, true );
	if ( sale_proven( $product_id ) ) {
		return ! is_array( $record ) || ! sale_recorded( $product_id, $record );
	}
	$left = get_option( SALES_LEFT_OPTION );
	return is_array( $left ) && isset( $left[ $product_id ] ) && release_fingerprint( $record ) !== ( $left[ $product_id ]['release'] ?? '' );
}

/**
 * The value that says a kind of decision was taken about this product and these files.
 *
 * @param string $kind       ACCEPTED_META or LISTED_META.
 * @param int    $book_id    Book.
 * @param int    $product_id Product.
 * @param array  $files      Files of the release.
 */
function release_mark( string $kind, int $book_id, int $product_id, array $files ): string {
	return hash_hmac( 'sha256', $kind, sale_proof( $book_id, $product_id, $files ) );
}

/**
 * Note a decision about a product on its book.
 *
 * @param string $kind       ACCEPTED_META or LISTED_META.
 * @param int    $book_id    Book.
 * @param int    $product_id Product.
 * @param array  $files      Files of the release.
 */
function mark_release( string $kind, int $book_id, int $product_id, array $files ): void {
	update_post_meta( $book_id, $kind . $product_id, release_mark( $kind, $book_id, $product_id, $files ) );
}

/**
 * Whether the book notes that decision for the files the product's release names.
 *
 * @param string $kind       ACCEPTED_META or LISTED_META.
 * @param int    $product_id Product.
 * @param mixed  $record     Release stored on the product.
 */
function release_marked( string $kind, int $product_id, $record ): bool {
	$book_id = is_array( $record ) ? ( $record['book'] ?? null ) : null;
	if ( ! is_int( $book_id ) ) {
		return false;
	}
	$mark = get_post_meta( $book_id, $kind . $product_id, true );
	try {
		return is_string( $mark ) && hash_equals( release_mark( $kind, $book_id, $product_id, release_files( $record ) ), $mark );
	} catch ( Import\Epub_Error ) {
		return false;
	}
}

/**
 * Note that a product PubliLeaf made has been on sale, so that it may go back as it was.
 *
 * @param int $product_id Product that just left the shop.
 */
function note_listed( int $product_id ): void {
	$record = get_post_meta( $product_id, RELEASE_META, true );
	if ( is_array( $record ) && sale_recorded( $product_id, $record ) ) {
		mark_release( LISTED_META, $record['book'], $product_id, release_files( $record ) );
	}
}

/**
 * A copy made in the shop sells what its original sells.
 *
 * Every way of copying passes here before the copy is saved, so the proof is written once
 * the copy has its ID.
 *
 * @param \WC_Product $duplicate The copy, not yet saved.
 * @param \WC_Product $source    The original.
 */
function record_duplicate_sale( \WC_Product $duplicate, \WC_Product $source ): void {
	$record = $source->get_meta( RELEASE_META );
	if ( awaits_file( $source->get_id(), $record ) ) {
		// Only the original gets the book's file. The copy is an ordinary product.
		strip_release( $duplicate );
		return;
	}
	if ( ! is_array( $record ) || ! sale_recorded( $source->get_id(), $record ) ) {
		return;
	}
	$accepted = release_marked( ACCEPTED_META, $source->get_id(), $record );
	$prove    = static function ( \WC_Product $saved ) use ( $duplicate, $record, $accepted, &$prove ): void {
		if ( $saved === $duplicate && $saved->get_id() ) {
			remove_action( 'woocommerce_after_product_object_save', $prove );
			// A copied variation has lost the release by now and gets no proof for it.
			if ( ! metadata_exists( 'post', $saved->get_id(), RELEASE_META ) ) {
				return;
			}
			record_sale( $record['book'], $saved->get_id(), release_files( $record ) );
			if ( $accepted ) {
				mark_release( ACCEPTED_META, $record['book'], $saved->get_id(), release_files( $record ) );
			}
		}
	};
	add_action( 'woocommerce_after_product_object_save', $prove );
}

/**
 * A product that is deleted for good takes its proof with it, so that nothing can return under its number.
 *
 * @param int      $post_id Post.
 * @param \WP_Post $post    The deleted post.
 */
function forget_sale( int $post_id, \WP_Post $post ): void {
	if ( ! in_array( $post->post_type, PRODUCT_TYPES, true ) ) {
		return;
	}
	foreach ( array( SALE_META, ACCEPTED_META, LISTED_META, WAITING_META ) as $key ) {
		delete_post_meta_by_key( $key . $post_id );
	}
	$left = get_option( SALES_LEFT_OPTION );
	if ( is_array( $left ) && isset( $left[ $post_id ] ) ) {
		unset( $left[ $post_id ] );
		update_option( SALES_LEFT_OPTION, $left, false );
	}
}

/**
 * Record once the products that earlier releases created.
 *
 * Those releases kept nothing on the book. The first requests after the update arrive
 * together, so one of them records while the others wait for it.
 */
function record_existing_sales(): void {
	record_once( SALES_RECORDED_OPTION, __NAMESPACE__ . '\\record_released_sales' );
}

/**
 * Carry over once what earlier releases noted on the products themselves, which the shop can
 * rewrite. A mark lets nothing be sold: that still takes the sale proof. It also covers products
 * that the recording above left out, for when someone records them by hand.
 */
function record_existing_marks(): void {
	if ( get_option( SALES_RECORDED_OPTION ) ) {
		record_once( MARKS_RECORDED_OPTION, __NAMESPACE__ . '\\record_released_marks' );
	}
}

/**
 * Note the decisions about the products that already exist.
 */
function record_released_marks(): void {
	global $wpdb;
	$ids = released_product_ids();
	if ( $wpdb->last_error ) {
		// Try again with the next request.
		return;
	}
	try {
		sale_key();
	} catch ( Import\Epub_Error ) {
		return;
	}
	$noted = array();
	foreach ( $ids as $id ) {
		$record = get_post_meta( $id, RELEASE_META, true );
		$book   = is_array( $record ) && is_int( $record['book'] ?? null ) ? get_post( $record['book'] ) : null;
		if ( ! $book || Catalogue\BOOK_TYPE !== $book->post_type ) {
			continue;
		}
		try {
			$files = release_files( $record );
		} catch ( Import\Epub_Error ) {
			continue;
		}
		$kinds = array_filter(
			array(
				ACCEPTED_META => ! empty( $record['accepted'] ),
				LISTED_META   => metadata_exists( 'post', $id, Catalogue\OFF_SALE_META ),
			)
		);
		foreach ( array_keys( $kinds ) as $kind ) {
			mark_release( $kind, $book->ID, $id, $files );
			$noted[] = array( $kind, $id, $record );
		}
	}
	// As with the sales, each mark is read back before the work counts as done.
	foreach ( $noted as list( $kind, $id, $record ) ) {
		wp_cache_delete( $record['book'], 'post_meta' );
		if ( ! release_marked( $kind, $id, $record ) ) {
			return;
		}
	}
	update_option( MARKS_RECORDED_OPTION, 1, true );
}

/**
 * Run a recording once, while the other first requests wait for it.
 *
 * @param string   $option Option that says it was done.
 * @param callable $record The recording, which sets the option when it succeeded.
 */
function record_once( string $option, callable $record ): void {
	global $wpdb;
	if ( get_option( $option ) ) {
		return;
	}
	$lock = 'publileaf_sales_' . md5( DB_NAME . '|' . $wpdb->prefix );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, 30 ) ) ) {
		return;
	}
	try {
		// Another request may have finished meanwhile; this request's option cache does not show it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $option ) ) ) {
			$record();
		} else {
			// A cache that still says otherwise would send every request through this lock.
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
	}
}

/**
 * Record the sales of books that were released or are listed.
 *
 * Only such a book has sales. Of its products, one counts when the book links to it, when
 * the book's author or someone who may edit every book created it, or when it sells only
 * files that such a product sells.
 */
function record_released_sales(): void {
	global $wpdb;
	$ids = released_product_ids();
	if ( $wpdb->last_error ) {
		// Try again with the next request.
		return;
	}
	try {
		sale_key();
	} catch ( Import\Epub_Error ) {
		return;
	}
	$released = array();
	$others   = array();
	$recorded = array();
	foreach ( $ids as $id ) {
		$record = get_post_meta( $id, RELEASE_META, true );
		$book   = is_array( $record ) && is_int( $record['book'] ?? null ) ? get_post( $record['book'] ) : null;
		if ( ! $book || Catalogue\BOOK_TYPE !== $book->post_type ) {
			continue;
		}
		$current = (int) get_post_meta( $book->ID, CURRENT_PRODUCT_META, true );
		if ( ! $current && ! Catalogue\public_listing( $book->ID ) ) {
			continue;
		}
		try {
			$files = release_files( $record );
		} catch ( Import\Epub_Error ) {
			continue;
		}
		if ( count( array_filter( array_column( $files, 'digest' ), 'is_string' ) ) !== count( $files ) ) {
			continue;
		}
		if ( $current === $id || created_by_seller( $book, (int) get_post_field( 'post_author', $id ) ) ) {
			record_sale( $book->ID, $id, $files );
			$recorded[ $id ]       = $book->ID;
			$released[ $book->ID ] = array_merge( $released[ $book->ID ] ?? array(), array_column( $files, 'digest' ) );
		} else {
			$others[ $id ] = array( $book->ID, $files );
		}
	}
	foreach ( $others as $id => list( $book_id, $files ) ) {
		if ( ! array_diff( array_column( $files, 'digest' ), $released[ $book_id ] ?? array() ) ) {
			record_sale( $book_id, $id, $files );
			$recorded[ $id ] = $book_id;
		}
	}
	// The note says that every proof counts, so each one is read back before it is written.
	wp_cache_delete( SALE_KEY_OPTION, 'options' );
	foreach ( $recorded as $id => $book_id ) {
		wp_cache_delete( $book_id, 'post_meta' );
		if ( ! sale_recorded( $id, get_post_meta( $id, RELEASE_META, true ) ) ) {
			return;
		}
	}
	// Only these may still be recorded by hand, and only as they are now: an earlier release
	// never sold a later product or later files. Whether their author entry allows the sale is
	// noted too, because a shop account can change the entry and accounts get deleted.
	$left = array();
	foreach ( array_diff( $ids, array_keys( $recorded ) ) as $id ) {
		$record      = get_post_meta( $id, RELEASE_META, true );
		$book        = is_array( $record ) && is_int( $record['book'] ?? null ) ? get_post( $record['book'] ) : null;
		$left[ $id ] = array(
			'release' => release_fingerprint( $record ),
			'seller'  => $book && created_by_seller( $book, (int) get_post_field( 'post_author', $id ) ),
		);
	}
	update_option( SALES_LEFT_OPTION, $left, false );
	update_option( SALES_RECORDED_OPTION, 1, true );
}

/**
 * The products that carry a release of a book, whatever their state.
 *
 * Read from the table itself: a query filter of another plugin must not shorten this list.
 */
function released_product_ids(): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT p.ID FROM $wpdb->posts p INNER JOIN $wpdb->postmeta m ON m.post_id = p.ID
			WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status IN ( 'draft', 'pending', 'publish', 'private', 'future', 'trash' )
			AND m.meta_key = %s",
			RELEASE_META
		)
	);
	return array_map( 'intval', $ids );
}

/**
 * Whether the book's author, or someone who may edit every book, created a product.
 *
 * @param \WP_Post $book    Book.
 * @param int      $creator Account that created the product.
 */
function created_by_seller( \WP_Post $book, int $creator ): bool {
	return (int) $book->post_author === $creator || user_can( $creator, Catalogue\EDIT_OTHERS_BOOKS );
}

/**
 * The digests that recorded products of a book sell.
 *
 * @param int $book_id Book.
 */
function sold_digests( int $book_id ): array {
	$digests = array();
	foreach ( released_product_ids() as $id ) {
		$record = get_post_meta( $id, RELEASE_META, true );
		if ( is_array( $record ) && ( $record['book'] ?? null ) === $book_id && sale_recorded( $id, $record ) ) {
			$digests = array_merge( $digests, array_column( release_files( $record ), 'digest' ) );
		}
	}
	return $digests;
}

/**
 * Record one product that the update did not record, on the word of an operator.
 *
 * Its files have to be there, and it has to be one the update would have recorded had the
 * book still been listed: it existed then with these files.
 *
 * @param int  $product_id Product.
 * @param bool $dry_run    Only report.
 * @param bool $later      The operator knows that the update did not see this product.
 * @throws Import\Epub_Error With a reason code when the product cannot be recorded.
 */
function record_sale_by_hand( int $product_id, bool $dry_run, bool $later = false ): array {
	global $wpdb;
	sale_key();
	$product = available() ? wc_get_product( $product_id ) : null;
	$record  = $product instanceof \WC_Product ? $product->get_meta( RELEASE_META ) : null;
	$book    = is_array( $record ) && is_int( $record['book'] ?? null ) ? get_post( $record['book'] ) : null;
	if ( ! $book || Catalogue\BOOK_TYPE !== $book->post_type ) {
		throw new Import\Epub_Error( 'not_a_book_product' );
	}
	$files   = release_files( $record );
	$current = Import\edition( $book->ID )['digest'] ?? '';
	// What the update saw of a product it left.
	$left    = (array) get_option( SALES_LEFT_OPTION, array() );
	$then    = $left[ $product_id ] ?? null;
	$creator = (int) get_post_field( 'post_author', $product_id );
	$shown   = array();
	foreach ( $files as $file ) {
		$path    = release_path( array( 'book' => $book->ID ) + $file, true );
		$shown[] = array(
			'format'                => $file['format'],
			'digest'                => $file['digest'],
			'current_edition'       => $current === $file['digest'],
			'approved_in_catalogue' => Catalogue\file_was_reviewed( $book->ID, $file['format'], $file['digest'] ),
			'stored'                => gmdate( 'Y-m-d', (int) filemtime( $path ) ),
		);
	}
	$result = 'already_recorded';
	if ( ! sale_recorded( $product_id, $record ) ) {
		// A proof on a book that no longer fits means the product was changed.
		if ( sale_proven( $product_id ) ) {
			throw new Import\Epub_Error( 'product_changed' );
		}
		// Not on the list: made later, or recorded by a build that kept no list. Only the
		// operator can know whether it was sold.
		if ( null !== $then ) {
			if ( release_fingerprint( $record ) !== ( $then['release'] ?? '' ) ) {
				throw new Import\Epub_Error( 'product_changed' );
			}
		} elseif ( ! $later ) {
			throw new Import\Epub_Error( 'made_after_update' );
		}
		$seller = $then['seller'] ?? created_by_seller( $book, $creator );
		if ( ! $seller && array_diff( array_column( $files, 'digest' ), sold_digests( $book->ID ) ) ) {
			throw new Import\Epub_Error( 'creator_cannot_sell' );
		}
		$result = 'would_record';
		if ( ! $dry_run ) {
			record_sale( $book->ID, $product_id, $files );
			$result = 'recorded';
		}
	}
	return array(
		'product' => $product_id,
		'book'    => $book->ID,
		'title'   => $book->post_title,
		'creator' => (string) get_the_author_meta( 'user_login', $creator ),
		'files'   => $shown,
		'result'  => $result,
	);
}

/**
 * The book products that may not sell, each with its orders and what stands in the way.
 */
function unrecorded_sales(): array {
	global $wpdb;
	$rows = array();
	foreach ( released_product_ids() as $id ) {
		$record = get_post_meta( $id, RELEASE_META, true );
		if ( ! is_array( $record ) || sale_recorded( $id, $record ) || awaits_file( $id, $record ) ) {
			continue;
		}
		try {
			$row = record_sale_by_hand( $id, true );
		} catch ( Import\Epub_Error $error ) {
			$row = array(
				'product' => $id,
				'title'   => get_the_title( $id ),
				'result'  => $error->getMessage(),
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row['orders'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT order_id ) FROM {$wpdb->prefix}woocommerce_downloadable_product_permissions WHERE product_id = %d", $id ) );
		$rows[]        = $row;
	}
	return $rows;
}

/**
 * Leave the file columns of a book product empty in a product export of anyone but an administrator.
 *
 * Empty columns leave the files of a product unchanged when the export is imported again.
 *
 * @param array       $row     Columns of one product.
 * @param \WC_Product $product Product.
 */
function export_row_without_private_files( array $row, \WC_Product $product ): array {
	if ( ! current_user_can( 'manage_options' ) && sells_private_files( $product ) ) {
		foreach ( array_keys( $row ) as $column ) {
			if ( str_starts_with( (string) $column, 'downloads:' ) ) {
				$row[ $column ] = '';
			}
		}
	}
	return $row;
}

/**
 * A product must not carry its release into an import.
 *
 * @param array $keys Meta keys the product export leaves out.
 */
function export_skip_release_keys( array $keys ): array {
	return array_merge( $keys, array( RELEASE_META, RELEASE_BOOK_META, RELEASE_DIGEST_META, CONVERTED_META ) );
}

/**
 * Keep releases and private paths out of the WordPress export.
 *
 * @param bool   $skip Whether the entry is left out already.
 * @param string $key  Meta key.
 * @param object $meta Meta row.
 */
function export_skip_private_meta( bool $skip, string $key, object $meta ): bool {
	return $skip || str_starts_with( $key, RELEASE_META ) || str_starts_with( $key, WAITING_META ) || names_release_file( (string) $meta->meta_value );
}

/**
 * Answer the shop interface without private paths and releases, except to administrators.
 *
 * @param mixed            $response Response.
 * @param \WP_REST_Server  $server   Server.
 * @param \WP_REST_Request $request  Request.
 */
function hide_private_files_in_rest( $response, \WP_REST_Server $server, \WP_REST_Request $request ) {
	if ( $response instanceof \WP_HTTP_Response && str_starts_with( strtolower( $request->get_route() ), '/wc' ) && ! current_user_can( 'manage_options' ) ) {
		$response->set_data( without_private_files( $response->get_data() ) );
	}
	return $response;
}

/**
 * The same data without private paths and releases.
 *
 * @param mixed $data Response data.
 */
function without_private_files( mixed $data ): mixed {
	if ( $data instanceof \JsonSerializable ) {
		$data = $data->jsonSerialize();
	}
	if ( is_string( $data ) ) {
		// A placeholder rather than nothing: saving it back is refused instead of removing the file.
		return names_release_file( $data ) ? HIDDEN_FILE : $data;
	}
	if ( ! is_array( $data ) && ! $data instanceof \stdClass ) {
		return $data;
	}
	$clean = array();
	foreach ( (array) $data as $key => $value ) {
		$value = without_private_files( $value );
		$meta  = is_array( $value ) ? ( $value['key'] ?? null ) : null;
		if ( is_string( $meta ) && str_starts_with( $meta, RELEASE_META ) ) {
			continue;
		}
		$clean[ $key ] = $value;
	}
	if ( is_object( $data ) ) {
		return (object) $clean;
	}
	return array_is_list( $data ) ? array_values( $clean ) : $clean;
}
