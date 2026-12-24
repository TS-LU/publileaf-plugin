<?php
/**
 * Shop products that exist before their book file, on a disposable shop.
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

function assert_waiting( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function waiting_refusal( callable $operation ): string {
	try {
		$operation();
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

$fixtures = (string) getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
$admin    = get_current_user_id();
$register = wc_get_container()->get( Register::class );
$register->set_mode( Register::MODE_ENABLED );
$register->add_approved_directory( trailingslashit( Storage\verified_directory() ) );
update_option( 'woocommerce_file_download_method', 'force' );

$file   = static function ( int $book, string $source ): string {
	$format = pathinfo( $source, PATHINFO_EXTENSION );
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.' . $format;
	assert_waiting( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed the edition.' );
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
$book   = static function ( string $title ): int {
	$id = Catalogue\save_draft( 0, $title );
	Catalogue\approve_listing( $id, $title, 'Fictional creator', 'Synthetic summary' );
	assert_waiting( null !== Catalogue\public_listing( $id ), 'The fixture has no public page.' );
	return $id;
};
$screen = static function ( int $id ): string {
	ob_start();
	Admin\render_book_commerce( $id );
	return (string) ob_get_clean();
};

// A product for a book without a file: visible in the shop, never for sale.
$first = $book( 'Synthetic early book' );
assert_waiting( str_contains( $screen( $first ), 'value="prepare"' ) && 'invalid_price' === waiting_refusal( static fn() => Commerce\prepare_product( $first, 'x' ) ), 'The form is missing or takes any price.' );
$id = Commerce\prepare_product( $first, '9' );
assert_waiting( 'product_waits' === waiting_refusal( static fn() => Commerce\prepare_product( $first, '9' ) ), 'A second product was made.' );
$product = wc_get_product( $id );
$product->set_status( 'publish' );
$product->save();
$product = wc_get_product( $id );
assert_waiting( 'publish' === $product->get_status() && ! $product->is_purchasable() && null === Commerce\current_product( $first ), 'A product without a file is for sale.' );
assert_waiting( 'current' === Commerce\relink_product( $id, false ) && ! in_array( $id, array_column( Commerce\unrecorded_sales(), 'product' ), true ), 'A product that waits is reported as broken.' );

// Nothing but PubliLeaf puts a file in, and a changed record does not help.
$digest = $file( $first, "$fixtures/reflowable.epub" );
$record = $product->get_meta( Commerce\RELEASE_META );
update_post_meta( $id, Commerce\RELEASE_META, array( 'files' => array( wp_generate_uuid4() => array( 'format' => 'epub', 'digest' => $digest ) ) ) + $record ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
wc_delete_product_transients( $id );
assert_waiting( ! wc_get_product( $id )->is_purchasable(), 'A forged record sells a file.' );
$buyable = static function ( int $product_id ): bool {
	wp_cache_flush();
	return wc_get_product( $product_id )->is_purchasable();
};
delete_post_meta( $id, Commerce\RELEASE_META );
assert_waiting( ! $buyable( $id ), 'A waiting product without its note is an ordinary sale.' );
wp_set_object_terms( $id, 'variable', 'product_type' );
$variation = new WC_Product_Variation();
$variation->set_parent_id( $id );
$variation->set_regular_price( '9' );
$variation->set_status( 'publish' );
$variation->save();
assert_waiting( ! $buyable( $variation->get_id() ) && Commerce\lost_its_book( wc_get_product( $variation->get_id() ) ), 'A variation of a waiting product is an ordinary sale.' );
wp_set_object_terms( $id, 'simple', 'product_type' );
// The product itself turned into a variation of another one.
$variation->set_props( array( 'parent_id' => 0 ) );
$variation->delete( true );
$family = new WC_Product_Variable();
$family->set_name( 'Synthetic family' );
$family->set_status( 'publish' );
$family->save();
wp_update_post(
	array(
		'ID'          => $id,
		'post_type'   => 'product_variation',
		'post_parent' => $family->get_id(),
	)
);
wp_cache_flush();
assert_waiting( wc_get_product( $id )->is_type( 'variation' ) && ! $buyable( $id ), 'A waiting product is an ordinary sale as a variation.' );
wp_update_post(
	array(
		'ID'          => $id,
		'post_type'   => 'product',
		'post_parent' => 0,
	)
);
wp_cache_flush();
$family->delete( true );
// The book stays while such a product is on sale, and goes offline with it.
$known = Catalogue\book_products( $first );
assert_waiting( array( $id ) === $known['lost'] && 'on_sale' === Catalogue\deletion_blocker( $first, $known ), 'The book can be deleted while the shop offers its product.' );
$order = wc_create_order( array( 'status' => 'processing' ) );
$order->add_product( wc_get_product( $id ) );
$order->save();
assert_waiting( 'sold' === Catalogue\deletion_blocker( $first, $known ), 'A book somebody ordered can be deleted.' );
$order->delete( true );
$public = array_intersect_key( get_post_meta( $first ), array_flip( array( Catalogue\PUBLIC_LISTING_META, Catalogue\PUBLIC_COVER_META, Catalogue\PUBLIC_SAMPLE_META, Catalogue\REVIEWED_FILES_META ) ) );
Catalogue\take_book_offline( $first );
foreach ( $public as $key => $values ) {
	update_post_meta( $first, $key, wp_slash( maybe_unserialize( $values[0] ) ) );
}
assert_waiting( 'draft' === get_post_status( $id ), 'Taking the book offline left its product in the shop.' );
$plain = new WC_Product_Simple();
$plain->set_name( 'Synthetic plain product' );
$plain->set_regular_price( '2' );
$plain->set_status( 'publish' );
$plain->save();
assert_waiting( $buyable( $plain->get_id() ), 'An ordinary product of the shop cannot be bought.' );
$plain->delete( true );
update_post_meta( $id, Commerce\RELEASE_META, $record );
wc_delete_product_transients( $id );
wp_cache_flush();
wp_update_post(
	array(
		'ID'          => $id,
		'post_status' => 'publish',
	)
);

// Whoever may not publish books cannot open preorders by publishing the product in the shop.
$shop_only = static fn( array $caps ): array => array( Catalogue\PUBLISH_BOOKS => false ) + $caps;
$status    = get_post_status( $id );
$ways      = array(
	'the shop itself' => static function () use ( $id ): void {
		$product = wc_get_product( $id );
		$product->set_status( 'publish' );
		$product->save();
	},
	'quick edit'      => static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	'a schedule'      => static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'future', 'post_date' => '2099-01-01 00:00:00', 'post_date_gmt' => '2099-01-01 00:00:00', 'edit_date' => true ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
);
wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
add_filter( 'user_has_cap', $shop_only );
foreach ( $ways as $name => $publish ) {
	$publish();
	assert_waiting( 'draft' === get_post_status( $id ), "Someone who may not publish books published a waiting product through $name." );
}
$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $id );
$request->set_param( 'status', 'publish' );
$answer = rest_do_request( $request );
assert_waiting( 200 === $answer->get_status() && 'draft' === get_post_status( $id ), 'Someone who may not publish books published a waiting product through REST.' );
$kept = get_post_meta( $id, Commerce\RELEASE_META, true );
delete_post_meta( $id, Commerce\RELEASE_META );
wp_update_post( array( 'ID' => $id, 'post_status' => 'publish', 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ), 'edit_date' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
assert_waiting( 'draft' === get_post_status( $id ), 'Without its note a waiting product can be published by someone who may not publish books.' );
update_post_meta( $id, Commerce\RELEASE_META, $kept );
remove_filter( 'user_has_cap', $shop_only );
delete_transient( Commerce\held_product_key() );
// The date of the schedule stayed on the draft.
wp_update_post( array( 'ID' => $id, 'post_status' => $status, 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ), 'edit_date' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
assert_waiting( get_post_status( $id ) === $status, 'Whoever may publish books cannot publish the product: ' . $status . ' became ' . get_post_status( $id ) );

// The file goes in once, with the same questions as for any sale.
$give    = static fn( bool $confirmed = false, ?string $expected = null, ?int $target = null ): int => Commerce\give_file( $first, $target ?? $id, $expected ?? $digest, array(), $confirmed );
assert_waiting( 'edition_changed' === waiting_refusal( static fn() => $give( true, str_repeat( 'a', 64 ) ) ) && 'file_unchecked' === waiting_refusal( $give ), 'An unseen or unchecked file was put in.' );
$creator = wp_insert_user(
	array(
		'user_login' => 'waiting_creator',
		'user_pass'  => wp_generate_password(),
		'role'       => 'publileaf_creator',
	)
);
wp_set_current_user( $creator );
assert_waiting( 'forbidden' === waiting_refusal( static fn() => $give( true ) ) && 'forbidden' === waiting_refusal( static fn() => Commerce\prepare_product( $first, '1' ) ), 'An account without shop rights changed a product.' );
wp_set_current_user( $admin );
assert_waiting( str_contains( $screen( $first ), 'value="give"' ) && ! str_contains( $screen( $first ), 'value="create"' ), 'The form for the file is missing.' );

// A request that stopped before the proof can be repeated; until then nothing is sold.
$stop = static function ( $check, $object_id, $key ) use ( $id ) {
	if ( Commerce\SALE_META . $id === $key ) {
		throw new RuntimeException( 'stopped' );
	}
	return $check;
};
add_filter( 'update_post_metadata', $stop, 10, 3 );
try {
	$give( true );
	$stopped = false;
} catch ( RuntimeException $error ) {
	$stopped = 'stopped' === $error->getMessage();
}
remove_filter( 'update_post_metadata', $stop, 10 );
assert_waiting( $stopped && ! wc_get_product( $id )->is_purchasable() && null !== Commerce\waiting_product( $first ), 'A stopped request sells or blocks the product.' );
assert_waiting( $id === $give( true ), 'The file could not be put in after a stop.' );
$product = wc_get_product( $id );
assert_waiting( $product->is_purchasable() && 1 === count( $product->get_downloads() ) && $id === Commerce\current_product( $first )?->get_id() && null === Commerce\waiting_product( $first ), 'The product with its file is not for sale.' );
$before = $product->get_meta( Commerce\RELEASE_META );
assert_waiting( $id === $give( true ), 'Sending the form twice fails.' );
$second = $file( $first, "$fixtures/comic.cbz" );
assert_waiting( 'product_conflict' === waiting_refusal( static fn() => $give( true, $second ) ) && wc_get_product( $id )->get_meta( Commerce\RELEASE_META ) === $before, 'The file of a product changed.' );
echo "PASS a product waits for its file and gets it once\n";

// Take over a connected product: everything of the shop stays.
$shop            = static function ( callable $change ) use ( $book ): array {
	$product = new WC_Product_Simple();
	$product->set_name( 'Synthetic shop title' );
	$product->set_slug( 'synthetic-shop-' . wp_generate_password( 6, false ) );
	$product->set_status( 'publish' );
	$product->set_regular_price( '4.99' );
	$product->set_virtual( true );
	$product->set_category_ids( array( (int) ( term_exists( 'Fixture', 'product_cat' )['term_id'] ?? wp_insert_term( 'Fixture', 'product_cat' )['term_id'] ) ) );
	$change( $product );
	$id   = $product->save();
	$book = $book( 'Synthetic connected book' );
	Commerce\link_product( $id, $book );
	return array( $book, $id );
};
$own             = static function ( WC_Product $product ): void {
	$download = new WC_Product_Download();
	$download->set_id( wp_generate_uuid4() );
	$download->set_name( 'Own file' );
	$download->set_file( 'https://example.invalid/own.pdf' );
	$product->set_downloadable( true );
	$product->set_downloads( array( $download ) );
};
list( $shipped ) = $shop( static fn( $product ) => $product->set_virtual( false ) );
list( $filled )  = $shop( $own );
assert_waiting( 'product_shipped' === waiting_refusal( static fn() => Commerce\adopt_product( $shipped ) ) && 'product_has_files' === waiting_refusal( static fn() => Commerce\adopt_product( $filled ) ), 'A printed book or a product with files was taken over.' );

list( $other, $adopted ) = $shop( static fn( $product ) => $product );
$facts                   = static fn(): array => array( wc_get_product( $adopted )->get_name(), wc_get_product( $adopted )->get_price(), wc_get_product( $adopted )->get_category_ids(), get_permalink( $adopted ), get_post_status( $adopted ) );
$was                     = $facts();
assert_waiting( str_contains( $screen( $other ), 'value="adopt"' ) && wc_get_product( $adopted )->is_purchasable() && $adopted === Commerce\adopt_product( $other ), 'The product was not taken over.' );
assert_waiting( $was === $facts() && ! wc_get_product( $adopted )->is_purchasable() && ! metadata_exists( 'post', $other, Commerce\LINKED_META ), 'Taking over changed the product or left it for sale.' );
Commerce\let_go_product( $other );
assert_waiting( $was === $facts() && wc_get_product( $adopted )->is_purchasable() && $adopted === Commerce\linked_shop_product( $other )?->get_id() && 'not_waiting' === waiting_refusal( static fn() => Commerce\let_go_product( $other ) ), 'Giving back did not restore the product.' );
Commerce\adopt_product( $other );
$digest = $file( $other, "$fixtures/reflowable.epub" );
// The product is published, so its file puts the book on sale.
add_filter( 'user_has_cap', $shop_only );
assert_waiting( 'publish_right' === waiting_refusal( static fn() => Commerce\give_file( $other, $adopted, $digest, array(), true ) ) && array( $adopted ) === Commerce\waiting_products( $other ), 'Someone who may not publish books put one on sale.' );
remove_filter( 'user_has_cap', $shop_only );
$form = array(
	'price'     => '6',
	'publish'   => true,
	'confirmed' => true,
	'settings'  => Commerce\DEFAULT_SALE_SETTINGS,
	'seen'      => 'none',
);
assert_waiting( 'sale_changed' === waiting_refusal( static fn() => Commerce\sell_book( $other, $digest, $form ) ) && array() !== Commerce\waiting_products( $other ), 'A form from before the product was taken over put the file into it.' );
$form['seen'] = Commerce\sale_state( wc_get_product( $adopted ) );
assert_waiting( $adopted === Commerce\sell_book( $other, $digest, $form ), 'The assistant made a second product.' );
assert_waiting( $adopted === Commerce\sell_book( $other, $digest, $form ), 'A form that was sent twice is refused.' );
assert_waiting( wc_get_product( $adopted )->is_purchasable() && 6.0 === (float) wc_get_product( $adopted )->get_price() && get_permalink( $adopted ) === $was[3] && 'not_waiting' === waiting_refusal( static fn() => Commerce\let_go_product( $other ) ), 'The taken over product is not for sale at its address.' );

// Deleting the book gives a product back that was only taken over.
list( $short, $kept ) = $shop( static fn( $product ) => $product );
Commerce\adopt_product( $short );
wp_delete_post( $short, true );
assert_waiting( wc_get_product( $kept )->is_purchasable() && '' === wc_get_product( $kept )->get_meta( Commerce\RELEASE_META ), 'The shop product was lost with the book.' );
echo "PASS a shop product is taken over and can be given back\n";

// A copy is an ordinary product, and a file that went out once closes the way back for good.
list( $again, $source ) = $shop( static fn( $product ) => $product );
Commerce\adopt_product( $again );
$copy = ( new WC_Admin_Duplicate_Product() )->product_duplicate( wc_get_product( $source ) );
assert_waiting( '' === $copy->get_meta( Commerce\RELEASE_META ) && array( $source ) === Commerce\waiting_products( $again ), 'A copy waits for the file too.' );
$copy->delete( true );
$digest = $file( $again, "$fixtures/reflowable.epub" );
// Taking over stopped at its last step: the page stays readable and leads nowhere.
add_post_meta( $again, Commerce\LINKED_META, $source, true );
assert_waiting( '' === Commerce\purchase_markup( $again ), 'A product without a file is offered on the book page.' );

// Putting the file in stopped before the proof. Whatever comes next works.
$halt = static function ( $check, $object_id, $key ) use ( $source ) {
	return Commerce\SALE_META . $source === $key ? false : $check;
};
add_filter( 'update_post_metadata', $halt, 10, 3 );
assert_waiting( 'failed' === waiting_refusal( static fn() => Commerce\give_file( $again, $source, $digest, array(), true ) ) && array( $source ) === Commerce\waiting_products( $again ), 'A proof that was not written counts as success.' );
remove_filter( 'update_post_metadata', $halt, 10 );
assert_waiting( array( $source ) === Catalogue\book_products( $again )['adopted'] && ! Catalogue\book_products( $again )['own'] && ! Catalogue\book_products( $again )['other'], 'The product of the shop would be deleted with the book.' );
Commerce\let_go_product( $again );
$product = wc_get_product( $source );
assert_waiting( array() === $product->get_downloads() && ! $product->is_downloadable() && '' === $product->get_meta( Commerce\RELEASE_DIGEST_META ) && $product->is_purchasable(), 'A product given back keeps the file of the book.' );
Commerce\adopt_product( $again );
add_filter( 'update_post_metadata', $halt, 10, 3 );
waiting_refusal( static fn() => Commerce\give_file( $again, $source, $digest, array(), true ) );
remove_filter( 'update_post_metadata', $halt, 10 );
assert_waiting( $source === Commerce\sell_book( $again, $digest, array( 'price' => '5', 'publish' => true, 'confirmed' => true ) ) && wc_get_product( $source )->is_purchasable(), 'The assistant cannot finish what stopped.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
$product = wc_get_product( $source );
$product->set_downloads( array() );
foreach ( array( Commerce\RELEASE_META, Commerce\RELEASE_BOOK_META ) as $key ) {
	$product->delete_meta_data( $key );
}
$product->save();
assert_waiting( 'product_linked' === waiting_refusal( static fn() => Commerce\link_product( $source, $again ) ), 'A product that sold a file was connected again.' );
update_post_meta( $again, Commerce\LINKED_META, $source );
assert_waiting( 'product_had_files' === waiting_refusal( static fn() => Commerce\adopt_product( $again ) ), 'A product that sold a file gets another one.' );

// Deleting a book: a product made for it goes along, one of the shop stays, one with orders is given back first.
$gone = $book( 'Synthetic book to delete' );
$made = Commerce\prepare_product( $gone, '3' );
ob_start();
Admin\render_delete_confirmation( get_post( $gone ), '' );
assert_waiting( str_contains( (string) ob_get_clean(), esc_html( get_the_title( $made ) ) ), 'The screen does not name the product that goes along.' );
Catalogue\delete_book( $gone );
assert_waiting( null === get_post( $made ) && null === get_post( $gone ), 'A product without a file outlived its book.' );
list( $gone, $stays ) = $shop( static fn( $product ) => $product );
Commerce\adopt_product( $gone );
wp_trash_post( $stays );
Catalogue\delete_book( $gone );
assert_waiting( 'trash' === get_post_status( $stays ) && '' === wc_get_product( $stays )->get_meta( Commerce\RELEASE_META ), 'A product in the trash was lost with the book.' );
list( $gone, $ordered ) = $shop( static fn( $product ) => $product );
$order = wc_create_order();
$order->add_product( wc_get_product( $ordered ) );
$order->save();
assert_waiting( str_contains( $screen( $gone ), 'value="adopt"' ), 'The product is not offered.' );
Commerce\adopt_product( $gone );
ob_start();
Admin\render_delete_confirmation( get_post( $gone ), '' );
assert_waiting( str_contains( (string) ob_get_clean(), esc_html( Admin\deletion_reason( 'give_back' ) ) ), 'The screen does not say what to do first.' );
assert_waiting( 'give_back' === waiting_refusal( static fn() => Catalogue\delete_book( $gone ) ), 'A product with orders was taken along.' );
Commerce\let_go_product( $gone );
$order->delete( true );
echo "PASS what stops half way can be repeated, given back or deleted\n";

foreach ( array( $id, $adopted, $kept, $source, $stays, $ordered ) as $product_id ) {
	wc_get_product( $product_id )->delete( true );
}
wp_delete_user( $creator );
