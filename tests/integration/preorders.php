<?php
/**
 * Preorders: who can order what and when, on a disposable shop. Prints values for preorders.sh.
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Admin;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Reservations;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_preorder( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

$admin    = get_current_user_id();
$register = wc_get_container()->get( Register::class );
$register->set_mode( Register::MODE_ENABLED );
$register->add_approved_directory( trailingslashit( Storage\verified_directory() ) );
update_option( 'woocommerce_file_download_method', 'force' );
$day     = static fn( string $when ): string => wp_date( 'Y-m-d', strtotime( $when ) );
$book    = static function ( string $title ): array {
	$id = Catalogue\save_draft( 0, $title );
	Catalogue\approve_listing( $id, $title, 'Fictional creator', 'Synthetic summary' );
	$product = wc_get_product( Commerce\prepare_product( $id, '9' ) );
	$product->set_status( 'publish' );
	$product->save();
	return array( $id, $product->get_id() );
};
$buyable = static fn( int $id ): bool => wc_get_product( $id )->is_purchasable();

list( $first, $product ) = $book( 'Synthetic preorder' );
list( $second, $other )  = $book( 'Synthetic second preorder' );
assert_preorder( 'day_needed' === Commerce\offer_preorder( $first ), 'A book without a day was offered.' );
Reservations\save_settings( $first, false, $day( '-1 day' ) );
assert_preorder( 'day_needed' === Commerce\offer_preorder( $first ), 'A book whose day has passed was offered.' );
Reservations\save_settings( $first, false, $day( '+30 days' ) );
Reservations\save_settings( $second, false, $day( '+60 days' ) );
assert_preorder( '' === Commerce\offer_preorder( $first ) && '' === Commerce\offer_preorder( $second ) && 'preorder_day' === Reservations\save_settings( $first, false, '' ), 'The book was not offered or lost its day.' );

// Everything has to be in place before anybody can order.
$terms = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Terms',
	)
);
update_option( 'woocommerce_terms_page_id', $terms );
$choose = static fn( string $sales, string $text = 'Synthetic preorder terms' ) => update_option(
	Commerce\PREORDER_OPTION,
	array(
		'sales' => $sales,
		'terms' => $text,
		'note'  => 'Synthetic cancellation note.',
	)
);
assert_preorder( 'off' === Commerce\preorder_problem() && ! $buyable( $product ), 'Preorders are open by default.' );
$choose( 'yes', '' );
assert_preorder( 'terms' === Commerce\preorder_problem() && ! $buyable( $product ), 'Preorders are open without a text.' );
$choose( 'yes' );
assert_preorder( 'page' === Commerce\preorder_problem() && ! $buyable( $product ), 'Preorders are open without terms and conditions.' );
wp_publish_post( $terms );
assert_preorder( '' === Commerce\preorder_problem() && $buyable( $product ), 'Preorders do not open.' );
$choose( 'test' );
wp_set_current_user( 0 );
assert_preorder( ! $buyable( $product ), 'A test is open for everybody.' );
wp_set_current_user( $admin );
assert_preorder( $buyable( $product ), 'A test is closed for the owner.' );
$choose( 'yes' );
wp_set_current_user( 0 );
assert_preorder( 'forbidden' === Commerce\offer_preorder( $first ) && 'forbidden' === Commerce\stop_preorder( $first ) && $buyable( $product ), 'A visitor cannot preorder or decides about preorders.' );
wp_set_current_user( $admin );
echo "PASS preorders open only when everything is in place\n";

// Product and book page.
assert_preorder( str_contains( Commerce\purchase_markup( $first ), Commerce\day_text( Commerce\release_time( $first ) ) ) && ! wc_get_product( $product )->is_sold_individually(), 'The book page does not say when the book comes out, or takes one copy only.' );
$GLOBALS['product'] = wc_get_product( $product );
ob_start();
Commerce\preorder_product_note();
assert_preorder( str_contains( ob_get_clean(), 'Synthetic cancellation note.' ) && 'x' !== Commerce\preorder_button_text( 'x', $GLOBALS['product'] ), 'The product page does not explain the preorder.' );

// The file can come early. The book is still only preordered until its day.
$source = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' ) . '/reflowable.epub';
$digest = hash_file( 'sha256', $source );
$path   = Import\edition_directory( $second, true ) . '/' . $digest . '.epub';
copy( $source, $path );
chmod( $path, 0600 );
Import\save_edition(
	$second,
	array(
		'digest'   => $digest,
		'format'   => 'epub',
		'metadata' => Import\edition_inspector( 'epub' )::inspect( $path ),
	)
);
Commerce\give_file( $second, $other, $digest, array(), true );
assert_preorder( Commerce\preorder_release( wc_get_product( $other ) ) > 0, 'A book with its file cannot be preordered.' );
$changed = wc_get_product( $other );
$note    = $changed->get_meta( Commerce\RELEASE_META );
$files   = $changed->get_downloads();
$changed->delete_meta_data( Commerce\RELEASE_META );
$changed->set_downloads( array() );
$changed->save();
assert_preorder( ! $buyable( $other ), 'A preordered product without note and files is an ordinary sale.' );
$offer = get_post_meta( $second, Reservations\OFFER_META, true );
update_post_meta( $second, Reservations\OFFER_META, array( 'release' => $day( 'now' ) ) + $offer );
assert_preorder( Commerce\is_released( $second ), 'The day of the book has not come.' );
assert_preorder( ! $buyable( $other ), 'A book is sold without its file from its day on.' );
update_post_meta( $second, Reservations\OFFER_META, $offer );
$changed = wc_get_product( $other );
$changed->update_meta_data( Commerce\RELEASE_META, $note );
$changed->set_downloads( $files );
$changed->save();
assert_preorder( Commerce\preorder_release( wc_get_product( $other ) ) > 0 && $buyable( $other ), 'The restored product cannot be preordered.' );
// A variation of a book product has no file, before the day and after it.
$variation = new WC_Product_Variation();
$variation->set_parent_id( $other );
$variation->set_regular_price( '9' );
$variation->set_status( 'publish' );
$variation->save();
foreach ( array( '+60 days', 'now' ) as $when ) {
	update_post_meta( $second, Reservations\OFFER_META, array( 'release' => $day( $when ) ) + $offer );
	assert_preorder( ! $buyable( $variation->get_id() ), "A variation without a file is sold ($when)." );
}
update_post_meta( $second, Reservations\OFFER_META, $offer );
$variation->delete( true );
$choose( 'no' );
assert_preorder( ! $buyable( $other ), 'Closing preorders sells a book before its day.' );
$choose( 'yes' );
Reservations\save_settings( $second, false, $day( 'now' ) );
Reservations\save_settings( $first, false, $day( 'now' ) );
assert_preorder( $buyable( $other ) && 0 === Commerce\preorder_release( wc_get_product( $other ) ) && ! $buyable( $product ), 'On its day a book with a file is not on sale, or one without a file is.' );
assert_preorder( 'on_sale' !== Commerce\offer_preorder( $second ), 'A repeated click reports an error.' );
Reservations\save_settings( $second, false, $day( '+60 days' ) );
assert_preorder( ! Commerce\preorder_book( $second ) && $buyable( $other ), 'A book that came out went back to preorder.' );
Commerce\stop_preorder( $second );
Reservations\save_settings( $second, false, $day( '+60 days' ) );
assert_preorder( 'on_sale' === Commerce\offer_preorder( $second ), 'A book on sale was offered for preorder.' );
Reservations\save_settings( $first, false, $day( '+30 days' ) );
ob_start();
Admin\render_preorder_page();
$screen = (string) ob_get_clean();
assert_preorder( str_contains( $screen, 'value="' . $first . '"' ) && str_contains( $screen, 'value="' . $second . '"' ), 'The screen misses a book.' );
echo "PASS the day decides between preorder and sale\n";

// Requests of the block checkout: only an answer changes the text, and lines follow the day.
wc_load_cart();
WC()->cart->empty_cart();
WC()->cart->add_to_cart( $product );
$order   = wc_create_order();
$line    = $order->add_product( wc_get_product( $product ) );
$request = static function ( ?bool $tick, ?int $id = null ) use ( &$order ): string {
	$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
	if ( null !== $id ) {
		$request['id'] = $id;
	}
	if ( null !== $tick ) {
		$request['additional_fields'] = array( Commerce\PREORDER_FIELD => $tick );
	}
	Commerce\save_block_preorder( $order, $request );
	$order->save();
	$order  = wc_get_order( $order->get_id() );
	$errors = new WP_Error();
	Commerce\validate_preorder_payment( $order, $errors );
	return Commerce\preorder_terms( $order ) . ( $errors->has_errors() ? '!' : '' );
};
$text    = 'Synthetic preorder terms';
assert_preorder( array( '!', $text, $text, '!', $text ) === array( $request( null ), $request( true ), $request( null ), $request( false ), $request( true ) ), 'An update lost the text, or a preorder was taken without it.' );
Reservations\save_settings( $first, false, $day( 'now' ) );
assert_preorder( '' === $request( null ) && ! Commerce\preordered_items( $order ), 'A retry after the day still asks for the box.' );
Reservations\save_settings( $first, false, $day( '+30 days' ) );
assert_preorder( '!' === $request( null, $order->get_id() ) && Commerce\preordered_items( $order ), 'An order without the day was taken as a normal sale.' );
$order->delete( true );
WC()->customer->update_meta_data( '_wc_other/' . Commerce\PREORDER_FIELD, '1' );
Commerce\forget_ticked_boxes( '' );
assert_preorder( ! WC()->customer->meta_exists( '_wc_other/' . Commerce\PREORDER_FIELD ), 'A box starts ticked.' );
WC()->cart->empty_cart();
echo "PASS an answer to the box is neither lost nor invented\n";

// A book that is taken offline is not sold any more, whoever made the product and whether its file is there.
$made  = array();
$offer = static function ( bool $adopt, bool $give, bool $preorder = true ) use ( $day, $source, $digest, &$made ): array {
	$id = Catalogue\save_draft( 0, 'Synthetic withdrawn book' );
	Catalogue\approve_listing( $id, 'Synthetic withdrawn book', 'Fictional creator', 'Synthetic summary' );
	if ( $adopt ) {
		$item = new WC_Product_Simple();
		$item->set_name( 'Synthetic shop product' );
		$item->set_regular_price( '9' );
		$item->set_virtual( true );
		$item->set_status( 'publish' );
		Commerce\link_product( $item->save(), $id );
		$item = Commerce\adopt_product( $id );
	} else {
		$item = Commerce\prepare_product( $id, '9' );
		wp_publish_post( $item );
	}
	$made[] = $item;
	Reservations\save_settings( $id, false, $day( '+20 days' ) );
	assert_preorder( ! $preorder || '' === Commerce\offer_preorder( $id ), 'The book to withdraw was not offered.' );
	if ( $give ) {
		$path = Import\edition_directory( $id, true ) . '/' . $digest . '.epub';
		copy( $source, $path );
		chmod( $path, 0600 );
		Import\save_edition(
			$id,
			array(
				'digest'   => $digest,
				'format'   => 'epub',
				'metadata' => Import\edition_inspector( 'epub' )::inspect( $path ),
			)
		);
		Commerce\give_file( $id, $item, $digest, array(), true );
	}
	return array( $id, $item );
};
foreach ( array( array( false, false ), array( false, true ), array( true, false ), array( true, true ) ) as list( $adopt, $give ) ) {
	list( $gone, $item ) = $offer( $adopt, $give );
	$case                = wp_json_encode( compact( 'adopt', 'give' ) );
	assert_preorder( $buyable( $item ) && Commerce\preorder_release( wc_get_product( $item ) ) > 0, "The book to withdraw cannot be preordered: $case" );
	Catalogue\take_book_offline( $gone );
	assert_preorder( 'draft' === get_post_status( $item ) && 0 === Commerce\preorder_release( wc_get_product( $item ) ), "A withdrawn book can still be preordered: $case" );
	wp_set_current_user( 0 );
	assert_preorder( ! $buyable( $item ), "A visitor can buy a withdrawn book: $case" );
	wp_set_current_user( $admin );
}
// Withdrawing the catalogue entry or archiving the book ends them too.
foreach ( array( false, true ) as $archive ) {
	list( $gone, $item ) = $offer( true, false );
	$order               = wc_create_order();
	$order->add_product( wc_get_product( $item ) );
	$order->save();
	assert_preorder( $buyable( $item ), 'The book to archive cannot be preordered.' );
	assert_preorder( Admin\withdraw_public_listing( $gone ) && ( ! $archive || '' === Catalogue\archive_book( $gone ) ), 'The book could not be withdrawn.' );
	assert_preorder( ! $buyable( $item ) && 0 === Commerce\preorder_release( wc_get_product( $item ) ), 'A book without its catalogue entry can be preordered.' );
	assert_preorder( __( 'Offered once the catalogue entry is approved', 'publileaf' ) === Admin\preorder_state( $gone, wc_get_product( $item ) ), 'The list does not say what is missing.' );
	$errors = new WP_Error();
	Commerce\validate_preorder_payment( $order, $errors );
	assert_preorder( Commerce\withdrawn_error() === $errors->get_error_message(), 'An order of a withdrawn book can be paid.' );
	$order->delete( true );
}
// Whoever may not change the product is told that it is still on sale.
list( $gone, $item ) = $offer( true, false );
$deny                = static fn( array $caps, string $cap, int $user, array $args ): array => 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $item ? array( 'do_not_allow' ) : $caps;
add_filter( 'map_meta_cap', $deny, 10, 4 );
$refused = '';
try {
	Catalogue\take_book_offline( $gone );
} catch ( Import\Epub_Error $error ) {
	$refused = $error->getMessage();
}
remove_filter( 'map_meta_cap', $deny, 10 );
assert_preorder( 'still_on_sale' === $refused && ! Catalogue\book_is_public( $gone ), 'Nobody is told that a withdrawn book can still be preordered.' );
ob_start();
Admin\render_delete_confirmation( get_post( $gone ), '' );
assert_preorder( str_contains( ob_get_clean(), 'publileaf_take_offline' ), 'A book that can be preordered cannot be taken offline.' );
// Also when somebody took the files out of the product in the shop.
list( $gone, $item ) = $offer( false, true );
$emptied             = wc_get_product( $item );
$emptied->set_downloads( array() );
$emptied->save();
assert_preorder( Commerce\preorder_release( wc_get_product( $item ) ) > 0, 'The product without its files cannot be preordered.' );
$order = wc_create_order();
$order->add_product( wc_get_product( $item ) );
$order->save();
$refusal = static function () use ( $order ): WP_Error {
	$errors = new WP_Error();
	Commerce\validate_preorder_payment( wc_get_order( $order->get_id() ), $errors );
	return $errors;
};
assert_preorder( Commerce\withdrawn_error() !== $refusal()->get_error_message(), 'An order of an offered book counts as withdrawn.' );
Catalogue\take_book_offline( $gone );
assert_preorder( 'draft' === get_post_status( $item ) && 0 === Commerce\preorder_release( wc_get_product( $item ) ), 'A withdrawn book without its files can still be preordered.' );
assert_preorder( Commerce\withdrawn_error() === $refusal()->get_error_message(), 'An unpaid order of a withdrawn book can still be paid.' );
$order->delete( true );
// Without a preorder nobody can buy it, so the product of the shop stays as it is.
list( $gone, $item ) = $offer( true, false, false );
Catalogue\take_book_offline( $gone );
assert_preorder( 'publish' === get_post_status( $item ) && ! $buyable( $item ), 'A shop product that nobody can buy was changed.' );
foreach ( $made as $item ) {
	wc_get_product( $item )->delete( true );
}
echo "PASS taking a book offline ends its preorders\n";

$classic = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Classic checkout',
		'post_content' => '[woocommerce_checkout]',
	)
);
$block   = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Block checkout',
		'post_content' => ( new ReflectionMethod( WC_Install::class, 'get_checkout_block_content' ) )->invoke( null ),
	)
);
update_option( 'woocommerce_checkout_page_id', $block );
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_cheque_settings', array( 'enabled' => 'yes' ) );
// Two more books that are only preordered, for carts with several of them.
$more = array();
foreach ( array( 'Synthetic French preorder', 'Synthetic English preorder' ) as $title ) {
	list( $id, $more[] ) = $book( $title );
	Reservations\save_settings( $id, false, $day( '+45 days' ) );
	assert_preorder( '' === Commerce\offer_preorder( $id ), 'A further book was not offered.' );
}
list( $french, $english ) = $more;
echo 'JSON ' . wp_json_encode( compact( 'first', 'second', 'product', 'other', 'french', 'english', 'classic', 'block' ) ) . "\n";
