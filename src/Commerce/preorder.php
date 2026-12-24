<?php
/**
 * Books that are paid now and delivered on the day they come out.
 *
 * Closed until the owner switches it on, enters the wording of the required checkbox and has a
 * published terms page. A book also needs a day in the future and the owner's choice to offer it.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Reservations;

defined( 'ABSPATH' ) || exit;

const PREORDER_OPTION = 'publileaf_preorders';
// On the book: it is offered before its day.
const PREORDER_META  = '_publileaf_preorder';
const PREORDER_FIELD = 'publileaf/preorder-terms';
// The same box in the classic checkout.
const PREORDER_INPUT = 'publileaf_preorder_terms';
// On the order: the text the buyer agreed to and when.
const PREORDER_TERMS_META = '_publileaf_preorder_terms';
// On the order line: the day that was promised with the order.
const PREORDER_DAY_META = '_publileaf_preorder_day';
// On an order line: its book, also when the product is gone.
const PREORDER_BOOK_META = '_publileaf_preorder_book';
// In the visitor's session: the text and the days the last checkout page showed.
const PREORDER_SEEN = 'publileaf_preorder_seen';

/**
 * The owner's choices for the whole shop.
 *
 * @return array{sales: string, terms: string, note: string}
 */
function preorder_settings(): array {
	$saved = get_option( PREORDER_OPTION );
	$saved = is_array( $saved ) ? $saved : array();
	$text  = static fn( string $key ): string => is_string( $saved[ $key ] ?? null ) ? trim( $saved[ $key ] ) : '';
	return array(
		'sales' => in_array( $saved['sales'] ?? '', array( 'test', 'yes' ), true ) ? $saved['sales'] : 'no',
		'terms' => $text( 'terms' ),
		'note'  => $text( 'note' ),
	);
}

/**
 * What keeps the shop from taking preorders: 'off', 'terms', 'page', 'checkout' or 'store'. Empty when nothing does.
 */
function preorder_problem(): string {
	$settings = preorder_settings();
	if ( ! available() || 'no' === $settings['sales'] ) {
		return 'off';
	}
	if ( '' === $settings['terms'] ) {
		return 'terms';
	}
	$page = (int) wc_get_page_id( 'terms' );
	if ( $page < 1 || 'publish' !== get_post_status( $page ) ) {
		return 'page';
	}
	if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
		return 'checkout';
	}
	try {
		require_store_settings();
	} catch ( Import\Epub_Error ) {
		return 'store';
	}
	return '';
}

/**
 * Whether this visitor can preorder at all. A test is open only for people who manage the shop.
 */
function preorders_open(): bool {
	return '' === preorder_problem() && ( 'yes' === preorder_settings()['sales'] || can_manage() );
}

/**
 * Whether the owner offers a book before its day.
 *
 * @param int $book_id Book.
 */
function preorder_book( int $book_id ): bool {
	return '1' === get_post_meta( $book_id, PREORDER_META, true );
}

/**
 * Midnight of the day a book comes out, or 0 without a day.
 *
 * @param int $book_id Book.
 */
function release_time( int $book_id ): int {
	$day = Reservations\settings( $book_id )['release'];
	return '' === $day ? 0 : ( new \DateTimeImmutable( $day . ' 00:00', wp_timezone() ) )->getTimestamp();
}

/**
 * Whether the day of a book has come.
 *
 * @param int $book_id Book.
 */
function is_released( int $book_id ): bool {
	$time = release_time( $book_id );
	return $time > 0 && $time <= time();
}

/**
 * The book of a product that waits for its day, or 0. Until then only a preorder can buy it.
 *
 * @param \WC_Product $product Product.
 */
function held_book( \WC_Product $product ): int {
	$record  = $product->get_meta( RELEASE_META );
	$book_id = is_array( $record ) ? ( $record['book'] ?? 0 ) : 0;
	return is_int( $book_id ) && $book_id > 0 && preorder_book( $book_id ) && ! is_released( $book_id ) ? $book_id : 0;
}

/**
 * When a product that can be preordered now comes out, otherwise 0.
 *
 * @param mixed $product Product.
 */
function preorder_release( $product ): int {
	$book_id = $product instanceof \WC_Product ? held_book( $product ) : 0;
	if ( ! $book_id || ! preorders_open() || 'publish' !== shop_status( $product ) || ! sellable_shape( $product )
		|| ! $product->is_virtual() || (float) $product->get_price() <= 0 || ! Catalogue\public_listing( $book_id ) ) {
		return 0;
	}
	$record = $product->get_meta( RELEASE_META );
	return awaits_file( $product->get_id(), $record ) || sale_recorded( $product->get_id(), $record ) ? release_time( $book_id ) : 0;
}

/**
 * A day in the words of the website.
 *
 * @param int $time Time.
 */
function day_text( int $time ): string {
	return (string) wp_date( get_option( 'date_format' ), $time );
}

/**
 * Offer a book before its day.
 *
 * @param int $book_id Book.
 * @return string Empty when saved, otherwise 'forbidden', 'no_product', 'on_sale' or 'day_needed'.
 */
function offer_preorder( int $book_id ): string {
	if ( ! may_preorder( $book_id ) ) {
		return 'forbidden';
	}
	if ( preorder_book( $book_id ) ) {
		return '';
	}
	if ( release_time( $book_id ) <= time() ) {
		return 'day_needed';
	}
	if ( ! preorder_product( $book_id ) ) {
		return 'no_product';
	}
	// Also an older product of the book that is still sold.
	foreach ( book_product_ids( array( $book_id ) ) as $id ) {
		$product = wc_get_product( $id );
		if ( $product && $product->is_purchasable() ) {
			return 'on_sale';
		}
	}
	update_post_meta( $book_id, PREORDER_META, '1' );
	return '';
}

/**
 * Take no more preorders for a book.
 *
 * @param int $book_id Book.
 * @return string Empty when saved, otherwise 'forbidden'.
 */
function stop_preorder( int $book_id ): string {
	if ( ! may_preorder( $book_id ) ) {
		return 'forbidden';
	}
	delete_post_meta( $book_id, PREORDER_META );
	// A book that is on normal sale now is delivered to those who preordered it, too.
	plan_delivery();
	return '';
}

/**
 * The published products made from these books.
 *
 * @param int[] $book_ids Books.
 * @return int[]
 */
function book_product_ids( array $book_ids ): array {
	return ! $book_ids ? array() : array_map(
		'intval',
		get_posts(
			array(
				'post_type'   => PRODUCT_TYPES,
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only while books are offered for preorder.
					array(
						'key'     => RELEASE_BOOK_META,
						'value'   => $book_ids,
						'compare' => 'IN',
					),
				),
			)
		)
	);
}

/**
 * The books the owner offers before their day.
 *
 * @return int[]
 */
function offered_books(): array {
	return get_posts(
		array(
			'post_type'   => Catalogue\BOOK_TYPE,
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_key'    => PREORDER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'  => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
}

/**
 * The products that can be preordered now.
 *
 * @return int[]
 */
function preorder_product_ids(): array {
	if ( ! preorders_open() ) {
		return array();
	}
	return array_values( array_filter( book_product_ids( offered_books() ), static fn( int $id ): bool => preorder_release( wc_get_product( $id ) ) > 0 ) );
}

/**
 * A book that came out with its file stays out when its day is changed later.
 *
 * @param int $book_id Book.
 */
function end_preorder_when_out( int $book_id ): void {
	$product = preorder_book( $book_id ) && is_released( $book_id ) ? preorder_product( $book_id ) : null;
	if ( $product && ! awaits_file( $product->get_id(), $product->get_meta( RELEASE_META ) ) ) {
		delete_post_meta( $book_id, PREORDER_META );
	}
}

/**
 * Whether this account decides about preorders of a book.
 *
 * @param int $book_id Book.
 */
function may_preorder( int $book_id ): bool {
	return can_manage() && current_user_can( 'publish_products' ) && current_user_can( Catalogue\PUBLISH_BOOKS ) && null !== Catalogue\editable_draft( $book_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
}

/**
 * The product a preorder of this book buys, or null.
 *
 * @param int $book_id Book.
 */
function preorder_product( int $book_id ): ?\WC_Product {
	$waiting = waiting_product( $book_id );
	if ( $waiting ) {
		return $waiting;
	}
	$product = wc_get_product( (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true ) );
	$record  = $product instanceof \WC_Product ? $product->get_meta( RELEASE_META ) : null;
	return is_array( $record ) && ( $record['book'] ?? null ) === $book_id && sale_recorded( $product->get_id(), $record ) ? $product : null;
}

/**
 * When the preorders in the cart come out. Empty without one.
 *
 * @return int[]
 */
function cart_preorders(): array {
	$times = array();
	foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $item ) {
		$times[] = preorder_release( $item['data'] ?? null );
	}
	return array_values( array_filter( $times ) );
}

/**
 * The prices of the preorders in the cart, by product.
 *
 * @return array<int, float>
 */
function cart_preorder_prices(): array {
	$prices = array();
	foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $item ) {
		if ( preorder_release( $item['data'] ?? null ) ) {
			$prices[ $item['data']->get_id() ] = (float) $item['data']->get_price();
		}
	}
	ksort( $prices );
	return $prices;
}

/**
 * What a buyer has to know before paying.
 *
 * @param string $price Price as WooCommerce prints it, or an empty string where the total stands beside it.
 * @param int[]  $times When the books come out.
 * @return string Markup.
 */
function preorder_notice( string $price, array $times ): string {
	/* translators: 1: Price, 2: Date. */
	$priced = _n( 'Preorder: you pay the full price of %1$s now. The e-book comes out on %2$s at the latest. You can download it from then on.', 'Preorder: you pay the full price of %1$s now. The last of these e-books comes out on %2$s at the latest. You can download each one from its day on.', count( $times ), 'publileaf' );
	/* translators: %s: Date. */
	$total = _n( 'Preorder: you pay the total of this order now. The e-book comes out on %s at the latest. You can download it from then on.', 'Preorder: you pay the total of this order now. The last of these e-books comes out on %s at the latest. You can download each one from its day on.', count( $times ), 'publileaf' );
	$day   = esc_html( day_text( max( $times ) ) );
	$note  = preorder_settings()['note'];
	return '<p class="publileaf-preorder-note">' . ( '' === $price ? sprintf( esc_html( $total ), $day ) : sprintf( esc_html( $priced ), wp_kses_post( $price ), $day ) )
		. ( '' === $note ? '' : ' ' . esc_html( $note ) ) . '</p>';
}

/**
 * Print that on the product page.
 */
function preorder_product_note(): void {
	global $product;
	$time = preorder_release( $product );
	if ( $time ) {
		echo preorder_notice( wc_price( wc_get_price_including_tax( $product ) ), array( $time ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
	}
}

/**
 * The same for everything in the cart, or an empty string. The amount can still change on the page.
 */
function preorder_cart_notice(): string {
	$times = cart_preorders();
	if ( WC()->session ) {
		WC()->session->set( PREORDER_SEEN, $times ? preorder_details( $times, cart_preorder_prices() ) : null );
	}
	return $times ? preorder_notice( '', $times ) : '';
}

/**
 * Stands for the texts, days and prices a buyer agrees to.
 *
 * @param int[]             $times  When the books come out.
 * @param array<int, float> $prices Prices by product. Those of an existing order are fixed.
 */
function preorder_details( array $times, array $prices = array() ): string {
	$settings = preorder_settings();
	sort( $times );
	return md5( (string) wp_json_encode( array( $settings['terms'], $settings['note'], $times, $prices ) ) );
}

/**
 * Whether the texts, a day or a price changed after the visitor opened the checkout. Without such a page there is nothing to compare.
 */
function preorder_changed(): bool {
	$times = cart_preorders();
	$seen  = $times && WC()->session ? WC()->session->get( PREORDER_SEEN ) : null;
	return is_string( $seen ) && preorder_details( $times, cart_preorder_prices() ) !== $seen;
}

/**
 * Message for that case.
 */
function preorder_changed_error(): string {
	return __( 'The details of this preorder have just changed. Reload the page, check them and order again.', 'publileaf' );
}

/**
 * Print that above the payment methods of the classic checkout.
 */
function preorder_classic_notice(): void {
	echo preorder_cart_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
}

/**
 * Name the button on product pages and in lists.
 *
 * @param string $text    Text.
 * @param mixed  $product Product.
 */
function preorder_button_text( string $text, $product = null ): string {
	return preorder_release( $product ) ? __( 'Preorder', 'publileaf' ) : $text;
}

/**
 * One copy for each order, as for any file.
 *
 * @param bool  $individually Whether WooCommerce sells one at a time.
 * @param mixed $product      Product.
 */
function preorder_sold_individually( bool $individually, $product ): bool {
	return $individually || preorder_release( $product ) > 0;
}

/**
 * Tell search engines that the book can be preordered, not bought.
 *
 * @param mixed $offer   Offer.
 * @param mixed $product Product.
 */
function preorder_structured_data( $offer, $product ) {
	$time = preorder_release( $product );
	if ( $time && is_array( $offer ) ) {
		$offer['availability']       = 'https://schema.org/PreOrder';
		$offer['availabilityStarts'] = wp_date( 'Y-m-d', $time );
	}
	return $offer;
}

/**
 * Keep preorders in orders of their own. Everything else is delivered at once under other terms.
 */
function validate_preorder_cart(): void {
	$preorders = count( cart_preorders() );
	if ( ! $preorders || count( WC()->cart->get_cart() ) === $preorders ) {
		return;
	}
	$message = __( 'Preorders need an order of their own. Remove either the preordered books or the other items from the cart and order them afterwards.', 'publileaf' );
	if ( ! wc_has_notice( $message, 'error' ) ) {
		wc_add_notice( $message, 'error' );
	}
}

/**
 * Show the day next to a book in cart and checkout.
 *
 * @param array $data Details.
 * @param array $item Cart item.
 */
function preorder_cart_day( array $data, array $item ): array {
	$time = preorder_release( $item['data'] ?? null );
	if ( $time ) {
		$data[] = array(
			'key'   => __( 'Preorder, comes out on', 'publileaf' ),
			'value' => day_text( $time ),
		);
	}
	return $data;
}

/**
 * Note on the order line that it is a preorder and which day was promised.
 *
 * @param mixed $item   Order line being made from the cart.
 * @param mixed $key    Cart item key.
 * @param mixed $values Cart item.
 */
function note_preorder( $item, $key = '', $values = array() ): void {
	if ( ! $item instanceof \WC_Order_Item_Product ) {
		return;
	}
	$time = preorder_release( $values['data'] ?? null );
	if ( $time ) {
		$item->update_meta_data( PREORDER_DAY_META, wp_date( 'Y-m-d', $time ) );
		$item->update_meta_data( PREORDER_BOOK_META, held_book( $values['data'] ) );
	} else {
		$item->delete_meta_data( PREORDER_DAY_META );
		$item->delete_meta_data( PREORDER_BOOK_META );
	}
}

/**
 * The preordered lines of an order.
 *
 * @param \WC_Order $order Order.
 * @return \WC_Order_Item_Product[]
 */
function preordered_items( \WC_Order $order ): array {
	return array_filter( $order->get_items(), static fn( $item ): bool => $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( PREORDER_DAY_META ) );
}

/**
 * Show the day in the order and its emails. A day that was moved counts for earlier orders too.
 *
 * @param mixed $shown Details WooCommerce shows.
 * @param mixed $item  Order line.
 */
function preorder_item_day( $shown, $item ) {
	$day = is_array( $shown ) && $item instanceof \WC_Order_Item_Product ? (string) $item->get_meta( PREORDER_DAY_META ) : '';
	if ( '' === $day ) {
		return $shown;
	}
	$product = $item->get_product();
	$record  = $product ? $product->get_meta( RELEASE_META ) : null;
	$time    = is_array( $record ) ? release_time( (int) ( $record['book'] ?? 0 ) ) : 0;
	$text    = day_text( $time ? $time : ( new \DateTimeImmutable( $day . ' 00:00', wp_timezone() ) )->getTimestamp() );
	$key     = __( 'Preorder, comes out on', 'publileaf' );
	// WooCommerce prints these two fields.
	$shown['publileaf_preorder'] = (object) array(
		'key'           => PREORDER_DAY_META,
		'value'         => $text,
		'display_key'   => $key,
		'display_value' => '<p>' . esc_html( $text ) . '</p>',
	);
	return $shown;
}

/**
 * Message when the box is left empty.
 */
function preorder_error(): string {
	return __( 'Please confirm the note about the preorder.', 'publileaf' );
}

/**
 * Add the required box to the block checkout, for carts with a preorder only.
 */
function register_preorder_field(): void {
	$ids = preorder_product_ids();
	if ( ! $ids ) {
		return;
	}
	woocommerce_register_additional_checkout_field(
		array(
			'id'            => PREORDER_FIELD,
			'label'         => preorder_settings()['terms'],
			'location'      => 'order',
			'type'          => 'checkbox',
			'required'      => cart_rule( array( 'contains' => array( 'enum' => $ids ) ) ),
			'hidden'        => cart_rule( array( 'not' => array( 'contains' => array( 'enum' => $ids ) ) ) ),
			'error_message' => preorder_error(),
		)
	);
}

/**
 * Print the same box in the classic checkout, above the payment methods.
 */
function classic_preorder_field(): void {
	if ( cart_preorders() ) {
		classic_box( PREORDER_INPUT, preorder_settings()['terms'] );
	}
}

/**
 * Refuse a classic checkout without the box. Express buttons do not send it, so they cannot preorder.
 *
 * @param array     $data   Posted checkout data.
 * @param \WP_Error $errors Checkout errors.
 */
function validate_classic_preorder( array $data, \WP_Error $errors ): void {
	if ( preorder_changed() ) {
		$errors->add( PREORDER_INPUT, preorder_changed_error() );
	} elseif ( cart_preorders() && empty( $_POST[ PREORDER_INPUT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$errors->add( PREORDER_INPUT, preorder_error() );
	}
}

/**
 * Keep the text a buyer agreed to in the classic checkout. Payment methods that make the order
 * themselves skip the check above, so it is refused here as well.
 *
 * @param \WC_Order $order New order.
 * @throws \Exception With the message for the buyer.
 */
function save_classic_preorder( \WC_Order $order ): void {
	if ( ! cart_preorders() ) {
		// An order of an earlier try is used again.
		$order->delete_meta_data( PREORDER_TERMS_META );
		return;
	}
	if ( empty( $_POST[ PREORDER_INPUT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		throw new \Exception( esc_html( preorder_error() ) );
	}
	save_preorder_terms( $order );
}

/**
 * Keep the text a buyer agreed to in the block checkout.
 *
 * @param \WC_Order        $order   Order.
 * @param \WP_REST_Request $request Request.
 */
function save_block_preorder( \WC_Order $order, \WP_REST_Request $request ): void {
	if ( null === $request['id'] ) {
		note_cart_preorders( $order );
	}
	$fields = $request['additional_fields'];
	$given  = is_array( $fields ) ? ( $fields[ PREORDER_FIELD ] ?? null ) : null;
	if ( ! preordered_items( $order ) || ( null !== $given && ! rest_sanitize_boolean( $given ) ) ) {
		$order->delete_meta_data( PREORDER_TERMS_META );
	} elseif ( null !== $given ) {
		save_preorder_terms( $order );
	}
	// Without the field the request changes something else, such as the payment method.
}

/**
 * Bring the lines up to date. WooCommerce keeps those of an earlier try while the cart is the same,
 * although a day may have come or moved.
 *
 * @param \WC_Order $order Order made from the cart.
 */
function note_cart_preorders( \WC_Order $order ): void {
	$products = array();
	foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $entry ) {
		$products[ (int) ( empty( $entry['variation_id'] ) ? $entry['product_id'] : $entry['variation_id'] ) ] = $entry['data'];
	}
	foreach ( $order->get_items() as $item ) {
		if ( $item instanceof \WC_Order_Item_Product && isset( $products[ line_product_id( $item ) ] ) ) {
			note_preorder( $item, '', array( 'data' => $products[ line_product_id( $item ) ] ) );
			$item->save();
		}
	}
}

/**
 * When the books of an unpaid order come out that are not out yet. An order made by hand gets the days here.
 *
 * @param \WC_Order $order Order.
 * @return int[]
 */
function unpaid_preorders( \WC_Order $order ): array {
	$times = array();
	foreach ( $order->get_items() as $item ) {
		$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
		$book_id = $product ? held_book( $product ) : 0;
		if ( ! $book_id ) {
			continue;
		}
		$times[] = release_time( $book_id );
		if ( '' === (string) $item->get_meta( PREORDER_DAY_META ) ) {
			$item->update_meta_data( PREORDER_DAY_META, wp_date( 'Y-m-d', release_time( $book_id ) ) );
			$item->update_meta_data( PREORDER_BOOK_META, $book_id );
			$item->save();
		}
	}
	return $times;
}

/**
 * Whether an unpaid order has a preorder of a book that was taken off sale since.
 *
 * @param \WC_Order $order Order.
 */
function withdrawn_preorder( \WC_Order $order ): bool {
	foreach ( $order->get_items() as $item ) {
		$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
		$book_id = $product ? held_book( $product ) : 0;
		if ( $book_id && ( 'publish' !== shop_status( $product ) || ! Catalogue\public_listing( $book_id ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * What a buyer reads who wants to pay such an order.
 */
function withdrawn_error(): string {
	return __( 'This book is not available any more, so the order cannot be paid. Please contact the shop.', 'publileaf' );
}

/**
 * Show note and box on the page that pays an existing order, unless the buyer agreed before.
 */
function pay_page_preorder(): void {
	$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
	$times = $order instanceof \WC_Order ? unpaid_preorders( $order ) : array();
	if ( $times && '' === preorder_terms( $order ) && '' !== preorder_settings()['terms'] ) {
		echo preorder_notice( '', $times ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
		echo '<input type="hidden" name="publileaf_preorder_details" value="' . esc_attr( preorder_details( $times ) ) . '">';
		classic_box( PREORDER_INPUT, preorder_settings()['terms'] );
	}
}

/**
 * Take no payment there without the box. WooCommerce checked its nonce and the key of the order.
 *
 * @param \WC_Order $order Order.
 */
function validate_pay_page_preorder( \WC_Order $order ): void {
	if ( withdrawn_preorder( $order ) ) {
		wc_add_notice( withdrawn_error(), 'error' );
		return;
	}
	$times = unpaid_preorders( $order );
	if ( ! $times || '' !== preorder_terms( $order ) || '' === preorder_settings()['terms'] ) {
		return;
	}
	if ( empty( $_POST[ PREORDER_INPUT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		wc_add_notice( preorder_error(), 'error' );
		return;
	}
	// What is kept has to be what the page showed.
	if ( ( $_POST['publileaf_preorder_details'] ?? '' ) !== preorder_details( $times ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Only compared.
		wc_add_notice( preorder_changed_error(), 'error' );
		return;
	}
	save_preorder_terms( $order );
	$order->save();
}

/**
 * Start every checkout page with empty boxes. WooCommerce keeps a tick for the next order,
 * which would then count as consent nobody gave.
 *
 * @param string $html Block with the fields.
 */
function forget_ticked_boxes( string $html ): string {
	$customer = WC()->customer;
	if ( ! $customer || is_admin() ) {
		return $html;
	}
	$ticked = array_filter( array( '_wc_other/' . PREORDER_FIELD, CONSENT_BLOCK_META ), static fn( string $key ): bool => $customer->meta_exists( $key ) );
	foreach ( $ticked as $key ) {
		$customer->delete_meta_data( $key );
	}
	if ( $ticked ) {
		$customer->save();
	}
	return $html;
}

/**
 * Write the text and the time to the order.
 *
 * @param \WC_Order $order Order.
 */
function save_preorder_terms( \WC_Order $order ): void {
	$settings = preorder_settings();
	$order->update_meta_data(
		PREORDER_TERMS_META,
		array(
			'text' => $settings['terms'],
			'note' => $settings['note'],
			'time' => gmdate( 'c' ),
		)
	);
}

/**
 * The text a buyer agreed to, or an empty string.
 *
 * @param \WC_Order $order Order.
 */
function preorder_terms( \WC_Order $order ): string {
	$terms = $order->get_meta( PREORDER_TERMS_META );
	return is_array( $terms ) ? (string) ( $terms['text'] ?? '' ) : '';
}

/**
 * Take no payment for a preorder without the box, whatever way the order was made in the block checkout.
 *
 * @param \WC_Order $order  Order.
 * @param \WP_Error $errors Errors.
 */
function validate_preorder_payment( \WC_Order $order, \WP_Error $errors ): void {
	if ( withdrawn_preorder( $order ) ) {
		$errors->add( PREORDER_INPUT, withdrawn_error() );
	} elseif ( preorder_changed() ) {
		$errors->add( PREORDER_INPUT, preorder_changed_error() );
	} elseif ( unpaid_preorders( $order ) && '' === preorder_terms( $order ) ) {
		$errors->add( PREORDER_INPUT, preorder_error() );
	}
}

/**
 * Name the button that orders in the classic checkout.
 *
 * @param string $text Text.
 */
function preorder_order_button( string $text ): string {
	return cart_preorders() ? __( 'Order with obligation to pay', 'publileaf' ) : $text;
}

/**
 * Name it in the block checkout, which reads the text from its markup.
 *
 * @param string $html Block.
 */
function preorder_block_button( string $html ): string {
	if ( ! cart_preorders() ) {
		return $html;
	}
	$tag = new \WP_HTML_Tag_Processor( $html );
	if ( $tag->next_tag( 'DIV' ) ) {
		$tag->set_attribute( 'data-place-order-button-label', __( 'Order with obligation to pay', 'publileaf' ) );
	}
	return $tag->get_updated_html();
}

/**
 * Put the note and the box above the payment methods, because their own buttons, such as Apple Pay,
 * sit among them. The block checkout keeps the order of its markup.
 *
 * @param string $html Block with the fields.
 */
function preorder_fields_first( string $html ): string {
	$notice  = preorder_cart_notice();
	$block   = static fn( string $name ): string => '<div\b[^>]*\bdata-block-name="woocommerce/checkout-' . $name . '-block"[^>]*>';
	$payment = '~' . $block( 'payment' ) . '~';
	if ( '' === $notice ) {
		return $html;
	}
	if ( ! preg_match( $payment, $html ) ) {
		return $notice . $html;
	}
	// A page without this block gets it here. WooCommerce would add it below the payment methods.
	$box = '<div data-block-name="woocommerce/checkout-additional-information-block" class="wp-block-woocommerce-checkout-additional-information-block"></div>';
	// The whole block with everything nested in it.
	if ( preg_match( '~' . $block( 'additional-information' ) . '((?:(?!</?div\b).|<div\b[^>]*>(?1)</div>)*+)</div>~s', $html, $found ) ) {
		$box  = $found[0];
		$html = str_replace( $box, '', $html );
	}
	return preg_replace_callback( $payment, static fn( array $start ): string => $notice . $box . $start[0], $html, 1 ) ?? $notice . $html;
}

/**
 * Repeat in the order email what the buyer agreed to.
 *
 * @param mixed $order         Order.
 * @param bool  $sent_to_admin Whether the shop gets this email.
 * @param bool  $plain_text    Whether the email has no markup.
 */
function preorder_email_note( $order, bool $sent_to_admin = false, bool $plain_text = false ): void {
	$terms = $order instanceof \WC_Order ? $order->get_meta( PREORDER_TERMS_META ) : null;
	if ( ! is_array( $terms ) ) {
		return;
	}
	/* translators: %s: Text of the box at checkout. */
	$lines = array_filter( array( (string) ( $terms['note'] ?? '' ), sprintf( __( 'You confirmed for your preorder: %s', 'publileaf' ), (string) ( $terms['text'] ?? '' ) ) ) );
	foreach ( $lines as $line ) {
		echo $plain_text ? "\n" . esc_html( wp_strip_all_tags( $line ) ) . "\n" : '<p>' . esc_html( $line ) . '</p>';
	}
}

/**
 * Show it on the order screen.
 *
 * @param \WC_Order $order Order.
 */
function preorder_admin_note( \WC_Order $order ): void {
	$terms = $order->get_meta( PREORDER_TERMS_META );
	if ( ! is_array( $terms ) ) {
		return;
	}
	$time = strtotime( (string) ( $terms['time'] ?? '' ) );
	/* translators: 1: Date and time, 2: Text of the box at checkout. */
	echo '<p>' . esc_html( sprintf( __( 'Preorder. The buyer confirmed on %1$s: %2$s', 'publileaf' ), wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $time ? $time : null ), (string) ( $terms['text'] ?? '' ) ) ) . '</p>';
}

/**
 * Include it in the export of a buyer's personal data.
 *
 * @param array     $data  Exported values.
 * @param \WC_Order $order Order.
 */
function export_preorder( array $data, \WC_Order $order ): array {
	if ( '' !== preorder_terms( $order ) ) {
		$data[] = array(
			'name'  => __( 'Preorder', 'publileaf' ),
			'value' => preorder_terms( $order ),
		);
	}
	return $data;
}
