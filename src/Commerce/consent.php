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
const CONSENT_META   = '_publileaf_digital_consent';
// Where WooCommerce stores an order field of the Block checkout. Spelled out
// because older releases lack the class constant and these hooks always run.
const CONSENT_BLOCK_META = '_wc_other/publileaf/digital-consent';

/**
 * Whether the shop asks for consent.
 */
function consent_required(): bool {
	return available() && (bool) get_option( CONSENT_OPTION, false );
}

/**
 * Text next to the checkbox.
 */
function consent_label(): string {
	return __( 'I want the download to start immediately and know that I lose my right of withdrawal once it starts.', 'publileaf' );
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
	$ids = array_map(
		'intval',
		get_posts(
			array(
				'post_type'   => 'product',
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
				// Only shops with the consent switched on run this lookup.
				'meta_key'    => RELEASE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		)
	);
	if ( ! $ids ) {
		return;
	}
	$contains = array( 'contains' => array( 'enum' => $ids ) );
	$rule     = static fn( array $items ): array => array(
		'type'       => 'object',
		'properties' => array(
			'cart' => array(
				'properties' => array( 'items' => $items ),
			),
		),
	);
	woocommerce_register_additional_checkout_field(
		array(
			'id'            => CONSENT_FIELD,
			'label'         => consent_label(),
			'location'      => 'order',
			'type'          => 'checkbox',
			'required'      => $rule( $contains ),
			'hidden'        => $rule( array( 'not' => $contains ) ),
			'error_message' => consent_error(),
		)
	);
}

/**
 * Whether the current cart holds a PubliLeaf product.
 */
function cart_needs_consent(): bool {
	if ( ! consent_required() || ! WC()->cart ) {
		return false;
	}
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( is_array( $item['data']->get_meta( RELEASE_META ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Show the checkbox in the classic checkout.
 */
function classic_consent_field(): void {
	if ( ! cart_needs_consent() ) {
		return;
	}
	// WooCommerce verifies its checkout nonces before the form is redisplayed or refreshed.
	// phpcs:disable WordPress.Security.NonceVerification.Missing
	$fields = array();
	if ( isset( $_POST['post_data'] ) && is_string( $_POST['post_data'] ) ) {
		// A payment refresh sends the form as one string; only the presence of the tick is read.
		parse_str( wp_unslash( $_POST['post_data'] ), $fields ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}
	$given = ! empty( $_POST[ CONSENT_OPTION ] ) || ! empty( $fields[ CONSENT_OPTION ] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	printf(
		'<p class="form-row validate-required"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="%1$s" value="1"%2$s> <span>%3$s</span></label></p>',
		esc_attr( CONSENT_OPTION ),
		checked( $given, true, false ),
		esc_html( consent_label() )
	);
}

/**
 * Refuse a classic checkout without consent.
 *
 * @param array     $data   Posted checkout data.
 * @param \WP_Error $errors Checkout errors.
 */
function validate_classic_consent( array $data, \WP_Error $errors ): void {
	if ( cart_needs_consent() && empty( $_POST[ CONSENT_OPTION ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$errors->add( CONSENT_OPTION, consent_error() );
	}
}

/**
 * Record the time of consent on the classic order.
 *
 * @param \WC_Order $order New order.
 */
function save_classic_consent( \WC_Order $order ): void {
	if ( cart_needs_consent() && ! empty( $_POST[ CONSENT_OPTION ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$order->update_meta_data( CONSENT_META, gmdate( 'c' ) );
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
	return '1' === (string) $order->get_meta( CONSENT_BLOCK_META );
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
	// Only the classic checkout stores the time.
	$time  = strtotime( (string) $order->get_meta( CONSENT_META ) );
	$value = $time
		/* translators: %s: Date and time. */
		? sprintf( __( 'Consented to the immediate download on %s.', 'publileaf' ), wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $time ) )
		: __( 'Consented to the immediate download with the order.', 'publileaf' );
	$data[] = array(
		'name'  => __( 'PubliLeaf download consent', 'publileaf' ),
		'value' => $value,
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
	$text = __( 'You asked for the download to start immediately and confirmed that you lose your right of withdrawal once it starts.', 'publileaf' );
	echo $plain_text ? "\n" . esc_html( $text ) . "\n" : '<p>' . esc_html( $text ) . '</p>';
}

/**
 * Show the consent on the order screen.
 *
 * @param \WC_Order $order Order.
 */
function consent_admin_note( \WC_Order $order ): void {
	if ( consent_given( $order ) ) {
		echo '<p>' . esc_html__( 'The buyer consented to the immediate download.', 'publileaf' ) . '</p>';
	}
}
