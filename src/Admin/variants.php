<?php
/**
 * The variants of a book on its screen: languages, and the variations of one shop product.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * What happened to each variant when PubliLeaf looked for its variation.
 *
 * @param string $result Result of link_variants() for one book.
 */
function variant_result( string $result ): string {
	$results = array(
		'linked'           => __( 'connected', 'publileaf' ),
		'connected'        => __( 'had a product already', 'publileaf' ),
		'missing'          => __( 'no free virtual variation in this language', 'publileaf' ),
		'ambiguous'        => __( 'more than one book or variation in this language: choose by hand', 'publileaf' ),
		'language_missing' => __( 'choose its language first', 'publileaf' ),
	);
	return $results[ $result ] ?? sale_message( $result );
}

/**
 * Message for the outcome of one of the forms.
 *
 * @param string $status Status from the address.
 */
function variant_message( string $status ): string {
	$messages = array(
		'variants_saved'        => __( 'Saved.', 'publileaf' ),
		'variants_linked'       => __( 'PubliLeaf looked for the variation of each variant. The result is below.', 'publileaf' ),
		'variation_created'     => __( 'The variation is ready. It is switched off until you put the book on sale.', 'publileaf' ),
		'joined_elsewhere'      => __( 'That book is a variant of another book already. Remove it there first.', 'publileaf' ),
		'too_many'              => __( 'A book can have at most 20 variants.', 'publileaf' ),
		'language_missing'      => __( 'Choose the language of this book first.', 'publileaf' ),
		'variation_taken'       => __( 'This variation cannot be connected. It has to be virtual, without files and not used by another book.', 'publileaf' ),
		'product_not_variable'  => __( 'Choose a product with variations.', 'publileaf' ),
		'no_language_attribute' => __( 'This product has no language attribute. Add the variation in WooCommerce and connect it here.', 'publileaf' ),
		'other_attributes'      => __( 'The variations of this product differ in more than the language. Add the variation in WooCommerce and connect it here.', 'publileaf' ),
	);
	return $messages[ $status ] ?? sale_message( $status );
}

/**
 * Print the hidden fields of one of these forms and open it.
 *
 * @param int $book_id Book on the screen.
 */
function variant_form( int $book_id ): void {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="publileaf_variants">';
	echo '<input type="hidden" name="book_id" value="' . esc_attr( (string) $book_id ) . '">';
	wp_nonce_field( 'publileaf_variants_' . $book_id );
}

/**
 * Print a choice of languages.
 *
 * @param string $id       ID of the field.
 * @param string $selected Code or an empty string.
 */
function language_select( string $id, string $selected ): void {
	echo '<select id="' . esc_attr( $id ) . '" name="variant_language"><option value="">' . esc_html__( 'As in the file or catalogue entry', 'publileaf' ) . '</option>';
	foreach ( Catalogue\book_languages() as $code => $label ) {
		echo '<option value="' . esc_attr( $code ) . '"' . selected( $selected, $code, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select>';
}

/**
 * Print the section of a book's screen that manages its variants.
 *
 * @param int $book_id Book.
 */
function render_variants( int $book_id ): void {
	if ( ! Catalogue\editable_draft( $book_id ) ) {
		return;
	}
	$books    = Catalogue\variant_books( $book_id );
	$shop     = Commerce\can_import();
	$variable = $shop ? Commerce\work_product( $book_id ) : null;
	$free     = $variable ? Commerce\free_variations( $variable ) : array();
	$status   = \PubliLeaf\request_string( INPUT_GET, 'variant_status', 'sanitize_text_field' );
	echo '<h2 id="publileaf-variants">' . esc_html__( 'Variants of this book', 'publileaf' ) . '</h2>';
	echo '<p>' . esc_html__( 'Each language is a variant with its own file, sample, cover and day. All of them can be sold as the variations of one shop product.', 'publileaf' ) . '</p>';
	if ( is_string( $status ) && '' !== $status ) {
		$success = in_array( $status, array( 'variants_saved', 'variants_linked', 'variation_created' ), true );
		echo '<div class="notice ' . ( $success ? 'notice-success' : 'notice-warning' ) . ' inline"><p>' . esc_html( variant_message( $status ) ) . '</p></div>';
		$results = get_transient( 'publileaf_variants_' . get_current_user_id() . '_' . $book_id );
		if ( 'variants_linked' === $status && is_array( $results ) ) {
			echo '<ul class="ul-disc">';
			foreach ( $results as $variant => $result ) {
				if ( ! Catalogue\editable_draft( (int) $variant ) ) {
					continue;
				}
				echo '<li>' . esc_html( get_the_title( $variant ) . ' · ' . ( Catalogue\book_languages()[ Catalogue\variant_language( $variant ) ] ?? '?' ) . ': ' . variant_result( $result ) ) . '</li>';
			}
			echo '</ul>';
		}
	}
	foreach ( $books as $variant ) {
		if ( ! Catalogue\editable_draft( $variant ) ) {
			continue;
		}
		$id = 'publileaf-variant-' . $variant;
		echo '<fieldset><legend><strong>' . esc_html( get_the_title( $variant ) ) . '</strong>' . ( $variant === $book_id ? ' ' . esc_html__( '(this book)', 'publileaf' ) : '' ) . '</legend>';
		if ( $variant !== $book_id ) {
			echo '<p><a href="' . esc_url( library_url( array( 'book' => $variant ) ) ) . '">' . esc_html__( 'Open this variant', 'publileaf' ) . '</a></p>';
		}
		variant_form( $book_id );
		echo '<input type="hidden" name="variant_book" value="' . esc_attr( (string) $variant ) . '">';
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Language', 'publileaf' ) . '</label> ';
		language_select( $id, Catalogue\variant_language( $variant ) );
		echo ' <button class="button" name="variant_step" value="language">' . esc_html__( 'Save language', 'publileaf' ) . '</button>';
		if ( count( $books ) > 1 ) {
			echo ' <button class="button-link" name="variant_step" value="leave">' . esc_html__( 'Remove from these variants', 'publileaf' ) . '</button>';
		}
		echo '</p>';
		if ( $shop ) {
			render_variant_sale( $variant, $variable, $free );
		}
		echo '</form></fieldset>';
	}
	render_variant_additions( $book_id );
	if ( $shop ) {
		render_variant_product( $book_id, $variable );
	}
}

/**
 * Print how one variant is sold, inside its form.
 *
 * @param int              $variant Book.
 * @param \WC_Product|null $variable  Variable product of the variants.
 * @param \WC_Product[]    $free    Variations nobody uses.
 */
function render_variant_sale( int $variant, ?\WC_Product $variable, array $free ): void {
	$product = Commerce\variant_product( $variant );
	if ( $product ) {
		$state = Commerce\awaits_file( $product->get_id(), $product->get_meta( Commerce\RELEASE_META ) ) ? __( 'waits for its file', 'publileaf' )
			: ( 'publish' === Commerce\shop_status( $product ) ? __( 'on sale', 'publileaf' ) : __( 'not on sale', 'publileaf' ) );
		echo '<p>' . esc_html__( 'Shop:', 'publileaf' ) . ' <a href="' . esc_url( Commerce\edit_link( $product->get_id() ) ) . '">' . esc_html( $product->get_name() . ' · #' . $product->get_id() ) . '</a> · ' . esc_html( $state ) . '</p>';
		return;
	}
	if ( ! $variable ) {
		return;
	}
	if ( $free ) {
		$id = 'publileaf-variation-' . $variant;
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Variation', 'publileaf' ) . '</label> <select id="' . esc_attr( $id ) . '" name="variation_id">';
		foreach ( $free as $variation ) {
			echo '<option value="' . esc_attr( (string) $variation->get_id() ) . '">' . esc_html( '#' . $variation->get_id() . ' · ' . wp_strip_all_tags( wc_get_formatted_variation( $variation, true ) ) ) . '</option>';
		}
		echo '</select> <button class="button" name="variant_step" value="link">' . esc_html__( 'Connect', 'publileaf' ) . '</button></p>';
	}
	$id = 'publileaf-variant-price-' . $variant;
	echo '<p><label for="' . esc_attr( $id ) . '">';
	/* translators: %s: Currency symbol. */
	echo esc_html( sprintf( __( 'Price in %s', 'publileaf' ), html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ) );
	echo '</label> <input type="text" id="' . esc_attr( $id ) . '" name="variant_price" inputmode="decimal" autocomplete="off" maxlength="12" class="small-text"> ';
	echo '<button class="button" name="variant_step" value="create">' . esc_html__( 'Create variation', 'publileaf' ) . '</button></p>';
}

/**
 * Print the forms that add a variant.
 *
 * @param int $book_id Book.
 */
function render_variant_additions( int $book_id ): void {
	variant_form( $book_id );
	echo '<p><label for="publileaf-new-variant">' . esc_html__( 'New variant in', 'publileaf' ) . '</label> ';
	language_select( 'publileaf-new-variant', '' );
	echo ' <button class="button" name="variant_step" value="add">' . esc_html__( 'Add variant', 'publileaf' ) . '</button></p></form>';
	$others = get_posts(
		array(
			'post_type'   => Catalogue\BOOK_TYPE,
			'post_status' => 'draft',
			'numberposts' => 100,
			'orderby'     => 'title',
			'order'       => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'  => array(
				array(
					'key'     => Catalogue\WORK_META,
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);
	$own    = Catalogue\variant_books( $book_id );
	$others = array_filter( $others, static fn( \WP_Post $other ): bool => ! in_array( $other->ID, $own, true ) && null !== Catalogue\editable_draft( $other->ID ) );
	if ( ! $others ) {
		return;
	}
	variant_form( $book_id );
	echo '<p><label for="publileaf-join-variant">' . esc_html__( 'A book you have already', 'publileaf' ) . '</label> <select id="publileaf-join-variant" name="variant_book">';
	foreach ( $others as $other ) {
		echo '<option value="' . esc_attr( (string) $other->ID ) . '">' . esc_html( $other->post_title . ' · #' . $other->ID ) . '</option>';
	}
	echo '</select> <button class="button" name="variant_step" value="join">' . esc_html__( 'Add as variant', 'publileaf' ) . '</button></p></form>';
}

/**
 * Print the choice of the shop product whose variations sell the variants.
 *
 * @param int              $book_id Book.
 * @param \WC_Product|null $variable  Product chosen now.
 */
function render_variant_product( int $book_id, ?\WC_Product $variable ): void {
	$found = wc_get_products(
		array(
			'type'    => 'variable',
			'status'  => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'limit'   => 200,
			'orderby' => 'title',
			'order'   => 'ASC',
		)
	);
	$found = array_filter( $found, static fn( \WC_Product $product ): bool => Commerce\can_edit_product( $product->get_id() ) );
	echo '<h3>' . esc_html__( 'Shop product with variations', 'publileaf' ) . '</h3>';
	echo '<p>' . esc_html__( 'PubliLeaf connects each variant to the virtual variation in its language, where there is exactly one. A connected variation cannot be bought until it has its book file.', 'publileaf' ) . '</p>';
	variant_form( $book_id );
	if ( $found ) {
		echo '<p><label for="publileaf-work-product">' . esc_html__( 'Product', 'publileaf' ) . '</label> <select id="publileaf-work-product" name="product_id">';
		foreach ( $found as $product ) {
			echo '<option value="' . esc_attr( (string) $product->get_id() ) . '"' . selected( $variable ? $variable->get_id() : 0, $product->get_id(), false ) . '>' . esc_html( $product->get_name() . ' · #' . $product->get_id() ) . '</option>';
		}
		echo '</select> <button class="button" name="variant_step" value="product">' . esc_html__( 'Use and connect', 'publileaf' ) . '</button></p>';
	}
	if ( $variable ) {
		echo '<p><a href="' . esc_url( Commerce\edit_link( $variable->get_id() ) ) . '">' . esc_html__( 'Edit product', 'publileaf' ) . '</a></p>';
	} elseif ( Catalogue\public_listing( $book_id ) ) {
		echo '<p><button class="button" name="variant_step" value="new_product">' . esc_html__( 'Create a new product', 'publileaf' ) . '</button></p>';
	} else {
		echo '<p>' . esc_html__( 'Approve the catalogue entry to create a new product here.', 'publileaf' ) . '</p>';
	}
	echo '</form>';
}

/**
 * Handle the forms of the variants section.
 */
function save_variants(): never {
	$id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $id ) || ! Catalogue\editable_draft( $id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_variants_' . $id );
	$text    = static fn( string $name ): string => (string) \PubliLeaf\request_string( INPUT_POST, $name, 'sanitize_text_field' );
	$variant = (int) $text( 'variant_book' );
	// A form of one variant changes only a variant of this book.
	$member = in_array( $variant, Catalogue\variant_books( $id ), true );
	$status = 'failed';
	try {
		switch ( $text( 'variant_step' ) ) {
			case 'language':
				$status = $member && Catalogue\set_variant_language( $variant, $text( 'variant_language' ) ) ? 'variants_saved' : 'failed';
				break;
			case 'leave':
				$status = $member && Catalogue\leave_variants( $variant ) ? 'variants_saved' : 'failed';
				break;
			case 'join':
				$joined = Catalogue\join_variants( $id, $variant );
				$status = '' === $joined ? 'variants_saved' : $joined;
				break;
			case 'add':
				$status = Catalogue\add_variant( $id, $text( 'variant_language' ) ) ? 'variants_saved' : 'language_missing';
				break;
			case 'link':
				if ( $member ) {
					Commerce\link_variation( $variant, (int) $text( 'variation_id' ) );
					$status = 'variants_saved';
				}
				break;
			case 'create':
				if ( $member ) {
					Commerce\create_variation( $variant, $text( 'variant_price' ) );
					$status = 'variation_created';
				}
				break;
			case 'product':
			case 'new_product':
				$product = 'product' === $text( 'variant_step' ) ? (int) $text( 'product_id' ) : Commerce\create_work_product( $id );
				$results = Commerce\choose_work_product( $id, $product );
				set_transient( 'publileaf_variants_' . get_current_user_id() . '_' . $id, $results, 5 * MINUTE_IN_SECONDS );
				$status = 'variants_linked';
				break;
		}
	} catch ( Import\Epub_Error $error ) {
		$status = $error->getMessage();
	} catch ( \Exception ) {
		$status = 'failed';
	}
	wp_safe_redirect(
		library_url(
			array(
				'book'           => $id,
				'variant_status' => $status,
			)
		) . '#publileaf-variants'
	);
	exit;
}
