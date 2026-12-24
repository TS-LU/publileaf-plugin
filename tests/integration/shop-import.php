<?php
/**
 * Take existing shop products over as books, on a disposable shop.
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Assistant;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_import( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function import_refuses( callable $operation, string $code ): void {
	try {
		$operation();
	} catch ( Import\Epub_Error $error ) {
		assert_import( $code === $error->getMessage(), 'Unexpected refusal: ' . $error->getMessage() );
		return;
	}
	throw new RuntimeException( 'Missing refusal: ' . $code );
}

function import_picture( string $name ): int {
	$upload = wp_upload_bits( $name . '.png', null, '' );
	$image  = imagecreatetruecolor( 600, 900 );
	imagefill( $image, 0, 0, imagecolorallocate( $image, 20, 90, 120 ) );
	imagepng( $image, $upload['file'] );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit' ), $upload['file'] );
	return (int) $id;
}

function import_fixture_product( string $title, array $files = array(), int $picture = 0, string $isbn = '' ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $title );
	$product->set_status( 'publish' );
	$product->set_regular_price( '4.99' );
	$product->set_short_description( '<p>A <strong>synthetic</strong> shop text.</p>[gallery]' );
	$product->set_image_id( $picture );
	if ( '' !== $isbn ) {
		$product->set_global_unique_id( $isbn );
	}
	$downloads = array();
	foreach ( $files as $file ) {
		$download = new WC_Product_Download();
		$download->set_id( wp_generate_uuid4() );
		$download->set_name( basename( $file ) );
		$download->set_file( $file );
		$download->check_is_valid( false );
		$downloads[] = $download;
	}
	if ( $downloads ) {
		$product->set_virtual( true );
		$product->set_downloadable( true );
		$product->set_downloads( $downloads );
	}
	$product->save();
	return $product;
}

$fixtures = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
$uploads  = wp_upload_dir()['basedir'];
wp_mkdir_p( $uploads . '/woocommerce_uploads' );
$epub = $uploads . '/woocommerce_uploads/shop-import.epub';
assert_import( copy( $fixtures . '/reflowable.epub', $epub ), 'Could not seed the shop file.' );
wc_get_container()->get( Register::class )->add_approved_directory( $uploads . '/woocommerce_uploads/' );
wc_get_container()->get( Register::class )->add_approved_directory( 'https://files.example.invalid/' );

$with_file = import_fixture_product( 'Synthetic Shop Book', array( $epub ), import_picture( 'shop-one' ), '9783161484100' );
$plain     = import_fixture_product( 'Synthetic Picture Book', array(), import_picture( 'shop-two' ) );
$twin      = import_fixture_product( 'Synthetic Twin Book' );
$outside   = import_fixture_product( 'Synthetic Outside Book', array( 'https://files.example.invalid/book.epub' ) );
$own_book  = Catalogue\save_draft( 0, 'synthetic twin book' );

$ids = array_map( static fn( WC_Product $product ): int => $product->get_id(), Commerce\import_candidates( 1 )['products'] );
assert_import( in_array( $with_file->get_id(), $ids, true ) && in_array( $plain->get_id(), $ids, true ), 'Shop products are not offered.' );

// A product with a book file becomes a private draft; the product stays as it was.
$before = get_post( $with_file->get_id() )->post_modified_gmt;
$result = Commerce\import_product( $with_file->get_id() );
$book   = $result['book'];
$detail = Assistant\progress( $book )['details'] ?? array();
assert_import( 'Synthetic Shop Book' === get_post( $book )->post_title, 'The title was not taken over.' );
assert_import( 'A synthetic shop text.' === ( $detail['summary'] ?? '' ), 'The description was not taken over as plain text: ' . ( $detail['summary'] ?? '' ) );
assert_import( '9783161484100' === ( $detail['isbn'] ?? '' ), 'The ISBN was not taken over.' );
assert_import( hash_file( 'sha256', $epub ) === ( Import\edition( $book )['digest'] ?? '' ), 'The book file was not copied.' );
assert_import( array() === $result['skipped'], 'A file was reported as left out.' );
assert_import( null === Catalogue\public_listing( $book ) && null === Catalogue\public_cover( $book ) && ! Catalogue\approved_sample( $book ), 'The import made something public.' );
assert_import( get_post( $with_file->get_id() )->post_modified_gmt === $before && is_file( $epub )
	&& $epub === array_values( wc_get_product( $with_file->get_id() )->get_downloads() )[0]->get_file(), 'The product was changed.' );

// No second book for the same product.
import_refuses( static fn() => Commerce\import_product( $with_file->get_id() ), 'product_linked' );
$ids = array_map( static fn( WC_Product $product ): int => $product->get_id(), Commerce\import_candidates( 1 )['products'] );
assert_import( ! in_array( $with_file->get_id(), $ids, true ), 'A linked product is offered again.' );

// The approved book page leads to the existing product.
assert_import( '' === Commerce\purchase_markup( 0 ), 'A button without a book.' );
assert_import( Catalogue\approve_listing( $book, 'Synthetic Shop Book', 'A. Author', 'Text' ), 'Could not approve the entry.' );
$markup = Commerce\purchase_markup( $book );
assert_import( str_contains( $markup, esc_url( get_permalink( $with_file->get_id() ) ) ) && str_contains( Commerce\shop_price( $book ), '4' ), 'No way to the existing product.' );
$with_file->set_status( 'draft' );
$with_file->save();
assert_import( '' === Commerce\purchase_markup( $book ), 'An unpublished product is offered.' );
$with_file->set_status( 'publish' );
$with_file->save();
Commerce\unlink_product( $book );
assert_import( '' === Commerce\purchase_markup( $book ) && 0 === Commerce\product_book( $with_file->get_id() ), 'The connection stayed.' );
assert_import( null !== wc_get_product( $with_file->get_id() ), 'Disconnecting touched the product.' );

// A product without a file gets its picture as a cover to approve.
$picture_book = Commerce\import_product( $plain->get_id() )['book'];
$digest       = Catalogue\cover_digest( $picture_book, Import\edition( $picture_book ) );
assert_import( '' !== $digest && null === Catalogue\public_cover( $picture_book ), 'The shop picture is missing or already public.' );
assert_import( str_starts_with( Catalogue\cover_candidate( $picture_book, $digest ), "\xFF\xD8" ), 'The shop picture is no JPEG.' );
Catalogue\approve_cover( $picture_book, $digest, 'Synthetic cover' );
assert_import( null !== Catalogue\public_cover( $picture_book ), 'The shop picture cannot be approved.' );

// A book with the same title is connected instead of doubled.
assert_import( $own_book === Commerce\title_match( $twin->get_name() ), 'The book with the same title was not found.' );
Commerce\link_product( $twin->get_id(), $own_book );
assert_import( $own_book === Commerce\product_book( $twin->get_id() ), 'The book was not connected.' );
import_refuses( static fn() => Commerce\link_product( $plain->get_id(), $own_book ), 'product_linked' );

// Another plugin may say that a product has a book already.
$claim = static fn( int $found, int $product ): int => $product === $outside->get_id() ? $own_book : $found;
add_filter( 'publileaf_product_book', $claim, 10, 2 );
import_refuses( static fn() => Commerce\import_product( $outside->get_id() ), 'product_linked' );
remove_filter( 'publileaf_product_book', $claim, 10 );

// Only files of this website's uploads are copied; a sale file elsewhere is left and named.
$result = Commerce\import_product( $outside->get_id() );
assert_import( array() === Import\edition( $result['book'] ) && array( 'book.epub' ) === $result['skipped'], 'A foreign file was taken or not reported.' );

// Without a folder that takes new files nothing is imported, so the product stays on the list.
$blocked = import_fixture_product( 'Synthetic Blocked Book', array( $epub ) );
$count   = count( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'any', 'posts_per_page' => -1 ) ) );
chmod( PUBLILEAF_VERIFIED_DIR, 0500 );
import_refuses( static fn() => Commerce\import_product( $blocked->get_id() ), 'storage_unavailable' );
chmod( PUBLILEAF_VERIFIED_DIR, 0700 );
clearstatcache();
assert_import( count( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'any', 'posts_per_page' => -1 ) ) ) === $count, 'A refused import left a draft.' );

// An import that was cut off goes on with the same draft, and that draft is not offered by title.
$half = Catalogue\save_draft( 0, 'Synthetic Blocked Book' );
add_post_meta( $half, Commerce\IMPORT_META, $blocked->get_id(), true );
assert_import( 0 === Commerce\title_match( 'Synthetic Blocked Book' ), 'An unfinished import counts as a book.' );
$result = Commerce\import_product( $blocked->get_id() );
assert_import( $half === $result['book'] && isset( Import\edition( $half )['digest'] ), 'The unfinished import was not completed.' );
assert_import( ! metadata_exists( 'post', $half, Commerce\IMPORT_META ) && $half === Commerce\product_book( $blocked->get_id() ), 'The completed import is not marked as such.' );

// A picture stays a JPEG whatever an image plugin asks for, and its name says which book folder it belongs to.
$convert = static fn(): array => array( 'image/jpeg' => 'image/webp' );
add_filter( 'image_editor_output_format', $convert );
$jpeg_book = Commerce\import_product( import_fixture_product( 'Synthetic Format Book', array(), import_picture( 'shop-three' ) )->get_id() )['book'];
remove_filter( 'image_editor_output_format', $convert );
$picture = Catalogue\shop_picture( $jpeg_book );
assert_import( 1 === preg_match( '/\A[a-f0-9]{64}\.shop\.jpg\z/', basename( $picture ) ) && "\xFF\xD8" === file_get_contents( $picture, false, null, 0, 2 ), 'The shop picture is no JPEG named after its content.' );

// The picture is only a help, so it leaves the last free space alone. The import goes on without it.
$reserve = static fn(): int => PHP_INT_MAX;
add_filter( 'publileaf_disk_reserve', $reserve );
$full_book = Commerce\import_product( import_fixture_product( 'Synthetic Full Book', array(), import_picture( 'shop-four' ) )->get_id() )['book'];
remove_filter( 'publileaf_disk_reserve', $reserve );
assert_import( $full_book > 0 && '' === Catalogue\shop_picture( $full_book ), 'The shop picture took the last free space.' );

// An address of the uploads folder with the other scheme and encoded characters is still the file.
copy( $epub, $uploads . '/woocommerce_uploads/shop import two.epub' );
$address = set_url_scheme( wp_get_upload_dir()['baseurl'], 'https' ) . '/woocommerce_uploads/shop%20import%20two.epub';
assert_import( realpath( $uploads . '/woocommerce_uploads/shop import two.epub' ) === Commerce\uploaded_file_path( $address ), 'A file of the uploads folder was not recognised.' );

// A page that is public already changes only for whoever may publish.
$public_book = Catalogue\save_draft( 0, 'Synthetic Public Book' );
assert_import( Catalogue\approve_listing( $public_book, 'Synthetic Public Book', '', '' ), 'Could not approve the entry.' );
$late   = import_fixture_product( 'Synthetic Public Book' );
$seller = wp_insert_user( array( 'user_login' => 'shop_seller', 'user_pass' => wp_generate_password(), 'role' => 'shop_manager' ) );
$user   = new WP_User( $seller );
$user->add_cap( Catalogue\EDIT_BOOKS );
$user->add_cap( Catalogue\EDIT_OTHERS_BOOKS );
wp_set_current_user( $seller );
import_refuses( static fn() => Commerce\link_product( $late->get_id(), $public_book ), 'publish_right' );
wp_set_current_user( get_user_by( 'login', 'setup_admin' )->ID );

// An import that goes on leaves a file that was uploaded to the draft in the meantime.
$kept = import_fixture_product( 'Synthetic Replaced Book', array( $epub ) );
$half = Catalogue\save_draft( 0, 'Synthetic Replaced Book' );
add_post_meta( $half, Commerce\IMPORT_META, $kept->get_id(), true );
$own  = $fixtures . '/export-umlaut-name.epub';
$mine = hash_file( 'sha256', $own );
Import\with_edition_lock(
	$half,
	static function ( string $directory ) use ( $half, $own, $mine ): void {
		$temporary = $directory . '/publication-own';
		copy( $own, $temporary );
		Import\store_edition( $half, $directory, $temporary, $mine, 'epub' );
	}
);
$result = Commerce\import_product( $kept->get_id() );
assert_import( $half === $result['book'] && $mine === Import\edition( $half )['digest'], 'The import replaced a file that was uploaded later.' );
assert_import( array( 'shop-import.epub' ) === $result['skipped'], 'The shop file that was left out is not named.' );

// An account with a storage limit takes its turn, so that an upload at the same time cannot use the same space.
$limited = wp_insert_user( array( 'user_login' => 'shop_limited', 'user_pass' => wp_generate_password(), 'role' => 'shop_manager' ) );
( new WP_User( $limited ) )->add_cap( Catalogue\EDIT_BOOKS );
$turn = import_fixture_product( 'Synthetic Turn Book', array( $epub ), import_picture( 'shop-five' ) );
wp_set_current_user( $limited );
$taken = null;
$watch = static function ( array $editors ) use ( $limited, &$taken ): array {
	$other = fopen( realpath( PUBLILEAF_PRIVATE_DIR ) . '/site-' . get_current_blog_id() . '-user-' . $limited . '.lock', 'c' );
	$taken = ! flock( $other, LOCK_EX | LOCK_NB );
	fclose( $other );
	return $editors;
};
add_filter( 'wp_image_editors', $watch );
$result = Commerce\import_product( $turn->get_id() );
remove_filter( 'wp_image_editors', $watch );
assert_import( true === $taken && array() === $result['skipped'], 'An import does not take the turn of its account.' );
wp_set_current_user( get_user_by( 'login', 'setup_admin' )->ID );

// A half-made draft that went online meanwhile is finished only by whoever may publish.
$online = import_fixture_product( 'Synthetic Online Book' );
$half   = Catalogue\save_draft( 0, 'Synthetic Online Book' );
add_post_meta( $half, Commerce\IMPORT_META, $online->get_id(), true );
wp_update_post( array( 'ID' => $half, 'post_author' => $seller ) );
assert_import( Catalogue\approve_listing( $half, 'Synthetic Online Book', '', '' ), 'Could not approve the half-made entry.' );
wp_set_current_user( $seller );
import_refuses( static fn() => Commerce\import_product( $online->get_id() ), 'publish_right' );

// A cut-off import of another account is finished on its draft, never doubled.
wp_set_current_user( get_user_by( 'login', 'setup_admin' )->ID );
$shared = import_fixture_product( 'Synthetic Shared Book' );
$half   = Catalogue\save_draft( 0, 'Synthetic Shared Book' );
add_post_meta( $half, Commerce\IMPORT_META, $shared->get_id(), true );
$count = count( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'any', 'posts_per_page' => -1 ) ) );
$user->remove_cap( Catalogue\EDIT_OTHERS_BOOKS );
wp_set_current_user( 0 );
wp_set_current_user( $seller );
import_refuses( static fn() => Commerce\import_product( $shared->get_id() ), 'import_started' );
$user->add_cap( Catalogue\EDIT_OTHERS_BOOKS );
wp_set_current_user( 0 );
wp_set_current_user( $seller );
assert_import( $half === Commerce\import_product( $shared->get_id() )['book'], 'Another account did not go on with the unfinished draft.' );
assert_import( count( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'any', 'posts_per_page' => -1 ) ) ) === $count, 'A second draft was made for one product.' );

// The refusal is shown with the product's name.
ob_start();
PubliLeaf\Admin\render_shop_import_result(
	array(
		'books'     => array(),
		'connected' => 0,
		'skipped'   => array(),
		'failed'    => array(),
		'started'   => array( 'Synthetic Shared Book' ),
	)
);
assert_import( str_contains( (string) ob_get_clean(), 'Synthetic Shared Book' ), 'The refused product is not named.' );

// Whoever may not publish is not offered to disconnect a public book.
add_post_meta( $public_book, Commerce\LINKED_META, $late->get_id(), true );
ob_start();
PubliLeaf\Admin\render_linked_product( $public_book );
assert_import( ! str_contains( (string) ob_get_clean(), 'publileaf_shop_unlink' ), 'A button that can only fail is shown.' );
wp_set_current_user( get_user_by( 'login', 'setup_admin' )->ID );
ob_start();
PubliLeaf\Admin\render_linked_product( $public_book );
assert_import( str_contains( (string) ob_get_clean(), 'publileaf_shop_unlink' ), 'The button to disconnect is missing.' );

// Without the shop rights nothing happens.
$creator = wp_insert_user( array( 'user_login' => 'shop_creator', 'user_pass' => wp_generate_password(), 'role' => 'publileaf_creator' ) );
wp_set_current_user( $creator );
import_refuses( static fn() => Commerce\import_product( $twin->get_id() ), 'forbidden' );
assert_import( array() === Commerce\import_candidates( 1 )['products'], 'Products are listed without shop rights.' );

echo "Shop import passed.\n";
