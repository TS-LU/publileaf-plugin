<?php
/**
 * One variable shop product for the variants of a book: a variation for each of them.
 *
 * A variation is connected the same way as a product that exists before its file: it names its book
 * and no file, gets the book's files once, and is sold only with the proof on the book.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

// On every variant of a book: the variable product their variations belong to.
const WORK_PRODUCT_META = '_publileaf_work_product';
// On a variation: the language PubliLeaf connected or created it for.
const VARIATION_LANGUAGE_META = '_publileaf_language';
// On a product that LinguaCart converted: what it had, for the way back.
// Named like the release, so that exports and the shop interface leave it out as they do that.
const CONVERTED_META = '_publileaf_release_converted';

/**
 * The product a variant is sold by now, whether it has its file or waits for it, or null.
 *
 * @param int $book_id Book.
 */
function variant_product( int $book_id ): ?\WC_Product {
	$product = waiting_product( $book_id );
	if ( $product ) {
		return $product;
	}
	$id      = (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true );
	$product = $id ? wc_get_product( $id ) : null;
	if ( $product instanceof \WC_Product && 'trash' !== $product->get_status() ) {
		$record = $product->get_meta( RELEASE_META );
		// What had variations added after its sale does not stand for a variation.
		if ( is_array( $record ) && ( $record['book'] ?? null ) === $book_id && ! sold_before_variations( $product ) ) {
			return $product;
		}
	}
	$id      = (int) get_post_meta( $book_id, LINKED_META, true );
	$product = $id ? wc_get_product( $id ) : null;
	return $product instanceof \WC_Product && 'trash' !== $product->get_status() ? $product : null;
}

/**
 * The variable product of a book and its variants, or null.
 *
 * @param int $book_id Book.
 */
function work_product( int $book_id ): ?\WC_Product {
	foreach ( Catalogue\variant_books( $book_id ) as $variant ) {
		$id      = (int) get_post_meta( $variant, WORK_PRODUCT_META, true );
		$product = $id ? wc_get_product( $id ) : null;
		if ( $product instanceof \WC_Product && $product->is_type( 'variable' ) && 'trash' !== $product->get_status() ) {
			return $product;
		}
	}
	return null;
}

/**
 * The names a language goes by, in lower case, mapped to its code.
 *
 * @return array<string, string>
 */
function language_names(): array {
	$names = array(
		'de' => array( 'deutsch', 'german', 'allemand', 'däitsch' ),
		'en' => array( 'englisch', 'english', 'anglais', 'englesch' ),
		'fr' => array( 'französisch', 'french', 'français', 'franséisch' ),
		'lb' => array( 'luxemburgisch', 'luxembourgish', 'luxembourgeois', 'lëtzebuergesch' ),
		'nl' => array( 'niederländisch', 'dutch', 'nederlands', 'néerlandais' ),
		'it' => array( 'italienisch', 'italian', 'italiano', 'italien' ),
		'es' => array( 'spanisch', 'spanish', 'español', 'espagnol' ),
		'pt' => array( 'portugiesisch', 'portuguese', 'português', 'portugais' ),
		'pl' => array( 'polnisch', 'polish', 'polski', 'polonais' ),
	);
	$map   = array();
	foreach ( Catalogue\book_languages() as $code => $label ) {
		foreach ( array_merge( array( $code, $label ), $names[ $code ] ?? array() ) as $name ) {
			$map[ mb_strtolower( $name ) ] = $code;
		}
	}
	return $map;
}

/**
 * Whether an attribute of a shop product holds the language.
 *
 * @param string $key Attribute as a variation names it, such as 'pa_sprache' or 'language'.
 */
function language_attribute( string $key ): bool {
	$chosen = (int) get_option( 'linguacart_edition_attribute', 0 );
	if ( $chosen > 0 && wc_attribute_taxonomy_name_by_id( $chosen ) === $key ) {
		return true;
	}
	return 1 === preg_match( '/\A(?:pa_)?(?:book[-_ ]?)?(?:language|sprache|langue|sprooch)(?:\z|[-_ ])/u', mb_strtolower( $key ) );
}

/**
 * The language of a variation, or an empty string when it does not clearly say one.
 *
 * @param \WC_Product $variation Variation.
 */
function variation_language( \WC_Product $variation ): string {
	$known = (string) $variation->get_meta( VARIATION_LANGUAGE_META );
	if ( isset( Catalogue\book_languages()[ $known ] ) ) {
		return $known;
	}
	// LinguaCart says it for the attribute chosen in its settings.
	if ( function_exists( 'linguacart_edition_language' ) ) {
		$told = strtolower( (string) strtok( str_replace( '_', '-', (string) linguacart_edition_language( $variation ) ), '-' ) );
		if ( isset( Catalogue\book_languages()[ $told ] ) ) {
			return $told;
		}
	}
	$names = language_names();
	$found = array();
	foreach ( $variation->get_attributes() as $key => $value ) {
		if ( '' === (string) $value || ! language_attribute( (string) $key ) ) {
			continue;
		}
		$term    = taxonomy_exists( (string) $key ) ? get_term_by( 'slug', $value, (string) $key ) : false;
		$name    = mb_strtolower( trim( $term instanceof \WP_Term ? $term->name : (string) $value ) );
		$found[] = $names[ $name ] ?? '';
	}
	$found = array_unique( $found );
	return 1 === count( $found ) ? (string) reset( $found ) : '';
}

/**
 * Whether a variation can still be connected to a book: virtual, without a file and nobody's yet.
 *
 * @param \WC_Product $variation Variation.
 */
function free_variation( \WC_Product $variation ): bool {
	return $variation->is_type( 'variation' ) && 'trash' !== $variation->get_status() && $variation->is_virtual()
		&& ! $variation->get_downloads() && ! $variation->get_meta( RELEASE_META ) && ! product_book( $variation->get_id() )
		&& ! sale_proven( $variation->get_id() ) && ! release_changed( $variation->get_id() );
}

/**
 * The variations of a product that can still be connected.
 *
 * @param \WC_Product $variable Variable product.
 * @return \WC_Product[]
 */
function free_variations( \WC_Product $variable ): array {
	return array_values( array_filter( array_map( 'wc_get_product', $variable->get_children() ), static fn( $child ): bool => $child instanceof \WC_Product && free_variation( $child ) ) );
}

/**
 * Connect a variation to a book. Until it has the book's file, nobody can buy it.
 *
 * @param int $book_id      Book.
 * @param int $variation_id Variation of the book's variable product.
 * @throws Import\Epub_Error 'forbidden', 'variation_taken' or reasons of adopt_product().
 * @throws \Exception Whatever the shop throws while saving.
 */
function link_variation( int $book_id, int $variation_id ): void {
	if ( ! can_import() || ! Catalogue\editable_draft( $book_id ) || ! can_edit_product( $variation_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	if ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'publish_right' );
	}
	$variable = work_product( $book_id );
	with_shop_lock(
		static function () use ( $book_id, $variation_id, $variable ): void {
			wp_cache_delete( $book_id, 'post_meta' );
			$variation = wc_get_product( $variation_id );
			if ( ! $variable || ! $variation || $variation->get_parent_id() !== $variable->get_id() || ! free_variation( $variation ) ) {
				throw new Import\Epub_Error( 'variation_taken' );
			}
			if ( variant_product( $book_id ) || ! add_post_meta( $book_id, LINKED_META, $variation_id, true ) ) {
				throw new Import\Epub_Error( 'product_linked' );
			}
		}
	);
	try {
		adopt_product( $book_id );
	} catch ( \Exception $error ) {
		delete_post_meta( $book_id, LINKED_META, $variation_id );
		throw $error;
	}
	$language  = Catalogue\variant_language( $book_id );
	$variation = wc_get_product( $variation_id );
	if ( ! $variation ) {
		return;
	}
	if ( '' !== $language ) {
		$variation->update_meta_data( VARIATION_LANGUAGE_META, $language );
	}
	// WooCommerce makes a variation without limits. Then those of another language apply.
	$settings = sale_settings( $variation );
	if ( ! $settings['limit'] && ! $settings['expiry'] ) {
		$other = sibling_settings( $variable, $variation_id );
		if ( $other ) {
			apply_sale_settings( $variation, $other );
		}
	}
	$variation->save();
}

/**
 * The limits and the copy mark of the first other variation of a product that sells a book now,
 * also where it has no limit. One that was replaced or never sold says nothing.
 *
 * @param \WC_Product $variable Variable product.
 * @param int         $except   Variation that asks.
 */
function sibling_settings( \WC_Product $variable, int $except ): ?array {
	// Read again: the product in hand may not know a variation that was just made.
	$variable = wc_get_product( $variable->get_id() );
	foreach ( $variable ? $variable->get_children() : array() as $id ) {
		$other = (int) $id === $except ? null : wc_get_product( $id );
		if ( $other && 'publish' === $other->get_status() && $other->get_meta( RELEASE_BOOK_META ) ) {
			return sale_settings( $other );
		}
	}
	return null;
}

/**
 * Connect every variant that has exactly one matching variation. What is unclear is left to a person.
 *
 * @param int $book_id Any variant.
 * @return array<int, string> By book: 'connected' (had a product), 'linked', 'language_missing',
 *                            'ambiguous', 'missing' or the reason a link failed.
 */
function link_variants( int $book_id ): array {
	$variable = work_product( $book_id );
	if ( ! $variable || ! can_import() ) {
		return array();
	}
	$books     = Catalogue\variant_books( $book_id );
	$languages = array();
	foreach ( $books as $book ) {
		$languages[ $book ] = Catalogue\variant_language( $book );
	}
	$count   = array_count_values( array_filter( $languages ) );
	$results = array();
	foreach ( $books as $book ) {
		if ( variant_product( $book ) ) {
			$results[ $book ] = 'connected';
			continue;
		}
		$language = $languages[ $book ];
		if ( '' === $language ) {
			$results[ $book ] = 'language_missing';
			continue;
		}
		$matches = array_values( array_filter( free_variations( $variable ), static fn( $variation ): bool => variation_language( $variation ) === $language ) );
		if ( $count[ $language ] > 1 || count( $matches ) > 1 ) {
			$results[ $book ] = 'ambiguous';
		} elseif ( ! $matches ) {
			$results[ $book ] = 'missing';
		} else {
			try {
				link_variation( $book, $matches[0]->get_id() );
				$results[ $book ] = 'linked';
			} catch ( Import\Epub_Error $error ) {
				$results[ $book ] = $error->getMessage();
			}
		}
	}
	return $results;
}

/**
 * Sell the variants of a book with this variable product, and connect what clearly matches.
 *
 * @param int $book_id    Any variant.
 * @param int $product_id Variable product.
 * @return array<int, string> See link_variants().
 * @throws Import\Epub_Error 'forbidden' or 'product_not_variable'.
 */
function choose_work_product( int $book_id, int $product_id ): array {
	if ( ! can_import() || ! Catalogue\editable_draft( $book_id ) || ! can_edit_product( $product_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$product = wc_get_product( $product_id );
	if ( ! $product || ! $product->is_type( 'variable' ) || 'trash' === $product->get_status() ) {
		throw new Import\Epub_Error( 'product_not_variable' );
	}
	foreach ( Catalogue\variant_books( $book_id ) as $variant ) {
		if ( Catalogue\editable_draft( $variant ) ) {
			update_post_meta( $variant, WORK_PRODUCT_META, $product_id );
		}
	}
	return link_variants( $book_id );
}

/**
 * The attribute that holds the language in a new variable product: LinguaCart's where one is
 * chosen there, otherwise one of the product itself.
 *
 * @return string Taxonomy, or an empty string.
 */
function shared_language_taxonomy(): string {
	$chosen = (int) get_option( 'linguacart_edition_attribute', 0 );
	return $chosen > 0 && function_exists( 'linguacart_edition_language' ) ? (string) wc_attribute_taxonomy_name_by_id( $chosen ) : '';
}

/**
 * The value of a language in a shared attribute. It is created when it is missing.
 *
 * @param string $taxonomy Taxonomy of the attribute.
 * @param string $language Code of book_languages().
 * @throws Import\Epub_Error 'forbidden' or 'no_language_attribute'.
 */
function language_term( string $taxonomy, string $language ): \WP_Term {
	$terms = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
		)
	);
	$names = language_names();
	foreach ( is_array( $terms ) ? $terms : array() as $term ) {
		$told = (string) get_term_meta( $term->term_id, '_linguacart_edition_language', true );
		if ( strtolower( (string) strtok( $told, '-_' ) ) === $language || ( '' === $told && ( $names[ mb_strtolower( $term->name ) ] ?? '' ) === $language ) ) {
			return $term;
		}
	}
	if ( ! current_user_can( 'manage_product_terms' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		throw new Import\Epub_Error( 'forbidden' );
	}
	$added = wp_insert_term( Catalogue\book_languages()[ $language ], $taxonomy );
	$term  = is_wp_error( $added ) ? null : get_term( $added['term_id'], $taxonomy );
	if ( ! $term instanceof \WP_Term ) {
		throw new Import\Epub_Error( 'no_language_attribute' );
	}
	if ( function_exists( 'linguacart_edition_language' ) ) {
		update_term_meta( $term->term_id, '_linguacart_edition_language', $language );
	}
	return $term;
}

/**
 * Offer a language in a variable product and say how a variation of it names it.
 *
 * @param \WC_Product $variable   Variable product.
 * @param string      $language Code of book_languages().
 * @return array<string, string> Attributes of the variation.
 * @throws Import\Epub_Error 'forbidden', 'no_language_attribute' or 'other_attributes'.
 */
function offer_language( \WC_Product $variable, string $language ): array {
	$attributes = $variable->get_attributes( 'edit' );
	$varying    = array_filter( $attributes, static fn( $attribute ): bool => $attribute instanceof \WC_Product_Attribute && $attribute->get_variation() );
	$found      = null;
	foreach ( $varying as $key => $attribute ) {
		if ( language_attribute( $attribute->is_taxonomy() ? $attribute->get_name() : sanitize_title( $attribute->get_name() ) ) ) {
			$found = $key;
		}
	}
	// A variation that left the others open would match every one of them.
	if ( count( $varying ) > ( null === $found ? 0 : 1 ) ) {
		throw new Import\Epub_Error( 'other_attributes' );
	}
	if ( null === $found ) {
		if ( $variable->get_children() ) {
			throw new Import\Epub_Error( 'no_language_attribute' );
		}
		$attribute = new \WC_Product_Attribute();
		$taxonomy  = shared_language_taxonomy();
		if ( '' !== $taxonomy ) {
			$attribute->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
			$attribute->set_name( $taxonomy );
		} else {
			$attribute->set_name( __( 'Language', 'publileaf' ) );
		}
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$found                = sanitize_title( $attribute->get_name() );
		$attributes[ $found ] = $attribute;
	}
	$attribute = clone $attributes[ $found ];
	$options   = $attribute->get_options();
	if ( $attribute->is_taxonomy() ) {
		$term      = language_term( $attribute->get_name(), $language );
		$options[] = $term->term_id;
		$value     = $term->slug;
	} else {
		$value = '';
		$names = language_names();
		foreach ( $options as $option ) {
			if ( ( $names[ mb_strtolower( $option ) ] ?? '' ) === $language ) {
				$value = $option;
			}
		}
		if ( '' === $value ) {
			$value     = Catalogue\book_languages()[ $language ];
			$options[] = $value;
		}
	}
	$attribute->set_options( array_values( array_unique( $options ) ) );
	$attributes[ $found ] = $attribute;
	$variable->set_attributes( $attributes );
	$variable->save();
	return array( $found => $value );
}

/**
 * Make the variable product of a book and its variants, as a draft without variations.
 *
 * @param int $book_id Any variant.
 * @return int Product.
 * @throws Import\Epub_Error 'forbidden', 'listing_required' or 'product_waits'.
 */
function create_work_product( int $book_id ): int {
	if ( ! can_import() || ! Catalogue\editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$listing = Catalogue\public_listing( $book_id );
	if ( ! $listing ) {
		throw new Import\Epub_Error( 'listing_required' );
	}
	return with_shop_lock(
		static function () use ( $book_id, $listing ): int {
			foreach ( Catalogue\variant_books( $book_id ) as $variant ) {
				wp_cache_delete( $variant, 'post_meta' );
			}
			if ( work_product( $book_id ) ) {
				throw new Import\Epub_Error( 'product_waits' );
			}
			$product = new \WC_Product_Variable();
			$product->set_name( shop_text( $listing['title'] ) );
			$product->set_short_description( shop_text( $listing['summary'] ) );
			$product->set_status( 'draft' );
			$id = $product->save();
			if ( ! $id ) {
				throw new Import\Epub_Error( 'product_not_ready' );
			}
			foreach ( Catalogue\variant_books( $book_id ) as $variant ) {
				if ( Catalogue\editable_draft( $variant ) ) {
					update_post_meta( $variant, WORK_PRODUCT_META, $id );
				}
			}
			return $id;
		}
	);
}

/**
 * Make the variation of a variant. It is switched off and without a file until it is put on sale.
 *
 * @param int    $book_id Book.
 * @param string $price   Price as typed, or an empty string.
 * @return int Variation.
 * @throws Import\Epub_Error 'forbidden', 'listing_required', 'invalid_price', 'language_missing',
 *                           'product_linked' or reasons of offer_language().
 */
function create_variation( int $book_id, string $price ): int {
	$variable = work_product( $book_id );
	if ( ! can_import() || ! Catalogue\editable_draft( $book_id ) || ! $variable || ! can_edit_product( $variable->get_id() ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$price = read_price( $price );
	if ( null === $price ) {
		throw new Import\Epub_Error( 'invalid_price' );
	}
	return Import\with_edition_lock(
		$book_id,
		static fn(): int => with_shop_lock(
			static function () use ( $book_id, $price, $variable ): int {
				wp_cache_delete( $book_id, 'post_meta' );
				$listing = Catalogue\public_listing( $book_id );
				if ( ! $listing ) {
					throw new Import\Epub_Error( 'listing_required' );
				}
				$language = Catalogue\variant_language( $book_id );
				if ( '' === $language ) {
					throw new Import\Epub_Error( 'language_missing' );
				}
				if ( variant_product( $book_id ) ) {
					throw new Import\Epub_Error( 'product_linked' );
				}
				sale_key();
				$variation = new \WC_Product_Variation();
				$variation->set_attributes( offer_language( wc_get_product( $variable->get_id() ), $language ) );
				$variation->set_parent_id( $variable->get_id() );
				$variation->set_status( 'private' );
				$variation->set_virtual( true );
				apply_sale_settings( $variation, array( 'price' => $price ), sibling_settings( $variable, 0 ) ?? DEFAULT_SALE_SETTINGS );
				$variation->update_meta_data( VARIATION_LANGUAGE_META, $language );
				$variation->update_meta_data( RELEASE_META, waiting_record( $book_id, $listing['title'], false ) );
				$variation->update_meta_data( RELEASE_BOOK_META, $book_id );
				// As for a product: the note comes before the record.
				$note = static function ( int $id ) use ( $book_id, &$note ): void {
					remove_action( 'save_post_product_variation', $note );
					mark_release( WAITING_META, $book_id, $id, array() );
				};
				add_action( 'save_post_product_variation', $note );
				try {
					$id = $variation->save();
				} finally {
					remove_action( 'save_post_product_variation', $note );
				}
				if ( ! $id ) {
					throw new Import\Epub_Error( 'product_not_ready' );
				}
				prefer_product( $book_id, $id );
				return $id;
			}
		)
	);
}

/**
 * The variation that sells a book now, or null.
 *
 * @param int $book_id Book.
 */
function replaced_variation( int $book_id ): ?\WC_Product {
	$id      = (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true );
	$product = $id ? wc_get_product( $id ) : null;
	$record  = $product instanceof \WC_Product ? $product->get_meta( RELEASE_META ) : null;
	return is_array( $record ) && ( $record['book'] ?? null ) === $book_id && $product->is_type( 'variation' ) && 'trash' !== $product->get_status() ? $product : null;
}

/**
 * Give the variation of a new file what the shop set on the one before.
 *
 * @param \WC_Product $old Variation that sold the book.
 * @param \WC_Product $next Variation that will.
 */
function carry_variation( \WC_Product $old, \WC_Product $next ): void {
	foreach ( array( 'tax_status', 'tax_class', 'description', 'image_id', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'menu_order' ) as $property ) {
		$next->{"set_$property"}( $old->{"get_$property"}( 'edit' ) );
	}
}

/**
 * Switch off the variation that sold the book before, so that the shop offers one file of it. Who
 * bought it keeps the download.
 *
 * @param int         $previous Product that sold the book before.
 * @param \WC_Product $product  Product that sells it now.
 * @param int         $book_id  Book.
 */
function retire_variation( int $previous, \WC_Product $product, int $book_id ): void {
	$old    = $previous && $previous !== $product->get_id() ? wc_get_product( $previous ) : null;
	$record = $old ? $old->get_meta( RELEASE_META ) : null;
	if ( is_array( $record ) && ( $record['book'] ?? null ) === $book_id && $old->is_type( 'variation' )
		&& $old->get_parent_id() === $product->get_parent_id() && 'publish' === $old->get_status() ) {
		// Numbers are unique in a shop, so they move rather than being copied. One that was
		// entered for the new variation stays.
		$next  = wc_get_product( $product->get_id() );
		$moved = array();
		foreach ( array( 'sku', 'global_unique_id' ) as $property ) {
			$number = (string) $old->{"get_$property"}( 'edit' );
			if ( '' !== $number && '' === (string) $next->{"get_$property"}( 'edit' ) ) {
				$moved[ $property ] = $number;
				$old->{"set_$property"}( '' );
			}
		}
		$old->set_status( 'private' );
		$old->save();
		if ( $moved ) {
			foreach ( $moved as $property => $number ) {
				$next->{"set_$property"}( $number );
				$product->{"set_$property"}( $number );
			}
			$next->save();
		}
	}
}

/**
 * A product page shows a variable product, so what a buyer has to know about one of its variations
 * comes with that variation.
 *
 * @param mixed $data      What the page gets for the variation.
 * @param mixed $variable  Variable product.
 * @param mixed $variation Variation.
 */
function variation_notes( $data, $variable, $variation ) {
	if ( ! is_array( $data ) || ! $variation instanceof \WC_Product ) {
		return $data;
	}
	$time  = preorder_release( $variation );
	$notes = $time ? preorder_notice( wc_price( wc_get_price_including_tax( $variation ) ), array( $time ) ) : '';
	$mark  = copy_mark_note( $variation );
	if ( '' !== $mark ) {
		$notes .= '<p class="publileaf-copy-note">' . esc_html( $mark ) . '</p>';
	}
	if ( '' !== $notes ) {
		$data['variation_description'] = ( $data['variation_description'] ?? '' ) . $notes;
	}
	return $data;
}

/**
 * WooCommerce copies the variations of a product without the hook that sees a copied product. A
 * new variation that names a release it has no right to is a copy: it keeps neither the release
 * nor a private file.
 *
 * @param int $variation_id New variation.
 */
function clean_copied_variation( $variation_id ): void {
	$variation = wc_get_product( $variation_id );
	$record    = $variation ? $variation->get_meta( RELEASE_META ) : null;
	if ( $record && ! sale_recorded( $variation_id, (array) $record ) && ! awaits_file( $variation_id, $record ) ) {
		strip_release( $variation );
		$variation->delete_meta_data( VARIATION_LANGUAGE_META );
		$variation->save();
	}
}

/**
 * Whether a product was sold as a book and then got variations. Its earlier buyers have their
 * download right on this product, so it goes on serving them.
 *
 * @param mixed $product Product.
 */
function sold_before_variations( $product ): bool {
	// Converted by LinguaCart, it stays such a product under whatever type the shop gives it.
	if ( ! $product instanceof \WC_Product || ( ! $product->is_type( 'variable' ) && ! $product->meta_exists( CONVERTED_META ) ) ) {
		return false;
	}
	$record = $product->get_meta( RELEASE_META );
	return is_array( $record ) && ! empty( $record['files'] ) && sale_recorded( $product->get_id(), $record );
}

/**
 * A variation whose product was given another type. It sells nothing, and still serves its buyers.
 *
 * @param \WC_Product $product Product.
 */
function orphaned_variation( \WC_Product $product ): bool {
	$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : null;
	return $parent instanceof \WC_Product && ! $parent->is_type( 'variable' );
}

/**
 * The files such a product serves. They come from its release, so that saving the product in the
 * shop, which keeps no files on a product with variations, takes nothing from earlier buyers.
 *
 * @param mixed       $downloads Downloads of the product.
 * @param \WC_Product $product   Product.
 */
function earlier_downloads( $downloads, \WC_Product $product ) {
	if ( ! sold_before_variations( $product ) ) {
		return $downloads;
	}
	$record = $product->get_meta( RELEASE_META );
	$served = array();
	try {
		foreach ( release_files( $record ) as $id => $asset ) {
			$file = new \WC_Product_Download();
			$file->set_id( $id );
			$file->set_name( $product->get_name() . ' (' . strtoupper( $asset['format'] ) . ')' );
			$file->set_file( release_path( array( 'book' => $record['book'] ) + $asset, false ) );
			$served[ $id ] = $file;
		}
	} catch ( Import\Epub_Error ) {
		return $downloads;
	}
	return $served;
}

/**
 * Such a product stays one that has downloads.
 *
 * @param mixed       $downloadable What the product says.
 * @param \WC_Product $product      Product.
 */
function earlier_downloadable( $downloadable, \WC_Product $product ) {
	return $downloadable || sold_before_variations( $product );
}

/**
 * LinguaCart refuses to convert a product that buyers have download rights for, unless whoever
 * sells the files keeps serving them. PubliLeaf does so for a product whose files are exactly those
 * of its proven release. It changes nothing: LinguaCart also asks in a dry run.
 *
 * @param mixed $keeps      What was said before.
 * @param mixed $product_id Product.
 */
function keeps_download_rights( $keeps, $product_id ) {
	if ( true === $keeps || ! available() ) {
		return $keeps;
	}
	$product = wc_get_product( $product_id );
	$record  = $product ? $product->get_meta( RELEASE_META ) : null;
	if ( ! is_array( $record ) || ! $product->is_type( 'simple' ) || empty( $record['files'] ) ) {
		return $keeps;
	}
	try {
		checked_downloads( $product, $record, false );
	} catch ( Import\Epub_Error ) {
		return $keeps;
	}
	return true;
}

/**
 * LinguaCart turned a simple product into a variable one and moved what it sold to a variation.
 * The variation takes over the release with its proof. A product that had its files keeps them for
 * its buyers; one that still waited passes the waiting on.
 *
 * @param int $product_id Product.
 * @param int $edition_id New variation.
 */
function adopt_converted_variation( $product_id, $edition_id ): void {
	$record    = get_post_meta( $product_id, RELEASE_META, true );
	$variation = wc_get_product( $edition_id );
	if ( ! is_array( $record ) || ! is_int( $record['book'] ?? null ) || ! $variation ) {
		return;
	}
	$book_id = $record['book'];
	$waiting = awaits_file( $product_id, $record );
	if ( ! $waiting && ! sale_recorded( $product_id, $record ) ) {
		return;
	}
	$variation->update_meta_data( RELEASE_META, $record );
	$variation->update_meta_data( RELEASE_BOOK_META, $book_id );
	$digest = get_post_meta( $product_id, RELEASE_DIGEST_META, true );
	if ( $digest ) {
		$variation->update_meta_data( RELEASE_DIGEST_META, $digest );
	}
	foreach ( array( MARK_META, NAME_META ) as $key ) {
		$variation->update_meta_data( $key, (string) get_post_meta( $product_id, $key, true ) );
	}
	$variation->save();
	move_preorders( (int) $product_id, (int) $edition_id );
	update_post_meta(
		$product_id,
		CONVERTED_META,
		array(
			'edition' => (int) $edition_id,
			'record'  => $record,
			'waiting' => $waiting,
		)
	);
	if ( $waiting ) {
		mark_release( WAITING_META, $book_id, $edition_id, array() );
		delete_post_meta( $book_id, WAITING_META . $product_id );
		delete_post_meta( $product_id, RELEASE_META );
		delete_post_meta( $product_id, RELEASE_BOOK_META );
	} else {
		record_sale( $book_id, $edition_id, release_files( $record ) );
		if ( release_marked( ACCEPTED_META, $product_id, $record ) ) {
			mark_release( ACCEPTED_META, $book_id, $edition_id, release_files( $record ) );
		}
	}
	if ( (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true ) === (int) $product_id ) {
		update_post_meta( $book_id, CURRENT_PRODUCT_META, $edition_id );
	}
	foreach ( Catalogue\variant_books( $book_id ) as $variant ) {
		update_post_meta( $variant, WORK_PRODUCT_META, $product_id );
	}
}

/**
 * A preordered line names the product it was ordered for, which sells nothing once it has editions.
 * The book is delivered by the edition, so the line names it too.
 *
 * @param int $product_id Product.
 * @param int $edition_id Variation that sells the book now.
 */
function move_preorders( int $product_id, int $edition_id ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no query for the lines of a product.
	$lines = $wpdb->get_col( $wpdb->prepare( "SELECT i.order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta i JOIN {$wpdb->prefix}woocommerce_order_itemmeta d ON d.order_item_id = i.order_item_id AND d.meta_key = %s WHERE i.meta_key = '_product_id' AND i.meta_value = %s", PREORDER_DAY_META, (string) $product_id ) );
	foreach ( $lines as $line ) {
		if ( ! wc_get_order_item_meta( (int) $line, DELIVERED_META ) && ! wc_get_order_item_meta( (int) $line, '_variation_id' ) ) {
			wc_update_order_item_meta( (int) $line, '_variation_id', $edition_id );
		}
	}
}

/**
 * The edition is gone, so a line that is not delivered yet names the product alone again.
 *
 * @param int $product_id Product.
 * @param int $edition_id Variation that sold the book.
 */
function return_preorders( int $product_id, int $edition_id ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no query for the lines of a variation.
	$lines = $wpdb->get_col( $wpdb->prepare( "SELECT i.order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta i JOIN {$wpdb->prefix}woocommerce_order_itemmeta d ON d.order_item_id = i.order_item_id AND d.meta_key = %s JOIN {$wpdb->prefix}woocommerce_order_itemmeta p ON p.order_item_id = i.order_item_id AND p.meta_key = '_product_id' AND p.meta_value = %s WHERE i.meta_key = '_variation_id' AND i.meta_value = %s", PREORDER_DAY_META, (string) $product_id, (string) $edition_id ) );
	foreach ( $lines as $line ) {
		if ( ! wc_get_order_item_meta( (int) $line, DELIVERED_META ) ) {
			wc_update_order_item_meta( (int) $line, '_variation_id', 0 );
		}
	}
}

/**
 * LinguaCart made a converted product the simple one again that it was, and deleted its editions.
 * The product sells the book again. One that had its files still has its release and proof; one
 * that waited for them waits again.
 *
 * @param int $product_id Product.
 */
function restore_converted_product( $product_id ): void {
	$saved  = get_post_meta( $product_id, CONVERTED_META, true );
	$record = is_array( $saved ) ? ( $saved['record'] ?? null ) : null;
	if ( ! is_array( $record ) || ! is_int( $record['book'] ?? null ) ) {
		return;
	}
	$book_id = $record['book'];
	$edition = (int) ( $saved['edition'] ?? 0 );
	delete_post_meta( $book_id, WAITING_META . $edition );
	delete_post_meta( $book_id, LINKED_META, $edition );
	if ( ! empty( $saved['waiting'] ) ) {
		mark_release( WAITING_META, $book_id, (int) $product_id, array() );
		update_post_meta( $product_id, RELEASE_META, wp_slash( $record ) );
		update_post_meta( $product_id, RELEASE_BOOK_META, $book_id );
	}
	return_preorders( (int) $product_id, $edition );
	$current = (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true );
	$now     = $current ? wc_get_product( $current ) : null;
	if ( ! $now || $current === $edition || $now->get_parent_id() === (int) $product_id ) {
		update_post_meta( $book_id, CURRENT_PRODUCT_META, (int) $product_id );
	}
	foreach ( Catalogue\variant_books( $book_id ) as $variant ) {
		delete_post_meta( $variant, WORK_PRODUCT_META, (int) $product_id );
	}
	delete_post_meta( $product_id, CONVERTED_META );
}
