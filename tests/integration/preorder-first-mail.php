<?php
/**
 * The very first email about a preordered book has its link, on a disposable shop. Run by preorder-delivery.sh for both ways WooCommerce stores orders.
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Reservations;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}
$hpos = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
if ( ( 'yes' === $args[0] ) !== $hpos ) {
	WP_CLI::error( 'WooCommerce stores its orders the other way.' );
}
$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $answer, array $mail ) use ( &$mails ) {
		$mails[] = $mail['message'];
		return true;
	},
	10,
	2
);
update_option(
	Commerce\PREORDER_OPTION,
	array(
		'sales' => 'yes',
		'terms' => 'Synthetic preorder terms',
		'note'  => '',
	)
);
$book = Catalogue\save_draft( 0, 'Synthetic first mail' );
Catalogue\approve_listing( $book, 'Synthetic first mail', 'Fictional creator', 'Synthetic summary' );
$product = wc_get_product( Commerce\prepare_product( $book, '9' ) );
$product->set_status( 'publish' );
$product->save();
Reservations\save_settings( $book, false, wp_date( 'Y-m-d', strtotime( '+20 days' ) ) );
Commerce\offer_preorder( $book );
$source = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' ) . '/reflowable.epub';
$digest = hash_file( 'sha256', $source );
$file   = Import\edition_directory( $book, true ) . '/' . $digest . '.epub';
copy( $source, $file );
chmod( $file, 0600 );
Import\save_edition(
	$book,
	array(
		'digest'   => $digest,
		'format'   => 'epub',
		'metadata' => Import\edition_inspector( 'epub' )::inspect( $file ),
	)
);
Commerce\give_file( $book, $product->get_id(), $digest, array(), true );
$order = wc_create_order();
$order->add_product( wc_get_product( $product->get_id() ) );
$order->set_billing_email( 'synthetic@example.invalid' );
$order->calculate_totals();
$order->save();
$order->payment_complete();
// As if it had been paid while PubliLeaf was switched off.
$order = wc_get_order( $order->get_id() );
$order->delete_meta_data( Commerce\PENDING_META );
$order->save();
Reservations\save_settings( $book, false, wp_date( 'Y-m-d' ) );
$mails = array();
Commerce\deliver_preorders();
$with_link = array_filter( $mails, static fn( string $mail ): bool => str_contains( $mail, 'download_file=' . $product->get_id() ) );
if ( 1 !== count( $mails ) || 1 !== count( $with_link ) ) {
	WP_CLI::error( 'The first email about a preordered book has no link.' );
}
wc_get_order( $order->get_id() )->delete( true );
wc_get_product( $product->get_id() )->delete( true );
delete_option( Commerce\PREORDER_OPTION );
wp_unschedule_hook( Commerce\DELIVERY_HOOK );
echo 'PASS the first email has its link (HPOS: ' . ( $hpos ? 'yes' : 'no' ) . ")\n";
