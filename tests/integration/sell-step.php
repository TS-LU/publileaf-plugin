<?php
/**
 * Sell a book from the assistant, on a disposable shop. Prints what the HTTP check needs.
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_sale( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function sale_refusal( callable $operation ): string {
	try {
		$operation();
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

/** A finished book with its page online. */
function sellable_book( string $title, string $source ): array {
	$book   = Catalogue\save_draft( 0, $title );
	$format = pathinfo( $source, PATHINFO_EXTENSION );
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.' . $format;
	assert_sale( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed the edition.' );
	Import\save_edition( $book, array( 'digest' => $digest, 'format' => $format, 'metadata' => Import\edition_inspector( $format )::inspect( $path ) ) );
	$input = array( 'title' => $title, 'author' => 'Fictional creator', 'summary' => 'Synthetic summary', 'isbn' => '' );
	Assistant\save_step( $book, 'details', Assistant\read_state( $book )['revision'], $input );
	Assistant\save_step( $book, 'skip', Assistant\read_state( $book )['revision'] );
	return array( $book, $digest );
}

function sell_screen( int $book ): string {
	$screen = array(
		'base'    => home_url( '/' ),
		'done'    => home_url( '/' ),
		'editor'  => '',
		'book'    => $book,
		'title'   => 'Sale fixture',
		'state'   => Assistant\read_state( $book ),
		'step'    => 'sell',
		'reached' => 4,
		'notice'  => '',
	);
	ob_start();
	Assistant\render_sell_step( $screen );
	return html_entity_decode( (string) ob_get_clean() );
}

$fixtures = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
$admin    = get_current_user_id();
list( $book, $digest ) = sellable_book( 'Synthetic sale book', $fixtures . '/reflowable.epub' );
$sale = static fn( array $input = array() ): int => Commerce\sell_book( $book, $digest, $input + array( 'price' => '12,50', 'publish' => true, 'settings' => array( 'limit' => '3', 'expiry' => '0', 'mark' => true, 'name' => false ) ) );

// A price is read the same way in every shop, and never guessed.
update_option( 'woocommerce_price_decimal_sep', ',' );
update_option( 'woocommerce_price_thousand_sep', '.' );
foreach ( array( '12,50' => '12.50', '12.50' => '12.50', ' 7 ' => '7', '0' => '0', '' => '' ) as $typed => $price ) {
	assert_sale( $price === Commerce\read_price( (string) $typed ), "Misread price: $typed" );
}
foreach ( array( '1.250', '1.250,00', '12,505', '-3', 'EUR 5', '1e3', '12 50' ) as $typed ) {
	assert_sale( null === Commerce\read_price( $typed ), "Accepted unclear price: $typed" );
}

// The step waits for the public page.
assert_sale( ! Assistant\can_sell( $book, Assistant\read_state( $book ) ) && 'listing_required' === sale_refusal( $sale ), 'A book without a public page can be sold.' );
Assistant\save_step( $book, 'publish', Assistant\read_state( $book )['shown'], array( 'page' => true ) );
assert_sale( Assistant\can_sell( $book, Assistant\read_state( $book ) ) && 'sell' === array_slice( Assistant\visible_steps(), -1 )[0], 'The step is missing after publishing.' );

// While the shop setting is missing, the step says so instead of failing later.
$register = wc_get_container()->get( Register::class );
$register->set_mode( Register::MODE_ENABLED );
$folder = $register->add_approved_directory( trailingslashit( Storage\verified_directory() ) );
assert_sale( str_contains( sell_screen( $book ), 'name="publileaf_price"' ), 'The price field is missing.' );
$register->disable_by_id( $folder );
assert_sale( ! str_contains( sell_screen( $book ), 'name="publileaf_price"' ), 'The form is shown although the shop is not ready.' );
$register->enable_by_id( $folder );

// Refused entries make no product.
$products = static fn(): int => count( get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => Commerce\RELEASE_BOOK_META, 'meta_value' => $book ) ) );
assert_sale( 'invalid_price' === sale_refusal( static fn() => $sale( array( 'price' => '1.250' ) ) )
	&& 'price_missing' === sale_refusal( static fn() => $sale( array( 'price' => '' ) ) )
	&& 'edition_changed' === sale_refusal( static fn() => Commerce\sell_book( $book, str_repeat( 'a', 64 ), array( 'price' => '1', 'publish' => true ) ) )
	&& 0 === $products(), 'A refused form left a product.' );

// Saved without a price, then with one, then on sale: one product all the way.
$id = $sale( array( 'price' => '', 'publish' => false ) );
assert_sale( 'draft' === get_post_status( $id ) && ! Assistant\is_on_sale( $book, $digest ), 'Saving put the book on sale.' );
assert_sale( $id === $sale() && $id === $sale() && 1 === $products(), 'Another product was made.' );
$product = wc_get_product( $id );
assert_sale( 'publish' === $product->get_status() && 12.5 === (float) $product->get_price() && $product->is_purchasable(), 'The book is not on sale at its price.' );
assert_sale( array( 'limit' => 3, 'expiry' => 0, 'mark' => true, 'name' => false ) === Commerce\sale_settings( $product ), 'The limits were not saved.' );
assert_sale( Assistant\is_on_sale( $book, $digest ) && str_contains( Commerce\purchase_markup( $book ), esc_url( $product->get_permalink() ) ), 'The book page does not lead to the shop.' );
$screen = sell_screen( $book );
assert_sale( str_contains( $screen, 'value="12,50"' ) && ! str_contains( $screen, 'value="sell"' ) && str_contains( $screen, 'value="sell_draft"' ), 'The step does not show the sale.' );

// A form from before a change is refused; the same form sent twice is not.
$seen = Commerce\sale_state( wc_get_product( $id ) );
assert_sale( 'sale_changed' === sale_refusal( static fn() => $sale( array( 'price' => '1', 'seen' => 'none' ) ) ) && 12.5 === (float) wc_get_product( $id )->get_price(), 'An old form changed the price.' );
assert_sale( 'sale_changed' === sale_refusal( static fn() => $sale( array( 'price' => '1.250', 'seen' => 'none' ) ) ), 'A typing mistake hides that the form is old.' );
assert_sale( $id === $sale( array( 'seen' => 'none' ) ) && $id === $sale( array( 'seen' => $seen ) ), 'A form sent twice was refused.' );

// A new price ends a discount above it, and a book on sale keeps a price.
$product->set_sale_price( '9' );
$product->save();
$sale( array( 'price' => '8', 'publish' => false ) );
assert_sale( 8.0 === (float) wc_get_product( $id )->get_price() && 'publish' === get_post_status( $id ), 'The new price does not apply.' );
assert_sale( 'price_missing' === sale_refusal( static fn() => $sale( array( 'price' => '', 'publish' => false ) ) ) && 8.0 === (float) wc_get_product( $id )->get_price(), 'A book on sale lost its price.' );

// A file nobody checked is sold only when that is confirmed.
list( $other, $other_digest ) = sellable_book( 'Synthetic unchecked book', $fixtures . '/comic.cbz' );
Assistant\save_step( $other, 'publish', Assistant\read_state( $other )['shown'], array( 'page' => true ) );
delete_post_meta( $other, Catalogue\REVIEWED_FILES_META );
$unchecked = static fn( bool $confirmed ): int => Commerce\sell_book( $other, $other_digest, array( 'price' => '3', 'publish' => true, 'confirmed' => $confirmed ) );
assert_sale( 'file_unchecked' === sale_refusal( static fn() => $unchecked( false ) ) && str_contains( sell_screen( $other ), 'name="sale_unchecked"' ), 'The unchecked file was not asked about.' );
assert_sale( 'publish' === get_post_status( $unchecked( true ) ), 'The confirmed file is not on sale.' );

// A book that sells through the shop's own product gets no second one from an old form.
list( $linked, $linked_digest ) = sellable_book( 'Synthetic linked book', $fixtures . '/reflowable.epub' );
Assistant\save_step( $linked, 'publish', Assistant\read_state( $linked )['shown'], array( 'page' => true ) );
$own = new WC_Product_Simple();
$own->set_name( 'Synthetic own product' );
$own->set_regular_price( '6' );
$own->set_status( 'publish' );
$own->save();
Commerce\link_product( $own->get_id(), $linked );
assert_sale( null !== Commerce\linked_shop_product( $linked ) && 'sold_already' === sale_refusal( static fn() => Commerce\sell_book( $linked, $linked_digest, array( 'price' => '3', 'publish' => true ) ) ), 'A second product was made for a book the shop sells.' );

// Without shop rights the step does not exist.
$creator = wp_insert_user( array( 'user_login' => 'sale_creator', 'user_pass' => wp_generate_password(), 'role' => 'publileaf_creator' ) );
wp_set_current_user( $creator );
assert_sale( Assistant\STEPS === Assistant\visible_steps() && 'forbidden' === sale_refusal( $sale ), 'An author without shop rights can sell.' );
wp_set_current_user( $admin );

// A third book for the form over HTTP.
list( $posted ) = sellable_book( 'Synthetic posted book', $fixtures . '/reflowable.epub' );
Assistant\save_step( $posted, 'publish', Assistant\read_state( $posted )['shown'], array( 'page' => true ) );
$comic      = $fixtures . '/comic.cbz';
$comic_hash = hash_file( 'sha256', $comic );
$comic_path = Import\edition_directory( $posted, true ) . '/' . $comic_hash . '.cbz';
assert_sale( copy( $comic, $comic_path ) && chmod( $comic_path, 0600 ), 'Could not seed the further format.' );
$expires = time() + HOUR_IN_SECONDS;
$token   = WP_Session_Tokens::get_instance( $admin )->create( $expires );
echo wp_json_encode(
	array(
		'book'   => $posted,
		'comic'  => $comic_hash,
		'cookie' => AUTH_COOKIE . '=' . wp_generate_auth_cookie( $admin, $expires, 'auth', $token )
			. '; ' . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $admin, $expires, 'logged_in', $token ),
	)
);
