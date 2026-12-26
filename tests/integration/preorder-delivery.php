<?php
/**
 * Preorders on their day: locks, delivery, emails and missing files, on a disposable shop. Prints values for preorder-delivery.sh.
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

function assert_delivery( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

$register = wc_get_container()->get( Register::class );
$register->set_mode( Register::MODE_ENABLED );
$register->add_approved_directory( trailingslashit( Storage\verified_directory() ) );
update_option( 'woocommerce_file_download_method', 'force' );
update_option( 'woocommerce_downloads_require_login', 'no' );
update_option( 'woocommerce_downloads_grant_access_after_payment', 'yes' );
$mails = array();
$works = true;
add_filter(
	'pre_wp_mail',
	static function ( $answer, array $mail ) use ( &$mails, &$works ) {
		$mails[] = ( is_array( $mail['to'] ) ? implode( ',', $mail['to'] ) : $mail['to'] ) . '|' . $mail['subject'] . '|' . $mail['message'];
		return $works;
	},
	10,
	2
);
$sent = static function ( string $part ) use ( &$mails ): int {
	return count( array_filter( $mails, static fn( string $mail ): bool => str_contains( $mail, $part ) ) );
};
$day  = static fn( string $when ): string => wp_date( 'Y-m-d', strtotime( $when ) );
$made = array();
$book = static function ( string $title, string $when ) use ( $day, &$made ): array {
	$id = Catalogue\save_draft( 0, $title );
	Catalogue\approve_listing( $id, $title, 'Fictional creator', 'Synthetic summary' );
	$product = wc_get_product( Commerce\prepare_product( $id, '9' ) );
	$product->set_status( 'publish' );
	$product->save();
	Reservations\save_settings( $id, false, $day( $when ) );
	assert_delivery( '' === Commerce\offer_preorder( $id ), 'The book was not offered.' );
	$made[] = $product->get_id();
	return array( $id, $product->get_id() );
};
$give = static function ( int $book_id, int $product_id ): void {
	$source = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' ) . '/reflowable.epub';
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book_id, true ) . '/' . $digest . '.epub';
	copy( $source, $path );
	chmod( $path, 0600 );
	Import\save_edition(
		$book_id,
		array(
			'digest'   => $digest,
			'format'   => 'epub',
			'metadata' => Import\edition_inspector( 'epub' )::inspect( $path ),
		)
	);
	Commerce\give_file( $book_id, $product_id, $digest, array(), true );
};
$pay  = static function ( int ...$products ): int {
	$order = wc_create_order();
	foreach ( $products as $id ) {
		$order->add_product( wc_get_product( $id ) );
	}
	$order->set_billing_email( 'synthetic@example.invalid' );
	$order->set_billing_first_name( 'Synthetic' );
	$order->calculate_totals();
	$order->save();
	$order->payment_complete();
	return $order->get_id();
};
$files  = static fn( int $id ): int => count( wc_get_order( $id )->get_downloadable_items() );
$guard  = static function ( int $order_id, int $product_id ): string {
	$die = static fn() => static function ( $message ): void {
		throw new RuntimeException( wp_strip_all_tags( $message ) );
	};
	add_filter( 'wp_die_handler', $die );
	$permission = new WC_Customer_Download();
	$permission->set_order_id( $order_id );
	try {
		return (string) Commerce\guard_preorder_download( 'served', '', wc_get_order( $order_id ), wc_get_product( $product_id ), $permission );
	} catch ( RuntimeException $error ) {
		return $error->getMessage();
	} finally {
		remove_filter( 'wp_die_handler', $die );
	}
};
update_option(
	Commerce\PREORDER_OPTION,
	array(
		'sales' => 'yes',
		'terms' => 'Synthetic preorder terms',
		'note'  => '',
	)
);
$terms = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Terms',
	)
);
update_option( 'woocommerce_terms_page_id', $terms );

// One book has its file early, the other has none yet.
list( $early, $first )  = $book( 'Synthetic early file', '+20 days' );
list( $late, $second ) = $book( 'Synthetic late file', '+40 days' );
$give( $early, $first );
$order = $pay( $first, $second );
$now   = wc_get_order( $order );
assert_delivery( $now->has_status( 'processing' ) && 'yes' === $now->get_meta( Commerce\PENDING_META ) && 2 === count( Commerce\undelivered_items( $now ) ), 'A paid preorder does not wait.' );
assert_delivery( 0 === $files( $order ) && ! $now->is_download_permitted() && 'served' !== $guard( $order, $first ), 'A book can be downloaded before its day.' );
$access = static fn( int $id ): int => count( WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $id ) ) );
assert_delivery( 0 === $access( $order ), 'An access is kept that would open the book without PubliLeaf.' );
assert_delivery( str_contains( Admin\deactivation_text(), sprintf( _n( '%s preorder is waiting for its book.', '%s preorders are waiting for their books.', 1, 'publileaf' ), '1' ) ), 'Nobody is told about preorders before PubliLeaf is deactivated.' );
Commerce\deliver_preorders();
assert_delivery( 0 === $files( $order ) && 0 === $sent( __( 'Your preordered e-book is out', 'publileaf' ) ), 'A book was delivered before its day.' );
// Completing it by hand opens nothing either.
$hand = $pay( $first );
wc_get_order( $hand )->update_status( 'completed' );
assert_delivery( 0 === $files( $hand ) && 0 === $access( $hand ) && 'served' !== $guard( $hand, $first ), 'Completing an order by hand opens a book before its day.' );
assert_delivery( array( $first => 2, $second => 1 ) == Commerce\open_preorders( array( $first, $second ) ), 'The number of open preorders is wrong.' ); // phpcs:ignore Universal.Operators.StrictComparisons -- The order of the keys does not matter.
echo "PASS nothing leaves before the day\n";

// The first book comes out.
Reservations\save_settings( $early, false, $day( 'now' ) );
$mails = array();
$works = false;
Commerce\deliver_preorders();
assert_delivery( 1 === $files( $order ) && 'yes' === wc_get_order( $hand )->get_meta( Commerce\PENDING_META ), 'A failed email keeps the book back or is forgotten.' );
$works = true;
$mails = array();
Commerce\deliver_preorders();
assert_delivery( array() === $mails, 'A failed email is tried again without a pause.' );
$later = static function ( int $id, int $tries ): void {
	$order = wc_get_order( $id );
	$order->update_meta_data( Commerce\RELEASE_MAIL_META, $tries . '|' . ( time() - DAY_IN_SECONDS ) );
	$order->save();
};
$later( $order, 1 );
$later( $hand, 1 );
Commerce\deliver_preorders();
$now = wc_get_order( $order );
assert_delivery( 2 === $sent( __( 'Your preordered e-book is out', 'publileaf' ) ) && 2 === $sent( 'download_file=' . $first ) && 2 === count( $mails ), 'The email does not go out once with its link.' );
assert_delivery( $now->has_status( 'processing' ) && 1 === $files( $order ) && 'served' === $guard( $order, $first ) && 'served' !== $guard( $order, $second ), 'The books of one order are not delivered one by one.' );
assert_delivery( '' === (string) wc_get_order( $hand )->get_meta( Commerce\PENDING_META ), 'A finished order still waits.' );
$permissions = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order ) );
assert_delivery( 1 === count( $permissions ) && abs( $permissions[0]->get_access_expires()->getTimestamp() - time() - 365 * DAY_IN_SECONDS ) < 2 * DAY_IN_SECONDS, 'The download does not run from the day of delivery.' );
$mails = array();
Commerce\deliver_preorders();
assert_delivery( array() === $mails, 'A second run writes again.' );
echo "PASS each book is delivered on its day with one email\n";

// The second one is due, but has no file.
$refund = $pay( $second );
$items  = wc_get_order( $refund )->get_items();
wc_create_refund(
	array(
		'order_id'   => $refund,
		'amount'     => '9',
		'line_items' => array(
			array_key_first( $items ) => array(
				'qty'          => 1,
				'refund_total' => 9,
			),
		),
	)
);
wc_get_order( $refund )->update_status( 'processing' );
Reservations\save_settings( $late, false, $day( 'now' ) );
$mails = array();
Commerce\deliver_preorders();
Commerce\deliver_preorders();
$to_shop = array_values( array_filter( $mails, static fn( $mail ): bool => str_starts_with( $mail, get_option( 'admin_email' ) ) ) );
assert_delivery( 1 === count( $to_shop ) && str_contains( $to_shop[0], 'Synthetic late file' ), 'The shop is not told once that a file is missing.' );
// Nothing was delivered for the refunded order, so it ends like one with a file, with the usual email.
assert_delivery( wc_get_order( $refund )->has_status( 'completed' ) && 2 === count( $mails ), 'A refunded order without a file stays open or ends without an email.' );
$no_file = __( 'Has a book no file yet? Give it its file, or set a new day. If its page was taken off the website, show it again first.', 'publileaf' );
$moved   = __( 'Giving them the file again does not help. Ask the person who manages this website to approve the private folder in WooCommerce and then choose “Repair the downloads” under PubliLeaf → Setup.', 'publileaf' );
assert_delivery( 1 === $sent( $no_file ) && 0 === $sent( $moved ), 'A book without a file gets the wrong advice.' );
$mails = array();
$give( $late, $second );
assert_delivery( false !== wp_next_scheduled( Commerce\DELIVERY_HOOK, array( 'soon' ) ), 'A new file does not start the delivery.' );
Commerce\deliver_preorders();
$now = wc_get_order( $order );
assert_delivery( $now->has_status( 'completed' ) && 2 === $files( $order ) && 1 === count( $mails ) && 1 === $sent( __( 'Your preordered e-book is out', 'publileaf' ) ), 'The late book is not delivered, or two emails say so.' );
assert_delivery( 0 === $files( $refund ) && array() === Commerce\open_preorders( array( $first, $second ) ), 'A refunded book was delivered.' );
echo "PASS a missing file is reported once and delivered later\n";

// What the review found: payment on delivery, refunds of one line, lines added later, a run that was killed, a mail that never leaves.
list( $third_book, $third )   = $book( 'Synthetic third book', '+20 days' );
list( $fourth_book, $fourth ) = $book( 'Synthetic fourth book', '+20 days' );
$cash                         = wc_create_order();
$cash->add_product( wc_get_product( $third ) );
$cash->calculate_totals();
$cash->save();
( new WC_Gateway_COD() )->process_payment( $cash->get_id() );
assert_delivery( wc_get_order( $cash->get_id() )->has_status( 'on-hold' ), 'Cash on delivery counts as paid.' );
$give( $third_book, $third );
$give( $fourth_book, $fourth );
$pair = $pay( $third, $fourth );
$line = current( array_filter( wc_get_order( $pair )->get_items(), static fn( $item ): bool => $item->get_product_id() === $fourth ) );
wc_create_refund(
	array(
		'order_id'   => $pair,
		'amount'     => '9',
		'line_items' => array(
			$line->get_id() => array(
				'qty'          => 1,
				'refund_total' => 9,
			),
		),
	)
);
assert_delivery( ! isset( Commerce\open_preorders( array( $fourth ) )[ $fourth ] ), 'A refunded book still counts as waiting.' );
$added = wc_get_order( $pay( $first ) );
$added->add_product( wc_get_product( $third ) );
$added->save();
wc_downloadable_product_permissions( $added->get_id(), true );
assert_delivery( 'served' !== $guard( $added->get_id(), $third ), 'A line that was added later is open before its day.' );
Reservations\save_settings( $third_book, false, $day( 'now' ) );
update_option( Commerce\DELIVERY_WORKING, $pair );
Commerce\deliver_preorders();
assert_delivery( 0 === $files( $pair ) && 'served' === $guard( $added->get_id(), $third ), 'An order that stops the run keeps later ones waiting.' );
$works = false;
Commerce\deliver_preorders();
$now = wc_get_order( $pair );
assert_delivery( $now->has_status( 'completed' ) && 1 === $files( $pair ) && 'served' !== $guard( $pair, $fourth ), 'An order with a refunded line is not completed.' );
$later( $pair, Commerce\RELEASE_MAIL_TRIES - 1 );
Commerce\deliver_preorders();
$works = true;
$mails = array();
Commerce\deliver_preorders();
Commerce\deliver_preorders();
assert_delivery( 1 === $sent( __( 'Buyers did not get their download link', 'publileaf' ) ) && '' === (string) wc_get_order( $pair )->get_meta( Commerce\PENDING_META ), 'The shop is not told once about an email that never left.' );
echo "PASS refunds, late lines, stopped runs and lost emails\n";

// After a move of the website the path of a file is wrong. The advice that is given has to help.
list( $moved_book, $gone ) = $book( 'Synthetic moved book', '+20 days' );
$give( $moved_book, $gone );
$stuck = $pay( $gone );
// Only the approval in WooCommerce is missing: there is nothing to repair, so no button for it either.
$approval   = $register->add_approved_directory( trailingslashit( Storage\verified_directory() ) );
$unapproved = __( 'Ask the person who manages this website to approve the private folder in WooCommerce. PubliLeaf → Setup shows how.', 'publileaf' );
$no_folder  = __( 'Please do not refund these orders yet. Ask the person who manages this website to open PubliLeaf → Setup and set up the private folder there. If something is still missing after that, you get another email.', 'publileaf' );
$register->disable_by_id( $approval );
Reservations\save_settings( $moved_book, false, $day( 'now' ) );
$mails = array();
Commerce\deliver_preorders();
assert_delivery( 0 === $files( $stuck ) && 1 === count( $mails ) && 1 === $sent( $unapproved ) && 0 === $sent( $moved ), 'A missing approval gets the wrong advice.' );
$register->enable_by_id( $approval );
update_option( Commerce\FILE_ALERTS, array() );
update_post_meta( $gone, '_downloadable_files', array_map( static fn( array $file ): array => array( 'file' => '/old-server' . $file['file'] ) + $file, get_post_meta( $gone, '_downloadable_files', true ) ) );
clean_post_cache( $gone );
wc_delete_product_transients( $gone );
// Until the private folder is set up again nobody can tell what else is wrong. The shop hears of that once it is.
$private = Storage\verified_directory();
chmod( $private, 0755 );
$mails = array();
Commerce\deliver_preorders();
Commerce\deliver_preorders();
chmod( $private, 0700 );
clearstatcache();
assert_delivery( 1 === count( $mails ) && 1 === $sent( $no_folder ) && 0 === $sent( $moved ), 'A folder that is not set up gets the wrong advice.' );
$mails = array();
Commerce\deliver_preorders();
assert_delivery( 0 === $files( $stuck ) && 1 === count( $mails ) && 1 === $sent( 'Synthetic moved book' ) && 1 === $sent( $moved ) && 0 === $sent( $no_file ), 'A book whose file was moved gets the wrong advice.' );
assert_delivery( 'moved' === Commerce\missing_cause( $gone ) && 'gone' === Commerce\missing_cause( PHP_INT_MAX ), 'The cause of a missing file is not told apart.' );
$path = current( glob( Import\edition_directory( $moved_book, true ) . '/*.epub' ) );
rename( $path, "$path.away" );
assert_delivery( 'broken' === Commerce\missing_cause( $gone ), 'A lost file gets the advice for a move.' );
update_option( Commerce\FILE_ALERTS, array() );
$mails = array();
Commerce\deliver_preorders();
assert_delivery( 1 === count( $mails ) && 0 === $sent( $moved ) && 0 === $sent( $no_file ), 'A lost file gets the wrong advice.' );
rename( "$path.away", $path );
$mails = array();
assert_delivery( 'relinked' === ( Commerce\relink_downloads( false )[ $gone ] ?? '' ), 'The path was not repaired.' );
Commerce\deliver_preorders();
assert_delivery( 1 === $files( $stuck ) && 1 === $sent( __( 'Your preordered e-book is out', 'publileaf' ) ), 'The book is not delivered after the repair.' );
echo "PASS a moved file is delivered after the repair the email names\n";

// Whoever paid before a book was taken offline still gets it, also through a product that was taken over.
$withdrawn = Catalogue\save_draft( 0, 'Synthetic withdrawn book' );
Catalogue\approve_listing( $withdrawn, 'Synthetic withdrawn book', 'Fictional creator', 'Synthetic summary' );
$shop = new WC_Product_Simple();
$shop->set_name( 'Synthetic shop product' );
$shop->set_regular_price( '9' );
$shop->set_virtual( true );
$shop->set_status( 'publish' );
$shop   = $shop->save();
$made[] = $shop;
Commerce\link_product( $shop, $withdrawn );
Commerce\adopt_product( $withdrawn );
Reservations\save_settings( $withdrawn, false, $day( '+20 days' ) );
assert_delivery( '' === Commerce\offer_preorder( $withdrawn ), 'The book was not offered.' );
$early = $pay( $shop );
Catalogue\take_book_offline( $withdrawn );
// The file goes into the product only with an approved book page. The product stays off sale.
Catalogue\approve_listing( $withdrawn, 'Synthetic withdrawn book', 'Fictional creator', 'Synthetic summary' );
$give( $withdrawn, $shop );
Commerce\deliver_preorders();
assert_delivery( 'draft' === get_post_status( $shop ) && 0 === $files( $early ), 'A withdrawn book is delivered before its day.' );
Reservations\save_settings( $withdrawn, false, $day( 'now' ) );
Commerce\deliver_preorders();
assert_delivery( 1 === $files( $early ) && 'served' === $guard( $early, $shop ), 'Whoever paid does not get a book that was taken offline.' );
echo "PASS a paid preorder is delivered although the book was taken offline\n";

// Taking no more preorders brings nothing out before the day, unless the book is on normal sale.
foreach ( array( true, false ) as $offline ) {
	list( $ended, $item ) = $book( 'Synthetic ended preorder', '+20 days' );
	$give( $ended, $item );
	$paid = $pay( $item );
	if ( $offline ) {
		Catalogue\take_book_offline( $ended );
	}
	assert_delivery( '' === Commerce\stop_preorder( $ended ), 'The preorders were not ended.' );
	$mails = array();
	Commerce\deliver_preorders();
	assert_delivery( ( $offline ? 0 : 1 ) === $files( $paid ) && ( $offline ? 0 : 1 ) === $sent( 'download_file=' . $item ), 'Ending the preorders brings the wrong books out: ' . wp_json_encode( $offline ) );
	Reservations\save_settings( $ended, false, $day( 'now' ) );
	Commerce\deliver_preorders();
	assert_delivery( 1 === $files( $paid ) && 1 === $sent( 'download_file=' . $item ), 'A book whose preorders were ended is not delivered on its day.' );
}
echo "PASS ending preorders keeps the day of a book that is not on sale\n";

// A product somebody waits for stays. If it is gone all the same, its orders are still found.
list( $kept, $item ) = $book( 'Synthetic deleted product', '+20 days' );
assert_delivery( current_user_can( 'delete_product', $item ), 'A product nobody waits for cannot be deleted.' );
$paid = $pay( $item );
assert_delivery( ! current_user_can( 'delete_product', $item ) && ! current_user_can( 'delete_post', $item ), 'A product somebody waits for can be deleted.' );
foreach ( array( false, true ) as $force ) {
	if ( $force ) {
		// It can be restored from the trash, but not deleted for good.
		assert_delivery( current_user_can( 'delete_post', $item ) && ! wp_delete_post( $item, true ) && 'trash' === get_post_status( $item ), 'A product somebody waits for cannot be restored from the trash, or can be deleted there.' );
		wp_untrash_post( $item );
		assert_delivery( 'trash' !== get_post_status( $item ) && ! current_user_can( 'delete_post', $item ) && array() === Commerce\stranded_preorders( $kept ), 'A product from the trash is not back.' );
		remove_filter( 'pre_delete_post', 'PubliLeaf\Commerce\refuse_awaited_deletion' );
	}
	wc_get_product( $item )->delete( $force );
	assert_delivery( array( $paid ) === array_map( 'intval', array_values( array_column( Commerce\stranded_preorders( $kept ), 'order_id' ) ) ) && array() === Commerce\stranded_preorders( $late ), 'The orders of a deleted product are not found.' );
	assert_delivery( 'sold' === Catalogue\deletion_blocker( $kept, Catalogue\book_products( $kept ) ), 'A book somebody waits for can be deleted.' );
	assert_delivery( 'gone' === Commerce\missing_cause( $item ), 'A deleted product gets the wrong advice.' );
	ob_start();
	Admin\render_stranded_preorders();
	assert_delivery( str_contains( ob_get_clean(), 'Synthetic deleted product' ), 'The list does not show orders without a product.' );
}
add_filter( 'pre_delete_post', 'PubliLeaf\Commerce\refuse_awaited_deletion', 10, 2 );
wc_get_order( $paid )->update_status( 'cancelled' );
assert_delivery( array() === Commerce\stranded_preorders(), 'A cancelled order still counts.' );
list( , $item ) = $book( 'Synthetic unpaid product', '+20 days' );
$unpaid = wc_create_order();
$unpaid->add_product( wc_get_product( $item ) );
$unpaid->save();
assert_delivery( $unpaid->has_status( 'pending' ) && ! current_user_can( 'delete_post', $item ), 'A product with an unpaid order can be deleted.' );
ob_start();
Admin\render_preorder_books();
assert_delivery( str_contains( ob_get_clean(), sprintf( __( '%s not paid yet', 'publileaf' ), '1' ) ), 'The list does not show the unpaid order that keeps the product.' );
$unpaid->update_status( 'cancelled' );
assert_delivery( current_user_can( 'delete_post', $item ), 'A cancelled order keeps the product.' );
echo "PASS a product with preorders stays, and orders without one are shown\n";

// Orders paid while PubliLeaf was switched off are found afterwards, locked again and delivered on the day.
$hooks = array();
foreach ( array( 'woocommerce_order_status_processing', 'woocommerce_order_status_completed', 'woocommerce_payment_complete', 'woocommerce_grant_product_download_permissions', 'woocommerce_order_item_needs_processing', 'woocommerce_order_is_download_permitted' ) as $hook ) {
	$hooks[ $hook ] = clone $GLOBALS['wp_filter'][ $hook ];
	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $callback ) {
			if ( is_string( $callback['function'] ) && str_starts_with( $callback['function'], 'PubliLeaf\\' ) ) {
				remove_filter( $hook, $callback['function'], $priority );
			}
		}
	}
}
list( $away, $item ) = $book( 'Synthetic order paid meanwhile', '+20 days' );
$give( $away, $item );
$paid = $pay( $item );
assert_delivery( '' === wc_get_order( $paid )->get_meta( Commerce\PENDING_META ) && 1 === $access( $paid ), 'The order does not look as if PubliLeaf had been switched off.' );
foreach ( $hooks as $hook => $callbacks ) {
	$GLOBALS['wp_filter'][ $hook ] = $callbacks;
}
$mails = array();
Commerce\deliver_preorders();
assert_delivery( 'yes' === wc_get_order( $paid )->get_meta( Commerce\PENDING_META ) && 0 === $access( $paid ) && 0 === $sent( 'download_file=' . $item ), 'An order paid meanwhile was not found, or its book is open before the day.' );
Reservations\save_settings( $away, false, $day( 'now' ) );
Commerce\deliver_preorders();
Commerce\deliver_preorders();
assert_delivery( 1 === $files( $paid ) && 1 === $sent( 'download_file=' . $item ) && '' === wc_get_order( $paid )->get_meta( Commerce\PENDING_META ), 'An order paid meanwhile is not delivered once.' );
echo "PASS an order paid while PubliLeaf was switched off is delivered on the day\n";

// Several copies and several lines: WooCommerce counts the downloads for every copy that is kept.
list( $german_book, $german ) = $book( 'Synthetic German copies', '+20 days' );
list( $french_book, $french ) = $book( 'Synthetic French copies', '+20 days' );
$give( $german_book, $german );
$give( $french_book, $french );
foreach ( array( $german, $french ) as $id ) {
	$limited = wc_get_product( $id );
	$limited->set_download_limit( 5 );
	$limited->save();
}
$many = wc_create_order();
$many->add_product( wc_get_product( $german ), 3 );
$many->add_product( wc_get_product( $french ), 2 );
$many->add_product( wc_get_product( $german ), 1 );
$many->set_billing_email( 'synthetic@example.invalid' );
$many->calculate_totals();
$many->save();
$many->payment_complete();
$many  = wc_get_order( $many->get_id() );
$lines = array_values( $many->get_items() );
assert_delivery( '54.00' === $many->get_total() && 3 === count( Commerce\undelivered_items( $many ) ), 'Quantities are not paid or not held.' );
$back = static function ( int $line, int $qty, float $amount ) use ( $many, $lines ): void {
	$refunded = wc_create_refund(
		array(
			'order_id'   => $many->get_id(),
			'amount'     => (string) $amount,
			'line_items' => array(
				$lines[ $line ]->get_id() => array(
					'qty'          => $qty,
					'refund_total' => $amount,
				),
			),
		)
	);
	assert_delivery( ! is_wp_error( $refunded ), 'The refund failed.' );
};
// One of three German copies and both French ones are given back.
$back( 0, 1, 9 );
$back( 1, 2, 18 );
assert_delivery( ! isset( Commerce\open_preorders( array( $french ) )[ $french ] ) && isset( Commerce\open_preorders( array( $german ) )[ $german ] ), 'A line given back in part or in full counts wrongly.' );
foreach ( array( $german_book, $french_book ) as $id ) {
	Reservations\save_settings( $id, false, $day( 'now' ) );
}
Commerce\deliver_preorders();
$granted = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $many->get_id() ) );
assert_delivery( 1 === count( $granted ) && $granted[0]->get_product_id() === $german && 15 === (int) $granted[0]->get_downloads_remaining(), 'The kept copies do not get their downloads, or returned ones do.' );
assert_delivery( wc_get_order( $many->get_id() )->has_status( 'completed' ), 'The order with quantities is not completed.' );
echo "PASS quantities are delivered and refunded line by line\n";

// Within the withdrawal period the buyer is asked first.
update_option( Commerce\CONSENT_OPTION, true );

// A book that is delivered at once beside a preorder: open at payment, also in a shop that opens downloads on completion.
$at_once = $book( 'Synthetic delivered at once', '+20 days' );
$beside  = $book( 'Synthetic preordered beside it', '+20 days' );
$give( ...$at_once );
$give( ...$beside );
Commerce\stop_preorder( $at_once[0] );
foreach ( array( 'yes', 'no' ) as $granting ) {
	update_option( 'woocommerce_downloads_grant_access_after_payment', $granting );
	$mixed = $pay( $at_once[1], $beside[1] );
	$got   = wc_get_order( $mixed );
	assert_delivery( $got->has_status( 'processing' ) && $got->is_download_permitted() && 1 === $files( $mixed ) && 1 === $access( $mixed ), "The book delivered at once is not open: $granting" );
	assert_delivery( 'served' === $guard( $mixed, $at_once[1] ) && 'served' !== $guard( $mixed, $beside[1] ), "The preordered book is not the only one locked: $granting" );
	// The box at checkout was about the book delivered at once.
	$got->update_meta_data( Commerce\CONSENT_META, gmdate( 'c' ) );
	$got->save();
	assert_delivery( Commerce\download_needs_consent( wc_get_order( $mixed ), $beside[1] ) && ! Commerce\download_needs_consent( wc_get_order( $mixed ), $at_once[1] ), "The box of the checkout answers for the preorder: $granting" );
}
Reservations\save_settings( $beside[0], false, $day( 'now' ) );
Commerce\deliver_preorders();
assert_delivery( wc_get_order( $mixed )->has_status( 'completed' ) && 2 === $files( $mixed ) && 2 === $access( $mixed ), 'A mixed order does not end with both books.' );
// The shop completes such an order itself: its own email still goes out, unlike after a delivery by PubliLeaf.
assert_delivery( ! Commerce\one_mail_for_delivery( true, wc_get_order( $mixed ) ), 'Two emails about one delivery.' );
assert_delivery( Commerce\one_mail_for_delivery( true, wc_get_order( $hand ) ), 'An order the shop completed gets no email.' );
// Regenerating the permissions of a waiting order keeps the book delivered at once.
$still = $book( 'Synthetic still to come', '+20 days' );
$give( ...$still );
$waits = $pay( $at_once[1], $still[1] );
WC_Data_Store::load( 'customer-download' )->delete_by_order_id( $waits );
wc_downloadable_product_permissions( $waits, true );
assert_delivery( 0 === $access( $waits ), 'WooCommerce gives the access back by itself.' );
$_POST['wc_order_action'] = 'regenerate_download_permissions';
Commerce\grant_after_regeneration( $waits );
Commerce\grant_after_regeneration( $waits );
unset( $_POST['wc_order_action'] );
assert_delivery( 1 === $access( $waits ) && 1 === $files( $waits ), 'The book delivered at once is lost.' );
WC_Data_Store::load( 'customer-download' )->delete_by_order_id( $waits );
wc_get_order( $waits )->update_status( 'completed' );
assert_delivery( 1 === $access( $waits ) && Commerce\one_mail_for_delivery( true, wc_get_order( $waits ) ), 'Completing does not add the missing access.' );
wc_get_order( $waits )->delete( true );
update_option( 'woocommerce_downloads_grant_access_after_payment', 'yes' );
// A preorder that is given back delivers nothing, so the shop's own email says that the order is done,
// whether or not the book has its file.
foreach ( array( 'with', 'without' ) as $file ) {
	$gone = $book( "Synthetic given back $file file", '+20 days' );
	if ( 'with' === $file ) {
		$give( ...$gone );
	}
	$returned = $pay( $at_once[1], $gone[1] );
	$line     = current( Commerce\preordered_items( wc_get_order( $returned ) ) );
	$mails    = array();
	wc_create_refund(
		array(
			'order_id'   => $returned,
			'amount'     => '9',
			'line_items' => array(
				$line->get_id() => array(
					'qty'          => 1,
					'refund_total' => 9,
				),
			),
		)
	);
	Commerce\deliver_preorders();
	$got = wc_get_order( $returned );
	assert_delivery( $got->has_status( 'completed' ) && Commerce\one_mail_for_delivery( true, $got ) && 0 === $sent( __( 'Your preordered e-book is out', 'publileaf' ) ), "A given back preorder $file a file leaves the order open or without its email." );
}
echo "PASS a preorder given back from a mixed order completes it with the usual email\n";

// A shop that switched the email of PubliLeaf off: the buyer gets WooCommerce's instead.
add_filter( 'woocommerce_email_enabled_publileaf_release', '__return_false' );
$silent = $book( 'Synthetic without the email', '+20 days' );
$give( ...$silent );
$quiet = $pay( $silent[1] );
Reservations\save_settings( $silent[0], false, $day( 'now' ) );
$mails = array();
Commerce\deliver_preorders();
$got = wc_get_order( $quiet );
assert_delivery( $got->has_status( 'completed' ) && Commerce\one_mail_for_delivery( true, $got ) && 1 === $sent( 'synthetic@example.invalid|' ) && 0 === $sent( __( 'Your preordered e-book is out', 'publileaf' ) ), 'Without the email of PubliLeaf the buyer gets none.' );
$notes = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $quiet ) ), 'content' ) );
assert_delivery( str_contains( $notes, __( 'The preordered book is out. The PubliLeaf email about it is switched off, so WooCommerce’s email about the completed order goes out instead.', 'publileaf' ) ) && ! str_contains( $notes, __( 'The preordered book is out, but the email with the link could not be sent. Please write to the buyer. The link is in the order.', 'publileaf' ) ), 'The note asks the shop to write although WooCommerce does.' );
remove_filter( 'woocommerce_email_enabled_publileaf_release', '__return_false' );
echo "PASS without the email of PubliLeaf WooCommerce says that the order is done\n";

assert_delivery( Commerce\download_needs_consent( wc_get_order( $order ), $first ), 'The buyer is not asked before the download.' );
$old = wc_get_order( $hand );
// The 14 days can end later after a weekend or holidays.
$old->set_date_created( time() - 20 * DAY_IN_SECONDS );
$old->set_date_paid( time() - 20 * DAY_IN_SECONDS );
$old->save();
assert_delivery( Commerce\download_needs_consent( wc_get_order( $hand ), $first ), 'The buyer is not asked while the withdrawal period may still run.' );
// An order made by hand can be paid much later.
$old->set_date_created( time() - 40 * DAY_IN_SECONDS );
$old->save();
assert_delivery( Commerce\download_needs_consent( wc_get_order( $hand ), $first ), 'The buyer who paid later is not asked.' );
$old->set_date_paid( time() - 22 * DAY_IN_SECONDS );
$old->save();
assert_delivery( ! Commerce\download_needs_consent( wc_get_order( $hand ), $first ), 'The buyer is asked after the withdrawal period.' );
$waiting = $book( 'Synthetic locked book', '+20 days' );
$give( ...$waiting );
$locked = $pay( $waiting[1] );
$url    = static function ( int $order_id, int $product_id ): string {
	$order = wc_get_order( $order_id );
	return add_query_arg(
		array(
			'download_file' => $product_id,
			'order'         => $order->get_order_key(),
			'uid'           => hash( 'sha256', $order->get_billing_email() ),
			'key'           => array_key_first( wc_get_product( $product_id )->get_downloads() ),
		),
		home_url( '/' )
	);
};
echo 'JSON ' . wp_json_encode(
	array(
		'open'     => $url( $order, $first ),
		'locked'   => $url( $locked, $waiting[1] ),
		'order'    => $order,
		'products' => implode( ',', array_filter( $made, 'wc_get_product' ) ),
	)
) . "\n";
