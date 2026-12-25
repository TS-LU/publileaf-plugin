<?php
/**
 * Optional consent to an immediate download, recorded at checkout.
 *
 * Covers carts with PubliLeaf products in the classic and the Block checkout.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

defined( 'ABSPATH' ) || exit;

const CONSENT_OPTION = 'publileaf_digital_consent';
const CONSENT_FIELD  = 'publileaf/digital-consent';
// The same box with the wording for an order that also holds a preorder. The text of a field is fixed.
const CONSENT_MIXED_FIELD = 'publileaf/digital-consent-mixed';
const CONSENT_META        = '_publileaf_digital_consent';
// Which of the two wordings the classic checkout printed, sent back with the tick.
const CONSENT_SHOWN = 'publileaf_digital_consent_shown';
// Where WooCommerce stores an order field of the Block checkout. Spelled out
// because older releases lack the class constant and these hooks always run.
const CONSENT_BLOCK_META = '_wc_other/publileaf/digital-consent';
const CONSENT_MIXED_META = '_wc_other/publileaf/digital-consent-mixed';
// What the buyer read at the checkout, so that later wording never speaks for an earlier order.
const CONSENT_TEXT_META = '_publileaf_digital_consent_text';

/**
 * Whether the shop asks for consent.
 */
function consent_required(): bool {
	return available() && (bool) get_option( CONSENT_OPTION, false );
}

/**
 * Text next to the checkbox.
 *
 * @param bool $beside Whether a preorder stands beside the e-book.
 */
function consent_label( bool $beside = false ): string {
	if ( $beside ) {
		return __( 'I expressly agree that the download of the e-books available at once may start before the withdrawal period ends. I know that I lose my right of withdrawal for each of these e-books once its download starts.', 'publileaf' );
	}
	return __( 'I expressly agree that the download may start before the withdrawal period ends. I know that I lose my right of withdrawal once the download starts.', 'publileaf' );
}

/**
 * What the order email says about it.
 *
 * @param bool $beside Whether a preorder stands beside the e-book.
 */
function consent_confirmation( bool $beside = false ): string {
	if ( $beside ) {
		return __( 'You expressly agreed that the download of the e-books available at once may start before the withdrawal period ends. You confirmed that you lose your right of withdrawal for each of these e-books once its download starts.', 'publileaf' );
	}
	return __( 'You expressly agreed that the download may start before the withdrawal period ends. You confirmed that you lose your right of withdrawal once the download starts.', 'publileaf' );
}

/**
 * Keep the wording and the time with the order.
 *
 * @param \WC_Order $order Order, not saved here.
 * @param bool      $beside Whether the box spoke of an order with a preorder.
 */
function note_consent( \WC_Order $order, bool $beside = false ): void {
	$order->update_meta_data(
		CONSENT_TEXT_META,
		array(
			'text' => consent_label( $beside ),
			'note' => consent_confirmation( $beside ),
			'time' => gmdate( 'c' ),
		)
	);
}

/**
 * The wording an order keeps. Orders from before 1.3.0 have none.
 *
 * @param \WC_Order $order Order.
 * @return array{text: string, note: string, time: string}
 */
function noted_consent( \WC_Order $order ): array {
	$saved = $order->get_meta( CONSENT_TEXT_META );
	$empty = array(
		'text' => '',
		'note' => '',
		'time' => '',
	);
	return is_array( $saved ) ? array_map( 'strval', array_intersect_key( $saved, $empty ) + $empty ) : $empty;
}

/**
 * Message when the box is left empty.
 */
function consent_error(): string {
	return __( 'Please consent to the immediate download to order this book.', 'publileaf' );
}

/**
 * Add the switch under Settings, General.
 */
function register_consent_setting(): void {
	register_setting(
		'general',
		CONSENT_OPTION,
		array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => false,
		)
	);
	if ( ! available() ) {
		return;
	}
	add_settings_field(
		CONSENT_OPTION,
		__( 'PubliLeaf download consent', 'publileaf' ),
		static function (): void {
			printf(
				'<label><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s> %3$s</label>',
				esc_attr( CONSENT_OPTION ),
				checked( (bool) get_option( CONSENT_OPTION, false ), true, false ),
				esc_html__( 'Require consent to an immediate download at checkout', 'publileaf' )
			);
			echo '<p class="description">' . esc_html__( 'Have the wording checked for your shop before you sell. PubliLeaf does not decide whether it meets your legal duties.', 'publileaf' ) . '</p>';
		},
		'general'
	);
}

/**
 * The Block checkout evaluates these rules in the browser and again on the server.
 */
function register_block_consent(): void {
	if ( ! consent_required() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
		return;
	}
	$ids = published_books();
	if ( ! $ids ) {
		return;
	}
	$at_once = array( 'contains' => array( 'enum' => $ids ) );
	$waiting = preorder_product_ids();
	if ( ! $waiting ) {
		register_consent_field( CONSENT_FIELD, consent_label(), $at_once, array( 'not' => $at_once ) );
		return;
	}
	// Two boxes, of which a cart shows at most one: with and without a preorder beside the e-book.
	$preorder = array( 'contains' => array( 'enum' => $waiting ) );
	$alone    = array( 'allOf' => array( $at_once, array( 'not' => $preorder ) ) );
	$both     = array( 'allOf' => array( $at_once, $preorder ) );
	register_consent_field( CONSENT_FIELD, consent_label(), $alone, array( 'not' => $alone ) );
	register_consent_field( CONSENT_MIXED_FIELD, consent_label( true ), $both, array( 'not' => $both ) );
}

/**
 * Add one of those boxes.
 *
 * @param string $id       Field.
 * @param string $label    Text.
 * @param array  $required Rule for the products in the cart that asks for the box.
 * @param array  $hidden   Rule that hides it.
 */
function register_consent_field( string $id, string $label, array $required, array $hidden ): void {
	woocommerce_register_additional_checkout_field(
		array(
			'id'            => $id,
			'label'         => $label,
			'location'      => 'order',
			'type'          => 'checkbox',
			'required'      => cart_rule( $required ),
			'hidden'        => cart_rule( $hidden ),
			'error_message' => consent_error(),
		)
	);
}

/**
 * The published products of PubliLeaf that are delivered at once.
 *
 * @return int[]
 */
function published_books(): array {
	$ids = get_posts(
		array(
			'post_type'   => PRODUCT_TYPES,
			'post_status' => 'publish',
			'numberposts' => -1,
			'fields'      => 'ids',
			// Only shops with the box switched on run this lookup.
			'meta_key'    => RELEASE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		)
	);
	return array_values( array_diff( array_map( 'intval', $ids ), preorder_product_ids() ) );
}

/**
 * A rule about the products in the cart for a field of the block checkout.
 *
 * @param array $items Rule for the list of product IDs.
 */
function cart_rule( array $items ): array {
	return array(
		'type'       => 'object',
		'properties' => array(
			'cart' => array(
				'properties' => array( 'items' => $items ),
			),
		),
	);
}

/**
 * Whether the current cart holds a PubliLeaf product that is delivered at once.
 */
function cart_needs_consent(): bool {
	if ( ! consent_required() || ! WC()->cart ) {
		return false;
	}
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( is_array( $item['data']->get_meta( RELEASE_META ) ) && ! preorder_release( $item['data'] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * With a book in the cart, let an order in the block checkout wait for entries that are still being saved.
 */
function enqueue_block_checkout(): void {
	foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $item ) {
		if ( is_array( $item['data']->get_meta( RELEASE_META ) ) ) {
			wp_enqueue_script( 'publileaf-checkout', plugins_url( 'checkout.js', __FILE__ ), array( 'wp-api-fetch' ), \PubliLeaf\VERSION, true );
			return;
		}
	}
}

/**
 * Show the checkbox in the classic checkout.
 */
function classic_consent_field(): void {
	if ( cart_needs_consent() ) {
		classic_box( CONSENT_OPTION, consent_label( (bool) cart_preorders() ), array( CONSENT_SHOWN => consent_variant() ) );
	}
}

/**
 * Which wording the current cart calls for.
 */
function consent_variant(): string {
	return cart_preorders() ? 'beside' : 'alone';
}

/**
 * Whether the classic checkout sent its tick for the wording the cart calls for now. Another tab may
 * have changed the cart since the page was printed.
 */
function consent_seen(): bool {
	// WooCommerce verifies its checkout nonces before these hooks run.
	return isset( $_POST[ CONSENT_SHOWN ] ) && consent_variant() === sanitize_key( wp_unslash( $_POST[ CONSENT_SHOWN ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
}

/**
 * Print one required box of the classic checkout.
 *
 * @param string                $name  Name of the field.
 * @param string                $label Text.
 * @param array<string, string> $shown What the text stands for. A tick given for something else is not kept.
 */
function classic_box( string $name, string $label, array $shown = array() ): void {
	// WooCommerce verifies its checkout nonces before the form is redisplayed or refreshed.
	// phpcs:disable WordPress.Security.NonceVerification.Missing
	$fields = array();
	if ( isset( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) {
		// A payment refresh sends the form as one string; only the presence of the tick is read.
		parse_str( wp_unslash( $_POST['post_data'] ), $fields ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
	$given = ! empty( $_POST[ $name ] ) || ! empty( $fields[ $name ] );
	foreach ( $shown as $key => $value ) {
		$sent  = $_POST[ $key ] ?? $fields[ $key ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared with our own value.
		$given = $given && $sent === $value;
		printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( $key ), esc_attr( $value ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	printf(
		'<p class="form-row validate-required"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="%1$s" value="1"%2$s> <span>%3$s</span></label></p>',
		esc_attr( $name ),
		checked( $given, true, false ),
		esc_html( $label )
	);
}

/**
 * Refuse a classic checkout without consent.
 *
 * @param array     $data   Posted checkout data.
 * @param \WP_Error $errors Checkout errors.
 */
function validate_classic_consent( array $data, \WP_Error $errors ): void {
	if ( cart_needs_consent() && ( empty( $_POST[ CONSENT_OPTION ] ) || ! consent_seen() ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$errors->add( CONSENT_OPTION, consent_error() );
		// The box is printed again. After a change of the cart the whole page is loaded again, because
		// the box and the note of a preorder are not part of the payment section.
		WC()->session->set( consent_seen() ? 'refresh_totals' : 'reload_checkout', true );
	}
}

/**
 * Record the time of consent on the classic order.
 *
 * @param \WC_Order $order New order.
 */
function save_classic_consent( \WC_Order $order ): void {
	if ( cart_needs_consent() && ! empty( $_POST[ CONSENT_OPTION ] ) && consent_seen() ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$order->update_meta_data( CONSENT_META, gmdate( 'c' ) );
		note_consent( $order, (bool) cart_preorders() );
	}
}

/**
 * Whether an order holds a PubliLeaf product that is delivered at once.
 *
 * @param \WC_Order $order Order.
 */
function delivers_at_once( \WC_Order $order ): bool {
	foreach ( $order->get_items() as $item ) {
		$product = $item instanceof \WC_Order_Item_Product && '' === (string) $item->get_meta( PREORDER_DAY_META ) ? $item->get_product() : null;
		if ( $product && is_array( $product->get_meta( RELEASE_META ) ) && ! held_book( $product ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Keep the wording for the Block checkout. WooCommerce stores the tick itself.
 *
 * @param \WC_Order        $order   Order.
 * @param \WP_REST_Request $request Checkout request.
 */
function save_block_consent( \WC_Order $order, \WP_REST_Request $request ): void {
	// A preordered book asks before its download, so the checkout answers only for what is delivered at once.
	$preorder = (bool) preordered_items( $order );
	if ( $preorder && ! delivers_at_once( $order ) ) {
		$order->delete_meta_data( CONSENT_BLOCK_META );
		$order->delete_meta_data( CONSENT_MIXED_META );
		$order->delete_meta_data( CONSENT_TEXT_META );
		return;
	}
	// A tick in the box that is not shown for this order counts for nothing.
	$order->delete_meta_data( $preorder ? CONSENT_BLOCK_META : CONSENT_MIXED_META );
	$fields = $request['additional_fields'];
	$given  = is_array( $fields ) ? ( $fields[ $preorder ? CONSENT_MIXED_FIELD : CONSENT_FIELD ] ?? null ) : null;
	// Without the field the request changes something else, such as the payment method.
	if ( null === $given ) {
		return;
	}
	if ( consent_required() && rest_sanitize_boolean( $given ) ) {
		note_consent( $order, $preorder );
	} else {
		$order->delete_meta_data( CONSENT_TEXT_META );
	}
}

/**
 * Whether an order records the consent.
 *
 * @param \WC_Order $order Order.
 */
function consent_given( \WC_Order $order ): bool {
	if ( '' !== (string) $order->get_meta( CONSENT_META ) ) {
		return true;
	}
	// Read the stored value directly: the field is not registered once the setting is off.
	return '1' === (string) $order->get_meta( CONSENT_BLOCK_META ) || '1' === (string) $order->get_meta( CONSENT_MIXED_META );
}

/**
 * Include the consent in WooCommerce's export of a buyer's personal data.
 *
 * @param array     $data  Names and values of one order.
 * @param \WC_Order $order Order.
 */
function export_consent( array $data, \WC_Order $order ): array {
	if ( ! consent_given( $order ) ) {
		return $data;
	}
	// Before 1.3.0 only the classic checkout stored the time.
	$noted = noted_consent( $order );
	$when  = (string) $order->get_meta( CONSENT_META );
	$time  = strtotime( '' !== $when ? $when : $noted['time'] );
	$value = $time
		/* translators: %s: Date and time. */
		? sprintf( __( 'Consented to the immediate download on %s.', 'publileaf' ), wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $time ) )
		: __( 'Consented to the immediate download with the order.', 'publileaf' );
	$data[] = array(
		'name'  => __( 'PubliLeaf download consent', 'publileaf' ),
		'value' => trim( $value . ' ' . $noted['text'] ),
	);
	return $data;
}

/**
 * Repeat the consent in the order email, which the buyer can keep.
 *
 * @param \WC_Order $order         Order.
 * @param bool      $sent_to_admin Sent to the merchant.
 * @param bool      $plain_text    Plain text email.
 */
function consent_email_note( $order, bool $sent_to_admin = false, bool $plain_text = false ): void {
	if ( ! $order instanceof \WC_Order || ! consent_given( $order ) ) {
		return;
	}
	$noted = noted_consent( $order )['note'];
	// Orders from before 1.3.0 keep the sentence their buyers agreed to.
	$text = '' !== $noted ? $noted : __( 'You asked for the download to start immediately and confirmed that you lose your right of withdrawal once it starts.', 'publileaf' );
	echo $plain_text ? "\n" . esc_html( $text ) . "\n" : '<p>' . esc_html( $text ) . '</p>';
}

/**
 * Show the consent on the order screen.
 *
 * @param \WC_Order $order Order.
 */
function consent_admin_note( \WC_Order $order ): void {
	if ( consent_given( $order ) ) {
		echo '<p>' . esc_html__( 'The buyer consented to the immediate download.', 'publileaf' ) . ' ' . esc_html( noted_consent( $order )['text'] ) . '</p>';
	}
}

/**
 * Keep the box out of what WooCommerce prints about an order: it would show today's wording, not the one
 * the buyer read. The email note and the order screen say what the order keeps.
 *
 * @param bool  $show    Whether WooCommerce shows the field.
 * @param array $field   Field of the Block checkout.
 * @param array $fields  All fields of the order.
 * @param array $context Where WooCommerce prints them.
 */
function hide_consent_field( $show, $field, $fields = array(), $context = array() ): bool {
	if ( ! $show || ! in_array( $field['id'] ?? '', array( CONSENT_FIELD, CONSENT_MIXED_FIELD ), true ) ) {
		return (bool) $show;
	}
	if ( 'AdditionalFields::render_content' === ( $context['caller'] ?? '' ) ) {
		consent_left_out( true );
	}
	return false;
}

/**
 * Whether the box was left out of the order confirmation that is being rendered.
 *
 * @param bool|null $set New state, or null to only read it.
 */
function consent_left_out( ?bool $set = null ): bool {
	static $left_out = false;
	$before          = $left_out;
	$left_out        = $set ?? $left_out;
	return $before;
}

/**
 * The same for the order screen, where the box could also be changed.
 *
 * @param array $fields Fields beside the shipping address.
 */
function hide_consent_admin_field( $fields ) {
	if ( is_array( $fields ) ) {
		unset( $fields[ CONSENT_FIELD ], $fields[ CONSENT_MIXED_FIELD ] );
	}
	return $fields;
}

/**
 * Drop the section for further details from the order confirmation when it held only the box that
 * PubliLeaf left out. Whatever else stands there stays.
 *
 * @param string $html Rendered block, after the blocks inside it.
 */
function drop_empty_order_details( $html ): string {
	$html = (string) $html;
	if ( ! consent_left_out( false ) ) {
		return $html;
	}
	$rest = (string) preg_replace( '~<h([1-6])\b.*?</h\1>~is', '', $html, 1 );
	// Things that show something without any text.
	$seen = array_fill_keys( array( 'img', 'svg', 'video', 'audio', 'iframe', 'object', 'embed', 'canvas', 'form', 'input', 'button', 'table', 'hr' ), array() );
	return '' === trim( wp_kses( $rest, $seen ) ) ? '' : $html;
}
