<?php
/**
 * Deleting a book that the shop knows. Run by commerce.sh on its disposable store.
 *
 * PUBLILEAF_DELETION_STEP is "sold" (prints a paid download URL) or "unsold".
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function check_shop_deletion( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
}

function shop_refusal( int $book ): string {
	try {
		Catalogue\delete_book( $book );
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

add_filter( 'pre_wp_mail', '__return_true' );
$source = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' ) . '/reflowable.epub';
$book   = Catalogue\save_draft( 0, 'Fictional shop book to delete' );
$digest = hash_file( 'sha256', $source );
$folder = Import\edition_directory( $book, true );
copy( $source, "$folder/$digest.epub" );
chmod( "$folder/$digest.epub", 0600 );
Import\save_edition( $book, array( 'digest' => $digest, 'format' => 'epub', 'metadata' => Import\edition_inspector( 'epub' )::inspect( "$folder/$digest.epub" ) ) );
Catalogue\approve_listing( $book, 'Fictional shop book to delete', 'Fictional creator', 'Synthetic summary' );
$id      = Commerce\save_product( $book, $digest, false );
$product = wc_get_product( $id );
$product->set_regular_price( '3.00' );
$product->save();
Commerce\save_product( $book, $digest, true, array(), $id );

$order = wc_create_order();
$order->add_product( wc_get_product( $id ) );
$order->set_billing_email( 'synthetic-buyer@example.invalid' );
$order->calculate_totals();
$order->save();

if ( 'unsold' === getenv( 'PUBLILEAF_DELETION_STEP' ) ) {
	check_shop_deletion( 'sold' === shop_refusal( $book ) && 'publish' === get_post_status( $id ), 'An open order did not protect the book.' );
	foreach ( array( 'failed', 'cancelled' ) as $state ) {
		$order->update_status( $state );
		check_shop_deletion( 'sold' === shop_refusal( $book ), "A fresh $state order did not protect the book." );
	}
	$order->set_date_created( time() - 30 * DAY_IN_SECONDS );
	$order->save();
	check_shop_deletion( 'sold' === shop_refusal( $book ), 'An old order cancelled just now did not protect the book.' );
	// Saving an order stamps it with the current time, so age it where both storages keep it.
	global $wpdb;
	$then = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	if ( Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'date_updated_gmt' => $then ), array( 'id' => $order->get_id() ) );
	}
	$wpdb->update( $wpdb->posts, array( 'post_modified' => $then, 'post_modified_gmt' => $then ), array( 'ID' => $order->get_id() ) );
	// phpcs:enable
	wp_cache_flush();
	check_shop_deletion( 'on_sale' === shop_refusal( $book ), 'A product on sale was deleted.' );
	Catalogue\take_book_offline( $book );
	check_shop_deletion( 'draft' === get_post_status( $id ) && 'recently_on_sale' === shop_refusal( $book ), 'No waiting time after the sale stopped.' );
	check_shop_deletion( in_array( 'sale_off', array_column( Catalogue\book_history( $book ), 'event' ), true ), 'The end of the sale is missing in the history.' );
	// A book with a product on sale is not archived, and selling an archived book brings it back.
	$archived = static fn(): bool => metadata_exists( 'post', $book, Catalogue\ARCHIVED_META );
	$sell     = static function ( string $status ) use ( $id ): void {
		$item = wc_get_product( $id );
		$item->set_status( $status );
		$item->save();
	};
	check_shop_deletion( '' === Catalogue\archive_book( $book ), 'A book with a draft product could not be archived.' );
	$sell( 'publish' );
	check_shop_deletion( ! $archived(), 'Selling an archived book did not bring it back.' );
	check_shop_deletion( 'on_sale' === Catalogue\archive_book( $book ) && ! $archived(), 'A book on sale was archived.' );
	$sell( 'draft' );
	check_shop_deletion( '' === Catalogue\archive_book( $book ), 'A book off sale could not be archived.' );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
	check_shop_deletion( ! $archived(), 'Publishing the product without the shop screen did not bring the book back.' );
	$sell( 'draft' );

	// What a product delivers decides, not what it was made for.
	$offer = static function ( WC_Product $item, array $downloads, string $status = 'publish' ): int {
		$item->set_name( 'Synthetic extra product' );
		$item->set_downloadable( (bool) $downloads );
		$item->set_downloads( $downloads );
		$item->set_status( $status );
		return $item->save();
	};
	$files = wc_get_product( $id )->get_downloads();
	check_shop_deletion( '' === Catalogue\archive_book( $book ), 'The book could not be archived before the extra products.' );
	$marked = new WC_Product_Simple();
	$marked->update_meta_data( Commerce\RELEASE_BOOK_META, $book );
	$marked = $offer( $marked, array() );
	check_shop_deletion( $archived(), 'A product that delivers nothing of the book brought it back.' );
	// A copy is published in one save, before the shop has stored its files.
	$copy_on_sale = $offer( new WC_Product_Simple(), $files );
	check_shop_deletion( ! $archived() && 'on_sale' === Catalogue\archive_book( $book ), 'A copy that delivers the file was not noticed.' );
	wc_get_product( $copy_on_sale )->delete( true );

	check_shop_deletion( '' === Catalogue\archive_book( $book ), 'The book could not be archived before the variation.' );
	$parent = new WC_Product_Variable();
	$parent->set_name( 'Synthetic variable product' );
	$parent->set_status( 'draft' );
	$parent_id = $parent->save();
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $parent_id );
	$variation_id = $offer( $variation, $files );
	check_shop_deletion( $archived(), 'A variation of a draft product brought the book back.' );
	$parent = wc_get_product( $parent_id );
	$parent->set_status( 'publish' );
	$parent->save();
	check_shop_deletion( ! $archived() && 'on_sale' === Catalogue\archive_book( $book ), 'A variation on sale was not noticed.' );
	wc_get_product( $variation_id )->delete( true );
	wc_get_product( $parent_id )->delete( true );
	wc_get_product( $marked )->delete( true );

	check_shop_deletion( '' === Catalogue\archive_book( $book ), 'The book could not be archived before the scheduled sale.' );
	$later = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
	wp_update_post(
		array(
			'ID'            => $id,
			'post_status'   => 'future',
			'post_date'     => get_date_from_gmt( $later ),
			'post_date_gmt' => $later,
			'edit_date'     => true,
		)
	);
	check_shop_deletion( 'future' === get_post_status( $id ) && ! $archived(), 'A scheduled sale did not bring the book back.' );
	wp_update_post(
		array(
			'ID'            => $id,
			'post_status'   => 'draft',
			'post_date'     => current_time( 'mysql' ),
			'post_date_gmt' => current_time( 'mysql', true ),
			'edit_date'     => true,
		)
	);

	update_post_meta( $id, Catalogue\OFF_SALE_META, time() - 2 * HOUR_IN_SECONDS );
	$copy = new WC_Product_Simple();
	$copy->set_name( 'Synthetic copied template' );
	$copy->update_meta_data( Commerce\RELEASE_BOOK_META, $book );
	$copy = $copy->save();
	check_shop_deletion( '' === shop_refusal( $book ), 'A book with only an old cancelled order could not be deleted.' );
	check_shop_deletion( (bool) wc_get_product( $copy ), 'A product that delivers nothing of the book was deleted.' );
	clearstatcache();
	check_shop_deletion( ! wc_get_product( $id ) && null === get_post( $book ) && ! file_exists( $folder ), 'Product, draft or files of an unsold book remained.' );
	return;
}

check_shop_deletion( $order->payment_complete(), 'Test payment could not complete.' );
check_shop_deletion( 'sold' === shop_refusal( $book ) && 'publish' === get_post_status( $id ) && is_file( "$folder/$digest.epub" )
	&& null !== Catalogue\public_listing( $book ), 'A sold book was changed by a refused deletion.' );
// What a shop sells beside the book stays on sale, also what it sold before an update.
$beside = static function ( array $props, array $files = array() ) use ( $id ): bool {
	$variation = new WC_Product_Variation();
	$variation->set_props( array( 'parent_id' => $id, 'regular_price' => '9', 'status' => 'publish' ) + $props ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	$variation->save();
	if ( $files ) {
		update_post_meta( $variation->get_id(), '_downloadable_files', $files );
	}
	wp_cache_flush();
	$buyable = wc_get_product( $variation->get_id() )->is_purchasable();
	$variation->delete( true );
	return $buyable;
};
$own    = array(
	'synthetic' => array(
		'id'   => 'synthetic',
		'name' => 'Synthetic extra',
		'file' => home_url( '/wp-content/uploads/synthetic-extra.pdf' ),
	),
);
check_shop_deletion( $beside( array() ) && $beside( array( 'virtual' => true ) ), 'A paperback or a service beside the book is no longer for sale.' );
check_shop_deletion( $beside( array( 'downloadable' => true ), $own ), 'A download of the shop beside the book is no longer for sale.' );
check_shop_deletion( ! $beside( array( 'downloadable' => true ) ), 'A download without a file is for sale.' );
// A note on another book does not make the product that book's.
$stranger = Catalogue\save_draft( 0, 'Fictional other book' );
update_post_meta( $stranger, Commerce\SALE_META . $id, 'synthetic' );
check_shop_deletion( ! Catalogue\book_products( $stranger )['lost'], 'A book claims the product of another one.' );
Catalogue\take_book_offline( $stranger );
check_shop_deletion( 'publish' === get_post_status( $id ), 'Taking a book offline stopped the sale of another one.' );
wp_delete_post( $stranger, true );

Catalogue\take_book_offline( $book );
check_shop_deletion( null === Catalogue\public_listing( $book ) && 'draft' === get_post_status( $id ) && is_file( "$folder/$digest.epub" ), 'Taking a sold book offline failed.' );
check_shop_deletion( 'sold' === shop_refusal( $book ), 'A sold book could be deleted once offline.' );
// What the product says about itself does not decide it.
$kept = array_map( static fn( string $key ) => get_post_meta( $id, $key, true ), array_combine( $keys = array( Commerce\RELEASE_META, Commerce\RELEASE_BOOK_META, '_downloadable_files' ), $keys ) );
foreach ( array( array(), '' ) as $empty ) {
	foreach ( $keys as $key ) {
		update_post_meta( $id, $key, $empty );
	}
	check_shop_deletion( 'sold' === Catalogue\deletion_blocker( $book, Catalogue\book_products( $book ) ), 'A sold book could be deleted because its product was emptied.' );
}
foreach ( $kept as $key => $value ) {
	update_post_meta( $id, $key, wp_slash( $value ) );
}
$items = $order->get_downloadable_items();
check_shop_deletion( 1 === count( $items ), 'The buyer lost the download.' );
echo $items[0]['download_url'];
