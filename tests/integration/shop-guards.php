<?php
/**
 * What must hold when requests overlap, storage is not this website's, or an account lacks a right.
 * Run by commerce.sh on its disposable shop.
 *
 * @package PubliLeaf
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Admin;
use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

$failed = array();
$guard  = static function ( bool $holds, string $message ) use ( &$failed ): void {
	if ( ! $holds ) {
		$failed[] = $message;
		WP_CLI::warning( $message );
	}
};
$refusal = static function ( callable $operation ): string {
	try {
		$operation();
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	} catch ( Throwable $error ) {
		return get_class( $error ) . ': ' . $error->getMessage();
	}
	return '';
};
$printed = static function ( callable $output ): string {
	ob_start();
	$output();
	return (string) ob_get_clean();
};

add_filter( 'pre_wp_mail', '__return_true' );
$admin  = get_current_user_id();
$source = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' ) . '/reflowable.epub';
$root   = Storage\verified_directory();
update_option( 'woocommerce_file_download_method', 'force' );
$register = wc_get_container()->get( Register::class );
$register->set_mode( Register::MODE_ENABLED );
$register->enable_by_id( $register->add_approved_directory( trailingslashit( $root ) ) );

/** An approved book with one edition. */
$seed = static function ( string $title ) use ( $source ): array {
	$book   = Catalogue\save_draft( 0, $title );
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . "/$digest.epub";
	copy( $source, $path );
	chmod( $path, 0600 );
	Import\save_edition( $book, array( 'digest' => $digest, 'format' => 'epub', 'metadata' => Import\edition_inspector( 'epub' )::inspect( $path ) ) );
	Catalogue\approve_listing( $book, $title, 'Fictional creator', 'Synthetic summary' );
	return array( $book, $digest );
};
$drafts = static fn(): int => count( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) );

// A draft whose folder cannot be made does not stay behind.
$before = $drafts();
chmod( $root, 0500 );
$reason = $refusal( static fn() => Import\new_upload_draft( 'Synthetic draft without a folder' ) );
chmod( $root, 0700 );
clearstatcache();
$guard( 'storage_unavailable' === $reason && $before === $drafts(), "An empty draft stayed behind, or the reason was lost: '$reason'." );

// Putting a book on sale changes its public page, so it takes the right to publish books.
list( $book, $digest ) = $seed( 'Synthetic guarded book' );
$seller = wp_insert_user( array( 'user_login' => 'guard_seller', 'user_pass' => wp_generate_password(), 'role' => 'shop_manager' ) );
$user   = new WP_User( $seller );
$user->add_cap( Catalogue\EDIT_BOOKS );
$user->add_cap( Catalogue\EDIT_OTHERS_BOOKS );
wp_set_current_user( $seller );
$sale = static fn( bool $publish ): int => Commerce\sell_book( $book, $digest, array( 'price' => '3', 'publish' => $publish, 'settings' => array( 'mark' => true ) ) );
$guard( 'publish_right' === $refusal( static fn() => $sale( true ) ) && null === Commerce\edition_product( $book, $digest ), 'The assistant sells a book without the right to publish.' );
$product = $sale( false );
$reason  = $refusal( static fn() => Commerce\save_product( $book, $digest, true, array(), $product ) );
$guard( 'publish_right' === $reason && 'draft' === get_post_status( $product ), 'A product was published without the right to publish books.' );
wp_update_post( array( 'ID' => $product, 'post_status' => 'draft' ) );
delete_post_meta( $book, Commerce\CURRENT_PRODUCT_META );
$screen = array(
	'base'    => home_url( '/' ),
	'done'    => home_url( '/' ),
	'editor'  => '',
	'book'    => $book,
	'title'   => 'Fixture',
	'state'   => Assistant\read_state( $book ),
	'step'    => 'sell',
	'reached' => 4,
	'notice'  => '',
);
$guard( ! str_contains( $printed( static fn() => Assistant\render_sell_step( $screen ) ), 'value="sell"' ), 'The assistant offers a button that can only fail.' );
$guard( ! str_contains( $printed( static fn() => Admin\render_book_commerce( $book ) ), 'value="publish"' ), 'The book screen offers a button that can only fail.' );
$guard( Admin\sale_message( 'publish_right' ) !== Admin\sale_message( 'unknown' ), 'The refusal is not explained.' );
// The shop's own ways to publish ask for the same right: editor, quick edit, schedule, interfaces and copies.
$status = static fn( int $id ): string => (string) get_post_status( $id );
$soon   = time() + DAY_IN_SECONDS;
wp_update_post( array( 'ID' => $product, 'post_status' => 'publish' ) );
$guard( 'draft' === $status( $product ), 'The shop publishes a book without the right to publish books.' );
$guard( str_contains( $printed( static fn() => Commerce\render_held_product() ), esc_html( sprintf( __( 'The product “%s” stays a draft, because only someone who may publish books can put a book on sale.', 'publileaf' ), get_the_title( $product ) ) ) ), 'Nothing says why the product stayed a draft.' );
wp_update_post( array( 'ID' => $product, 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', $soon ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $soon ), 'edit_date' => true ) );
$guard( 'draft' === $status( $product ), 'The shop schedules a book without the right to publish books.' );
$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product );
$request->set_body_params( array( 'status' => 'publish' ) );
$guard( 200 === rest_do_request( $request )->get_status() && 'draft' === $status( $product ), 'The interface of the shop publishes a book without the right to publish books.' );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
$copied = ( new WC_Admin_Duplicate_Product() )->product_duplicate( wc_get_product( $product ) )->get_id();
wp_update_post( array( 'ID' => $copied, 'post_status' => 'publish' ) );
$guard( 'draft' === $status( $copied ), 'The copy of a book product is published without the right to publish books.' );
wp_delete_post( $copied, true );
// What somebody with the right scheduled keeps its date.
wp_set_current_user( $admin );
$date = gmdate( 'Y-m-d H:i:s', $soon );
wp_update_post( array( 'ID' => $product, 'post_status' => 'future', 'post_date' => $date, 'post_date_gmt' => $date, 'edit_date' => true ) );
$guard( 'future' === $status( $product ), 'Whoever may publish cannot schedule.' );
wp_set_current_user( $seller );
$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product );
$request->set_body_params( array( 'status' => 'publish' ) );
rest_do_request( $request );
$guard( 'future' === $status( $product ) && get_post( $product )->post_date_gmt === $date, 'A scheduled book goes on sale at once without the right to publish books.' );
$early = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
wp_update_post( array( 'ID' => $product, 'post_status' => 'future', 'post_date' => $early, 'post_date_gmt' => $early, 'edit_date' => true ) );
$guard( 'future' === $status( $product ) && get_post( $product )->post_date_gmt === $date, 'A scheduled book goes on sale earlier without the right to publish books.' );
wp_update_post( array( 'ID' => $product, 'post_status' => 'draft', 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ), 'edit_date' => true ) );
$ordinary = new WC_Product_Simple();
$ordinary->set_name( 'Synthetic ordinary product' );
$ordinary->set_status( 'publish' );
$guard( 'publish' === $status( $ordinary->save() ), 'An ordinary product cannot be published any more.' );
wp_set_current_user( $admin );
$guard( str_contains( $printed( static fn() => Admin\render_book_commerce( $book ) ), 'value="publish"' ), 'Whoever may publish lacks the button.' );
$guard( '' === $refusal( static fn() => $sale( true ) ) && 'publish' === get_post_status( $product ), 'Whoever may publish cannot sell.' );

// A product of an early version names its one file directly. Its mark settings show all the same.
$record = get_post_meta( $product, Commerce\RELEASE_META, true );
$file   = reset( $record['files'] );
update_post_meta( $product, Commerce\RELEASE_META, array( 'book' => $book, 'filename' => $record['filename'], 'download' => key( $record['files'] ) ) + $file );
clean_post_cache( $product );
$guard( str_contains( $printed( static fn() => Admin\render_book_commerce( $book ) ), 'id="publileaf-product-mark"' ), 'The copy mark of an early product cannot be changed.' );
// Damaged details of a product take neither the book page nor the settings with them.
$force = static fn(): bool => true;
add_filter( 'woocommerce_is_purchasable', $force, PHP_INT_MAX );
foreach ( array( array( 'files' => 'damaged' ), array( 'download' => array(), 'format' => 'epub', 'digest' => $digest ) ) as $damaged ) {
	update_post_meta( $product, Commerce\RELEASE_META, array( 'book' => $book ) + $damaged );
	clean_post_cache( $product );
	$markup = '';
	$reason = $refusal(
		static function () use ( $book, &$markup ): void {
			$markup = Commerce\purchase_markup( $book );
		}
	);
	$guard( '' === $reason && str_contains( $markup, 'publileaf-book-purchase' ), "A damaged product breaks the book page: '$reason'." );
}
remove_filter( 'woocommerce_is_purchasable', $force, PHP_INT_MAX );
update_post_meta( $product, Commerce\RELEASE_META, $record );
clean_post_cache( $product );

// The connected product is named only to whoever may see it, and a deleted one has no link.
$other = new WC_Product_Simple();
$other->set_name( 'Synthetic hidden product' );
$other->save();
list( $linked ) = $seed( 'Synthetic connected book' );
add_post_meta( $linked, Commerce\LINKED_META, $other->get_id(), true );
$hide = static fn( array $caps, string $cap, int $user_id, array $args ): array => 'edit_post' === $cap && $other->get_id() === (int) ( $args[0] ?? 0 ) ? array( 'do_not_allow' ) : $caps;
add_filter( 'map_meta_cap', $hide, 10, 4 );
$text = $printed( static fn() => Admin\render_linked_product( $linked ) );
remove_filter( 'map_meta_cap', $hide, 10 );
$guard( ! str_contains( $text, 'Synthetic hidden product' ) && ! str_contains( $text, '<a ' ) && str_contains( $text, 'publileaf_shop_unlink' ), 'A product is named to an account that may not see it.' );
$text = $printed( static fn() => Admin\render_linked_product( $linked ) );
$guard( str_contains( $text, 'Synthetic hidden product' ) && str_contains( $text, 'post=' . $other->get_id() ), 'The connected product is not named.' );
$other->delete( true );
$text = $printed( static fn() => Admin\render_linked_product( $linked ) );
$guard( ! str_contains( $text, 'href=""' ) && str_contains( $text, 'publileaf_shop_unlink' ), 'A deleted product leaves an empty link.' );

// Access given by hand to a book that was not ordered is marked like a sale.
$plain = new WC_Product_Simple();
$plain->set_name( 'Synthetic plain item' );
$plain->set_regular_price( '1' );
$plain->set_status( 'publish' );
$plain->save();
$order_with = static function ( int $item ): WC_Order {
	$order = wc_create_order();
	$order->add_product( wc_get_product( $item ) );
	$order->set_billing_email( 'synthetic-buyer@example.invalid' );
	$order->calculate_totals();
	$order->save();
	return $order;
};
$mode  = static fn( WC_Order $order ): string => (string) ( ( (array) wc_get_order( $order->get_id() )->get_meta( Commerce\COPY_PRODUCTS_META ) )[ $product ] ?? '' );
$given = $order_with( $plain->get_id() );
$given->update_status( 'completed' );
foreach ( array_keys( wc_get_product( $product )->get_downloads() ) as $download_id ) {
	wc_downloadable_file_permission( $download_id, wc_get_product( $product ), wc_get_order( $given->get_id() ) );
}
$guard( 'yes' === $mode( $given ) && '' !== Commerce\copy_code( $given ), 'A book given by hand is delivered without its mark.' );
// Access given again for a line paid before there were marks stays as it was.
$early = $order_with( $product );
wc_downloadable_file_permission( $download_id, wc_get_product( $product ), wc_get_order( $early->get_id() ), 1, current( $early->get_items() ) );
$guard( '' === $mode( $early ), 'Access to an ordered book was decided outside its payment.' );
// So is a book added to an order that was paid without any.
$goods = $order_with( $plain->get_id() );
$goods->update_status( 'completed' );
$goods = wc_get_order( $goods->get_id() );
$goods->add_product( wc_get_product( $product ) );
$goods->save();
foreach ( $goods->get_items() as $line ) {
	if ( $line->get_product_id() === $product ) {
		wc_downloadable_file_permission( $download_id, wc_get_product( $product ), wc_get_order( $goods->get_id() ), 1, $line );
	}
}
$guard( 'yes' === $mode( $goods ), 'A book added to a paid order without books is delivered without its mark.' );
// A line added to an order whose books are settled already is settled when it gets its access.
$added = $order_with( $product );
$added->update_meta_data( Commerce\COPY_PRODUCTS_META, array( $plain->get_id() => 'no' ) );
$added->save();
wc_downloadable_file_permission( $download_id, wc_get_product( $product ), wc_get_order( $added->get_id() ), 1, current( $added->get_items() ) );
$guard( 'yes' === $mode( $added ), 'A book added to a paid order is delivered without its mark.' );

// A payment waits for another request once, not at each of its steps.
$waits = array();
$busy  = static function ( string $query ) use ( &$waits ): string {
	if ( preg_match( "/GET_LOCK\( '[^']*_order', (\d+) \)/", $query, $match ) ) {
		$waits[] = (int) $match[1];
		return "SELECT '0'";
	}
	return $query;
};
$late = $order_with( $product );
add_filter( 'query', $busy );
Commerce\note_order_copy( $late->get_id() );
Commerce\note_order_copy( $late->get_id() );
remove_filter( 'query', $busy );
$guard( array( Commerce\COPY_WAIT_SECONDS, 0 ) === $waits && 'yes' === $mode( $late ), 'A payment waits more than once: ' . implode( ', ', $waits ) );

// Two notices of one payment agree on one code: the second waits and keeps what the first decided.
$paid   = $order_with( $product );
$theirs = 'AAAA-BBBB-CCCC';
$racing = static function ( string $query ) use ( &$racing, $paid, $product, $theirs ): string {
	if ( str_contains( $query, 'GET_LOCK' ) ) {
		remove_filter( 'query', $racing );
		$first = wc_get_order( $paid->get_id() );
		$first->update_meta_data( Commerce\COPY_CODE_META, $theirs );
		$first->update_meta_data( Commerce\COPY_PRODUCTS_META, array( $product => 'yes' ) );
		$first->save();
	}
	return $query;
};
add_filter( 'query', $racing );
Commerce\note_order_copy( $paid->get_id() );
remove_filter( 'query', $racing );
$guard( $theirs === Commerce\copy_code( $paid ), 'Two notices of one payment made two codes.' );

// After a move, buyers get their marked copies. They are made outside the folder until somebody says
// that it belongs to this website, because a copy of the website writes nothing into it.
$folder = Import\edition_directory( $book );
$note   = $root . '/' . Storage\OWNER_FILE;
$mine   = file_get_contents( $note );
$left   = $folder . '/watermarked-original';
touch( $left, time() - DAY_IN_SECONDS );
$list = scandir( $folder );
// What stopped requests left in the temporary directory goes with the next marked copy, but only
// folders of this website's own account, never what a link leads to, and nothing recent.
$temp    = realpath( sys_get_temp_dir() );
$leave   = static function ( int $age ) use ( $temp ): string {
	$path = $temp . '/publileaf-copy-' . bin2hex( random_bytes( 16 ) );
	mkdir( $path, 0700 );
	touch( $path . '/watermarked-left.epub' );
	touch( $path, time() - $age );
	return $path;
};
$stale   = $leave( DAY_IN_SECONDS );
$recent  = $leave( 0 );
$aside   = $temp . '/publileaf-test-' . bin2hex( random_bytes( 8 ) );
$pointer = $temp . '/publileaf-copy-' . bin2hex( random_bytes( 16 ) );
rename( $leave( DAY_IN_SECONDS ), $aside );
symlink( $aside, $pointer );
$guard( '' === $refusal( static fn() => Commerce\make_marked_copy( "$folder/$digest.epub", wc_get_order( $given->get_id() ), 'epub', 'yes' ) ), 'No marked copy is made.' );
clearstatcache();
$guard( ! file_exists( $stale ), 'A copy left in the temporary directory stays there.' );
$guard( is_file( $recent . '/watermarked-left.epub' ), 'The copy of another running request is removed.' );
$guard( is_file( $aside . '/watermarked-left.epub' ), 'Tidying up follows a link.' );
$theirs = $leave( DAY_IN_SECONDS );
if ( function_exists( 'PubliLeaf\Storage\remove_left_copies' ) ) {
	Storage\remove_left_copies( fileowner( $theirs ) + 1 );
	clearstatcache();
	$guard( is_file( $theirs . '/watermarked-left.epub' ), 'Tidying up touches the folder of another account.' );
} else {
	$guard( false, 'Tidying up does not ask whose folder it is.' );
}
unlink( $pointer );
foreach ( array( $stale, $recent, $aside, $theirs ) as $path ) {
	if ( is_dir( $path ) ) {
		unlink( $path . '/watermarked-left.epub' );
		rmdir( $path );
	}
}
touch( $left, time() - DAY_IN_SECONDS );
$list = scandir( $folder );
file_put_contents( $note, '{"address":"original.invalid","database":"0"}' );
$copy   = '';
$reason = $refusal(
	static function () use ( $folder, $digest, $given, &$copy ): void {
		$copy = Commerce\make_marked_copy( "$folder/$digest.epub", wc_get_order( $given->get_id() ), 'epub', 'yes' );
	}
);
clearstatcache();
$guard( scandir( $folder ) === $list, 'A copy of the website changed the folder of the original.' );
$guard( '' === $reason && is_file( $copy ) && str_contains( (string) file_get_contents( $copy ), Commerce\copy_code( $given ) ), "Buyers get no marked copy after a move: '$reason'." );
$guard( ! str_starts_with( $copy, $root ) && 'epub' === pathinfo( $copy, PATHINFO_EXTENSION ) && '' !== $copy && 0700 === ( fileperms( dirname( $copy ) ) & 0777 ), 'The copy made after a move is not kept private.' );
file_put_contents( $note, $mine );
wp_delete_file( $left );

// A book without a file but with a picture is not deleted while its folder cannot be emptied.
$pictured = Catalogue\save_draft( 0, 'Synthetic pictured book' );
$picture  = Import\edition_directory( $pictured, true ) . '/' . str_repeat( 'a', 64 ) . '.shop.jpg';
touch( $picture );
chmod( $root, 0500 );
$reason = $refusal( static fn() => Catalogue\delete_book( $pictured ) );
$guard( 'storage_unavailable' === $reason && null !== get_post( $pictured ), "A book was deleted and its picture left: '$reason'." );
$unused = Catalogue\save_draft( 0, 'Synthetic unused draft' );
$guard( '' === $refusal( static fn() => Catalogue\delete_book( $unused ) ) && null === get_post( $unused ), 'A draft that never had a file cannot be deleted.' );
chmod( $root, 0700 );
$lost = Catalogue\save_draft( 0, 'Synthetic draft of a lost folder' );
Import\edition_directory( $lost, true );
rename( $root, $root . '-away' );
clearstatcache();
$guard( '' === $refusal( static fn() => Catalogue\delete_book( $lost ) ) && null === get_post( $lost ), 'A draft without a file cannot be deleted once the private folder is gone.' );
rename( $root . '-away', $root );
clearstatcache();
if ( get_post( $pictured ) ) {
	$guard( '' === $refusal( static fn() => Catalogue\delete_book( $pictured ) ) && ! file_exists( $picture ), 'The picture stayed when the folder could be emptied again.' );
}

// A sample withdrawn while one of its pictures is prepared leaves no picture behind.
$fixed  = Catalogue\save_draft( 0, 'Synthetic picture book' );
$pages  = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' ) . '/fixed-layout.epub';
$edition = hash_file( 'sha256', $pages );
$folder = Import\edition_directory( $fixed, true );
copy( $pages, "$folder/$edition.epub" );
chmod( "$folder/$edition.epub", 0600 );
Import\save_edition( $fixed, array( 'digest' => $edition, 'format' => 'epub', 'metadata' => Import\edition_inspector( 'epub' )::inspect( "$folder/$edition.epub" ) ) );
Import\generate_sample( $fixed, $edition, array( 1 ) );
$snapshot = hash( 'sha256', Catalogue\sample_snapshot( Import\read_sample( $fixed, Import\edition( $fixed ) ) ) );
Catalogue\approve_sample( $fixed, $edition, $snapshot );
$images = static fn(): array => preg_grep( '/\.sample-\d+(-\d+)?\.jpg\z/', scandir( $folder ) );
$guard( '' !== Catalogue\sample_image( $fixed, 1 ) && $images(), 'The picture of the sample is missing.' );
Catalogue\remove_sample_images( $folder );
$reads  = 0;
$vanish = static function ( $value, int $post_id, string $key ) use ( &$vanish, &$reads, $fixed ) {
	// The first two questions come before the picture is made; the withdrawal of another request follows them.
	if ( $post_id === $fixed && Catalogue\PUBLIC_SAMPLE_META === $key && 2 === ++$reads ) {
		remove_filter( 'get_post_metadata', $vanish, 10 );
		$value = array( get_post_meta( $fixed, $key, true ) );
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->postmeta, array( 'post_id' => $fixed, 'meta_key' => $key ) );
	}
	return $value;
};
add_filter( 'get_post_metadata', $vanish, 10, 3 );
$shown = Catalogue\sample_image( $fixed, 1 );
remove_filter( 'get_post_metadata', $vanish, 10 );
$guard( '' === $shown && ! $images(), 'A withdrawn sample left a picture behind.' );

// The end of an export writes nothing on a book that is gone.
$export = Import\note_export( $fixed, $folder, $edition );
$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->postmeta, array( 'post_id' => $fixed, 'meta_key' => Import\EXPORT_NOTE_META ) );
Import\fail_export( $fixed, $export, 'export_failed' );
wp_cache_delete( $fixed, 'post_meta' );
$guard( ! metadata_exists( 'post', $fixed, Import\EXPORT_NOTE_META ), 'A failed export noted itself on a book that no longer had its note.' );

// The withdrawal and the assistant's note of it belong together under the lock of the book.
$locked = null;
$watch  = static function ( $check, int $post_id, string $key ) use ( &$locked, $fixed, $folder ) {
	if ( $post_id === $fixed && Assistant\PROGRESS_META === $key ) {
		$lock   = fopen( $folder . '/.lock', 'c' );
		$locked = ! flock( $lock, LOCK_EX | LOCK_NB );
		fclose( $lock );
	}
	return $check;
};
add_filter( 'update_post_metadata', $watch, 10, 3 );
foreach ( array( 'cover' => Catalogue\PUBLIC_COVER_META, 'sample' => Catalogue\PUBLIC_SAMPLE_META ) as $part => $key ) {
	$locked = null;
	update_post_meta( $fixed, $key, array( 'synthetic' => true ) );
	$reason = $refusal( static fn() => Admin\withdraw_public_part( $fixed, $part ) );
	$guard( '' === $reason && true === $locked && ! metadata_exists( 'post', $fixed, $key )
		&& isset( Assistant\progress( $fixed )['declined'][ $part ] ), "The $part was withdrawn without holding the book: '$reason'." );
}
remove_filter( 'update_post_metadata', $watch, 10 );

// On an archive the search and the pages of a catalogue stay on that archive.
list( $second ) = $seed( 'Synthetic second book' );
$term = wp_insert_term( 'Synthetic archive', 'category' );
$post = wp_insert_post( array( 'post_title' => 'Synthetic post', 'post_status' => 'publish', 'post_content' => '[publileaf_catalogue]', 'post_category' => array( $term['term_id'] ) ) );
$kept = array( $_SERVER['REQUEST_URI'] ?? null, $GLOBALS['wp_query'], $GLOBALS['wp_the_query'] );
$address = '/?cat=' . $term['term_id'];
$_SERVER['REQUEST_URI'] = $address . '&publileaf_q=old&publileaf_page=2&shelf[]=a&shelf[]=b';
$GLOBALS['wp_query']     = new WP_Query( array( 'cat' => $term['term_id'] ) );
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
$form = Catalogue\catalogue_shortcode();
$guard( is_category() && str_contains( $form, 'name="cat" value="' . $term['term_id'] . '"' ) && ! str_contains( $form, 'value="old"' ), 'The search of a catalogue on an archive leads elsewhere.' );
$guard( str_contains( html_entity_decode( $form ), 'name="shelf[1]" value="b"' ), 'The search of a catalogue loses a list from the address.' );
$GLOBALS['wp_query']->is_feed = true;
$guard( ! str_contains( Catalogue\catalogue_address(), 'cat=' ), 'The links of a catalogue in a feed lead to the feed.' );

// A page with nothing but a cover is asked for again after a withdrawal too.
$page = wp_insert_post( array( 'post_title' => 'Synthetic cover page', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '[publileaf_cover id="' . $fixed . '"]' ) );
$GLOBALS['wp_query']     = new WP_Query( array( 'page_id' => $page ) );
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
$asked = false;
$note  = static function ( array $headers ) use ( &$asked ): array {
	$asked = true;
	return $headers;
};
add_filter( 'nocache_headers', $note );
Catalogue\catalogue_cache_headers();
remove_filter( 'nocache_headers', $note );
$guard( is_page() && $asked, 'A page with only a cover may stay in a cache.' );
list( $_SERVER['REQUEST_URI'], $GLOBALS['wp_query'], $GLOBALS['wp_the_query'] ) = $kept;

// Clean up books whose storage directories must not persist across test jobs.
wp_set_current_user( $admin );
$guard( '' === $refusal( static fn() => Catalogue\delete_book( $fixed ) ), 'The synthetic picture book could not be cleaned up.' );
$guard( '' === $refusal( static fn() => Catalogue\delete_book( $second ) ), 'The synthetic second book could not be cleaned up.' );
wp_delete_post( $post, true );
wp_delete_post( $page, true );
wp_delete_term( $term['term_id'], 'category' );

if ( $failed ) {
	WP_CLI::error( count( $failed ) . ' of the guards do not hold.' );
}
echo "PASS rights, overlapping requests and foreign storage around the shop\n";
