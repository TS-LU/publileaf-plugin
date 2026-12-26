<?php
/**
 * The sample button and the cover on shop products, and the takeover of earlier connections.
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_display( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

$fixtures = (string) getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
$book_for = static function ( string $title, string $source ): int {
	$book   = Catalogue\save_draft( 0, $title );
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.epub';
	assert_display( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed the edition.' );
	Import\save_edition(
		$book,
		array(
			'digest'   => $digest,
			'format'   => 'epub',
			'metadata' => Import\edition_inspector( 'epub' )::inspect( $path ),
		)
	);
	Catalogue\approve_listing( $book, $title, 'Fictional creator', 'Synthetic summary' );
	return $book;
};
$sample   = static function ( int $book ): void {
	$digest = Import\edition( $book )['digest'];
	Import\generate_sample( $book, $digest, array( 1 ) );
	Catalogue\approve_sample( $book, $digest, hash( 'sha256', Catalogue\sample_snapshot( Import\read_sample( $book, Import\edition( $book ) ) ) ) );
};
$fresh    = static function ( int $id ): WC_Product {
	wp_cache_flush();
	return wc_get_product( $id );
};
$book     = $book_for( 'Synthetic shown book', "$fixtures/reflowable.epub" );
$other    = $book_for( 'Synthetic second language', "$fixtures/reflowable.epub" );
Catalogue\approve_cover( $book, Import\edition( $book )['digest'], 'Fictional cover' );
$sample( $book );
$sample( $other );

$product = new WC_Product_Simple();
$product->set_name( 'Synthetic paperback' );
$product->set_regular_price( '12' );
$product->set_status( 'publish' );
$id = $product->save();

assert_display( '' === Commerce\product_sample_html( $id ) && 0 === Commerce\own_shown_book( $id ), 'A product without a book shows one.' );
update_post_meta( $id, Commerce\SHOWN_BOOK_META, $book );
assert_display( str_contains( Commerce\product_sample_html( $id ), 'publileaf_sample=' . $book ), 'No sample button for the chosen book.' );
assert_display( ! $fresh( $id )->get_image_id() && ! Commerce\cover_copies( $book ), 'The cover shows although the switch is off.' );

add_filter( 'publileaf_cover_copies_per_request', static fn(): int => 100 );
update_option( Commerce\PRODUCT_COVER_OPTION, true );
$cover = (int) $fresh( $id )->get_image_id();
assert_display( $cover && (int) get_post_meta( $cover, Commerce\COVER_COPY_META, true ) === $book, 'The approved cover is not the product picture.' );
assert_display( 'Fictional cover' === get_post_meta( $cover, '_wp_attachment_image_alt', true ) && wp_get_attachment_image_url( $cover, 'thumbnail' ), 'The copy has no description or no small size.' );
assert_display( (int) get_post_thumbnail_id( $id ) === $cover && ! $fresh( $id )->get_image_id( 'edit' ) && ! metadata_exists( 'post', $id, '_thumbnail_id' ), 'The stored picture was changed.' );
assert_display( (int) $fresh( $id )->get_image_id() === $cover && 1 === count( Commerce\cover_copies( $book ) ), 'A second copy was made.' );

$api = static function ( int $product_id ): array {
	$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/products/' . $product_id ) );
	return array_column( (array) $response->get_data()['images'], 'id' );
};
assert_display( ! in_array( $cover, $api( $id ), true ) && (int) $fresh( $id )->get_image_id() === $cover, 'The management API hands out the copy.' );

// A picture that the earlier plugin had tied to a book is never shown without an approval.
$tied = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/jpeg',
		'post_title'     => 'Synthetic upload',
		'meta_input'     => array( '_avarello_publileaf_cover' => $other ),
	)
);
$hidden = new WC_Product_Simple();
$hidden->set_name( 'Synthetic tied product' );
$hidden->set_image_id( $tied );
$hidden_id   = $hidden->save();
$placeholder = (int) get_option( 'woocommerce_placeholder_image', 0 );
assert_display( (int) $fresh( $hidden_id )->get_image_id() === $placeholder && (int) $fresh( $hidden_id )->get_image_id( 'edit' ) === $tied, 'A tied upload shows without approval.' );
// With an approval, the stored picture stays until the copy exists.
$none = static fn(): int => 0;
Commerce\drop_cover_copies( $book );
update_post_meta( $tied, '_avarello_publileaf_cover', $book );
add_filter( 'publileaf_cover_copies_per_request', $none, 1000 );
assert_display( (int) $fresh( $hidden_id )->get_image_id() === $tied, 'A tied picture with an approved cover shows the placeholder while its copy is missing.' );
remove_filter( 'publileaf_cover_copies_per_request', $none, 1000 );
$made = Commerce\make_cover_copies();
assert_display( $made['ready'] >= 1 && ! $made['missing'] && 1 === count( Commerce\cover_copies( $book ) ), 'The copies were not made in one run: ' . wp_json_encode( $made ) );
$cover = (int) $fresh( $id )->get_image_id();
assert_display( (int) $fresh( $hidden_id )->get_image_id() === $cover, 'A tied picture does not show the copy.' );
$analytics = static function ( string $route ): bool {
	Commerce\enter_api_route( null, null, new WP_REST_Request( 'GET', $route ) );
	$answer = Commerce\in_shop_api();
	Commerce\leave_api_route( null );
	return $answer;
};
assert_display( $analytics( '/wc-analytics/products' ) && ! $analytics( '/wc/store/v1/cart' ), 'The shop API routes are told apart wrongly.' );
$fresh( $hidden_id )->delete( true );
wp_delete_attachment( $tied, true );

$file = (string) get_attached_file( $cover );
Catalogue\withdraw_cover( $book );
assert_display( ! glob( substr( $file, 0, -4 ) . '*' ), 'Files of a withdrawn cover stay.' );
// Removing the files of a copy takes every form of them.
$left = array( $file, $file . '.webp', $file . '.Ab12.tmp.webp', substr( $file, 0, -4 ) . '-300x400.jpg.webp' );
array_map( 'touch', $left );
Commerce\delete_cover_files( $file );
assert_display( ! array_filter( $left, 'file_exists' ), 'Files of a removed copy stay.' );
assert_display( ! Commerce\cover_copies( $book ) && ! $fresh( $id )->get_image_id(), 'A withdrawn cover stays in the shop.' );
Catalogue\approve_cover( $book, Import\edition( $book )['digest'], 'Fictional cover' );
assert_display( (int) $fresh( $id )->get_image_id() > 0, 'A new approval does not show.' );
// A running copy keeps its lock; the lock of a run that was cut off is taken over at once.
$lock = 'publileaf_cover_lock_' . $book;
Commerce\drop_cover_copies( $book );
update_option( $lock, time(), false );
assert_display( 0 === Commerce\cover_attachment( $book ), 'A second request makes a copy at the same time.' );
update_option( $lock, time() - HOUR_IN_SECONDS, false );
$copy = Commerce\cover_attachment( $book );
assert_display( $copy && false === get_option( $lock ), 'An old lock holds up the copy.' );
// An unfinished copy does not list its sizes.
$stem = substr( (string) get_attached_file( $copy ), 0, -4 );
delete_post_meta( $copy, Commerce\COVER_SOURCE_META );
delete_post_meta( $copy, '_wp_attachment_metadata' );
touch( $stem . '-999x999.jpg' );
Commerce\drop_cover_copies( $book );
assert_display( ! glob( $stem . '*' ), 'An unfinished copy is not tidied up.' );
assert_display( (int) $fresh( $id )->get_image_id() > 0, 'No copy follows an unfinished one.' );

// Files without a media library entry go; those of a listed copy and of other books stay.
$listed   = (string) get_attached_file( (int) $fresh( $id )->get_image_id() );
$sizes    = glob( substr( $listed, 0, -4 ) . '*' );
$folder   = dirname( $listed );
$unlisted = "$folder/publileaf-cover-$book-" . str_repeat( 'a', 16 );
$unlisted = array( "$unlisted.jpg", "$unlisted.jpg.Ab12.tmp.webp", "$unlisted-300x400.jpg" );
array_map( 'touch', $unlisted );
Commerce\delete_unlisted_cover_files( $book );
assert_display( ! array_filter( $unlisted, 'file_exists' ), 'Files without an entry are not tidied up.' );
assert_display( in_array( $listed, $sizes, true ) && glob( substr( $listed, 0, -4 ) . '*' ) === $sizes, 'A listed copy lost files.' );
// The number of this book is the start of the other one.
$longer = "$folder/publileaf-cover-{$book}3-" . str_repeat( 'b', 16 ) . '.jpg';
touch( $longer );
array_map( 'touch', $unlisted );
Commerce\drop_cover_copies( $book );
assert_display( ! array_filter( $unlisted, 'file_exists' ) && is_file( $longer ), 'The files of another book are not left alone.' );
unlink( $longer );
assert_display( (int) $fresh( $id )->get_image_id() > 0, 'No copy after tidying up.' );
$state = Commerce\shop_state( $book );
assert_display( $state && $state['live'] && get_permalink( $id ) === $state['url'], 'The shop state is wrong.' );

// Editions: one with a book of its own, one that shows the product's.
$attribute = new WC_Product_Attribute();
$attribute->set_name( 'Sprache' );
$attribute->set_options( array( 'Deutsch', 'English' ) );
$attribute->set_variation( true );
$parent = new WC_Product_Variable();
$parent->set_name( 'Synthetic editions' );
$parent->set_attributes( array( $attribute ) );
$parent->set_status( 'publish' );
$parent_id = $parent->save();
$editions  = array();
foreach ( array( 'Deutsch', 'English' ) as $language ) {
	$child = new WC_Product_Variation();
	$child->set_parent_id( $parent_id );
	$child->set_attributes( array( 'sprache' => $language ) );
	$child->set_regular_price( '9' );
	$child->set_status( 'publish' );
	$editions[] = $child->save();
}
update_post_meta( $parent_id, Commerce\SHOWN_BOOK_META, $book );
update_post_meta( $editions[1], Commerce\SHOWN_BOOK_META, $other );
WC_Product_Variable::sync( $parent_id );
wp_dequeue_script( 'publileaf-product-sample' );
add_filter( 'publileaf_product_sample_books', '__return_empty_array', 20 );
Commerce\product_sample_html( $parent_id );
assert_display( ! wp_script_is( 'publileaf-product-sample' ), 'The script competes with a theme that supplies the books.' );
remove_filter( 'publileaf_product_sample_books', '__return_empty_array', 20 );
$books = Commerce\page_books( $fresh( $parent_id ) );
assert_display( array( $editions[0] ) === $books[ $book ]['variations'] && array( $editions[1] ) === $books[ $other ]['variations'] && $books[ $book ]['shown'] && ! $books[ $other ]['shown'], 'Editions have the wrong books: ' . wp_json_encode( $books ) );
$cover = (int) $fresh( $parent_id )->get_image_id();
assert_display( $cover && (int) $fresh( $editions[0] )->get_image_id() === $cover, 'An edition without a book does not show the cover of the product.' );
assert_display( (int) $fresh( $editions[1] )->get_image_id() === $cover, 'An edition without an approved cover does not fall back.' );

update_option( Commerce\PRODUCT_COVER_OPTION, false );
assert_display( ! Commerce\cover_copies( $book ) && ! $fresh( $id )->get_image_id(), 'Switching off leaves copies.' );

// Connections of the earlier add-on plugins.
$old = new WC_Product_Simple();
$old->set_name( 'Synthetic earlier product' );
$old_id = $old->save();
update_post_meta( $old_id, '_avarello_publileaf_book', $other );
update_post_meta( $parent_id, '_avarello_publileaf_book', $other );
assert_display( 1 === Commerce\take_over_shop_links(), 'The takeover connected the wrong number.' );
assert_display( (int) get_post_meta( $old_id, Commerce\SHOWN_BOOK_META, true ) === $other && (int) get_post_meta( $old_id, '_avarello_publileaf_book', true ) === $other, 'The takeover is wrong.' );
assert_display( (int) get_post_meta( $parent_id, Commerce\SHOWN_BOOK_META, true ) === $book && 0 === Commerce\take_over_shop_links(), 'The takeover overwrote a choice.' );

foreach ( array( $id, $old_id, ...$editions, $parent_id ) as $remove ) {
	wc_get_product( $remove )->delete( true );
}
WP_CLI::success( 'Shop display checks passed.' );
