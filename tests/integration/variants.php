<?php
/**
 * Variants of a book sold as the variations of one shop product, on a disposable shop.
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Admin;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_variants( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function variants_refusal( callable $operation ): string {
	try {
		$operation();
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

$fixtures = (string) getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
$register = wc_get_container()->get( Register::class );
$register->set_mode( Register::MODE_ENABLED );
$register->add_approved_directory( trailingslashit( Storage\verified_directory() ) );
update_option( 'woocommerce_file_download_method', 'force' );

$file  = static function ( int $book, string $source ): string {
	$format = pathinfo( $source, PATHINFO_EXTENSION );
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.' . $format;
	assert_variants( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed the edition.' );
	Import\save_edition(
		$book,
		array(
			'digest'   => $digest,
			'format'   => $format,
			'metadata' => Import\edition_inspector( $format )::inspect( $path ),
		)
	);
	return $digest;
};
// What this file puts on sale is taken off again, for the checks that come after it.
$products = static fn(): array => get_posts(
	array(
		'post_type'   => array( 'product', 'product_variation' ),
		'post_status' => 'any',
		'numberposts' => -1,
		'fields'      => 'ids',
	)
);
$before   = $products();
$orders   = static fn(): array => wc_get_orders(
	array(
		'limit'  => -1,
		'return' => 'ids',
		'type'   => 'shop_order',
	)
);
$earlier  = $orders();
$fresh    = static function ( int $id ): WC_Product {
	wp_cache_flush();
	return wc_get_product( $id );
};

// Two languages of one title, and a paperback the shop sells beside them.
$german = Catalogue\save_draft( 0, 'Synthetic variant book' );
assert_variants( Catalogue\set_variant_language( $german, 'de' ) && Catalogue\approve_listing( $german, 'Synthetic variant book', 'Fictional creator', 'Synthetic summary' ), 'No first variant.' );
$french = Catalogue\add_variant( $german, 'fr' );
assert_variants( $french && array( $german, $french ) === Catalogue\variant_books( $german ) && array( $french, $german ) === Catalogue\variant_books( $french ), 'The variants are not grouped.' );
Catalogue\approve_listing( $french, 'Livre fictif', 'Fictional creator', 'Résumé' );
assert_variants( 'fr' === Catalogue\variant_language( $french ) && 'variants_saved' !== Catalogue\join_variants( $german, $german ), 'Language or group rules are wrong.' );

$attribute = new WC_Product_Attribute();
$attribute->set_name( 'Sprache' );
$attribute->set_options( array( 'Deutsch', 'Paperback' ) );
$attribute->set_visible( true );
$attribute->set_variation( true );
$parent = new WC_Product_Variable();
$parent->set_name( 'Synthetic variable product' );
$parent->set_attributes( array( $attribute ) );
$parent->set_status( 'publish' );
$parent->save();
$variation = static function ( string $language, bool $virtual ) use ( $parent ): int {
	$child = new WC_Product_Variation();
	$child->set_parent_id( $parent->get_id() );
	$child->set_attributes( array( 'sprache' => $language ) );
	$child->set_regular_price( '9' );
	$child->set_virtual( $virtual );
	$child->set_status( 'publish' );
	return $child->save();
};
$german_variation = $variation( 'Deutsch', true );
$paperback        = $variation( 'Paperback', false );

$results = Commerce\choose_work_product( $german, $parent->get_id() );
assert_variants( 'linked' === $results[ $german ] && 'missing' === $results[ $french ], 'The clear match was not connected: ' . wp_json_encode( $results ) );
assert_variants( Commerce\variant_product( $german )->get_id() === $german_variation && ! $fresh( $german_variation )->is_purchasable(), 'A variation without its file is for sale.' );
assert_variants( $fresh( $paperback )->is_purchasable() && ! $fresh( $paperback )->get_meta( Commerce\RELEASE_META ), 'The paperback was touched.' );

// The missing one is made: switched off, without a file.
$french_variation = Commerce\create_variation( $french, '8' );
$made             = $fresh( $french_variation );
assert_variants( $made->get_parent_id() === $parent->get_id() && 'private' === $made->get_status() && ! $made->is_purchasable() && 'fr' === Commerce\variation_language( $made ), 'The new variation is wrong.' );
assert_variants( 'product_linked' === variants_refusal( static fn() => Commerce\create_variation( $french, '8' ) ), 'A second variation was made.' );

// Each variant sells its own file.
$digests = array(
	$german => $file( $german, "$fixtures/reflowable.epub" ),
	$french => $file( $french, "$fixtures/fixed-layout.epub" ),
);
foreach ( array( $german => $german_variation, $french => $french_variation ) as $book => $id ) {
	assert_variants( $id === Commerce\sell_book( $book, $digests[ $book ], array( 'price' => '7', 'publish' => true, 'confirmed' => true ) ), 'Another product was made for the sale.' );
	$sold = $fresh( $id );
	assert_variants( 'publish' === Commerce\shop_status( $sold ) && $sold->is_purchasable() && $sold->is_downloadable() && 1 === count( $sold->get_downloads() ), 'The variation is not on sale with its file.' );
	assert_variants( Commerce\current_product( $book )?->get_id() === $id, 'The book page does not lead to the variation.' );
}

// An order of one variation grants exactly its file.
$order = wc_create_order();
$order->add_product( $fresh( $french_variation ) );
$order->set_billing_email( 'reader@example.org' );
$order->save();
$order->payment_complete();
$permissions = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) );
assert_variants( 1 === count( $permissions ) && $permissions[0]->get_product_id() === $french_variation, 'The order does not grant the file of its variation.' );
$download = current( $fresh( $french_variation )->get_downloads() );
assert_variants( $download->get_file() === Commerce\verify_download_path( $download->get_file(), 'reader@example.org', wc_get_order( $order->get_id() ), $fresh( $french_variation ), $permissions[0] ) || str_contains( $download->get_file(), $digests[ $french ] ), 'The download is refused.' );

// Nothing but its proof lets a variation sell.
$record = $fresh( $german_variation )->get_meta( Commerce\RELEASE_META );
update_post_meta( $german_variation, Commerce\RELEASE_META, array( 'book' => $french ) + $record );
assert_variants( ! $fresh( $german_variation )->is_purchasable(), 'A changed record sells.' );
update_post_meta( $german_variation, Commerce\RELEASE_META, $record );
assert_variants( $fresh( $german_variation )->is_purchasable(), 'The record does not come back.' );

// A variation of a draft product cannot be bought.
$parent = $fresh( $parent->get_id() );
$parent->set_status( 'draft' );
$parent->save();
assert_variants( ! $fresh( $german_variation )->is_purchasable() && null === Commerce\current_product( $german ), 'A draft product sells its variation.' );
$parent->set_status( 'publish' );
$parent->save();

// A copy of the product sells no private file.
require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-duplicate-product.php';
$copy = ( new WC_Admin_Duplicate_Product() )->product_duplicate( $fresh( $parent->get_id() ) );
foreach ( $fresh( $copy->get_id() )->get_children() as $child ) {
	$child = $fresh( $child );
	assert_variants( ! Commerce\sells_private_files( $child ) && ! $child->get_meta( Commerce\RELEASE_META ), 'A copied variation keeps a release or a file.' );
}

ob_start();
Admin\render_variants( $german );
$screen = (string) ob_get_clean();
assert_variants( str_contains( $screen, 'id="publileaf-variants"' ) && str_contains( $screen, '#' . $french_variation ), 'The section does not show the variants.' );

// A new product for a title without one gets its own language attribute.
$solo = Catalogue\save_draft( 0, 'Synthetic lone variant' );
Catalogue\approve_listing( $solo, 'Synthetic lone variant', 'Fictional creator', 'Synthetic summary' );
Catalogue\set_variant_language( $solo, 'lb' );
$made_parent = Commerce\create_work_product( $solo );
$first       = $fresh( Commerce\create_variation( $solo, '' ) );
assert_variants( $first->get_parent_id() === $made_parent && 'lb' === Commerce\variation_language( $first ), 'A new product has no usable variation.' );

// A product that was sold and then got variations keeps serving its buyers. The conversion is
// done as LinguaCart does it: the same product, its files moved to a first variation.
$old = Catalogue\save_draft( 0, 'Synthetic converted book' );
Catalogue\approve_listing( $old, 'Synthetic converted book', 'Fictional creator', 'Synthetic summary' );
Catalogue\set_variant_language( $old, 'de' );
$old_digest = $file( $old, "$fixtures/reflowable.epub" );
$sold_id    = Commerce\sell_book( $old, $old_digest, array( 'price' => '6', 'publish' => true, 'confirmed' => true ) );
$order      = wc_create_order();
$order->add_product( $fresh( $sold_id ) );
$order->set_billing_email( 'earlier@example.org' );
$order->save();
$order->payment_complete();
$rights = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) );
assert_variants( 1 === count( $rights ), 'The earlier buyer has no download.' );
$files = get_post_meta( $sold_id, '_downloadable_files', true );
wp_set_object_terms( $sold_id, 'variable', 'product_type' );
delete_post_meta( $sold_id, '_downloadable_files' );
update_post_meta( $sold_id, '_downloadable', 'no' );
update_post_meta( $sold_id, '_virtual', 'no' );
wc_delete_product_transients( $sold_id );
$edition = new WC_Product_Variation();
$edition->set_parent_id( $sold_id );
$edition->set_status( 'publish' );
$edition->set_regular_price( '6' );
$edition->set_virtual( true );
$edition->set_downloadable( true );
$edition_id = $edition->save();
update_post_meta( $edition_id, '_downloadable_files', $files );
do_action( 'linguacart_converted_to_editions', $sold_id, $edition_id );
$parent_now = $fresh( $sold_id );
$served     = $parent_now->get_file_download_path( $rights[0]->get_download_id() );
assert_variants( '' !== $served && $served === Commerce\verify_download_path( $served, 'earlier@example.org', wc_get_order( $order->get_id() ), $parent_now, $rights[0] ), 'The earlier buyer is locked out.' );
assert_variants( $fresh( $edition_id )->is_purchasable() && Commerce\current_product( $old )?->get_id() === $edition_id && Commerce\variant_product( $old )?->get_id() === $edition_id, 'The variation does not sell the book.' );
assert_variants( Commerce\sell_book( $old, $old_digest, array( 'price' => '6', 'publish' => true, 'confirmed' => true ) ) === $edition_id, 'Selling again does not use the variation.' );
// Saving the product in the shop keeps no files on it; the buyer still gets theirs.
$parent_now = $fresh( $sold_id );
$parent_now->set_downloadable( false );
$parent_now->set_downloads( array() );
$parent_now->save();
assert_variants( $fresh( $sold_id )->has_file( $rights[0]->get_download_id() ), 'Saving the product takes the file from earlier buyers.' );
$found  = $fresh( $sold_id )->get_file_download_path( $rights[0]->get_download_id() );
assert_variants( $found === Commerce\verify_download_path( $found, 'earlier@example.org', wc_get_order( $order->get_id() ), $fresh( $sold_id ), $rights[0] ), 'The download is refused after saving.' );

// A variation can be preordered: paid now, and its download stays closed until the day.
$terms = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Synthetic terms' ) );
$pages = get_option( 'woocommerce_terms_page_id' );
update_option( 'woocommerce_terms_page_id', $terms );
$preorders = get_option( Commerce\PREORDER_OPTION );
update_option( Commerce\PREORDER_OPTION, array( 'sales' => 'yes', 'terms' => 'Synthetic terms text' ) );
$early = Catalogue\add_variant( $solo, 'de' );
Catalogue\approve_listing( $early, 'Synthetic early variant', 'Fictional creator', 'Synthetic summary' );
$early_variation = Commerce\create_variation( $early, '5' );
$made            = $fresh( $early_variation );
$made->set_status( 'publish' );
$made->save();
$shell = $fresh( $made_parent );
$shell->set_status( 'publish' );
$shell->save();
PubliLeaf\Reservations\save_settings( $early, false, wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ) );
assert_variants( '' === Commerce\offer_preorder( $early ) && Commerce\preorder_release( $fresh( $early_variation ) ) > 0 && $fresh( $early_variation )->is_purchasable(), 'A variation cannot be preordered.' );
$shown = $fresh( $made_parent )->get_available_variation( $fresh( $early_variation ) );
// A printed edition beside it stays on sale although the file of the preorder is already there.
$beside = new WC_Product_Variation();
$beside->set_parent_id( $made_parent );
$beside->set_status( 'publish' );
$beside->set_regular_price( '12' );
$beside->save();
assert_variants( $fresh( $beside->get_id() )->is_purchasable(), 'A preorder takes the printed edition off sale.' );
$fresh( $beside->get_id() )->delete( true );
// The normal variation selection takes a quantity of its own.
wc_load_cart();
WC()->cart->empty_cart();
WC()->cart->add_to_cart( $fresh( $early_variation )->get_parent_id(), 3, $early_variation, $fresh( $early_variation )->get_variation_attributes() );
assert_variants( array( 3 ) === array_values( wp_list_pluck( WC()->cart->get_cart(), 'quantity' ) ) && 1 === count( Commerce\cart_preorders() ), 'Several copies of a preordered variation do not go into the cart.' );
WC()->cart->empty_cart();
assert_variants( str_contains( $shown['variation_description'] ?? '', 'publileaf-preorder' ) || str_contains( $shown['variation_description'] ?? '', wp_date( get_option( 'date_format' ), time() + 30 * DAY_IN_SECONDS ) ), 'The product page does not say it is a preorder.' );
$order = wc_create_order();
$order->add_product( $fresh( $early_variation ) );
$order->set_billing_email( 'early@example.org' );
Commerce\unpaid_preorders( $order );
$order->save();
$order->payment_complete();
$order = wc_get_order( $order->get_id() );
assert_variants( 1 === count( Commerce\preordered_items( $order ) ) && null !== Commerce\locked_line( $order, $early_variation ) && ( Commerce\open_preorders( array( $early_variation ) )[ $early_variation ] ?? 0 ) === 1, 'The preorder of a variation is not held.' );
assert_variants( Commerce\awaited_product( $made_parent ) && array() === Commerce\stranded_preorders(), 'An awaited variation does not keep its product.' );
Commerce\stop_preorder( $early );
$paid_early = Catalogue\save_draft( 0, 'Synthetic preordered conversion' );
Catalogue\approve_listing( $paid_early, 'Synthetic preordered conversion', 'Fictional creator', 'Synthetic summary' );
$paid_id = Commerce\prepare_product( $paid_early, '6' );
$ready   = $fresh( $paid_id );
$ready->set_status( 'publish' );
$ready->save();
PubliLeaf\Reservations\save_settings( $paid_early, false, wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ) );
$why = Commerce\offer_preorder( $paid_early );
assert_variants( '' === $why, 'The book cannot be preordered: ' . $why );
$order = wc_create_order();
$order->add_product( $fresh( $paid_id ) );
$order->set_billing_email( 'converted-early@example.org' );
Commerce\unpaid_preorders( $order );
$order->save();
$order->payment_complete();
wp_set_object_terms( $paid_id, 'variable', 'product_type' );
wc_delete_product_transients( $paid_id );
$moved = new WC_Product_Variation();
$moved->set_parent_id( $paid_id );
$moved->set_regular_price( '6' );
$moved->set_virtual( true );
$moved->set_downloadable( true );
$moved_id = $moved->save();
update_post_meta( $paid_id, Commerce\MARK_META, 'yes' );
do_action( 'linguacart_converted_to_editions', $paid_id, $moved_id );
$order = wc_get_order( $order->get_id() );
$line  = current( $order->get_items() );
assert_variants( $moved_id === $line->get_variation_id() && ( Commerce\open_preorders( array( $moved_id ) )[ $moved_id ] ?? 0 ) === 1 && 'waiting' === Commerce\line_state( $order, $line ), 'The preorder does not follow the book to the edition.' );
assert_variants( 'yes' === $fresh( $moved_id )->get_meta( Commerce\MARK_META ), 'The edition lost the copy mark.' );
assert_variants( Commerce\waiting_product( $paid_early )?->get_id() === $moved_id, 'The edition does not wait for the file.' );
$late = $file( $paid_early, "$fixtures/reflowable.epub" );
Commerce\sell_book( $paid_early, $late, array( 'price' => '6', 'publish' => true, 'confirmed' => true ) );
Commerce\stop_preorder( $paid_early );
$order = wc_get_order( $order->get_id() );
$line  = current( $order->get_items() );
assert_variants( in_array( Commerce\line_state( $order, $line ), array( 'ready', 'delivered' ), true ), 'The preordered book cannot be delivered.' );

// Turned back, an open preorder names the product again and can be delivered.
$returned = Catalogue\save_draft( 0, 'Synthetic returned preorder' );
Catalogue\approve_listing( $returned, 'Synthetic returned preorder', 'Fictional creator', 'Synthetic summary' );
$returned_id = Commerce\prepare_product( $returned, '6' );
$ready       = $fresh( $returned_id );
$ready->set_status( 'publish' );
$ready->save();
PubliLeaf\Reservations\save_settings( $returned, false, wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ) );
Commerce\offer_preorder( $returned );
$order = wc_create_order();
$order->add_product( $fresh( $returned_id ) );
$order->set_billing_email( 'returned@example.org' );
Commerce\unpaid_preorders( $order );
$order->save();
$order->payment_complete();
wp_set_object_terms( $returned_id, 'variable', 'product_type' );
wc_delete_product_transients( $returned_id );
$gone = new WC_Product_Variation();
$gone->set_parent_id( $returned_id );
$gone->set_regular_price( '6' );
$gone->set_virtual( true );
$gone_id = $gone->save();
do_action( 'linguacart_converted_to_editions', $returned_id, $gone_id );
wp_set_object_terms( $returned_id, 'simple', 'product_type' );
wc_delete_product_transients( $returned_id );
do_action( 'linguacart_restored_from_editions', $returned_id );
$order = wc_get_order( $order->get_id() );
$line  = current( $order->get_items() );
assert_variants( 0 === $line->get_variation_id() && ( Commerce\open_preorders( array( $returned_id ) )[ $returned_id ] ?? 0 ) === 1 && $line->get_product()?->get_id() === $returned_id, 'The preorder stays with an edition that is gone.' );
Commerce\stop_preorder( $returned );
update_option( Commerce\PREORDER_OPTION, $preorders );
update_option( 'woocommerce_terms_page_id', $pages );

// A new file of a book that a variation sells gets a new variation; the earlier one is switched off.
$fixed = Catalogue\save_draft( 0, 'Synthetic corrected book' );
Catalogue\approve_listing( $fixed, 'Synthetic corrected book', 'Fictional creator', 'Synthetic summary' );
Catalogue\set_variant_language( $fixed, 'de' );
$shelf = Commerce\create_work_product( $fixed );
$one   = Commerce\create_variation( $fixed, '7' );
$first_file = $file( $fixed, "$fixtures/reflowable.epub" );
Commerce\sell_book( $fixed, $first_file, array( 'price' => '7', 'publish' => true, 'confirmed' => true ) );
$order = wc_create_order();
$order->add_product( $fresh( $one ) );
$order->set_billing_email( 'first-file@example.org' );
$order->save();
$order->payment_complete();
$rights      = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) );
$set = $fresh( $one );
$set->set_sku( 'SYNTHETIC-1' );
$set->set_description( 'Synthetic text of the edition' );
$set->set_download_limit( 2 );
$set->set_download_expiry( 40 );
$set->save();
$second_file = $file( $fixed, "$fixtures/long-chapters.epub" );
Catalogue\approve_listing( $fixed, 'Synthetic corrected book', 'Fictional creator', 'Synthetic summary' );
ob_start();
PubliLeaf\Assistant\render_sell_step(
	array(
		'base'    => home_url( '/' ),
		'done'    => home_url( '/' ),
		'editor'  => '',
		'book'    => $fixed,
		'title'   => 'Synthetic corrected book',
		'state'   => PubliLeaf\Assistant\read_state( $fixed ),
		'step'    => 'sell',
		'reached' => 4,
		'notice'  => '',
	)
);
$form  = html_entity_decode( (string) ob_get_clean() );
$value = static fn( string $name ): string => preg_match( '/<input[^>]*name="' . $name . '"[^>]*>/', $form, $found ) && preg_match( '/value="([^"]*)"/', $found[0], $held ) ? $held[1] : 'none';
assert_variants( '2' === $value( 'sale_limit' ) && '40' === $value( 'sale_expiry' ) && '7' === $value( 'publileaf_price' ), 'The sale of a new file does not start with what the variation before had: ' . $value( 'sale_limit' ) . ' ' . $value( 'sale_expiry' ) . ' ' . $value( 'publileaf_price' ) );
// The classic screen starts with the same.
ob_start();
PubliLeaf\Admin\render_book_commerce( $fixed );
$classic = (string) ob_get_clean();
assert_variants( str_contains( $classic, 'name="sale_limit" value="2"' ) && str_contains( $classic, 'name="sale_expiry" value="40"' ), 'The classic screen does not start with what the variation before had.' );
// A price changed since the form was opened is not overwritten by the one in it.
$earlier_one = $fresh( $one );
$earlier_one->set_regular_price( '8' );
$earlier_one->save();
$old_form = array( 'price' => '7', 'publish' => true, 'confirmed' => true, 'seen' => $value( 'sale_seen' ) );
assert_variants( 'sale_changed' === variants_refusal( static fn() => Commerce\sell_book( $fixed, $second_file, $old_form ) ), 'An old form of a new file overwrites a changed price.' );
$earlier_one->set_regular_price( '7' );
$earlier_one->save();
$two = Commerce\sell_book( $fixed, $second_file, array( 'price' => '7', 'publish' => true, 'confirmed' => true ) );
assert_variants( $two !== $one && $fresh( $two )->is_type( 'variation' ) && $fresh( $two )->get_parent_id() === $shelf && $fresh( $two )->is_purchasable(), 'A new file does not become a variation.' );
assert_variants( 'SYNTHETIC-1' === $fresh( $two )->get_sku() && 'Synthetic text of the edition' === $fresh( $two )->get_description() && 2 === $fresh( $two )->get_download_limit() && 40 === $fresh( $two )->get_download_expiry(), 'The new variation loses what the shop set.' );
assert_variants( 'private' === $fresh( $one )->get_status() && Commerce\current_product( $fixed )?->get_id() === $two && 'de' === Commerce\variation_language( $fresh( $two ) ), 'The earlier variation is still on sale.' );
$served = $fresh( $one )->get_file_download_path( $rights[0]->get_download_id() );
assert_variants( '' !== $served && $served === Commerce\verify_download_path( $served, 'first-file@example.org', wc_get_order( $order->get_id() ), $fresh( $one ), $rights[0] ), 'Who bought the earlier file is locked out.' );
assert_variants( Commerce\sell_book( $fixed, $second_file, array( 'price' => '7', 'publish' => true, 'confirmed' => true ) ) === $two, 'Selling again makes another variation.' );

// Another language, new or connected, gets the limits of the one on sale, not the unlimited of WooCommerce.
$limited = $fresh( $two );
$limited->set_download_limit( 3 );
$limited->set_download_expiry( 30 );
$limited->save();
$other_french = Catalogue\add_variant( $fixed, 'fr' );
Catalogue\approve_listing( $other_french, 'Synthetic limited French', 'Fictional creator', 'Synthetic summary' );
$made = $fresh( Commerce\create_variation( $other_french, '7' ) );
assert_variants( 3 === $made->get_download_limit() && 30 === $made->get_download_expiry(), 'A new language has other limits.' );
$italian_too = Catalogue\add_variant( $fixed, 'it' );
Catalogue\approve_listing( $italian_too, 'Synthetic limited Italian', 'Fictional creator', 'Synthetic summary' );
$manual = new WC_Product_Variation();
$manual->set_parent_id( $shelf );
$manual->set_attributes( Commerce\offer_language( $fresh( $shelf ), 'it' ) );
$manual->set_regular_price( '7' );
$manual->set_virtual( true );
$manual->save();
assert_variants( -1 === $fresh( $manual->get_id() )->get_download_limit(), 'The made variation already has a limit.' );
Commerce\link_variation( $italian_too, $manual->get_id() );
$connected = $fresh( $manual->get_id() );
assert_variants( 3 === $connected->get_download_limit() && 30 === $connected->get_download_expiry(), 'A connected language stays unlimited.' );

// A number entered for the new variation is not overwritten by the one before.
$connected->set_sku( 'SYNTHETIC-NEW' );
$connected->save();
Commerce\retire_variation( $two, $fresh( $manual->get_id() ), $fixed );
assert_variants( 'SYNTHETIC-NEW' === $fresh( $manual->get_id() )->get_sku() && 'private' === $fresh( $two )->get_status(), 'An entered number is overwritten.' );

// Neither the trash, nor emptying it, nor another product type takes a bought file away.
$paid_path = static function () use ( $fresh, $one, $rights, $order ): bool {
	$path = $fresh( $one )->get_file_download_path( $rights[0]->get_download_id() );
	return '' !== $path && $path === Commerce\verify_download_path( $path, 'first-file@example.org', wc_get_order( $order->get_id() ), $fresh( $one ), $rights[0] );
};
wp_trash_post( $shelf );
assert_variants( Commerce\sold_variation( $shelf ) && ! wp_delete_post( $shelf, true ) && 'product_variation' === get_post_type( $one ), 'A sold variation goes with the emptied trash.' );
wp_untrash_post( $shelf );
wp_publish_post( $shelf );
wp_set_object_terms( $shelf, 'simple', 'product_type' );
wc_delete_product_transients( $shelf );
do_action( 'woocommerce_product_type_changed', $fresh( $shelf ), 'variable', 'simple' );
assert_variants( 'product_variation' === get_post_type( $one ) && $paid_path(), 'Another product type locks buyers out.' );

// LinguaCart may convert a sold product only when PubliLeaf goes on serving its files, and may
// turn an unsold edition back.
$convert = static function ( int $product_id ) use ( $fresh ): int {
	$files = get_post_meta( $product_id, '_downloadable_files', true );
	wp_set_object_terms( $product_id, 'variable', 'product_type' );
	delete_post_meta( $product_id, '_downloadable_files' );
	wc_delete_product_transients( $product_id );
	$edition = new WC_Product_Variation();
	$edition->set_parent_id( $product_id );
	$edition->set_status( 'publish' );
	$edition->set_regular_price( '6' );
	$edition->set_virtual( true );
	$edition->set_downloadable( true );
	$id = $edition->save();
	if ( $files ) {
		update_post_meta( $id, '_downloadable_files', $files );
	}
	do_action( 'linguacart_converted_to_editions', $product_id, $id );
	return $id;
};
$restore = static function ( int $product_id, int $edition_id, $files ) use ( $fresh ): void {
	$fresh( $edition_id )->delete( true );
	wp_set_object_terms( $product_id, 'simple', 'product_type' );
	wc_delete_product_transients( $product_id );
	if ( $files ) {
		update_post_meta( $product_id, '_downloadable_files', $files );
		update_post_meta( $product_id, '_downloadable', 'yes' );
		update_post_meta( $product_id, '_virtual', 'yes' );
	}
	do_action( 'linguacart_restored_from_editions', $product_id );
};
$keeps   = static fn( int $product_id ): bool => true === apply_filters( 'linguacart_keeps_download_rights', false, $product_id );

$back = Catalogue\save_draft( 0, 'Synthetic restored book' );
Catalogue\approve_listing( $back, 'Synthetic restored book', 'Fictional creator', 'Synthetic summary' );
$back_id = Commerce\sell_book( $back, $file( $back, "$fixtures/reflowable.epub" ), array( 'price' => '6', 'publish' => true, 'confirmed' => true ) );
assert_variants( $keeps( $back_id ), 'A sold book cannot be converted.' );
$files   = get_post_meta( $back_id, '_downloadable_files', true );
$foreign = $files;
$foreign['00000000-0000-4000-8000-000000000000'] = array( 'id' => '00000000-0000-4000-8000-000000000000', 'name' => 'Own file', 'file' => reset( $files )['file'], 'enabled' => true );
update_post_meta( $back_id, '_downloadable_files', $foreign );
wc_delete_product_transients( $back_id );
clean_post_cache( $back_id );
assert_variants( ! $keeps( $back_id ) && ! $keeps( $made_parent ), 'A product with files of its own, or another one, may be converted.' );
update_post_meta( $back_id, '_downloadable_files', $files );
clean_post_cache( $back_id );
$edition_id = $convert( $back_id );
assert_variants( Commerce\current_product( $back )?->get_id() === $edition_id && ! $keeps( $back_id ), 'The converted book is not sold by its edition.' );
$restore( $back_id, $edition_id, $files );
assert_variants( $fresh( $back_id )->is_purchasable() && Commerce\current_product( $back )?->get_id() === $back_id && Commerce\variant_product( $back )?->get_id() === $back_id, 'The restored product does not sell the book.' );

$later = Catalogue\save_draft( 0, 'Synthetic unfinished book' );
Catalogue\approve_listing( $later, 'Synthetic unfinished book', 'Fictional creator', 'Synthetic summary' );
$later_id   = Commerce\prepare_product( $later, '4' );
$edition_id = $convert( $later_id );
assert_variants( Commerce\waiting_product( $later )?->get_id() === $edition_id, 'The edition does not wait for the file.' );
$restore( $later_id, $edition_id, null );
assert_variants( Commerce\waiting_product( $later )?->get_id() === $later_id, 'The restored product does not wait for the file.' );

// Made simple by hand, such a product stays closed: it has no file to deliver.
$handled = Catalogue\save_draft( 0, 'Synthetic hand-changed book' );
Catalogue\approve_listing( $handled, 'Synthetic hand-changed book', 'Fictional creator', 'Synthetic summary' );
$handled_id = Commerce\prepare_product( $handled, '4' );
$convert( $handled_id );
wp_set_object_terms( $handled_id, 'simple', 'product_type' );
wc_delete_product_transients( $handled_id );
$simple = $fresh( $handled_id );
$simple->set_regular_price( '4' );
$simple->set_status( 'publish' );
$simple->save();
assert_variants( $fresh( $handled_id )->is_type( 'simple' ) && ! $fresh( $handled_id )->is_purchasable(), 'A product without its file can be bought.' );

// Who bought a converted product keeps the download when the shop gives it another type.
$typed = Catalogue\save_draft( 0, 'Synthetic retyped book' );
Catalogue\approve_listing( $typed, 'Synthetic retyped book', 'Fictional creator', 'Synthetic summary' );
$typed_id = Commerce\sell_book( $typed, $file( $typed, "$fixtures/reflowable.epub" ), array( 'price' => '6', 'publish' => true, 'confirmed' => true ) );
$bought   = wc_create_order();
$bought->add_product( $fresh( $typed_id ) );
$bought->set_billing_email( 'retyped@example.org' );
$bought->save();
$bought->payment_complete();
$held = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $bought->get_id() ) );
$convert( $typed_id );
wp_set_object_terms( $typed_id, 'simple', 'product_type' );
wc_delete_product_transients( $typed_id );
$path = $fresh( $typed_id )->get_file_download_path( $held[0]->get_download_id() );
assert_variants( '' !== $path && $path === Commerce\verify_download_path( $path, 'retyped@example.org', wc_get_order( $bought->get_id() ), $fresh( $typed_id ), $held[0] ) && ! $fresh( $typed_id )->is_purchasable(), 'A retyped product locks buyers out.' );

// What a shop on sale has: a format and a language per variation, several copies of several
// languages in one order, downloads only after approval.
$multi = Catalogue\save_draft( 0, 'Synthetic launch book' );
Catalogue\approve_listing( $multi, 'Synthetic launch book', 'Fictional creator', 'Synthetic summary' );
Catalogue\set_variant_language( $multi, 'de' );
$family = array( 'de' => $multi );
foreach ( array( 'fr', 'it' ) as $language ) {
	$family[ $language ] = Catalogue\add_variant( $multi, $language );
	Catalogue\approve_listing( $family[ $language ], "Synthetic launch book $language", 'Fictional creator', 'Synthetic summary' );
}
$attribute = static function ( string $name, array $options ): WC_Product_Attribute {
	$one = new WC_Product_Attribute();
	$one->set_name( $name );
	$one->set_options( $options );
	$one->set_visible( true );
	$one->set_variation( true );
	return $one;
};
$shop = new WC_Product_Variable();
$shop->set_name( 'Synthetic launch product' );
$shop->set_attributes( array( $attribute( 'Format', array( 'E-Book', 'Print' ) ), $attribute( 'Language', array( 'Deutsch', 'Français', 'Italiano' ) ) ) );
$shop->set_status( 'publish' );
$shop_id = $shop->save();
$make    = static function ( string $format, string $language, bool $virtual ) use ( $shop_id ): int {
	$one = new WC_Product_Variation();
	$one->set_parent_id( $shop_id );
	$one->set_attributes(
		array(
			'format'   => $format,
			'language' => $language,
		)
	);
	$one->set_status( 'publish' );
	$one->set_regular_price( '5' );
	$one->set_virtual( $virtual );
	return $one->save();
};
$digital = array(
	'de' => $make( 'E-Book', 'Deutsch', true ),
	'fr' => $make( 'E-Book', 'Français', true ),
	'it' => $make( 'E-Book', 'Italiano', true ),
);
$printed = $make( 'Print', 'Deutsch', false );
$linked  = Commerce\choose_work_product( $multi, $shop_id );
foreach ( $family as $language => $member ) {
	assert_variants( 'linked' === ( $linked[ $member ] ?? '' ) && Commerce\variant_product( $member )?->get_id() === $digital[ $language ], "The e-book in $language is not connected." );
	Commerce\sell_book( $member, $file( $member, "$fixtures/reflowable.epub" ), array( 'price' => '5', 'publish' => true, 'confirmed' => true ) );
}

// The printed edition is shown with its day and cannot be bought, and the e-books beside it can.
$out  = wp_date( 'Y-m-d', time() + 20 * DAY_IN_SECONDS );
$book = $fresh( $printed );
Commerce\save_not_out( $book, 'yes', $out );
$book->save();
$shown = $fresh( $shop_id )->get_available_variation( $fresh( $printed ) );
assert_variants( ! $shown['is_purchasable'] && str_contains( $shown['availability_html'], wp_date( get_option( 'date_format' ), strtotime( $out ) ) ), 'The printed edition does not show its day, or can be bought.' );
assert_variants( $fresh( $digital['de'] )->is_purchasable() && false !== wp_next_scheduled( Commerce\OUT_HOOK, array( $shop_id, $out ) ), 'The e-book is blocked, or the day is not planned.' );
$book = $fresh( $printed );
Commerce\save_not_out( $book, 'yes', wp_date( 'Y-m-d' ) );
$book->save();
assert_variants( $fresh( $printed )->is_purchasable(), 'The printed edition cannot be bought on its day.' );
// A mark on the whole product holds for its printed variation, moves with a conversion, and the
// refresh on the day keeps the description as it was.
$whole = $fresh( $shop_id );
Commerce\save_not_out( $whole, 'yes', '' );
$whole->save();
assert_variants( ! $fresh( $printed )->is_purchasable() && $fresh( $digital['de'] )->is_purchasable(), 'The mark on the product does nothing.' );
Commerce\save_not_out( $whole, '', '' );
$whole->save();
assert_variants( in_array( Commerce\NOT_OUT_META, apply_filters( 'linguacart_edition_meta_keys', array(), $shop_id ), true ), 'A conversion would drop the mark.' );
$text = '<iframe src="https://example.invalid/trailer"></iframe>';
kses_remove_filters();
wp_update_post(
	array(
		'ID'           => $shop_id,
		'post_content' => $text,
	)
);
kses_init();
$user = get_current_user_id();
wp_set_current_user( 0 );
kses_init();
Commerce\refresh_edition_page( $shop_id );
wp_set_current_user( $user );
kses_init();
assert_variants( get_post_field( 'post_content', $shop_id ) === $text, 'The refresh changes the description.' );
// Both kinds of fields are in one form of the product editor; saving keeps both.
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
$whole = $fresh( $shop_id );
Commerce\save_not_out( $whole, '', '' );
$whole->save();
$fields = static function ( WC_Product $product, string $suffix ): array {
	ob_start();
	Commerce\render_not_out_fields( $product, $suffix );
	preg_match_all( '/ name="([^"]+)"/', (string) ob_get_clean(), $names );
	return $names[1];
};
assert_variants( array() === array_intersect( array_map( static fn( $name ): string => strtok( $name, '[' ), $fields( $whole, '' ) ), array_map( static fn( $name ): string => strtok( $name, '[' ), $fields( $fresh( $printed ), '0' ) ) ), 'The variation fields overwrite the product fields.' );
$form = array();
foreach ( $fields( $fresh( $printed ), '0' ) as $name ) {
	$form[] = $name . '=' . ( str_contains( $name, 'out_on' ) ? $out : 'yes' );
}
parse_str( implode( '&', $form ), $_POST );
$book = $fresh( $printed );
Commerce\save_not_out_variation( $book, 0 );
$book->save();
$_POST = array();
assert_variants( ! $fresh( $printed )->is_purchasable(), 'The mark of a variation is not saved.' );
// A printed product with a download of its own is not out either, and an old order cannot pay it.
$book = $fresh( $printed );
$book->set_downloadable( true );
$book->save();
assert_variants( ! $fresh( $printed )->is_purchasable(), 'A download box switches the mark off.' );
$old_order = wc_create_order();
$old_order->add_product( $fresh( $printed ) );
$old_order->save();
wc_load_cart();
wc_clear_notices();
do_action( 'woocommerce_before_pay_action', $old_order );
assert_variants( 1 === wc_notice_count( 'error' ), 'An old order pays for what is not out.' );
wc_clear_notices();
$errors = new WP_Error();
Commerce\refuse_block_payment_before_out( $old_order, $errors );
assert_variants( $errors->has_errors() && false !== has_action( 'woocommerce_checkout_validate_order_before_payment', 'PubliLeaf\\Commerce\\refuse_block_payment_before_out' ), 'The Store API pays for what is not out.' );
// The same for a product that is only printed, without any file or day.
$pad = new WC_Product_Simple();
$pad->set_name( 'Synthetic notebook' );
$pad->set_regular_price( '3' );
$pad->set_status( 'publish' );
Commerce\save_not_out( $pad, 'yes', '' );
$pad->save();
assert_variants( ! $fresh( $pad->get_id() )->is_purchasable(), 'A product that is not out can be bought.' );

$granting = get_option( 'woocommerce_downloads_grant_access_after_payment' );
update_option( 'woocommerce_downloads_grant_access_after_payment', 'no' );
add_filter( 'woocommerce_order_item_needs_processing', '__return_true' );
$buyer = wp_insert_user(
	array(
		'user_login' => 'variant_buyer_' . wp_generate_password( 6, false ),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'buyer-' . wp_generate_password( 6, false ) . '@example.org',
		'role'       => 'customer',
	)
);
$order = wc_create_order( array( 'customer_id' => $buyer ) );
foreach ( array( 'de' => 3, 'fr' => 2, 'it' => 1 ) as $language => $copies ) {
	$order->add_product( $fresh( $digital[ $language ] ), $copies );
}
$order->set_billing_email( get_userdata( $buyer )->user_email );
$order->save();
$order->payment_complete();
$downloads = static fn(): array => WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) );
assert_variants( 'processing' === wc_get_order( $order->get_id() )->get_status() && array() === $downloads(), 'A download opens before the order is approved.' );
wc_get_order( $order->get_id() )->update_status( 'completed' );
remove_filter( 'woocommerce_order_item_needs_processing', '__return_true' );
update_option( 'woocommerce_downloads_grant_access_after_payment', $granting );
assert_variants( 3 === count( $downloads() ), 'Not every language has its download.' );
foreach ( $downloads() as $right ) {
	$bought = $fresh( $right->get_product_id() );
	$path   = $bought->get_file_download_path( $right->get_download_id() );
	assert_variants( str_starts_with( $path, Storage\verified_directory() ) && $path === Commerce\verify_download_path( $path, get_userdata( $buyer )->user_email, wc_get_order( $order->get_id() ), $bought, $right ), 'A bought language is not delivered from the private folder.' );
}

// What LinguaCart keeps for the way back stays out of exports, as a release does.
assert_variants( true === apply_filters( 'wxr_export_skip_postmeta', false, Commerce\CONVERTED_META, (object) array( 'meta_value' => '' ) ), 'The export carries what a converted product had.' );

// A variation that sold a file cannot be removed, and neither can its product.
assert_variants( ! $fresh( $digital['de'] )->delete( true ) || null !== get_post( $digital['de'] ), 'A sold variation can be removed.' );
assert_variants( null !== get_post( $digital['de'] ) && Commerce\sold_variation( $shop_id ) && ! Commerce\sold_variation( $printed ), 'A sold variation can be removed.' );
// The product editor is told why.
$die = static fn() => static function (): void {
	throw new RuntimeException( 'answered' );
};
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', $die );
$_POST    = array(
	'variation_ids' => array( $digital['de'] ),
	'security'      => wp_create_nonce( 'delete-variations' ),
);
$_REQUEST = $_POST;
ob_start();
try {
	do_action( 'wp_ajax_woocommerce_remove_variations' );
} catch ( RuntimeException $answer ) {
	unset( $answer );
}
$told     = (string) ob_get_clean();
$_POST    = array();
$_REQUEST = array();
remove_filter( 'wp_doing_ajax', '__return_true' );
remove_filter( 'wp_die_ajax_handler', $die );
assert_variants( str_contains( $told, '"publileaf"' ) && null !== get_post( $digital['de'] ), 'The product editor is not told why a variation stays.' );
// Only what is virtual or a download can lose its book this way.
$kit = new WC_Product_Simple();
$kit->update_meta_data( Commerce\CONVERTED_META, array() );
$physical = Commerce\lost_its_book( $kit );
$kit->set_virtual( true );
assert_variants( ! $physical && Commerce\lost_its_book( $kit ), 'A shipped product is held back.' );
// A failed order can still be paid. Given up ones keep nothing.
foreach ( array_diff( $orders(), $earlier ) as $id ) {
	wc_get_order( $id )->update_status( 'failed' );
}
assert_variants( Commerce\sold_variation( $shop_id ), 'A failed order gives up the variation.' );
foreach ( array_diff( $orders(), $earlier ) as $id ) {
	wc_get_order( $id )->update_status( 'cancelled' );
}
assert_variants( ! Commerce\sold_variation( $shop_id ), 'A cancelled order keeps the variation.' );

// No order and no product of this file stays behind for the checks that come after it.
foreach ( array_diff( $orders(), $earlier ) as $id ) {
	wc_get_order( $id )->delete( true );
}
$on_sale = PubliLeaf\Admin\products_on_sale();
wp_update_post(
	array(
		'ID'          => $shop_id,
		'post_status' => 'draft',
	)
);
assert_variants( $on_sale - 3 === PubliLeaf\Admin\products_on_sale(), 'Variations of a draft product count as on sale.' );
foreach ( array_diff( $products(), $before ) as $id ) {
	wp_delete_post( $id, true );
}

WP_CLI::success( 'Variants of a book are sold as variations of one product.' );
