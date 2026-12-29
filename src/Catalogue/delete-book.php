<?php
/**
 * Removing a book together with its private files.
 *
 * Purchases come first: a book somebody bought can only be taken offline, so that the
 * paid downloads keep working.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Assistant;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const OFF_SALE_META = '_publileaf_off_sale';
// A checkout that started while the product was on sale may still be paid this long.
const OFF_SALE_WAIT = HOUR_IN_SECONDS;
// A gateway may confirm a payment after its order was cancelled.
const LATE_PAYMENT_DAYS = 7;

/**
 * Remember when a book product left the shop, whoever took it off.
 *
 * @param string   $to   New status.
 * @param string   $from Old status.
 * @param \WP_Post $post Post.
 */
function note_off_sale( string $to, string $from, \WP_Post $post ): void {
	if ( in_array( $post->post_type, Commerce\PRODUCT_TYPES, true ) && $to !== $from && in_array( $from, array( 'publish', 'future' ), true )
		&& metadata_exists( 'post', $post->ID, Commerce\RELEASE_BOOK_META ) ) {
		update_post_meta( $post->ID, OFF_SALE_META, time() );
		Commerce\note_listed( $post->ID );
	}
}

/**
 * A book whose product goes on sale is not archived any more, wherever that was done.
 *
 * @param int $product_id Saved product or variation.
 */
function restore_sold_book( int $product_id ): void {
	$ids    = array_merge(
		array( $product_id ),
		get_children(
			array(
				'post_parent' => $product_id,
				'post_type'   => 'product_variation',
				'post_status' => 'any',
				'fields'      => 'ids',
			)
		)
	);
	$folder = '#/site-' . get_current_blog_id() . '-book-(\d+)/#';
	foreach ( array_map( 'intval', $ids ) as $id ) {
		if ( ! on_sale( array( $id ) ) ) {
			continue;
		}
		// Only what a product delivers counts, as for archiving.
		$books = array();
		foreach ( (array) get_post_meta( $id, '_downloadable_files', true ) as $file ) {
			if ( preg_match( $folder, wp_normalize_path( (string) ( $file['file'] ?? '' ) ), $found ) ) {
				$books[] = (int) $found[1];
			}
		}
		foreach ( array_unique( array_filter( $books ) ) as $book_id ) {
			if ( BOOK_TYPE === get_post_type( $book_id ) ) {
				delete_post_meta( $book_id, ARCHIVED_META );
			}
		}
	}
}

/**
 * Notice a product that was published without the shop's own saving, such as by quick editing.
 *
 * @param string   $to   New status.
 * @param string   $from Old status.
 * @param \WP_Post $post Post.
 */
function note_on_sale( string $to, string $from, \WP_Post $post ): void {
	if ( $to !== $from && in_array( $to, array( 'publish', 'future' ), true )
		&& in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
		restore_sold_book( $post->ID );
	}
}

/**
 * The shop saves a new product's files after its status, so look again once all is saved.
 *
 * @param \WC_Data $saved Saved shop object.
 */
function note_saved_product( $saved ): void {
	if ( $saved instanceof \WC_Product ) {
		restore_sold_book( $saved->get_id() );
	}
}

/**
 * A copy of a book product is a new product, not the book's.
 *
 * @param \WC_Product $duplicate Copy before it is saved.
 */
function forget_book_on_copy( $duplicate ): void {
	// The copy still delivers the same file, so it keeps what consent and file checks depend on.
	foreach ( array( Commerce\RELEASE_BOOK_META, OFF_SALE_META ) as $key ) {
		$duplicate->delete_meta_data( $key );
	}
}

/**
 * Shop products that belong to a book or deliver one of its files.
 *
 * A product counts as the book's own only while every file it delivers is one of the book's;
 * a copy of it that sells something else is left alone.
 *
 * @param int $book_id Book.
 * @return array{own: int[], other: int[], marked: int[], adopted: int[], lost: int[]} Own products, other products using the
 *                                                       folder, every product made for the book, those
 *                                                       of the shop that only wait for its file, and those
 *                                                       that the book names without one of these.
 */
function book_products( int $book_id ): array {
	$folder = '/site-' . get_current_blog_id() . '-book-' . $book_id . '/';
	$query  = array(
		'post_type'      => array( 'product', 'product_variation' ),
		// Trashed products count too: they can be restored.
		'post_status'    => array_values( get_post_stati() ),
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'ASC',
	);
	// Runs only when a single book is about to be deleted or taken offline.
	// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	$marked = get_posts(
		$query + array(
			'meta_query' => array(
				array(
					'key'   => Commerce\RELEASE_BOOK_META,
					'value' => $book_id,
				),
			),
		)
	);
	$using  = get_posts(
		$query + array(
			'meta_query' => array(
				array(
					'key'     => '_downloadable_files',
					'value'   => $folder,
					'compare' => 'LIKE',
				),
			),
		)
	);
	// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	$marked = array_map( 'intval', $marked );
	$using  = array_map( 'intval', $using );
	// A product that waits delivers nothing. One that the shop had before goes back to it, the others go with the book.
	$waiting = Commerce\waiting_products( $book_id, array_values( get_post_stati() ) );
	$adopted = array_values( array_filter( $waiting, 'PubliLeaf\\Commerce\\was_adopted' ) );
	$own     = array_values(
		array_filter(
			array_diff( array_intersect( $using, $marked ), $waiting ),
			static function ( int $id ) use ( $folder ): bool {
				foreach ( (array) get_post_meta( $id, '_downloadable_files', true ) as $file ) {
					if ( ! str_contains( wp_normalize_path( (string) ( $file['file'] ?? '' ) ), $folder ) ) {
						return false;
					}
				}
				return true;
			}
		)
	);

	$own   = array_values( array_unique( array_merge( $own, array_diff( $waiting, $adopted ) ) ) );
	$other = array_values( array_diff( $using, $own, $adopted ) );
	$lost  = array_filter(
		array_diff( Commerce\noted_products( $book_id ), $own, $other, $adopted ),
		static function ( int $id ) use ( $book_id ): bool {
			$record = get_post_meta( $id, Commerce\RELEASE_META, true );
			// The product of another book that names it too is not this book's.
			$elsewhere = is_array( $record ) && ( $record['book'] ?? null ) !== $book_id
				&& ( Commerce\sale_recorded( $id, $record ) || Commerce\awaits_file( $id, $record ) );
			return ! $elsewhere && in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true );
		}
	);

	return array(
		'own'     => $own,
		'other'   => $other,
		'marked'  => $marked,
		'adopted' => $adopted,
		'lost'    => array_values( $lost ),
	);
}

/**
 * Products of a book that are sold as a preorder, but not as its own ones: they deliver none of its files yet or no more.
 *
 * @param int                                                                         $book_id  Book.
 * @param array{own: int[], other: int[], marked: int[], adopted: int[], lost: int[]} $products Result of book_products().
 * @return int[]
 */
function preordered_products( int $book_id, array $products ): array {
	if ( ! Commerce\preorder_book( $book_id ) ) {
		return array();
	}
	return array_values(
		array_filter(
			array_diff( $products['marked'], $products['own'], $products['other'] ),
			static function ( int $id ) use ( $book_id ): bool {
				$record = get_post_meta( $id, Commerce\RELEASE_META, true );
				return is_array( $record ) && ( $record['book'] ?? null ) === $book_id;
			}
		)
	);
}

/**
 * Whether one of the products can be bought now or goes on sale by itself.
 *
 * @param int[] $product_ids Products.
 */
function on_sale( array $product_ids ): bool {
	$live = static fn( int $id ): bool => in_array( get_post_status( $id ), array( 'publish', 'future' ), true );
	return (bool) array_filter(
		$product_ids,
		static function ( int $id ) use ( $live ): bool {
			$parent = (int) wp_get_post_parent_id( $id );
			return $live( $id ) && ( 'product_variation' !== get_post_type( $id ) || ! $parent || $live( $parent ) );
		}
	);
}

/**
 * Whether an order or a download permission refers to a product.
 *
 * Every order counts, whatever its state: a failed one can still be paid. Only cancelled
 * orders and abandoned checkouts left untouched for a week do not.
 *
 * @param int $product_id Product or variation.
 */
function product_sold( int $product_id ): bool {
	global $wpdb;
	// WooCommerce offers no lookup of orders by product; the answer must not be cached.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$permissions = $wpdb->get_var(
		$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_downloadable_product_permissions WHERE product_id = %d", $product_id )
	);
	$orders      = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT items.order_id FROM {$wpdb->prefix}woocommerce_order_items AS items
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS meta ON meta.order_item_id = items.order_item_id
			WHERE meta.meta_key IN ( '_product_id', '_variation_id' ) AND meta.meta_value = %s",
			(string) $product_id
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
	if ( null === $permissions || $wpdb->last_error ) {
		// An unreadable shop must never look like a book nobody bought.
		return true;
	}
	if ( (int) $permissions > 0 ) {
		return true;
	}
	foreach ( $orders as $order_id ) {
		$order = wc_get_order( (int) $order_id );
		// An order that cannot be read must not look like no order.
		if ( ! $order || ! $order->has_status( array( 'cancelled', 'checkout-draft' ) ) ) {
			return true;
		}
		$changed = $order->get_date_modified() ?? $order->get_date_created();
		if ( ! $changed || $changed->getTimestamp() > time() - LATE_PAYMENT_DAYS * DAY_IN_SECONDS ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether anything of the book is approved for the public.
 *
 * @param int $book_id Book.
 */
function book_is_public( int $book_id ): bool {
	foreach ( array( PUBLIC_LISTING_META, PUBLIC_COVER_META, PUBLIC_SAMPLE_META ) as $key ) {
		if ( metadata_exists( 'post', $book_id, $key ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Why the current user cannot delete a book, or an empty string.
 *
 * @param int                                                                         $book_id  Editable book.
 * @param array{own: int[], other: int[], marked: int[], adopted: int[], lost: int[]} $products Result of book_products().
 * @return string '' or a reason code.
 */
function deletion_blocker( int $book_id, array $products ): string {
	// Somebody paid for it, although its product is gone.
	if ( Commerce\stranded_preorders( $book_id ) ) {
		return 'sold';
	}
	$known = array_unique( array_merge( $products['marked'], $products['other'], $products['lost'] ) );
	if ( $known ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return 'shop_unavailable';
		}
		$sold = array_filter( $known, __NAMESPACE__ . '\\product_sold' );
		if ( array_diff( $sold, $products['adopted'] ) ) {
			return 'sold';
		}
		if ( $sold ) {
			return 'give_back';
		}
		foreach ( $products['adopted'] as $id ) {
			try {
				$product = wc_get_product( $id );
				if ( $product ) {
					Commerce\require_product_right( $product );
				}
			} catch ( Import\Epub_Error ) {
				return 'shop_right';
			}
		}
		if ( $products['other'] ) {
			return 'used_elsewhere';
		}
		foreach ( $products['own'] as $id ) {
			if ( ! Commerce\can_manage() || ! current_user_can( 'delete_post', $id ) ) {
				return 'shop_right';
			}
		}
		$ours = array_merge( $products['own'], $products['lost'] );
		if ( on_sale( $ours ) ) {
			return 'on_sale';
		}
		foreach ( $ours as $id ) {
			if ( (int) get_post_meta( $id, OFF_SALE_META, true ) > time() - OFF_SALE_WAIT ) {
				return 'recently_on_sale';
			}
		}
	}
	// Files go for good only once someone has said that the folder is used by this website alone.
	$root = Storage\verified_directory();
	if ( null !== $root && 'unconfirmed' === Storage\owner_state( $root )
		&& Storage\holds_files( $root . '/site-' . get_current_blog_id() . '-book-' . $book_id ) ) {
		return 'storage_unconfirmed';
	}
	return book_is_public( $book_id ) && ! current_user_can( PUBLISH_BOOKS ) ? 'publish_right' : '';
}

/**
 * Remove every public approval of a book.
 *
 * @param int $book_id Book.
 * @throws Import\Epub_Error When something stayed public.
 */
function withdraw_approvals( int $book_id ): void {
	foreach ( array( PUBLIC_SAMPLE_META, PUBLIC_COVER_META, PUBLIC_LISTING_META, REVIEWED_FILES_META ) as $key ) {
		delete_post_meta( $book_id, $key );
	}
	if ( book_is_public( $book_id ) ) {
		throw new Import\Epub_Error( 'still_public' );
	}
}

/**
 * Remove the pictures that were made for visitors from the approved cover and sample.
 *
 * @param int $book_id Book.
 */
function remove_derived_pictures( int $book_id ): void {
	try {
		$directory = Import\edition_directory( $book_id );
		if ( is_dir( $directory ) && 'foreign' !== Storage\owner_state( dirname( $directory ) ) ) {
			Import\with_edition_lock( $book_id, static fn( string $pending_directory ) => Import\remove_pending_samples( $pending_directory ), false );
			remove_sample_images( $directory );
			remove_cover_sizes( $directory );
		}
	} catch ( Import\Epub_Error | \RuntimeException ) {
		// Nobody can ask for them any more; the book goes offline without the private folder too.
		return;
	}
}

/**
 * Withdraw everything public of a book and stop its sale. Files and earlier purchases stay.
 *
 * The website comes first: it is withdrawn even when the shop cannot be changed.
 *
 * @param int $book_id Book.
 * @throws Import\Epub_Error When the user may not, or something stayed public or on sale.
 */
function take_book_offline( int $book_id ): void {
	if ( ! editable_draft( $book_id ) || ! current_user_can( PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'publish_right' );
	}
	// Asked before: without a public entry nothing tells whether the assistant's copy was behind it.
	$older = (bool) Assistant\earlier_details( $book_id );
	// At once, without waiting for an upload or export that holds the lock.
	withdraw_approvals( $book_id );

	$stop_sale = static function () use ( $book_id ): void {
		// Something may have been approved again while waiting for the lock.
		withdraw_approvals( $book_id );
		remove_derived_pictures( $book_id );
		$products = book_products( $book_id );
		$ours     = array_merge( $products['own'], $products['lost'], preordered_products( $book_id, $products ) );
		foreach ( $ours as $id ) {
			if ( ! on_sale( array( $id ) ) || ! function_exists( 'wc_get_product' ) || ! Commerce\can_manage()
				|| ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			try {
				$product = wc_get_product( $id );
				$product->set_status( 'draft' );
				$product->save();
				note_history( $book_id, 'sale_off' );
			} catch ( \Throwable ) {
				// The check below reports what is still on sale.
				continue;
			}
		}
		$all = array_merge( $ours, $products['other'] );
		array_map( 'clean_post_cache', $all );
		if ( on_sale( $all ) ) {
			throw new Import\Epub_Error( 'still_on_sale' );
		}
	};
	// The sale comes before the assistant's notes, so that a failing note cannot keep it on.
	$finish = static function () use ( $book_id, $stop_sale, $older ): void {
		try {
			$stop_sale();
		} finally {
			remember_offline( $book_id, $older );
		}
	};
	// The lock keeps a product or a picture from being published meanwhile.
	if ( null === Storage\writable_directory() ) {
		$finish();
		return;
	}
	try {
		// A publication holds the book for a moment, so its end is waited for.
		for ( $tries = 1; ; ++$tries ) {
			try {
				Import\with_edition_lock( $book_id, $finish );
				return;
			} catch ( Import\Epub_Error $error ) {
				if ( 'upload_busy' !== $error->getMessage() || 20 === $tries ) {
					throw $error;
				}
				usleep( 250000 );
			}
		}
	} catch ( Import\Epub_Error $error ) {
		if ( in_array( $error->getMessage(), array( 'storage_unavailable', 'storage_foreign' ), true ) ) {
			// Nobody can hold the lock of a folder that cannot be used.
			$finish();
			return;
		}
		if ( 'upload_busy' !== $error->getMessage() ) {
			throw $error;
		}
		// What the other action saved while this request waited must not be written back over.
		clean_post_cache( $book_id );
		// The other action may still publish something. What fails here is reported as it is.
		try {
			$finish();
		} catch ( Import\Epub_Error $still ) {
			if ( 'still_on_sale' !== $still->getMessage() ) {
				throw $still;
			}
			throw new Import\Epub_Error( 'offline_unconfirmed_on_sale' );
		}
		throw new Import\Epub_Error( 'offline_unconfirmed' );
	}
}

/**
 * The assistant must not offer to put it all back with one click, nor keep the book waiting.
 *
 * @param int  $book_id Book, with its edition lock held where there is storage.
 * @param bool $older   Whether the assistant's entries may be older than the withdrawn page.
 */
function remember_offline( int $book_id, bool $older ): void {
	try {
		foreach ( array( 'page', 'cover', 'sample' ) as $part ) {
			Assistant\remember_declined( $book_id, $part, $older && 'page' === $part );
		}
		wp_cache_delete( $book_id, 'post_meta' );
		Assistant\store_progress( $book_id, array_diff_key( Assistant\progress( $book_id ), array_fill_keys( array( 'requested', 'returned' ), true ) ) );
	} catch ( \Throwable ) {
		// The book is offline whether or not this note can be kept.
		return;
	}
}

/**
 * Remove everything in a private book directory except its lock and mark, without following links.
 *
 * @param string $directory Directory inside verified private storage.
 * @param string $last      File to remove only when everything else is gone.
 */
function empty_book_directory( string $directory, string $last = '' ): bool {
	Import\remove_pending_samples( $directory );
	// A failed removal shows in the listing afterwards.
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	try {
		$entries = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $entries as $entry ) {
			if ( $directory . '/.lock' === $entry->getPathname() || $directory . '/.owner' === $entry->getPathname()
				|| $last === $entry->getPathname() ) {
				continue;
			}
			if ( $entry->isDir() && ! $entry->isLink() ) {
				@rmdir( $entry->getPathname() );
			} else {
				@unlink( $entry->getPathname() );
			}
		}
		$left = array_diff( (array) scandir( $directory ), array( '.', '..', '.lock', '.owner' ) );
		if ( '' !== $last && array( basename( $last ) ) === array_values( $left ) ) {
			return @unlink( $last );
		}
		return ! $left;
	} catch ( \UnexpectedValueException ) {
		return false;
	}
	// phpcs:enable
}

/**
 * Whether a book without an edition had a folder that still holds something, such as a picture
 * from the shop, or that cannot be looked at now. A private folder that is gone holds nothing.
 *
 * @param int $book_id Book.
 */
function may_leave_files( int $book_id ): bool {
	if ( '' === (string) get_post_meta( $book_id, Import\FOLDER_META, true ) ) {
		return false;
	}
	$root = untrailingslashit( Storage\configured_folder() );
	return '' === $root || ( is_dir( $root ) && ! is_readable( $root ) ) || Storage\holds_files( $root . '/site-' . get_current_blog_id() . '-book-' . $book_id );
}

/**
 * Delete a book for good: public approvals, unsold shop products, private files and the draft.
 *
 * @param int $book_id Book.
 * @throws Import\Epub_Error With the reason that kept the book.
 */
function delete_book( int $book_id ): void {
	if ( ! editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}

	$delete = static function ( ?string $directory ) use ( $book_id ): void {
		$products = book_products( $book_id );
		$blocker  = deletion_blocker( $book_id, $products );
		if ( '' !== $blocker ) {
			// An internal code, turned into a translated sentence where it is shown.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new Import\Epub_Error( $blocker );
		}
		// Nothing stays public, even if a later step fails.
		withdraw_approvals( $book_id );
		foreach ( $products['adopted'] as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				Commerce\detach_product( $book_id, $product );
			}
		}
		foreach ( $products['own'] as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$product->delete( true );
			}
			if ( get_post( $id ) ) {
				throw new Import\Epub_Error( 'not_deleted' );
			}
		}
		// The selected file goes last: it shows that the folder is this book's, also for a second try.
		$record   = Import\edition( $book_id );
		$selected = null !== $directory && $record ? $directory . '/' . ( $record['digest'] ?? '' ) . '.' . ( $record['format'] ?? 'epub' ) : '';
		if ( null !== $directory && ! empty_book_directory( $directory, $selected ) ) {
			// Someone may have approved it again in the meantime.
			withdraw_approvals( $book_id );
			throw new Import\Epub_Error( 'files_not_removed' );
		}
		// The lock stays until the draft is gone, so no upload can start in between.
		if ( ! wp_delete_post( $book_id, true ) ) {
			throw new Import\Epub_Error( 'not_deleted' );
		}
		if ( null !== $directory ) {
			// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
			@unlink( $directory . '/.owner' );
			@unlink( $directory . '/.lock' );
			@rmdir( $directory );
			// phpcs:enable
		}
	};

	// A draft that never received a file can go even where private storage is not set up.
	if ( null === Storage\writable_directory() ) {
		if ( Import\edition( $book_id ) || may_leave_files( $book_id ) ) {
			throw new Import\Epub_Error( null === Storage\verified_directory() ? 'storage_unavailable' : 'storage_elsewhere' );
		}
		$delete( null );
		return;
	}
	try {
		Import\with_edition_lock( $book_id, $delete );
	} catch ( Import\Epub_Error $error ) {
		// The folder of this number holds files that are not this book's. A draft that never had a
		// file goes and leaves them. A book that had one stays until someone has looked at the folder,
		// so that no file of it is left behind unnoticed.
		if ( 'storage_foreign' !== $error->getMessage() || Import\edition( $book_id ) ) {
			throw $error;
		}
		$delete( null );
	}
}
