<?php
/**
 * Sell the current file of a book in one go: product, price, limits and publication.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * A typed price as the shop stores it, an empty string for no price, or null when it is unclear.
 *
 * A comma and a point both separate the cents, whatever the shop is set to. Anything that could
 * also mean thousands is refused, because a guess could sell the book for a hundredfold.
 *
 * @param mixed $typed Entered price.
 */
function read_price( mixed $typed ): ?string {
	$typed = is_string( $typed ) ? trim( $typed ) : '';
	if ( '' === $typed ) {
		return '';
	}
	$decimals = wc_get_price_decimals();
	$cents    = $decimals > 0 ? '(?:[.,][0-9]{1,' . $decimals . '})?' : '';
	return preg_match( '/\A[0-9]{1,7}' . $cents . '\z/', $typed ) ? str_replace( ',', '.', $typed ) : null;
}

/**
 * The product that sells this file: the one the book page leads to, otherwise the newest.
 *
 * @param int    $book_id Book.
 * @param string $digest  Digest of the file.
 */
function edition_product( int $book_id, string $digest ): ?\WC_Product {
	$ids = get_posts(
		array(
			'post_type'      => PRODUCT_TYPES,
			'post_status'    => array( 'draft', 'pending', 'publish', 'private', 'future' ),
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
	$current = (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true );
	if ( in_array( $current, $ids, true ) ) {
		$ids = array_unique( array( $current, ...$ids ) );
	}
	foreach ( $ids as $id ) {
		// WooCommerce writes the version last. Without it the product is unfinished, and save_product() completes it.
		$product = metadata_exists( 'post', $id, '_product_version' ) ? wc_get_product( $id ) : null;
		if ( ! $product instanceof \WC_Product || ! can_edit_product( $id ) || sold_before_variations( $product ) ) {
			continue;
		}
		try {
			$record = (array) $product->get_meta( RELEASE_META );
			if ( ( $record['book'] ?? null ) === $book_id && ! awaits_file( $id, $record ) && in_array( $digest, array_column( release_files( $record ), 'digest' ), true ) ) {
				return $product;
			}
		} catch ( Import\Epub_Error ) {
			continue;
		}
	}
	return null;
}

/**
 * Set the regular price. A discount that is no longer below it ends.
 *
 * @param \WC_Product $product Book product.
 * @param string      $price   Price from read_price().
 */
function apply_price( \WC_Product $product, string $price ): void {
	$product->set_regular_price( $price );
	$sale = (string) $product->get_sale_price( 'edit' );
	if ( '' !== $sale && ( '' === $price || (float) $sale >= (float) $price ) ) {
		$product->set_sale_price( '' );
	}
}

/**
 * A short mark of how a file is sold now, so that a form from before a change is noticed.
 *
 * @param \WC_Product|null $product Product of the current file, or else the variation a new file replaces.
 */
function sale_state( ?\WC_Product $product ): string {
	return $product ? md5( (string) wp_json_encode( array( $product->get_id(), $product->get_status( 'edit' ), $product->get_regular_price( 'edit' ), sale_settings( $product ) ) ) ) : 'none';
}

/**
 * Save how the current file of a book is sold, and put it on sale if asked.
 *
 * What stops on the way leaves at most a product draft, which the next call goes on with.
 *
 * @param int    $book_id Book.
 * @param string $digest  Digest of the file as the person was shown it.
 * @param array  $sale    'price' as typed, 'publish' and 'confirmed' as booleans, 'formats' with the
 *                        digests of further files, 'settings' for apply_sale_settings(), and
 *                        optionally 'seen', the sale_state() the person was shown.
 * @return int Product.
 * @throws Import\Epub_Error 'forbidden', 'invalid_price', 'price_missing', 'edition_changed', 'sale_changed',
 *                           'sold_already', 'file_unchecked'
 *                           and the reasons of save_product().
 */
function sell_book( int $book_id, string $digest, array $sale ): int {
	$publish   = ! empty( $sale['publish'] );
	$confirmed = ! empty( $sale['confirmed'] );
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability to publish products.
	if ( ! can_manage() || ( $publish && ! current_user_can( 'publish_products' ) ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	// Before a product draft is made that this account could not put on sale.
	if ( $publish && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'publish_right' );
	}
	$price = read_price( $sale['price'] ?? '' );
	return Import\with_edition_lock(
		$book_id,
		static function () use ( $book_id, $digest, $sale, $publish, $confirmed, $price ): int {
			if ( ( Import\edition( $book_id )['digest'] ?? null ) !== $digest ) {
				throw new Import\Epub_Error( 'edition_changed' );
			}
			$product = edition_product( $book_id, $digest );
			// A product that was made before its file gets this one.
			$waiting  = $product ? null : waiting_product( $book_id );
			$target   = $product ?? $waiting;
			$settings = (array) ( $sale['settings'] ?? array() );
			if ( ! current_product( $book_id ) && linked_shop_product( $book_id ) ) {
				throw new Import\Epub_Error( 'sold_already' );
			}
			// Before the entries are looked at, or correcting a typo would hide the change. A form sent twice
			// asks for what is there already.
			if ( isset( $sale['seen'] ) && sale_state( $target ?? replaced_variation( $book_id ) ) !== $sale['seen']
				&& ! ( $target && null !== $price && '' !== $price && (float) $price === (float) $target->get_regular_price( 'edit' ) && has_sale_settings( $target, $settings ) && ( ! $publish || ( $product && 'publish' === shop_status( $product ) ) ) ) ) {
				throw new Import\Epub_Error( 'sale_changed' );
			}
			if ( null === $price ) {
				throw new Import\Epub_Error( 'invalid_price' );
			}
			if ( '' === $price && ( $publish || ( $target && 'publish' === shop_status( $target ) ) ) ) {
				throw new Import\Epub_Error( 'price_missing' );
			}
			// Asked before the file goes in, because that cannot be undone.
			if ( $waiting && $publish && ! in_array( $waiting->get_status(), array( 'draft', 'publish', $waiting->is_type( 'variation' ) ? 'private' : 'draft' ), true ) ) {
				throw new Import\Epub_Error( 'product_not_ready' );
			}
			if ( $product && $publish && ! $confirmed && \PubliLeaf\Admin\product_has_unchecked_files( $book_id, $product ) ) {
				throw new Import\Epub_Error( 'file_unchecked' );
			}
			if ( $waiting ) {
				// The price first, because a published product is on sale as soon as it has its file.
				save_sale_settings( $book_id, $waiting->get_id(), array( 'price' => $price ) + $settings );
				if ( ! $publish ) {
					return $waiting->get_id();
				}
				$id = give_file( $book_id, $waiting->get_id(), $digest, (array) ( $sale['formats'] ?? array() ), $confirmed );
				return save_product( $book_id, $digest, true, array(), $id, $confirmed );
			}
			$id = $product ? $product->get_id() : save_product( $book_id, $digest, false, (array) ( $sale['formats'] ?? array() ), 0, $confirmed, $settings );
			save_sale_settings( $book_id, $id, array( 'price' => $price ) + $settings );
			return $publish ? save_product( $book_id, $digest, true, array(), $id, $confirmed ) : $id;
		}
	);
}
