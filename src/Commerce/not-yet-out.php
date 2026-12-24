<?php
/**
 * A printed edition that is not out yet stands in the shop with its day and cannot be bought.
 *
 * Only for what is shipped: a book file has its own preorders.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

defined( 'ABSPATH' ) || exit;

const NOT_OUT_META  = '_publileaf_not_out';
const OUT_ON_META   = '_publileaf_out_on';
const OUT_HOOK      = 'publileaf_edition_out';
const NOT_OUT_FIELD = '_publileaf_variation_not_out';
const OUT_ON_FIELD  = '_publileaf_variation_out_on';

/**
 * Whether a product is shipped and still marked as not out. A mark on a variable product holds for
 * all its shipped variations.
 *
 * @param mixed $product Product or variation.
 */
function not_yet_out( $product ): bool {
	if ( ! $product instanceof \WC_Product || $product->is_virtual() || is_array( $product->get_meta( RELEASE_META ) ) ) {
		return false;
	}
	$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
	return marked_not_out( $product ) || ( $parent && marked_not_out( $parent ) );
}

/**
 * Whether the mark is set and its day has not come.
 *
 * @param \WC_Product $product Product or variation.
 */
function marked_not_out( \WC_Product $product ): bool {
	$day = (string) $product->get_meta( OUT_ON_META );
	return 'yes' === $product->get_meta( NOT_OUT_META ) && ( '' === $day || $day > wp_date( 'Y-m-d' ) );
}

/**
 * The day a product that is not out comes out, or an empty string.
 *
 * @param \WC_Product $product Product or variation.
 */
function out_day( \WC_Product $product ): string {
	if ( ! marked_not_out( $product ) && $product->get_parent_id() ) {
		$parent  = wc_get_product( $product->get_parent_id() );
		$product = $parent ? $parent : $product;
	}
	return (string) $product->get_meta( OUT_ON_META );
}

/**
 * LinguaCart moves what belongs to the thing sold to the edition, and back.
 *
 * @param mixed $keys Meta keys it moves.
 */
function not_out_edition_keys( $keys ): array {
	return array_merge( (array) $keys, array( NOT_OUT_META, OUT_ON_META ) );
}

/**
 * Such an edition is not for sale yet.
 *
 * @param mixed $purchasable What was said before.
 * @param mixed $product     Product or variation.
 */
function not_out_purchasable( $purchasable, $product ) {
	return $purchasable && ! not_yet_out( $product );
}

/**
 * The page that pays an earlier order does not ask whether its products are for sale.
 *
 * @param mixed $order Order.
 */
function refuse_payment_before_out( $order ): void {
	foreach ( $order instanceof \WC_Order ? $order->get_items() : array() as $item ) {
		if ( $item instanceof \WC_Order_Item_Product && not_yet_out( $item->get_product() ) ) {
			/* translators: %s: Product name. */
			wc_add_notice( sprintf( __( '“%s” is not published yet and cannot be paid for now.', 'publileaf' ), $item->get_name() ), 'error' );
		}
	}
}

/**
 * The same for the Store API, which pays an order without asking either.
 *
 * @param \WC_Order $order  Order.
 * @param \WP_Error $errors Errors found so far.
 */
function refuse_block_payment_before_out( \WC_Order $order, \WP_Error $errors ): void {
	foreach ( $order->get_items() as $item ) {
		if ( $item instanceof \WC_Order_Item_Product && not_yet_out( $item->get_product() ) ) {
			/* translators: %s: Product name. */
			$errors->add( NOT_OUT_META, sprintf( __( '“%s” is not published yet and cannot be paid for now.', 'publileaf' ), $item->get_name() ) );
		}
	}
}

/**
 * Say when it comes out where the shop says whether something is in stock.
 *
 * @param mixed $availability Text and class.
 * @param mixed $product      Product or variation.
 */
function not_out_availability( $availability, $product ) {
	if ( ! not_yet_out( $product ) ) {
		return $availability;
	}
	$out = out_day( $product );
	$day = date_create_immutable( $out . ' 00:00', wp_timezone() );
	return array(
		'availability' => '' !== $out && $day
			/* translators: %s: Date. */
			? sprintf( __( 'Comes out on %s', 'publileaf' ), day_text( $day->getTimestamp() ) )
			: __( 'Not published yet', 'publileaf' ),
		'class'        => 'publileaf-not-out',
	);
}

/**
 * The two fields in the product editor.
 *
 * @param mixed  $product Product or variation.
 * @param string $suffix  Index of the variation in the form, or an empty string.
 */
function render_not_out_fields( $product, string $suffix = '' ): void {
	if ( ! $product instanceof \WC_Product ) {
		return;
	}
	// The product and its variations share one form, so the variations need names of their own.
	$at     = '' === $suffix ? '' : "[$suffix]";
	$marked = '' === $suffix ? NOT_OUT_META : NOT_OUT_FIELD;
	$on     = '' === $suffix ? OUT_ON_META : OUT_ON_FIELD;
	woocommerce_wp_checkbox(
		array(
			'id'            => $marked . $suffix,
			'name'          => $marked . $at,
			'label'         => __( 'Not published yet', 'publileaf' ),
			'description'   => __( 'Shows this printed edition in the shop without selling it. PubliLeaf does not apply this to virtual products or book files.', 'publileaf' ),
			'value'         => $product->get_meta( NOT_OUT_META ),
			'wrapper_class' => '' === $suffix ? 'hide_if_virtual' : 'form-row form-row-full hide_if_variation_virtual',
		)
	);
	woocommerce_wp_text_input(
		array(
			'id'            => $on . $suffix,
			'name'          => $on . $at,
			'type'          => 'date',
			'label'         => __( 'Day it comes out (optional)', 'publileaf' ),
			'value'         => $product->get_meta( OUT_ON_META ),
			'wrapper_class' => '' === $suffix ? 'hide_if_virtual' : 'form-row form-row-full hide_if_variation_virtual',
		)
	);
}

/**
 * The fields of a product, in its general settings.
 */
function render_not_out_product(): void {
	global $product_object;
	echo '<div class="options_group">';
	render_not_out_fields( $product_object );
	echo '</div>';
}

/**
 * The same for a variation.
 *
 * @param int      $loop Position in the form.
 * @param array    $data Data of the variation.
 * @param \WP_Post $post Variation.
 */
function render_not_out_variation( $loop, $data, $post ): void {
	render_not_out_fields( wc_get_product( $post->ID ), (string) (int) $loop );
}

/**
 * Keep the two fields. WooCommerce has checked its form token and the right to edit the product.
 *
 * @param \WC_Product $product Product or variation.
 * @param mixed       $marked  Value of the box.
 * @param mixed       $day     Value of the date field.
 */
function save_not_out( \WC_Product $product, $marked, $day ): void {
	$marked = 'yes' === $marked;
	$day    = is_string( $day ) && preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $day ) ? $day : '';
	$product->update_meta_data( NOT_OUT_META, $marked ? 'yes' : '' );
	$product->update_meta_data( OUT_ON_META, $day );
}

/**
 * Save the fields of a product.
 *
 * @param \WC_Product $product Product.
 */
function save_not_out_product( $product ): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified it before this hook.
	save_not_out( $product, sanitize_key( $_POST[ NOT_OUT_META ] ?? '' ), sanitize_text_field( wp_unslash( $_POST[ OUT_ON_META ] ?? '' ) ) );
	// phpcs:enable
}

/**
 * Save the fields of a variation.
 *
 * @param \WC_Product $variation Variation.
 * @param int         $loop      Position in the form.
 */
function save_not_out_variation( $variation, $loop ): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified it before this hook.
	save_not_out( $variation, sanitize_key( $_POST[ NOT_OUT_FIELD ][ $loop ] ?? '' ), sanitize_text_field( wp_unslash( $_POST[ OUT_ON_FIELD ][ $loop ] ?? '' ) ) );
	// phpcs:enable
}

/**
 * Plan the moment the edition is out, so that cached pages show the button then.
 *
 * @param mixed $product Product or variation that was saved.
 */
function plan_edition_out( $product ): void {
	if ( ! $product instanceof \WC_Product || ! marked_not_out( $product ) || '' === (string) $product->get_meta( OUT_ON_META ) ) {
		return;
	}
	$out = (string) $product->get_meta( OUT_ON_META );
	$day = date_create_immutable( $out . ' 00:00', wp_timezone() );
	// The day is part of the event, so that a moved day and each variation get their own.
	$args = array( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(), $out );
	if ( $day && ! wp_next_scheduled( OUT_HOOK, $args ) ) {
		wp_schedule_single_event( $day->getTimestamp() + MINUTE_IN_SECONDS, OUT_HOOK, $args );
	}
}

/**
 * Empty the caches of the product page. Saving the post is what page caches listen to.
 *
 * @param int $product_id Product.
 */
function refresh_edition_page( $product_id ): void {
	if ( ! function_exists( 'wc_delete_product_transients' ) || 'product' !== get_post_type( $product_id ) ) {
		return;
	}
	wc_delete_product_transients( $product_id );
	// The scheduler has no user, so WordPress would filter the description while saving it.
	kses_remove_filters();
	wp_update_post( array( 'ID' => (int) $product_id ) );
	kses_init();
}
