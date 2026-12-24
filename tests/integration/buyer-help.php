<?php
/**
 * Help for buyers and the hint before deactivation, on a disposable shop. Runs after sell-step.php.
 */

use PubliLeaf\Admin;
use PubliLeaf\Commerce;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_help( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function printed( callable $output ): string {
	ob_start();
	$output();
	return (string) ob_get_clean();
}

$by_format = array();
foreach ( get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => Commerce\RELEASE_META ) ) as $id ) {
	$formats = Commerce\sold_formats( wc_get_product( $id ) );
	$by_format[ implode( ',', $formats ) ] ??= $id;
}
assert_help( isset( $by_format['epub'], $by_format['cbz'] ), 'The sale fixtures are missing: ' . implode( ' ', array_keys( $by_format ) ) );

$buyer = wp_insert_user( array( 'user_login' => 'help_buyer', 'user_pass' => wp_generate_password(), 'user_email' => 'buyer@example.invalid', 'role' => 'customer' ) );
$other = new WC_Product_Simple();
$other->set_name( 'Synthetic mug' );
$other->set_regular_price( '5' );
$other->save();
$order_with = static function ( array $products ) use ( $buyer ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $buyer ) );
	foreach ( $products as $product ) {
		$order->add_product( wc_get_product( $product ) );
	}
	$order->set_billing_email( 'buyer@example.invalid' );
	$order->calculate_totals();
	$order->save();
	return $order;
};
$page  = static fn( WC_Order $order ): string => printed( static fn() => do_action( 'woocommerce_order_details_after_order_table', $order ) );
$mail  = static fn( WC_Order $order, bool $admin, bool $plain ): string => printed( static fn() => do_action( 'woocommerce_email_order_meta', $order, $admin, $plain, null ) );
$has   = static fn( string $text ): bool => str_contains( $text, 'EPUB:' );

// Nothing before payment, help for exactly the bought formats after it.
$order = $order_with( array( $by_format['epub'] ) );
assert_help( ! str_contains( $page( $order ), 'publileaf-buyer-help' ) && ! $has( $mail( $order, false, false ) ), 'An unpaid order shows the help.' );
$order->update_status( 'completed' );
$order = wc_get_order( $order->get_id() );
assert_help( $has( $page( $order ) ) && ! str_contains( $page( $order ), 'CBZ:' ), 'The order page does not show the help for its format.' );
assert_help( $has( $mail( $order, false, false ) ) && $has( $mail( $order, false, true ) ) && ! $has( $mail( $order, true, false ) ), 'The help is not in the email to the buyer only.' );
assert_help( ! str_contains( $mail( $order, false, true ), '<' ), 'The plain text email has markup.' );

// Access that the shop took away takes the help with it.
$revoked = $order_with( array( $by_format['epub'] ) );
$revoked->update_status( 'completed' );
WC_Data_Store::load( 'customer-download' )->delete_by_order_id( $revoked->get_id() );
assert_help( ! str_contains( $page( wc_get_order( $revoked->get_id() ) ), 'publileaf-buyer-help' ), 'An order without download access shows the help.' );

// An order without a book stays as it was, and a refunded one shows no help.
$mug = $order_with( array( $other->get_id() ) );
$mug->update_status( 'completed' );
assert_help( ! str_contains( $page( wc_get_order( $mug->get_id() ) ), 'publileaf-buyer-help' ), 'An order without a book shows the help.' );

// The list of downloads covers all orders of the account.
$comic = $order_with( array( $by_format['cbz'] ) );
$comic->update_status( 'completed' );
$admin = get_current_user_id();
wp_set_current_user( $buyer );
$list = printed( static fn() => do_action( 'woocommerce_after_account_downloads', true ) );
assert_help( $has( $list ) && str_contains( $list, 'CBZ:' ) && ! str_contains( $list, 'PDF:' ), 'The download list does not cover the bought formats.' );
assert_help( '' === printed( static fn() => do_action( 'woocommerce_after_account_downloads', false ) ), 'An empty list shows the help.' );
wp_set_current_user( $admin );
$order->update_status( 'refunded' );
assert_help( ! str_contains( $page( wc_get_order( $order->get_id() ) ), 'publileaf-buyer-help' ), 'A refunded order shows the help.' );

// The plugins screen counts the products on sale, for whoever may deactivate plugins.
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'plugins' );
$row  = static fn(): string => printed( static fn() => do_action( 'after_plugin_row_' . plugin_basename( WP_PLUGIN_DIR . '/publileaf/publileaf.php' ), '', array(), 'all' ) );
$sold = Admin\products_on_sale();
assert_help( $sold >= 2 && str_contains( $row(), 'publileaf-on-sale' ) && str_contains( $row(), (string) $sold ), 'The plugins screen does not name the products on sale.' );
wp_set_current_user( $buyer );
assert_help( '' === $row(), 'The hint is shown to an account that cannot deactivate plugins.' );
wp_set_current_user( $admin );
foreach ( get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => Commerce\RELEASE_META ) ) as $id ) {
	wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
	$drafted[] = $id;
}
assert_help( '' === $row(), 'The hint stays although nothing is on sale.' );
foreach ( $drafted as $id ) {
	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
}
WP_CLI::log( 'PASS help for buyers and the hint before deactivation' );
