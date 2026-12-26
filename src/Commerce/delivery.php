<?php
/**
 * Delivers preorders on the day a book comes out.
 *
 * Each preordered line of an order is delivered on its own: its download is locked until then,
 * and afterwards the buyer gets one email with the link. An order is complete once all its lines
 * are. A task looks once an hour, so nothing is lost when a request stops half way.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const DELIVERY_HOOK = 'publileaf_deliver_preorders';
// Where a run that took too long goes on.
const DELIVERY_CURSOR = 'publileaf_preorder_cursor';
// On an order: something is still to be delivered or an email is still to be sent.
const PENDING_META = '_publileaf_preorder_pending';
// The order a run is working on. Left over only when the run was stopped by force.
const DELIVERY_WORKING = 'publileaf_preorder_working';
// Orders whose email was given up and of which the shop was not told yet.
const DELIVERY_UNSENT = 'publileaf_preorder_unsent';
// On an order: tries of the email about the last delivery and the time of the last one. Missing once it is sent.
const RELEASE_MAIL_META = '_publileaf_preorder_mail';
// Products and days for which the shop was told that a file is missing.
const FILE_ALERTS = 'publileaf_preorder_alerts';
// On an order: consent to a download within the withdrawal period, by product.
const DOWNLOAD_CONSENT_META = '_publileaf_download_consent';
// Days after the order, or its payment if that came later, in which a download asks for consent.
const ASK_CONSENT_DAYS = 21;
// On an order line: it was given back before its book came out, so nobody waits for it.
const GIVEN_BACK_META = '_publileaf_preorder_given_back';
// On an order line: when its book was delivered.
const DELIVERED_META = '_publileaf_preorder_delivered';
// On an order: when PubliLeaf completed it itself, after the last delivery.
const COMPLETED_META   = '_publileaf_preorder_completed';
const DELIVERY_SECONDS = 20;
// With growing pauses these take about two days.
const RELEASE_MAIL_TRIES  = 7;
const RELEASE_EMAIL_CLASS = 'PubliLeaf_Release_Email';

/**
 * Look every hour, soon after it has struck, because books come out at midnight.
 */
function schedule_deliveries(): void {
	if ( false !== get_option( PREORDER_OPTION ) && ! wp_next_scheduled( DELIVERY_HOOK ) ) {
		wp_schedule_event( ( intdiv( time(), HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS + 30, 'hourly', DELIVERY_HOOK );
	}
}

/**
 * Look soon, for example because a book got its file.
 *
 * @param int $wait Seconds until then.
 */
function plan_delivery( int $wait = 0 ): void {
	if ( ! wp_next_scheduled( DELIVERY_HOOK, array( 'soon' ) ) ) {
		wp_schedule_single_event( time() + $wait, DELIVERY_HOOK, array( 'soon' ) );
	}
}

/**
 * Whether a line was given back completely.
 *
 * @param \WC_Order              $order Order.
 * @param \WC_Order_Item_Product $item  Line.
 */
function line_refunded( \WC_Order $order, \WC_Order_Item_Product $item ): bool {
	$total = (float) $item->get_total();
	return abs( $order->get_qty_refunded_for_item( $item->get_id() ) ) >= $item->get_quantity()
		|| ( $total > 0 && (float) $order->get_total_refunded_for_item( $item->get_id() ) >= $total );
}

/**
 * What a preordered line is waiting for: 'delivered', 'refunded', 'waiting' for its day,
 * 'missing' a file although the day has come, or 'ready'.
 *
 * @param \WC_Order              $order Order.
 * @param \WC_Order_Item_Product $item  Line with the day that was promised.
 */
function line_state( \WC_Order $order, \WC_Order_Item_Product $item ): string {
	if ( '' !== (string) $item->get_meta( DELIVERED_META ) ) {
		return 'delivered';
	}
	if ( line_refunded( $order, $item ) ) {
		return 'refunded';
	}
	$product = $item->get_product();
	if ( $product && held_book( $product ) ) {
		return 'waiting';
	}
	$record = $product ? $product->get_meta( RELEASE_META ) : null;
	$time   = is_array( $record ) ? release_time( (int) ( $record['book'] ?? 0 ) ) : 0;
	// Taking no more preorders brings nothing out: the day still counts, unless everybody can buy the book now.
	if ( ( $time ? $time : promised_time( $item ) ) > time() && ! ( is_array( $record ) && $product->is_purchasable() ) ) {
		return 'waiting';
	}
	try {
		if ( is_array( $record ) ) {
			checked_downloads( $product, $record, false );
			return 'ready';
		}
	} catch ( \Exception ) {
		return 'missing';
	}
	return 'missing';
}

/**
 * Midnight of the day that was promised with the order.
 *
 * @param \WC_Order_Item_Product $item Line.
 */
function promised_time( \WC_Order_Item_Product $item ): int {
	$day = date_create_immutable( (string) $item->get_meta( PREORDER_DAY_META ) . ' 00:00', wp_timezone() );
	return $day ? $day->getTimestamp() : 0;
}

/**
 * The lines of an order that are not delivered yet.
 *
 * @param \WC_Order $order Order.
 * @return \WC_Order_Item_Product[]
 */
function undelivered_items( \WC_Order $order ): array {
	return array_filter( preordered_items( $order ), static fn( $item ): bool => '' === (string) $item->get_meta( DELIVERED_META ) );
}

/**
 * The same without lines that were given back.
 *
 * @param \WC_Order $order Order.
 * @return \WC_Order_Item_Product[]
 */
function awaited_items( \WC_Order $order ): array {
	return array_filter( undelivered_items( $order ), static fn( $item ): bool => ! line_refunded( $order, $item ) );
}

/**
 * Keep an order unpaid when it is paid on delivery. WooCommerce counts it as paid if a book has no file yet.
 *
 * @param mixed $status Status the payment method sets.
 * @param mixed $order  Order.
 */
function unpaid_until_money_came( $status, $order = null ) {
	return $order instanceof \WC_Order && preordered_items( $order ) ? 'on-hold' : $status;
}

/**
 * Give a line its day also when it is added to an order by hand, by an import or after the payment.
 *
 * @param int   $item_id  Line.
 * @param mixed $item     The same.
 * @param int   $order_id Order.
 */
function note_added_line( $item_id, $item, $order_id ): void {
	$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
	$book_id = $product ? held_book( $product ) : 0;
	$order   = $book_id ? wc_get_order( $order_id ) : null;
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	if ( '' === (string) $item->get_meta( PREORDER_DAY_META ) ) {
		$item->update_meta_data( PREORDER_DAY_META, wp_date( 'Y-m-d', release_time( $book_id ) ) );
		$item->update_meta_data( PREORDER_BOOK_META, $book_id );
		$item->save_meta_data();
	}
	if ( $order->is_paid() ) {
		$order->update_meta_data( PENDING_META, 'yes' );
		$order->save_meta_data();
		add_option( PREORDER_OPTION, array() );
	}
}

/**
 * Take note of a refund, or of one that was deleted.
 *
 * @param int $order_id Order.
 */
function note_refund( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order || ! undelivered_items( $order ) ) {
		return;
	}
	foreach ( undelivered_items( $order ) as $item ) {
		if ( line_refunded( $order, $item ) ) {
			$item->update_meta_data( GIVEN_BACK_META, 'yes' );
		} else {
			$item->delete_meta_data( GIVEN_BACK_META );
		}
		$item->save_meta_data();
	}
	if ( $order->is_paid() ) {
		$order->update_meta_data( PENDING_META, 'yes' );
		$order->save_meta_data();
		plan_delivery();
	}
}

/**
 * The same for a deleted refund.
 *
 * @param int $refund_id Refund.
 * @param int $order_id  Order.
 */
function note_deleted_refund( $refund_id, $order_id ): void {
	note_refund( $order_id );
}

/**
 * Take back the access WooCommerce gives at payment to books that are not delivered yet. It would
 * open them as soon as PubliLeaf is switched off.
 *
 * @param int $order_id Order.
 */
function drop_early_access( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	$store = \WC_Data_Store::load( 'customer-download' );
	foreach ( undelivered_items( $order ) as $item ) {
		if ( ! locked_line( $order, line_product_id( $item ) ) ) {
			continue;
		}
		foreach ( $store->get_downloads(
			array(
				'order_id'   => $order->get_id(),
				'product_id' => line_product_id( $item ),
			)
		) as $permission ) {
			$permission->delete();
		}
	}
}

/**
 * Take back the second access WooCommerce gives when an order with other products is completed.
 *
 * @param int $order_id Order.
 */
function drop_double_access( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	$store = \WC_Data_Store::load( 'customer-download' );
	foreach ( preordered_items( $order ) as $item ) {
		if ( '' === (string) $item->get_meta( DELIVERED_META ) ) {
			continue;
		}
		$seen = array();
		foreach ( $store->get_downloads(
			array(
				'order_id'   => $order->get_id(),
				'product_id' => line_product_id( $item ),
				'orderby'    => 'permission_id',
				'order'      => 'ASC',
			)
		) as $permission ) {
			if ( isset( $seen[ $permission->get_download_id() ] ) ) {
				$permission->delete();
			}
			$seen[ $permission->get_download_id() ] = true;
		}
	}
}

/**
 * Note on a paid order that it is to be delivered later. An order made by hand gets the day here.
 *
 * @param int $order_id Order.
 */
function expect_delivery( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return;
	}
	// Whoever had access before the book was offered for preorder keeps it.
	if ( ! $order->get_data_store()->get_download_permissions_granted( $order ) ) {
		unpaid_preorders( $order );
	}
	$open = undelivered_items( $order );
	if ( ! $open ) {
		return;
	}
	$order->update_meta_data( PENDING_META, 'yes' );
	$order->save();
	// Without the settings the hourly task would not start.
	add_option( PREORDER_OPTION, array() );
	// Paid after its day, for example by bank transfer.
	if ( array_filter( $open, static fn( $item ): bool => 'ready' === line_state( $order, $item ) ) ) {
		plan_delivery();
	}
}

/**
 * Do not let WooCommerce complete an order at payment while a book is still to come.
 *
 * @param bool  $needs    Whether the product needs somebody to do something.
 * @param mixed $product  Product.
 * @param int   $order_id Order.
 */
function preorder_needs_processing( $needs, $product, $order_id ): bool {
	if ( ! $product instanceof \WC_Product || ! is_array( $product->get_meta( RELEASE_META ) ) ) {
		return (bool) $needs;
	}
	// A book without a file yet is not downloadable, so WooCommerce would have somebody complete it.
	$no_file = $product->is_virtual() && ! $product->is_downloadable();
	if ( $needs && ! $no_file ) {
		return true;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order ) {
		return $needs || held_book( $product ) > 0;
	}
	// A line that was given back holds nothing up, also when its book is not out or has no file.
	$noted = array_filter( preordered_items( $order ), static fn( $item ): bool => line_product_id( $item ) === $product->get_id() );
	if ( $needs ) {
		return ! $noted || array() !== array_filter( $noted, static fn( $item ): bool => ! line_refunded( $order, $item ) );
	}
	return (bool) awaited_items( $order ) || ( ! $noted && held_book( $product ) );
}

/**
 * Keep the downloads of an order closed until one of its books is delivered, and open them for
 * that book although the order goes on.
 *
 * @param mixed $permitted What WooCommerce decided.
 * @param mixed $order     Order.
 */
function preorder_download_permitted( $permitted, $order ): bool {
	$items = $order instanceof \WC_Order ? preordered_items( $order ) : array();
	if ( ! $items ) {
		return (bool) $permitted;
	}
	if ( count( undelivered_items( $order ) ) < count( $items ) ) {
		return $permitted || $order->is_paid();
	}
	// What is not preordered opens as if it had an order of its own.
	return count( $order->get_items() ) > count( $items ) && ( $permitted || ( $order->has_status( 'processing' ) && held_only_by_preorders( $order ) ) );
}

/**
 * Whether WooCommerce would have completed the order at payment without its preorders: everything
 * else in it is a file.
 *
 * @param \WC_Order $order Order.
 */
function held_only_by_preorders( \WC_Order $order ): bool {
	foreach ( $order->get_items() as $item ) {
		if ( ! $item instanceof \WC_Order_Item_Product || '' !== (string) $item->get_meta( PREORDER_DAY_META ) ) {
			continue;
		}
		$product = $item->get_product();
		if ( ! $product || ! $product->is_virtual() || ! $product->is_downloadable() ) {
			return false;
		}
	}
	return array() !== preordered_items( $order );
}

/**
 * A shop may open downloads only once an order is completed. An order of files alone is completed at
 * payment, but with a preorder it waits for the day. Open the files that are there at once all the same.
 *
 * @param int $order_id Order.
 */
function grant_files_beside_preorders( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order || 'no' !== get_option( 'woocommerce_downloads_grant_access_after_payment' )
		|| count( $order->get_items() ) <= count( preordered_items( $order ) ) || ! held_only_by_preorders( $order ) ) {
		return;
	}
	$yes = static fn(): string => 'yes';
	add_filter( 'pre_option_woocommerce_downloads_grant_access_after_payment', $yes );
	wc_downloadable_product_permissions( $order_id );
	remove_filter( 'pre_option_woocommerce_downloads_grant_access_after_payment', $yes );
}

/**
 * Add what is delivered at once and has lost its access. “Regenerate download permissions” takes
 * everything away and, in a shop that opens downloads on completion, gives nothing back before that.
 *
 * @param int $order_id Order.
 */
function grant_missing_files( $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order || ! preordered_items( $order ) || ! $order->get_data_store()->get_download_permissions_granted( $order )
		|| ! ( $order->has_status( 'completed' ) || ( $order->has_status( 'processing' ) && held_only_by_preorders( $order ) ) ) ) {
		return;
	}
	$store = \WC_Data_Store::load( 'customer-download' );
	foreach ( $order->get_items() as $item ) {
		$product = $item instanceof \WC_Order_Item_Product && '' === (string) $item->get_meta( PREORDER_DAY_META ) ? $item->get_product() : null;
		if ( ! $product || ! $product->is_downloadable() || line_refunded( $order, $item ) ) {
			continue;
		}
		$granted = array();
		foreach ( $store->get_downloads(
			array(
				'order_id'   => $order->get_id(),
				'product_id' => $product->get_id(),
			)
		) as $permission ) {
			$granted[ $permission->get_download_id() ] = true;
		}
		foreach ( array_keys( array_diff_key( $product->get_downloads(), $granted ) ) as $download_id ) {
			wc_downloadable_file_permission( $download_id, $product, $order, $item->get_quantity(), $item );
		}
	}
}

/**
 * The same as soon as the order screen has regenerated the permissions of an order that waits.
 *
 * @param int $order_id Order.
 */
function grant_after_regeneration( $order_id ): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checked it before this hook.
	if ( 'regenerate_download_permissions' === sanitize_key( $_POST['wc_order_action'] ?? '' ) ) {
		grant_missing_files( $order_id );
	}
}

/**
 * Show no download for a line that is not delivered.
 *
 * @param mixed $files Files WooCommerce found.
 * @param mixed $item  Line.
 */
function hide_locked_files( $files, $item ) {
	return $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( PREORDER_DAY_META ) && '' === (string) $item->get_meta( DELIVERED_META ) ? array() : $files;
}

/**
 * The same in the account of a buyer.
 *
 * @param mixed $downloads Downloads of all orders.
 */
function hide_locked_downloads( $downloads ) {
	if ( ! is_array( $downloads ) ) {
		return $downloads;
	}
	return array_values(
		array_filter(
			$downloads,
			static function ( array $download ): bool {
				$order = wc_get_order( $download['order_id'] ?? 0 );
				return ! $order instanceof \WC_Order || ! locked_line( $order, (int) ( $download['product_id'] ?? 0 ) );
			}
		)
	);
}

/**
 * The line that keeps a product of this order locked, or null.
 *
 * @param \WC_Order $order      Order.
 * @param int       $product_id Product.
 */
function locked_line( \WC_Order $order, int $product_id ): ?\WC_Order_Item_Product {
	$locked = null;
	foreach ( preordered_items( $order ) as $item ) {
		if ( line_product_id( $item ) !== $product_id ) {
			continue;
		}
		if ( '' !== (string) $item->get_meta( DELIVERED_META ) ) {
			return null;
		}
		$locked = $item;
	}
	return $locked;
}

/**
 * Serve no preordered book before it is delivered, and ask first while the buyer can still withdraw.
 *
 * @param mixed                 $path     File.
 * @param string                $email    Address of the buyer.
 * @param mixed                 $order    Order.
 * @param \WC_Product           $product  Product.
 * @param \WC_Customer_Download $download Permission.
 */
function guard_preorder_download( $path, string $email, $order, \WC_Product $product, \WC_Customer_Download $download ) {
	if ( ! $order instanceof \WC_Order || ! $order->is_paid() ) {
		return $path;
	}
	$line = locked_line( $order, $product->get_id() );
	if ( $line ) {
		nocache_headers();
		$text = 'waiting' === line_state( $order, $line )
			? __( 'This book is not out yet. You get an email with the link on the day it comes out.', 'publileaf' )
			: __( 'This book is being prepared. You get an email with the link as soon as it is ready.', 'publileaf' );
		wp_die( esc_html( $text ), esc_html__( 'Preorder', 'publileaf' ), array( 'response' => 403 ) );
	}
	if ( download_needs_consent( $order, $product->get_id() ) && ! download_will_be_refused( $order, $download ) ) {
		ask_download_consent( $order, $product );
	}
	return $path;
}

/**
 * Whether the buyer has to agree before this download. The shop asks for consent, the withdrawal
 * period is not over, and nothing was agreed to yet. A box ticked at checkout was about the files
 * delivered at once, so it never answers for a preordered one.
 *
 * @param \WC_Order $order      Order.
 * @param int       $product_id Product.
 */
function download_needs_consent( \WC_Order $order, int $product_id ): bool {
	$items = array_filter( preordered_items( $order ), static fn( $item ): bool => line_product_id( $item ) === $product_id );
	$made  = max( (int) $order->get_date_created()?->getTimestamp(), (int) $order->get_date_paid()?->getTimestamp() );
	if ( ! $items || ! $made || ! consent_required() || isset( download_consents( $order )[ $product_id ] ) ) {
		return false;
	}
	// The withdrawal period is 14 days and goes on to the next working day after a weekend or holidays.
	return time() < $made + ASK_CONSENT_DAYS * DAY_IN_SECONDS;
}

/**
 * What the buyer agreed to before downloads, by product.
 *
 * @param \WC_Order $order Order.
 * @return array<int, array{text: string, time: string}>
 */
function download_consents( \WC_Order $order ): array {
	$saved = $order->get_meta( DOWNLOAD_CONSENT_META );
	return is_array( $saved ) ? array_filter( $saved, 'is_array' ) : array();
}

/**
 * Shows that the answer came from the page this website showed for this download within the last hour.
 *
 * @param \WC_Order $order      Order.
 * @param int       $product_id Product.
 * @param int|null  $time       Time to sign, or null for now.
 */
function download_token( \WC_Order $order, int $product_id, ?int $time = null ): string {
	$time ??= time();
	return $time . '.' . hash_hmac( 'sha256', 'download|' . $order->get_order_key() . "|$product_id|$time", wp_salt( 'nonce' ) );
}

/**
 * Take the consent and go on with the download, or ask for it.
 *
 * @param \WC_Order   $order   Order.
 * @param \WC_Product $product Product.
 */
function ask_download_consent( \WC_Order $order, \WC_Product $product ): void {
	nocache_headers();
	$text = consent_label();
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- The signed token below is checked instead; guests share one nonce.
	$sent = isset( $_POST['publileaf_token'] ) && is_string( $_POST['publileaf_token'] ) ? sanitize_text_field( wp_unslash( $_POST['publileaf_token'] ) ) : '';
	$time = (int) strtok( $sent, '.' );
	if ( '' !== $sent && ! empty( $_POST['publileaf_consent'] ) && $time <= time() && $time > time() - HOUR_IN_SECONDS
		&& hash_equals( download_token( $order, $product->get_id(), $time ), $sent ) ) {
		save_download_consent( $order, $product, $text );
		return;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	header( 'Referrer-Policy: no-referrer' );
	header( 'X-Frame-Options: DENY' );
	header( "Content-Security-Policy: frame-ancestors 'none'" );
	wp_die(
		'<h1>' . esc_html__( 'Before the download', 'publileaf' ) . '</h1><p>' . esc_html( $product->get_name() ) . '</p><form method="post"><p><label><input type="checkbox" name="publileaf_consent" value="1" required> '
		. esc_html( $text ) . '</label></p><p>' . esc_html__( 'You can withdraw from the purchase until the withdrawal period ends, as long as you have not started the download. The link stays the same, so you can also download the book later.', 'publileaf' )
		. '</p><input type="hidden" name="publileaf_token" value="' . esc_attr( download_token( $order, $product->get_id() ) ) . '"><p><button type="submit" class="button">' . esc_html__( 'Download now', 'publileaf' ) . '</button></p></form>',
		esc_html__( 'Before the download', 'publileaf' ),
		array( 'response' => 200 )
	);
}

/**
 * Keep the consent and confirm it by email, which the buyer can keep.
 *
 * @param \WC_Order   $order   Order.
 * @param \WC_Product $product Product.
 * @param string      $text    Text the buyer agreed to.
 */
function save_download_consent( \WC_Order $order, \WC_Product $product, string $text ): void {
	$consents                       = download_consents( $order );
	$consents[ $product->get_id() ] = array(
		'text' => $text,
		'time' => gmdate( 'c' ),
	);
	$order->update_meta_data( DOWNLOAD_CONSENT_META, $consents );
	$order->save();
	$saved = wc_get_order( $order->get_id() );
	if ( ! $saved instanceof \WC_Order || ! isset( download_consents( $saved )[ $product->get_id() ] ) ) {
		wp_die( esc_html__( 'Your confirmation could not be saved. Open the link again. If it happens again, write to the shop.', 'publileaf' ), esc_html__( 'Before the download', 'publileaf' ), array( 'response' => 503 ) );
	}
	$when   = (string) wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ) );
	$mailer = WC()->mailer();
	/* translators: 1: Order number, 2: Book title, 3: Date and time. */
	$line = sprintf( __( 'Order %1$s, %2$s: you confirmed on %3$s:', 'publileaf' ), $order->get_order_number(), $product->get_name(), $when );
	$sent = $mailer->send(
		$order->get_billing_email(),
		__( 'Confirmation of your download', 'publileaf' ),
		$mailer->wrap_message( __( 'Confirmation of your download', 'publileaf' ), '<p>' . esc_html( $line ) . '</p><p>' . esc_html( $text ) . '</p>' )
	);
	$order->add_order_note(
		sprintf(
			$sent
				/* translators: 1: Book title, 2: Text of the box. */
				? __( '%1$s: before the download the buyer confirmed: “%2$s” The confirmation was sent by email.', 'publileaf' )
				/* translators: 1: Book title, 2: Text of the box. */
				: __( '%1$s: before the download the buyer confirmed: “%2$s” The confirmation could not be sent by email. Please send it yourself.', 'publileaf' ),
			$product->get_name(),
			$text
		)
	);
}

/**
 * Include that consent in the export of a buyer's personal data.
 *
 * @param array     $data  Exported values.
 * @param \WC_Order $order Order.
 */
function export_download_consent( array $data, \WC_Order $order ): array {
	foreach ( download_consents( $order ) as $consent ) {
		$data[] = array(
			'name'  => __( 'PubliLeaf download consent', 'publileaf' ),
			'value' => (string) ( $consent['time'] ?? '' ) . ': ' . (string) ( $consent['text'] ?? '' ),
		);
	}
	return $data;
}

/**
 * Deliver everything that is due.
 */
function deliver_preorders(): void {
	if ( ! available() ) {
		return;
	}
	// Two runs at once would send an email twice.
	if ( ! lock_copy( 'preorders' ) ) {
		plan_delivery( MINUTE_IN_SECONDS );
		return;
	}
	find_missed_orders();
	$end  = microtime( true ) + DELIVERY_SECONDS;
	$last = (int) get_option( DELIVERY_CURSOR, 0 );
	$dead = (int) get_option( DELIVERY_WORKING, 0 );
	if ( $dead ) {
		// The last run was stopped at this order. Go on behind it; a later run tries it again.
		wc_get_logger()->error( 'Preorder ' . $dead . ' stopped the delivery.', array( 'source' => 'publileaf' ) );
		$last = max( $last, $dead );
	}
	$ids = array_map(
		'intval',
		wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'type'       => 'shop_order',
				'status'     => wc_get_is_paid_statuses(),
				'meta_key'   => PENDING_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs in the background.
				'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		)
	);
	sort( $ids );
	$missing = array();
	foreach ( $ids as $id ) {
		if ( $id <= $last ) {
			continue;
		}
		update_option( DELIVERY_WORKING, $id, false );
		try {
			$missing += deliver_order( $id );
		} catch ( \Throwable $error ) {
			// One broken order does not keep the others waiting.
			wc_get_logger()->error( 'Preorder ' . $id . ' could not be delivered: ' . $error->getMessage(), array( 'source' => 'publileaf' ) );
		}
		if ( microtime( true ) > $end && end( $ids ) !== $id ) {
			update_option( DELIVERY_CURSOR, $id, false );
			delete_option( DELIVERY_WORKING );
			plan_delivery();
			tell_missing_files( $missing );
			tell_unsent_mails();
			return;
		}
	}
	delete_option( DELIVERY_CURSOR );
	delete_option( DELIVERY_WORKING );
	tell_missing_files( $missing );
	tell_unsent_mails();
	refresh_released_pages();
}

/**
 * Note the orders that were paid while PubliLeaf was switched off, and lock their books until the day. At most 200 at once.
 */
function find_missed_orders(): void {
	global $wpdb;
	list( $lines, $values ) = waiting_lines( true );
	$hpos                   = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	$values                 = array( ...$values, $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta, $hpos ? 'order_id' : 'post_id', PENDING_META );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only placeholders are put together there.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT i.order_id $lines AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.%i = i.order_id AND m.meta_key = %s) ORDER BY i.order_id LIMIT 200", $values ) );
	foreach ( $ids as $id ) {
		try {
			$order = wc_get_order( (int) $id );
			if ( $order instanceof \WC_Order ) {
				$order->update_meta_data( PENDING_META, 'yes' );
				$order->save();
				drop_early_access( $order->get_id() );
			}
		} catch ( \Throwable $error ) {
			wc_get_logger()->error( 'Preorder ' . (int) $id . ' could not be noted: ' . $error->getMessage(), array( 'source' => 'publileaf' ) );
		}
	}
}

/**
 * Let page caches forget the pages of books that have just come out. They still say “Preorder”.
 */
function refresh_released_pages(): void {
	foreach ( offered_books() as $book_id ) {
		$age = time() - release_time( $book_id );
		if ( $age >= 0 && $age < 2 * HOUR_IN_SECONDS ) {
			array_map( 'clean_post_cache', array( $book_id, ...book_product_ids( array( $book_id ) ) ) );
		}
	}
}

/**
 * Deliver the lines of one order that are due.
 *
 * @param int $order_id Order.
 * @return array<string, string> Titles of the books whose file is missing, by product and day.
 */
function deliver_order( int $order_id ): array {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof \WC_Order || ! $order->is_paid() ) {
		return array();
	}
	$ready     = array();
	$missing   = array();
	$open      = false;
	$completed = false;
	foreach ( preordered_items( $order ) as $item ) {
		$state = line_state( $order, $item );
		if ( 'ready' === $state ) {
			$ready[] = $item->get_id();
		} elseif ( 'refunded' === $state && ! $item->meta_exists( GIVEN_BACK_META ) ) {
			$item->update_meta_data( GIVEN_BACK_META, 'yes' );
			$item->save();
		} elseif ( 'missing' === $state ) {
			$product = $item->get_product();
			$record  = $product ? $product->get_meta( RELEASE_META ) : null;
			$time    = is_array( $record ) ? release_time( (int) ( $record['book'] ?? 0 ) ) : 0;

			$missing[ line_product_id( $item ) . '|' . ( $time ? $time : promised_time( $item ) ) ] = $item->get_name();
		}
		$open = $open || 'waiting' === $state || 'missing' === $state;
	}
	if ( $ready ) {
		note_order_copy( $order_id );
		$order = wc_get_order( $order_id );
		// Written first, so that a run that stops here still sends the email later.
		$order->update_meta_data( RELEASE_MAIL_META, '0' );
		$order->save();
		foreach ( $ready as $item_id ) {
			// The line this order holds itself: the email reads it again from there.
			deliver_line( $order, $order->get_item( $item_id, false ) );
		}
		if ( count( $order->get_items() ) === count( preordered_items( $order ) ) ) {
			// WooCommerce would grant everything again when the order is completed.
			$order->get_data_store()->set_download_permissions_granted( $order, true );
		}
	}
	if ( ! $open && $order->has_status( 'processing' ) ) {
		wp_cache_delete( 'order-needs-processing-' . $order_id, 'orders' );
		if ( ! $order->needs_processing() ) {
			// Read by one_mail_for_delivery(), also when the shop sends its emails later. Without a
			// delivery email of PubliLeaf, for example after a refund or when the shop switched it
			// off, WooCommerce's own goes out.
			if ( '' !== (string) $order->get_meta( RELEASE_MAIL_META ) && release_email_on() ) {
				$order->update_meta_data( COMPLETED_META, (string) time() );
			}
			$completed = $order->update_status( 'completed', __( 'All preordered books are delivered.', 'publileaf' ) );
			if ( ! $completed ) {
				$order->delete_meta_data( COMPLETED_META );
			}
		}
	}
	$mail = (string) $order->get_meta( RELEASE_MAIL_META );
	if ( '' !== $mail ) {
		$mail = send_delivery_mail( $order, $mail, $completed );
	}
	if ( ! $open && '' === $mail ) {
		$order->delete_meta_data( PENDING_META );
		$order->save();
	}
	return $missing;
}

/**
 * The copies of a product the buyer keeps: WooCommerce counts the download limit for each of them.
 * The access belongs to the order and the product, so it covers all lines of that product.
 *
 * @param \WC_Order $order      Order.
 * @param int       $product_id Product.
 */
function copies_due( \WC_Order $order, int $product_id ): int {
	$copies = 0;
	foreach ( preordered_items( $order ) as $item ) {
		if ( line_product_id( $item ) === $product_id && ! line_refunded( $order, $item ) ) {
			$copies += $item->get_quantity() - (int) abs( $order->get_qty_refunded_for_item( $item->get_id() ) );
		}
	}
	return max( 1, $copies );
}

/**
 * Open the download of one line. Doing it again changes nothing for the buyer.
 *
 * @param \WC_Order              $order Order.
 * @param \WC_Order_Item_Product $item  Line whose book is out and has its file.
 * @throws \RuntimeException When the access cannot be stored.
 */
function deliver_line( \WC_Order $order, \WC_Order_Item_Product $item ): void {
	$product = $item->get_product();
	$store   = \WC_Data_Store::load( 'customer-download' );
	// Access WooCommerce granted at payment would already have used up its days.
	foreach ( $store->get_downloads(
		array(
			'order_id'   => $order->get_id(),
			'product_id' => $product->get_id(),
		)
	) as $old ) {
		$old->delete();
	}
	$days   = (int) $product->get_download_expiry();
	$copies = copies_due( $order, $product->get_id() );
	foreach ( array_keys( $product->get_downloads() ) as $download_id ) {
		$id = wc_downloadable_file_permission( $download_id, $product, $order, $copies, $item );
		if ( ! $id ) {
			throw new \RuntimeException( 'permission_failed' );
		}
		if ( $days > 0 ) {
			$permission = new \WC_Customer_Download( $id );
			$permission->set_access_expires( time() + $days * DAY_IN_SECONDS );
			$permission->save();
		}
	}
	$item->update_meta_data( DELIVERED_META, gmdate( 'c' ) );
	$item->save();
}

/**
 * Whether the shop sends the email of PubliLeaf about a delivery.
 */
function release_email_on(): bool {
	$email = WC()->mailer()->get_emails()[ RELEASE_EMAIL_CLASS ] ?? null;
	return $email && $email->is_enabled();
}

/**
 * Whether WooCommerce writes to the buyer of an order that was just completed.
 *
 * @param \WC_Order $order Order.
 */
function completed_email_goes_out( \WC_Order $order ): bool {
	$email = WC()->mailer()->get_emails()['WC_Email_Customer_Completed_Order'] ?? null;
	return $email && $email->is_enabled() && '' !== $order->get_billing_email();
}

/**
 * Send the email with the links, or wait for the next try.
 *
 * @param \WC_Order $order     Order.
 * @param string    $tries     Tries so far and the time of the last one, as "3|1700000000".
 * @param bool      $completed Whether this run has completed the order.
 * @return string Empty when nothing is left to do, otherwise the new state.
 */
function send_delivery_mail( \WC_Order $order, string $tries, bool $completed ): string {
	list( $count, $last ) = array_map( 'intval', explode( '|', $tries . '|0' ) );
	// 1, 2, 4, 8, 16 and 24 hours, less some minutes because the task runs once an hour.
	if ( $count > 0 && time() < $last + min( 2 ** ( $count - 1 ), 24 ) * HOUR_IN_SECONDS - 10 * MINUTE_IN_SECONDS ) {
		return $tries;
	}
	$sent  = false;
	$email = WC()->mailer()->get_emails()[ RELEASE_EMAIL_CLASS ] ?? null;
	$off   = ! release_email_on();
	if ( ! $off && $count < RELEASE_MAIL_TRIES ) {
		$tries = ( $count + 1 ) . '|' . time();
		// Counted first, in case sending stops the whole run.
		$order->update_meta_data( RELEASE_MAIL_META, $tries );
		$order->save();
		$sent = $email->trigger( $order );
		if ( ! $sent && $count + 1 < RELEASE_MAIL_TRIES ) {
			return $tries;
		}
	}
	$order->delete_meta_data( RELEASE_MAIL_META );
	$order->save();
	if ( $sent ) {
		$note = __( 'The preordered book is out. The buyer got an email with the link.', 'publileaf' );
	} elseif ( $off && $completed && completed_email_goes_out( $order ) ) {
		$note = __( 'The preordered book is out. The PubliLeaf email about it is switched off, so WooCommerce’s email about the completed order goes out instead.', 'publileaf' );
	} else {
		$note = __( 'The preordered book is out, but the email with the link could not be sent. Please write to the buyer. The link is in the order.', 'publileaf' );
	}
	$order->add_order_note( $note );
	if ( ! $sent && ! $off ) {
		update_option( DELIVERY_UNSENT, array_unique( array( ...(array) get_option( DELIVERY_UNSENT, array() ), $order->get_id() ) ), false );
	}
	return '';
}

/**
 * Tell the shop in one email about buyers who could not be reached. It is tried until it leaves.
 */
function tell_unsent_mails(): void {
	$orders = array_filter( array_map( 'wc_get_order', (array) get_option( DELIVERY_UNSENT, array() ) ) );
	if ( ! $orders ) {
		return;
	}
	$text = __( 'The email with the download link could not be sent for these orders. Please write to the buyers. The link is in the order:', 'publileaf' ) . "\n";
	foreach ( $orders as $order ) {
		$text .= "\n- " . $order->get_order_number() . ': ' . $order->get_edit_order_url();
	}
	if ( wp_mail( (string) get_option( 'admin_email' ), __( 'Buyers did not get their download link', 'publileaf' ), $text ) ) {
		delete_option( DELIVERY_UNSENT );
	}
}

/**
 * Why a book that is out cannot be delivered.
 *
 * Its product is 'gone', it has 'no_file' yet, there is 'no_folder' to look in, WooCommerce has the folder 'unapproved',
 * it was 'moved' and its path can be repaired, or it is 'broken'.
 *
 * @param int $product_id Product.
 */
function missing_cause( int $product_id ): string {
	$product = wc_get_product( $product_id );
	if ( ! $product || 'trash' === $product->get_status() ) {
		return 'gone';
	}
	$record = $product->get_meta( RELEASE_META );
	if ( is_array( $record ) && awaits_file( $product_id, $record ) ) {
		return 'no_file';
	}
	// Without the folder every file looks lost.
	if ( null === Storage\verified_directory() ) {
		return 'no_folder';
	}
	try {
		return 'outdated' === relink_product( $product_id, true ) ? 'moved' : 'broken';
	} catch ( Import\Epub_Error $error ) {
		if ( 'directory_unapproved' !== $error->getMessage() ) {
			return 'broken';
		}
		// Setup has the button for the repair only where there is something to repair.
		return in_array( $product_id, stale_products(), true ) ? 'moved' : 'unapproved';
	}
}

/**
 * Tell the shop once about files that are missing although the day has come. What a missing folder hides is told after it.
 *
 * @param array<string, string> $missing Titles by product and day, see deliver_order().
 */
function tell_missing_files( array $missing ): void {
	$known = (array) get_option( FILE_ALERTS, array() );
	$new   = array_diff_key( $missing, array_flip( $known ) );
	// A product that has its file already never takes another one, so the shop needs other advice.
	$causes = array();
	$told   = array();
	foreach ( $new as $key => $title ) {
		$cause = missing_cause( (int) $key );
		$note  = 'no_folder' === $cause ? $key . '|no_folder' : $key;
		if ( in_array( $note, $known, true ) ) {
			unset( $new[ $key ] );
			continue;
		}
		$causes[ $cause ][] = $title;
		$told[]             = $note;
	}
	if ( ! $new ) {
		return;
	}
	$advice = array();
	if ( isset( $causes['no_folder'] ) ) {
		$advice[] = __( 'PubliLeaf cannot use the private folder with the files of these books, for example after a move of the website:', 'publileaf' ) . "\n\n- " . implode( "\n- ", array_unique( $causes['no_folder'] ) );
		$advice[] = __( 'Please do not refund these orders yet. Ask the person who manages this website to open PubliLeaf → Setup and set up the private folder there. If something is still missing after that, you get another email.', 'publileaf' );
	}
	if ( isset( $causes['unapproved'] ) ) {
		$advice[] = __( 'WooCommerce does not allow downloads from the private folder with the files of these books:', 'publileaf' ) . "\n\n- " . implode( "\n- ", array_unique( $causes['unapproved'] ) );
		$advice[] = __( 'Ask the person who manages this website to approve the private folder in WooCommerce. PubliLeaf → Setup shows how.', 'publileaf' );
	}
	if ( isset( $causes['no_file'] ) ) {
		$advice[] = __( 'Has a book no file yet? Give it its file, or set a new day. If its page was taken off the website, show it again first.', 'publileaf' );
	}
	if ( isset( $causes['gone'] ) ) {
		$advice[] = __( 'The shop product of these books was deleted:', 'publileaf' ) . "\n\n- " . implode( "\n- ", array_unique( $causes['gone'] ) );
		$advice[] = __( 'Is it still in the trash of WooCommerce? Then restore it. Otherwise refund the orders in WooCommerce. PubliLeaf → Preorders lists them.', 'publileaf' );
	}
	if ( isset( $causes['moved'] ) ) {
		$advice[] = __( 'These books have a file that cannot be downloaded, for example after a move of the website:', 'publileaf' ) . "\n\n- " . implode( "\n- ", array_unique( $causes['moved'] ) );
		$advice[] = __( 'Giving them the file again does not help. Ask the person who manages this website to approve the private folder in WooCommerce and then choose “Repair the downloads” under PubliLeaf → Setup.', 'publileaf' );
	}
	if ( isset( $causes['broken'] ) ) {
		$advice[] = __( 'These books have their file, but it was changed or is gone, or their product was changed:', 'publileaf' ) . "\n\n- " . implode( "\n- ", array_unique( $causes['broken'] ) );
		$advice[] = __( 'Ask the person who manages this website to restore the private folder and the product from a backup. If that is not possible, refund the orders in WooCommerce.', 'publileaf' );
	}
	$advice[] = __( 'The buyers then get their email by themselves.', 'publileaf' );
	$count    = max( 1, array_sum( open_preorders( array_map( 'intval', array_keys( $new ) ) ) ) );
	$text     = __( 'These books were preordered and should be out, but PubliLeaf cannot deliver them because their file is missing or cannot be found:', 'publileaf' )
		. "\n\n- " . implode( "\n- ", array_unique( $new ) ) . "\n\n"
		/* translators: %d: Number of orders. */
		. sprintf( _n( '%d paid order is waiting for it.', '%d paid orders are waiting for them.', $count, 'publileaf' ), $count ) . "\n\n"
		. implode( "\n\n", $advice ) . "\n"
		. admin_url( 'admin.php?page=publileaf-preorders' );
	if ( wp_mail( (string) get_option( 'admin_email' ), __( 'Preorders cannot be delivered', 'publileaf' ), $text ) ) {
		update_option( FILE_ALERTS, array_slice( array( ...$known, ...$told ), -500 ), false );
	}
}

/**
 * Add the email to those of WooCommerce, where its texts can be changed.
 *
 * @param array $emails Emails.
 */
function register_release_email( array $emails ): array {
	require_once __DIR__ . '/class-release-email.php';
	return $emails + array( RELEASE_EMAIL_CLASS => new Release_Email() );
}

/**
 * Do not send the email about the completed order as well when PubliLeaf completed it after a
 * delivery. Ours says the same. When the shop completes an order itself, its email goes out.
 *
 * @param mixed $enabled Whether WooCommerce sends it.
 * @param mixed $order   Order.
 */
function one_mail_for_delivery( $enabled, $order = null ): bool {
	if ( ! $enabled || ! $order instanceof \WC_Order ) {
		return (bool) $enabled;
	}
	// Some shops send their emails a little later.
	return (int) $order->get_meta( COMPLETED_META ) <= time() - HOUR_IN_SECONDS;
}

// In a query over order lines: the variation of a line where it has one, otherwise its product.
const SOLD_PRODUCT = "IF( v.meta_value IS NULL OR v.meta_value = '0', p.meta_value, v.meta_value )";

/**
 * How many orders wait for each of these products.
 *
 * @param int[] $product_ids Products.
 * @param bool  $paid        Count only orders that are paid, otherwise also those that are not paid yet.
 * @return array<int, int> Numbers by product, only where there are any.
 */
function open_preorders( array $product_ids, bool $paid = true ): array {
	global $wpdb;
	if ( ! $product_ids || ! available() ) {
		return array();
	}
	list( $lines, $values ) = waiting_lines( $paid );
	$marks                  = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only placeholders are put together here.
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . SOLD_PRODUCT . " AS product, COUNT(DISTINCT i.order_id) AS orders $lines AND " . SOLD_PRODUCT . " IN ($marks) GROUP BY product", array( ...$values, ...$product_ids ) ) );
	return array_map( 'intval', array_column( $rows, 'orders', 'product' ) );
}

/**
 * The part of a query that finds the preordered lines nobody delivered or gave back yet: i is the line,
 * SOLD_PRODUCT what it sells.
 *
 * @param bool $paid Only orders that are paid, otherwise also those that are not paid yet.
 * @return array{string, array} SQL with placeholders, and their values.
 */
function waiting_lines( bool $paid ): array {
	global $wpdb;
	$hpos     = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	$statuses = array_map( static fn( string $status ): string => 'wc-' . $status, $paid ? wc_get_is_paid_statuses() : array( ...wc_get_is_paid_statuses(), 'on-hold', 'pending' ) );
	$states   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
	// Refunds repeat the lines of their order, so only orders count.
	return array(
		"FROM {$wpdb->prefix}woocommerce_order_items i JOIN {$wpdb->prefix}woocommerce_order_itemmeta p ON p.order_item_id = i.order_item_id AND p.meta_key = '_product_id' LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta v ON v.order_item_id = i.order_item_id AND v.meta_key = '_variation_id' JOIN {$wpdb->prefix}woocommerce_order_itemmeta d ON d.order_item_id = i.order_item_id AND d.meta_key = %s LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta x ON x.order_item_id = i.order_item_id AND x.meta_key IN (%s, %s) JOIN %i o ON o.%i = i.order_id AND o.%i = 'shop_order' AND o.%i IN ($states) WHERE x.meta_id IS NULL",
		array( PREORDER_DAY_META, DELIVERED_META, GIVEN_BACK_META, $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts, $hpos ? 'id' : 'ID', $hpos ? 'type' : 'post_type', $hpos ? 'status' : 'post_status', ...$statuses ),
	);
}

/**
 * How many orders, paid or not, wait for a book that is not delivered yet.
 */
function waiting_orders(): int {
	global $wpdb;
	if ( ! available() ) {
		return 0;
	}
	list( $lines, $values ) = waiting_lines( false );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only placeholders are put together there.
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT i.order_id) $lines", $values ) );
}

/**
 * Preorders whose product was deleted or is in the trash, so that no list of products shows them. At most 100.
 *
 * @param int $book_id Only those of this book, or 0 for all.
 * @return array<int, object{order_id: string, title: string}> Order and title by order line.
 */
function stranded_preorders( int $book_id = 0 ): array {
	global $wpdb;
	if ( ! available() ) {
		return array();
	}
	list( $lines, $values ) = waiting_lines( false );
	if ( $book_id ) {
		$lines .= " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}woocommerce_order_itemmeta b WHERE b.order_item_id = i.order_item_id AND b.meta_key = %s AND b.meta_value = %s)";
		$values = array( ...$values, PREORDER_BOOK_META, (string) $book_id );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only placeholders are put together here.
	return $wpdb->get_results( $wpdb->prepare( "SELECT i.order_item_id AS line, i.order_id, i.order_item_name AS title $lines AND NOT EXISTS (SELECT 1 FROM $wpdb->posts q WHERE q.ID = " . SOLD_PRODUCT . " AND q.post_status <> 'trash') GROUP BY i.order_item_id, i.order_id, i.order_item_name ORDER BY i.order_id LIMIT 100", $values ), OBJECT_K );
}

/**
 * Keep a product out of the trash while somebody waits for its book. In the trash the same right restores it.
 *
 * @param string[] $caps    Rights that are needed.
 * @param string   $cap     Right that is asked for.
 * @param int      $user_id Account.
 * @param array    $args    The product comes first.
 * @return string[]
 */
function keep_awaited_product( $caps, $cap, $user_id, $args ) {
	$id = 'delete_post' === $cap ? (int) ( $args[0] ?? 0 ) : 0;
	return $id && 'trash' !== get_post_status( $id ) && awaited_product( $id ) ? array( 'do_not_allow' ) : $caps;
}

/**
 * Whether somebody waits for the book of this product.
 *
 * @param int $product_id Product.
 */
function awaited_product( int $product_id ): bool {
	// Deleting a variable product deletes its variations with it.
	$ids = array( $product_id );
	if ( 'product' === get_post_type( $product_id ) ) {
		$ids = array_merge(
			$ids,
			get_posts(
				array(
					'post_type'   => 'product_variation',
					'post_parent' => $product_id,
					'post_status' => array( 'any', 'trash' ),
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);
	}
	$ids = array_values( array_filter( $ids, static fn( int $id ): bool => (bool) get_post_meta( $id, RELEASE_BOOK_META, true ) ) );
	return (bool) open_preorders( $ids, false );
}

/**
 * Whether a variation sold a book file, or a product has such a variation. Its buyers download
 * from the variation itself, so deleting it would take their file.
 *
 * @param int $product_id Product or variation.
 */
function sold_variation( int $product_id ): bool {
	$ids = 'product' === get_post_type( $product_id )
		? get_posts(
			array(
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
				'post_status' => array( 'any', 'trash' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		)
		: array( $product_id );
	global $wpdb;
	// Read as stored: a product can be deleted while WooCommerce is switched off.
	$hpos = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
	foreach ( $ids as $id ) {
		if ( 'product_variation' !== get_post_type( $id ) || ! get_post_meta( $id, RELEASE_BOOK_META, true ) || ! sale_proven( (int) $id ) ) {
			continue;
		}
		// Orders that were given up leave nobody with a download. A failed one can still be paid. Refunds are of another type.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no query for the lines of a variation.
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT m.meta_id FROM {$wpdb->prefix}woocommerce_order_itemmeta m JOIN {$wpdb->prefix}woocommerce_order_items i ON i.order_item_id = m.order_item_id JOIN %i o ON o.%i = i.order_id AND o.%i = 'shop_order' AND o.%i NOT IN ('wc-cancelled', 'wc-refunded', 'wc-checkout-draft', 'trash') WHERE m.meta_key = '_variation_id' AND m.meta_value = %s LIMIT 1", $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts, $hpos ? 'id' : 'ID', $hpos ? 'type' : 'post_type', $hpos ? 'status' : 'post_status', (string) $id ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Do not delete such a product for good either, not even when the trash is emptied.
 *
 * @param mixed $delete Something other than null keeps the post.
 * @param mixed $post   Post.
 */
function refuse_awaited_deletion( $delete, $post ) {
	if ( null !== $delete || ! $post instanceof \WP_Post || ! in_array( $post->post_type, PRODUCT_TYPES, true ) ) {
		return $delete;
	}
	$refusal = removal_refusal( $post->ID );
	if ( '' === $refusal ) {
		return $delete;
	}
	// WordPress would only say that something went wrong.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses whether to explain.
	$asked = isset( $_REQUEST['delete_all'] ) || 'delete' === sanitize_key( $_REQUEST['action'] ?? '' );
	if ( $asked && ( did_action( 'load-post.php' ) || did_action( 'load-edit.php' ) ) ) {
		wp_die(
			esc_html( $refusal ),
			'',
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}
	return false;
}

/**
 * Why a product has to stay, or an empty string.
 *
 * @param int $product_id Product or variation.
 */
function removal_refusal( int $product_id ): string {
	if ( awaited_product( $product_id ) ) {
		return \PubliLeaf\Admin\awaited_text();
	}
	return sold_variation( $product_id ) ? __( 'Somebody bought a book file of this variation. Disable it instead of removing it, or they lose the download.', 'publileaf' ) : '';
}

/**
 * The product editor removes variations in the background and ignores the answer, so a refused one
 * would only come back on the next load. Refuse the whole request and say why.
 */
function refuse_variation_removal(): void {
	$bulk = 'wp_ajax_woocommerce_bulk_edit_variations' === current_action();
	check_ajax_referer( $bulk ? 'bulk-edit-variations' : 'delete-variations', 'security' );
	if ( ! current_user_can( 'edit_products' ) || ( $bulk && 'delete_all' !== sanitize_key( $_POST['bulk_action'] ?? '' ) ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		return;
	}
	$ids = $bulk
		? get_posts(
			array(
				'post_type'   => 'product_variation',
				'post_parent' => absint( $_POST['product_id'] ?? 0 ),
				'post_status' => array( 'any', 'trash' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		)
		: array_map( 'absint', (array) ( $_POST['variation_ids'] ?? array() ) );
	foreach ( $ids as $id ) {
		$refusal = removal_refusal( $id );
		if ( '' !== $refusal ) {
			wp_send_json_error( array( 'publileaf' => $refusal ), 409 );
		}
	}
}

/**
 * Show that answer in the product editor.
 */
function explain_refused_removal(): void {
	wp_add_inline_script( 'wc-admin-variation-meta-boxes', 'jQuery( document ).ajaxError( function ( event, request ) { var data = request.responseJSON && request.responseJSON.data; if ( data && data.publileaf ) { window.alert( data.publileaf ); jQuery( "#woocommerce-product-data" ).unblock(); } } );' );
}
