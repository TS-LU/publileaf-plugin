<?php
/**
 * Shop products that exist before their book file does.
 *
 * Such a product names its book and no file, so every check for a sale refuses it. A signed note
 * on the book says that it may get its files once. After that it is a book product like any other,
 * and its files never change.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

const WAITING_META = '_publileaf_waiting_';

/**
 * Whether a product still waits for its file.
 *
 * @param int   $product_id Product.
 * @param mixed $record     Release stored on the product.
 */
function awaits_file( int $product_id, $record ): bool {
	$book_id = is_array( $record ) ? ( $record['book'] ?? null ) : null;
	// A proof says that it had its files, whatever its record says now.
	if ( ! is_int( $book_id ) || $book_id < 1 || metadata_exists( 'post', $book_id, SALE_META . $product_id ) ) {
		return false;
	}
	$note = get_post_meta( $book_id, WAITING_META . $product_id, true );
	return is_string( $note ) && '' !== $note && hash_equals( release_mark( WAITING_META, $book_id, $product_id, array() ), $note );
}

/**
 * All products of a book that wait for their file, the newest first.
 *
 * @param int      $book_id  Book.
 * @param string[] $statuses Statuses to look in.
 * @return int[]
 */
function waiting_products( int $book_id, array $statuses = array( 'draft', 'pending', 'publish', 'private', 'future' ) ): array {
	$ids = get_posts(
		array(
			'post_type'      => PRODUCT_TYPES,
			'post_status'    => $statuses,
			'posts_per_page' => 50,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'DESC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_key'       => RELEASE_BOOK_META,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'     => $book_id,
		)
	);
	return array_values(
		array_filter(
			array_map( 'intval', $ids ),
			static function ( int $id ) use ( $book_id ): bool {
				$record = get_post_meta( $id, RELEASE_META, true );
				return is_array( $record ) && ( $record['book'] ?? null ) === $book_id && awaits_file( $id, $record );
			}
		)
	);
}

/**
 * The product of a book that waits for its file, or null.
 *
 * @param int $book_id Book.
 */
function waiting_product( int $book_id ): ?\WC_Product {
	$ids     = available() ? waiting_products( $book_id ) : array();
	$product = $ids ? wc_get_product( $ids[0] ) : null;
	return $product instanceof \WC_Product ? $product : null;
}

/**
 * Whether a product was in the shop before PubliLeaf took it over.
 *
 * @param int $product_id Product.
 */
function was_adopted( int $product_id ): bool {
	$record = get_post_meta( $product_id, RELEASE_META, true );
	return is_array( $record ) && ! empty( $record['adopted'] );
}

/**
 * The connected shop product, if it can become the product of its book.
 *
 * @param int $book_id Book.
 * @throws Import\Epub_Error 'product_missing', 'product_not_simple', 'product_shipped', 'product_has_files',
 *                           'product_linked' or 'product_had_files'.
 */
function adoptable_product( int $book_id ): \WC_Product {
	$id      = (int) get_post_meta( $book_id, LINKED_META, true );
	$product = $id ? wc_get_product( $id ) : null;
	if ( ! $product instanceof \WC_Product || 'trash' === $product->get_status() ) {
		throw new Import\Epub_Error( 'product_missing' );
	}
	if ( ! sellable_shape( $product ) ) {
		throw new Import\Epub_Error( 'product_not_simple' );
	}
	if ( ! $product->is_virtual() ) {
		throw new Import\Epub_Error( 'product_shipped' );
	}
	// Its buyers have a right to exactly these files.
	if ( $product->get_downloads() ) {
		throw new Import\Epub_Error( 'product_has_files' );
	}
	$record = $product->get_meta( RELEASE_META );
	// A record without files for this very book is left by a request that stopped half way.
	if ( $record && ( ! is_array( $record ) || ( $record['book'] ?? null ) !== $book_id || array() !== ( $record['files'] ?? null ) ) ) {
		throw new Import\Epub_Error( 'product_linked' );
	}
	if ( sale_proven( $id ) || release_changed( $id ) ) {
		throw new Import\Epub_Error( 'product_had_files' );
	}
	return $product;
}

/**
 * Whether the current user may change this product, and what is on sale only with that right.
 *
 * @param \WC_Product $product Product.
 * @throws Import\Epub_Error 'forbidden'.
 */
function require_product_right( \WC_Product $product ): void {
	// phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
	if ( ! can_manage() || ! can_edit_product( $product->get_id() )
		|| ( in_array( shop_status( $product ), array( 'publish', 'future' ), true ) && ! current_user_can( 'publish_products' ) ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	// phpcs:enable WordPress.WP.Capabilities.Unknown
}

/**
 * What a product without files says about itself.
 *
 * @param int    $book_id Book.
 * @param string $title   Title for the name of the later file.
 * @param bool   $adopted Whether the product existed before.
 */
function waiting_record( int $book_id, string $title, bool $adopted ): array {
	$name = substr( sanitize_title( $title ), 0, 100 );
	return array(
		'book'     => $book_id,
		'filename' => '' === $name ? 'publileaf-book' : $name,
		'files'    => array(),
		'adopted'  => $adopted,
	);
}

/**
 * Let the book page lead to this product, unless it leads to one that has its files. That one
 * may be off sale only for a while.
 *
 * @param int $book_id    Book.
 * @param int $product_id Product.
 */
function prefer_product( int $book_id, int $product_id ): void {
	$current = (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true );
	$record  = $current && $current !== $product_id && 'trash' !== get_post_status( $current ) ? get_post_meta( $current, RELEASE_META, true ) : null;
	if ( ! is_array( $record ) || ! sale_recorded( $current, $record ) ) {
		update_post_meta( $book_id, CURRENT_PRODUCT_META, $product_id );
	}
}

/**
 * Make a product draft for a book whose file is not finished.
 *
 * @param int    $book_id Book.
 * @param string $price   Price as typed, or an empty string.
 * @return int Product.
 * @throws Import\Epub_Error 'forbidden', 'listing_required', 'invalid_price', 'product_linked' or 'product_waits'.
 */
function prepare_product( int $book_id, string $price ): int {
	if ( ! can_manage() || ! Catalogue\editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$price = read_price( $price );
	if ( null === $price ) {
		throw new Import\Epub_Error( 'invalid_price' );
	}
	return Import\with_edition_lock(
		$book_id,
		static function () use ( $book_id, $price ): int {
			$listing = Catalogue\public_listing( $book_id );
			if ( ! $listing ) {
				throw new Import\Epub_Error( 'listing_required' );
			}
			if ( metadata_exists( 'post', $book_id, LINKED_META ) ) {
				throw new Import\Epub_Error( 'product_linked' );
			}
			if ( waiting_product( $book_id ) ) {
				throw new Import\Epub_Error( 'product_waits' );
			}
			sale_key();
			$product = new \WC_Product_Simple();
			$product->set_name( shop_text( $listing['title'] ) );
			$product->set_short_description( shop_text( $listing['summary'] ) );
			$product->set_status( 'draft' );
			$product->set_virtual( true );
			apply_sale_settings( $product, array( 'price' => $price ) );
			$product->update_meta_data( RELEASE_META, waiting_record( $book_id, $listing['title'], false ) );
			$product->update_meta_data( RELEASE_BOOK_META, $book_id );
			// The note comes before the record, so that a request that stops leaves nothing half made.
			$note = static function ( int $id ) use ( $book_id, &$note ): void {
				remove_action( 'save_post_product', $note );
				mark_release( WAITING_META, $book_id, $id, array() );
			};
			add_action( 'save_post_product', $note );
			try {
				$id = $product->save();
			} finally {
				remove_action( 'save_post_product', $note );
			}
			if ( ! $id ) {
				throw new Import\Epub_Error( 'product_not_ready' );
			}
			prefer_product( $book_id, $id );
			return $id;
		}
	);
}

/**
 * Turn the connected shop product into the product of the book. Its name, price, categories,
 * texts and address stay. Until it has its file, nobody can buy it.
 *
 * @param int $book_id Book.
 * @return int Product.
 * @throws Import\Epub_Error Reasons of adoptable_product(), 'forbidden', 'publish_right' or 'product_waits'.
 */
function adopt_product( int $book_id ): int {
	if ( ! can_import() || ! Catalogue\editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	if ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'publish_right' );
	}
	return Import\with_edition_lock(
		$book_id,
		static fn(): int => with_shop_lock(
			static function () use ( $book_id ): int {
				wp_cache_delete( $book_id, 'post_meta' );
				$product = adoptable_product( $book_id );
				$id      = $product->get_id();
				require_product_right( $product );
				$waiting = waiting_product( $book_id );
				if ( $waiting && $waiting->get_id() !== $id ) {
					throw new Import\Epub_Error( 'product_waits' );
				}
				// The note comes first and the connection goes last, so that a request that stops can be repeated.
				mark_release( WAITING_META, $book_id, $id, array() );
				$product->update_meta_data( RELEASE_META, waiting_record( $book_id, $product->get_name(), true ) + array( 'downloadable' => $product->is_downloadable() ) );
				$product->update_meta_data( RELEASE_BOOK_META, $book_id );
				$product->save();
				prefer_product( $book_id, $id );
				delete_post_meta( $book_id, LINKED_META );
				return $id;
			}
		)
	);
}

/**
 * Give a product back that was taken over and has no file yet. It is again what it was before.
 *
 * @param int $book_id Book.
 * @throws Import\Epub_Error 'forbidden', 'publish_right', 'preorder_offered', 'preorders_open' or 'not_waiting'.
 */
function let_go_product( int $book_id ): void {
	if ( ! can_import() || ! Catalogue\editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	if ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'publish_right' );
	}
	Import\with_edition_lock(
		$book_id,
		static function () use ( $book_id ): void {
			$product = waiting_product( $book_id );
			if ( ! $product || empty( $product->get_meta( RELEASE_META )['adopted'] ) ) {
				throw new Import\Epub_Error( 'not_waiting' );
			}
			if ( preorder_book( $book_id ) ) {
				throw new Import\Epub_Error( 'preorder_offered' );
			}
			if ( open_preorders( array( $product->get_id() ), false ) ) {
				throw new Import\Epub_Error( 'preorders_open' );
			}
			require_product_right( $product );
			detach_product( $book_id, $product );
		}
	);
}

/**
 * Take away what a product that waits got from PubliLeaf, also files a request that stopped left.
 *
 * @param \WC_Product $product Product, not saved here.
 */
function strip_release( \WC_Product $product ): void {
	$record    = (array) $product->get_meta( RELEASE_META );
	$downloads = $product->get_downloads();
	$product->set_downloads( array_filter( $downloads, static fn( $download ): bool => ! private_file( (string) $download->get_file() ) ) );
	$product->set_downloadable( ! empty( $record['downloadable'] ) );
	foreach ( array( RELEASE_META, RELEASE_BOOK_META, RELEASE_DIGEST_META, CONVERTED_META ) as $key ) {
		$product->delete_meta_data( $key );
	}
}

/**
 * Turn a product that waits into the connected shop product again.
 *
 * @param int         $book_id Book.
 * @param \WC_Product $product Product that waits.
 */
function detach_product( int $book_id, \WC_Product $product ): void {
	// Connected first: a request that stops leaves a product that can be taken over again.
	add_post_meta( $book_id, LINKED_META, $product->get_id(), true );
	strip_release( $product );
	$product->save();
	delete_post_meta( $book_id, CURRENT_PRODUCT_META, $product->get_id() );
	delete_post_meta( $book_id, WAITING_META . $product->get_id() );
}

/**
 * A product that was taken over outlives its book as the shop product it was.
 *
 * @param int $post_id Post that is about to be deleted.
 */
function return_adopted_product( int $post_id ): void {
	if ( Catalogue\BOOK_TYPE !== get_post_type( $post_id ) || ! available() ) {
		return;
	}
	foreach ( array_filter( waiting_products( $post_id, array_values( get_post_stati() ) ), __NAMESPACE__ . '\\was_adopted' ) as $id ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			detach_product( $post_id, $product );
		}
	}
}

/**
 * Put the current file, and further ones if chosen, into the product that waits for it. A product
 * that is published is on sale from then on. This works once.
 *
 * @param int    $book_id    Book.
 * @param int    $product_id Product.
 * @param string $expected   Digest of the current file as the person was shown it.
 * @param array  $additional Digests of further files, by format.
 * @param bool   $confirmed  The person wants to sell a file that nobody checked.
 * @return int Product.
 * @throws Import\Epub_Error 'forbidden', 'publish_right', 'edition_changed', 'listing_required', 'product_conflict', 'file_sold',
 *                           'product_has_files', 'price_missing', 'file_unchecked', 'failed' and reasons of release_path().
 */
function give_file( int $book_id, int $product_id, string $expected, array $additional = array(), bool $confirmed = false ): int {
	if ( ! can_manage() || ! Catalogue\editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	return Import\with_edition_lock(
		$book_id,
		static function () use ( $book_id, $product_id, $expected, $additional, $confirmed ): int {
			wp_cache_delete( $book_id, 'post_meta' );
			$edition = Import\edition( $book_id );
			if ( ( $edition['digest'] ?? null ) !== $expected ) {
				throw new Import\Epub_Error( 'edition_changed' );
			}
			$listing = Catalogue\public_listing( $book_id );
			if ( ! $listing ) {
				throw new Import\Epub_Error( 'listing_required' );
			}
			require_store_settings();
			$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
			$record  = $product instanceof \WC_Product ? $product->get_meta( RELEASE_META ) : null;
			if ( ! is_array( $record ) || ( $record['book'] ?? null ) !== $book_id || ! sellable_shape( $product ) ) {
				throw new Import\Epub_Error( 'product_conflict' );
			}
			require_product_right( $product );
			if ( sale_recorded( $product_id, $record ) ) {
				// An earlier request got as far as the proof. The files are fixed since then.
				delete_post_meta( $book_id, WAITING_META . $product_id );
				if ( in_array( $expected, array_column( release_files( $record ), 'digest' ), true ) ) {
					return $product_id;
				}
				throw new Import\Epub_Error( 'product_conflict' );
			}
			if ( ! awaits_file( $product_id, $record ) ) {
				throw new Import\Epub_Error( 'product_conflict' );
			}
			foreach ( $product->get_downloads() as $download ) {
				// Files somebody added in the shop stay theirs. Ours come from a request that stopped.
				if ( ! private_file( (string) $download->get_file() ) ) {
					throw new Import\Epub_Error( 'product_has_files' );
				}
			}
			$live = in_array( shop_status( $product ), array( 'publish', 'future' ), true );
			// The product is on sale with its file, and the public page of the book shows it.
			if ( $live && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
				throw new Import\Epub_Error( 'publish_right' );
			}
			if ( $live && ( '' === $product->get_price() || (float) $product->get_price() < 0 ) ) {
				throw new Import\Epub_Error( 'price_missing' );
			}
			$assets = selected_release( $book_id, $edition, $additional );
			$key    = release_key( $assets );
			$other  = linked_product( $book_id, $key );
			if ( $other && $other->get_id() !== $product_id ) {
				throw new Import\Epub_Error( 'file_sold' );
			}
			list( $files, $downloads ) = release_downloads( $book_id, $listing['title'], $assets );
			$unchecked                 = has_unchecked_files( $book_id, $files );
			if ( $unchecked && ! $confirmed ) {
				throw new Import\Epub_Error( 'file_unchecked' );
			}
			$record['files'] = $files;
			$product->set_virtual( true );
			$product->set_downloadable( true );
			$product->set_downloads( $downloads );
			$product->update_meta_data( RELEASE_META, $record );
			$product->update_meta_data( RELEASE_DIGEST_META, $key );
			$product->save();
			if ( $unchecked ) {
				mark_release( ACCEPTED_META, $book_id, $product_id, $files );
			}
			// Without the proof nothing is sold, so it comes after everything else.
			record_sale( $book_id, $product_id, $files );
			wp_cache_delete( $book_id, 'post_meta' );
			if ( ! sale_recorded( $product_id, $record ) ) {
				// Still waiting, so the same step can be repeated.
				throw new Import\Epub_Error( 'failed' );
			}
			delete_post_meta( $book_id, WAITING_META . $product_id );
			// Left when taking the product over stopped at its last step.
			delete_post_meta( $book_id, LINKED_META, $product_id );
			if ( 'publish' === shop_status( $product ) ) {
				update_post_meta( $book_id, CURRENT_PRODUCT_META, $product_id );
			} else {
				prefer_product( $book_id, $product_id );
			}
			plan_delivery();
			return $product_id;
		}
	);
}
