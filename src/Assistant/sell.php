<?php
/**
 * The optional last step of the book assistant: sell the book in the WooCommerce shop.
 *
 * It is not one of STEPS, because a book is finished without it. It appears for whoever may
 * manage the shop, once the book page is online.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Assistant;

use PubliLeaf\Admin;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

const SELL_STEP = 'sell';

/**
 * The steps this account sees.
 *
 * @return string[]
 */
function visible_steps(): array {
	return Commerce\can_manage() ? array( ...STEPS, SELL_STEP ) : STEPS;
}

/**
 * Whether this account can sell this book now.
 *
 * @param int        $book_id Draft the caller checked, or 0.
 * @param array|null $state   State from read_state().
 */
function can_sell( int $book_id, ?array $state ): bool {
	return $book_id && $state && 'publish' === $state['step'] && Commerce\can_manage() && null !== Catalogue\public_listing( $book_id );
}

/**
 * Whether the shop sells the current file of this book.
 *
 * @param int    $book_id Draft the caller checked.
 * @param string $digest  Digest of the current file.
 */
function is_on_sale( int $book_id, string $digest ): bool {
	$product = Commerce\current_product( $book_id );
	try {
		return $product && in_array( $digest, array_column( Commerce\release_files( (array) $product->get_meta( Commerce\RELEASE_META ) ), 'digest' ), true );
	} catch ( Import\Epub_Error ) {
		return false;
	}
}

/**
 * Save the form of this step and redirect. The caller checked the book and the nonce.
 *
 * @param string $base    Page that shows the assistant.
 * @param int    $book_id Draft.
 * @param bool   $publish Put the book on sale, not only save it.
 * @throws Import\Epub_Error Caught here; every reason goes back with the redirect.
 */
function save_sale( string $base, int $book_id, bool $publish ): never {
	$files = filter_input(
		INPUT_POST,
		'sale_formats',
		FILTER_CALLBACK,
		array(
			'flags'   => FILTER_REQUIRE_ARRAY,
			'options' => 'sanitize_text_field',
		)
	);
	$text  = static fn( string $name ): string => mb_substr( (string) \PubliLeaf\request_string( INPUT_POST, $name, 'sanitize_text_field' ), 0, 100 );
	$typed = array(
		'price'    => mb_substr( $text( 'publileaf_price' ), 0, 20 ),
		'formats'  => array_map( static fn( $digest ): string => is_string( $digest ) ? substr( $digest, 0, 64 ) : '', array_intersect_key( is_array( $files ) ? $files : array(), array_flip( array( 'epub', 'cbz', 'pdf' ) ) ) ),
		'settings' => array(
			'limit'  => $text( 'sale_limit' ),
			'expiry' => $text( 'sale_expiry' ),
			'mark'   => '1' === $text( 'sale_mark' ),
			'name'   => '1' === $text( 'sale_name' ),
		),
	);
	try {
		if ( ! can_sell( $book_id, read_state( $book_id ) ) ) {
			throw new Import\Epub_Error( 'listing_required' );
		}
		Commerce\sell_book(
			$book_id,
			$text( 'sale_edition' ),
			array(
				'publish'   => $publish,
				'confirmed' => '1' === $text( 'sale_unchecked' ),
				'seen'      => $text( 'sale_seen' ),
			) + $typed
		);
		$back = array( 'publileaf_notice' => $publish ? 'on_sale' : 'sale_saved' );
	} catch ( Import\Epub_Error $error ) {
		$back = array( 'publileaf_notice' => $error->getMessage() );
	} catch ( \Exception ) {
		// The shop's own errors can name private folders.
		$back = array( 'publileaf_notice' => 'product_not_saved' );
	}
	// A refused form comes back as it was filled in. After a change elsewhere the current sale is shown instead.
	if ( in_array( $back['publileaf_notice'], array( 'on_sale', 'sale_saved', 'sale_changed', 'edition_changed' ), true ) ) {
		delete_transient( typed_sale_key( $book_id ) );
	} else {
		set_transient( typed_sale_key( $book_id ), $typed, 10 * MINUTE_IN_SECONDS );
	}
	redirect( step_url( $base, $book_id, SELL_STEP, $back ) );
}

/**
 * Where a refused form is kept for the next page, separately for each account and book.
 *
 * @param int $book_id Draft.
 */
function typed_sale_key( int $book_id ): string {
	return 'publileaf_sale_typed_' . get_current_user_id() . '_' . $book_id;
}

/**
 * The entries of the form that was just refused, or an empty array.
 *
 * @param array $screen Screen data.
 */
function typed_sale( array $screen ): array {
	$typed = in_array( $screen['notice'], array( '', 'on_sale', 'sale_saved', 'sale_changed', 'edition_changed' ), true ) ? null : get_transient( typed_sale_key( $screen['book'] ) );
	return is_array( $typed ) ? $typed : array();
}

/**
 * Print the step.
 *
 * @param array $screen Screen data from render().
 */
function render_sell_step( array $screen ): void {
	$book_id = $screen['book'];
	$edition = $screen['state']['edition'];
	$digest  = $screen['state']['digest'];
	$format  = Import\edition_format( $edition );

	render_form_start( $screen, '' );
	render_frame( $screen );
	render_question(
		__( 'Do you want to sell the book?', 'publileaf' ),
		__( 'This step is optional. The book page stays online either way.', 'publileaf' )
	);
	$back = '<a class="pla-button" href="' . esc_url( $screen['done'] ) . '">' . esc_html__( 'To my books', 'publileaf' ) . '</a>';

	$other = Commerce\linked_shop_product( $book_id );
	if ( $other && ! Commerce\current_product( $book_id ) ) {
		/* translators: %s: Product name. */
		echo '<p class="pla-note">' . esc_html( sprintf( __( 'This book already sells through your shop product “%s”. There is nothing to do here.', 'publileaf' ), $other->get_name() ) ) . ' ' . sale_link( $other ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
		echo '<p class="pla-actions">' . $back . '</p></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		return;
	}
	list( $check, $problem ) = Admin\store_check();
	if ( 'ready' !== $check ) {
		echo '<p class="pla-notice is-problem">' . esc_html__( 'The shop is not ready for books yet.', 'publileaf' ) . ' ';
		if ( Admin\can_run_setup() ) {
			echo esc_html( $problem ) . ' <a href="' . esc_url( Admin\setup_url() ) . '">' . esc_html__( 'Setup', 'publileaf' ) . '</a>';
		} else {
			esc_html_e( 'Please ask the person who manages this website to look at PubliLeaf → Setup.', 'publileaf' );
		}
		echo '</p><p class="pla-actions">' . $back . '</p></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		return;
	}

	$product = Commerce\edition_product( $book_id, $digest );
	$waiting = $product ? null : Commerce\waiting_product( $book_id );
	$on_sale = $product && is_on_sale( $book_id, $digest );
	$earlier = $on_sale ? null : Commerce\current_product( $book_id );
	// A preorder of the product that gets this file sells no earlier one.
	$earlier = $waiting && $earlier && $waiting->get_id() === $earlier->get_id() ? null : $earlier;
	if ( $on_sale ) {
		echo '<p class="pla-note"><strong>' . ( Commerce\preorder_release( $product ) ? esc_html__( 'The book can be preordered.', 'publileaf' ) : esc_html__( 'The book is on sale.', 'publileaf' ) ) . '</strong> <a href="' . esc_url( $product->get_permalink() ) . '">' . esc_html__( 'View in shop', 'publileaf' ) . '</a></p>';
	} elseif ( $earlier ) {
		/* translators: %s: Product name. */
		echo '<p class="pla-note">' . esc_html( sprintf( __( 'The shop still sells an earlier file of this book as “%s”. If you put the new file on sale, the book page leads there. Then take the earlier product off sale in WooCommerce. Whoever bought it keeps their file.', 'publileaf' ), $earlier->get_name() ) ) . ' ' . sale_link( $earlier ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
	}

	if ( $waiting ) {
		/* translators: %s: Product name. */
		echo '<p class="pla-note">' . esc_html( sprintf( __( 'Your shop product “%s” waits for this file. If you put the book on sale, the file goes into it and cannot be changed afterwards.', 'publileaf' ), $waiting->get_name() ) ) . ' ' . sale_link( $waiting ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
	}

	echo '<input type="hidden" name="sale_edition" value="' . esc_attr( $digest ) . '">';
	$typed = typed_sale( $screen );
	// A new file of a book that a variation sells starts with what that variation has.
	$before = $product ?? $waiting ?? Commerce\replaced_variation( $book_id );
	echo '<input type="hidden" name="sale_seen" value="' . esc_attr( Commerce\sale_state( $before ) ) . '">';
	$settings = $typed['settings'] ?? ( $before ? Commerce\sale_settings( $before ) : Commerce\DEFAULT_SALE_SETTINGS );
	render_price( $typed['price'] ?? null, $before );
	render_sale_files( $book_id, $product, $format, $digest, $typed['formats'] ?? array() );
	$formats = $product ? array_column( Commerce\release_files( (array) $product->get_meta( Commerce\RELEASE_META ) ), 'format' )
		: array( $format, ...array_column( Import\edition_inventory( $book_id ), 'format' ) );
	echo '<details class="pla-help pla-sale"' . ( $typed ? ' open' : '' ) . '><summary>' . esc_html__( 'Download limits and copy mark', 'publileaf' ) . '</summary>';
	Admin\render_sale_settings( 'pla-sale', $settings, (bool) array_intersect( Commerce\MARKED_FORMATS, $formats ) );
	echo '</details>';
	if ( $product ) {
		echo '<p class="pla-aside">' . esc_html__( 'Tax, picture, categories and taking the book off sale are in WooCommerce.', 'publileaf' ) . ' ' . sale_link( $product ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
	}
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability to publish products.
	$may   = current_user_can( 'publish_products' ) && current_user_can( Catalogue\PUBLISH_BOOKS );
	$draft = ! $product || 'publish' !== Commerce\shop_status( $product );
	echo '<p class="pla-actions">' . $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	// First, so that the Enter key in a field never puts a book on sale.
	if ( $draft || $on_sale || ! $may ) {
		echo ' <button type="submit" class="pla-button' . ( $on_sale || ! $may ? ' is-primary' : '' ) . '" name="publileaf_do" value="sell_draft">'
			. ( $draft ? esc_html__( 'Save, not on sale yet', 'publileaf' ) : esc_html__( 'Save changes', 'publileaf' ) ) . '</button>';
	}
	if ( $may && ! $on_sale ) {
		echo ' <button type="submit" class="pla-button is-primary" name="publileaf_do" value="sell">' . esc_html__( 'Put on sale', 'publileaf' ) . '</button>';
	}
	echo '</p></form>';
}

/**
 * Print the price field.
 *
 * @param string|null      $typed   Price of a refused form.
 * @param \WC_Product|null $product Product of the current file, or the variation it replaces.
 */
function render_price( ?string $typed, ?\WC_Product $product ): void {
	$price = $typed ?? ( $product ? str_replace( '.', wc_get_price_decimal_separator(), (string) $product->get_regular_price( 'edit' ) ) : '' );
	$tax   = '';
	if ( wc_tax_enabled() ) {
		$tax = wc_prices_include_tax() ? __( 'The price includes tax, as set in WooCommerce.', 'publileaf' ) : __( 'Tax is added to this price, as set in WooCommerce.', 'publileaf' );
	}
	?>
	<div class="pla-fields">
		<label class="pla-field pla-price">
			<?php
			/* translators: %s: Currency symbol. */
			echo esc_html( sprintf( __( 'Price in %s', 'publileaf' ), html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ) );
			?>
			<input type="text" name="publileaf_price" inputmode="decimal" autocomplete="off" maxlength="12" value="<?php echo esc_attr( $price ); ?>">
			<?php if ( $tax ) : ?>
				<span class="pla-aside"><?php echo esc_html( $tax ); ?></span>
			<?php endif; ?>
		</label>
		<?php if ( $product && $product->is_on_sale( 'edit' ) ) : ?>
			<?php /* translators: %s: Price. */ ?>
			<p class="pla-aside"><?php echo esc_html( sprintf( __( 'A discount set in WooCommerce applies now: %s', 'publileaf' ), html_entity_decode( wp_strip_all_tags( wc_price( $product->get_sale_price() ) ), ENT_QUOTES, 'UTF-8' ) ) ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Print what buyers get, and for a new product the choice of further formats.
 *
 * @param int              $book_id Draft.
 * @param \WC_Product|null $product Product of the current file.
 * @param string           $format  Format of the current file.
 * @param string           $digest  Digest of the current file.
 * @param string[]         $chosen  Further files chosen in a refused form, by format.
 */
function render_sale_files( int $book_id, ?\WC_Product $product, string $format, string $digest, array $chosen = array() ): void {
	if ( $product ) {
		echo '<p class="pla-aside">' . esc_html( Commerce\format_label( Commerce\release_files( (array) $product->get_meta( Commerce\RELEASE_META ) ) ) ) . '</p>';
		if ( Admin\product_has_unchecked_files( $book_id, $product ) ) {
			Admin\render_unchecked_warning( $book_id );
			Admin\render_unchecked_box( 'pla-sale-unchecked' );
		}
		return;
	}
	echo '<p class="pla-aside">' . esc_html( Commerce\format_label( array( array( 'format' => $format ) ) ) ) . '</p>';
	$unchecked = ! Catalogue\file_was_reviewed( $book_id, $format, $digest );
	if ( $unchecked ) {
		Admin\render_unchecked_warning( $book_id );
	}
	if ( Admin\render_additional_formats( $book_id, $format, $chosen ) || $unchecked ) {
		Admin\render_unchecked_box( 'pla-sale-unchecked' );
	}
}

/**
 * Link to a product in WooCommerce, or nothing for an account that may not edit it.
 *
 * @param \WC_Product $product Product.
 */
function sale_link( \WC_Product $product ): string {
	$url = Commerce\edit_link( $product->get_id() );
	return '' === $url ? '' : '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open in WooCommerce', 'publileaf' ) . '</a>';
}
