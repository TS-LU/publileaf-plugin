<?php
/**
 * Seed and inspect the checks that private book files stay private in a shop.
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use Automattic\WooCommerce\Internal\ProductFeed\Integrations\POSCatalog\ProductMapper;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Embeds;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_private( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function private_edition( int $book, string $source, string $format ): string {
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.' . $format;
	assert_private( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed the edition.' );
	Import\save_edition( $book, array( 'digest' => $digest, 'format' => $format, 'metadata' => Import\edition_inspector( $format )::inspect( $path ) ) );
	return $digest;
}

function private_user( string $login, string $role ): array {
	$user = wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@example.invalid', 'role' => $role ) );
	assert_private( is_int( $user ), 'Could not create ' . $login . '.' );
	$expires = time() + HOUR_IN_SECONDS;
	$token   = WP_Session_Tokens::get_instance( $user )->create( $expires );
	return array(
		'id'       => $user,
		'password' => WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'Private file check' ) )[0],
		'cookie'   => AUTH_COOKIE . '=' . wp_generate_auth_cookie( $user, $expires, 'auth', $token )
			. '; ' . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $user, $expires, 'logged_in', $token ),
	);
}

$step     = getenv( 'PUBLILEAF_PRIVATE_STEP' );
$fixtures = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
$state    = get_option( 'publileaf_private_fixture' );

if ( 'setup' === $step ) {
	$register = wc_get_container()->get( Register::class );
	$register->set_mode( Register::MODE_ENABLED );
	$register->add_approved_directory( Storage\verified_directory() );
	update_option( 'woocommerce_file_download_method', 'force' );

	// A book its author never released. Nobody but the author and administrators may get its file.
	$author = private_user( 'synthetic-private-author', 'publileaf_creator' );
	wp_set_current_user( $author['id'] );
	$secret = Catalogue\save_draft( 0, 'Unreleased Manuscript Heron' );
	$digest = private_edition( $secret, $fixtures . '/comic.cbz', 'cbz' );
	wp_set_current_user( get_user_by( 'login', 'setup_admin' )->ID );

	// A book that is on sale.
	$sold = Catalogue\save_draft( 0, 'Released shop fixture' );
	$sold_digest = private_edition( $sold, $fixtures . '/reflowable.epub', 'epub' );
	Catalogue\approve_listing( $sold, 'Released shop edition', 'Fictional creator', 'Synthetic summary' );
	$product     = Commerce\save_product( $sold, $sold_digest, false );
	$object      = wc_get_product( $product );
	$object->set_regular_price( '2.00' );
	$object->save();
	Commerce\save_product( $sold, $sold_digest, true, array(), $product );

	Embeds\create_snippet( 'Unreleased template Heron', Embeds\snippet_config( array( 'type' => 'book', 'book_id' => $sold ) ) );

	$customer = wc_create_new_customer( 'synthetic-buyer@example.invalid', 'synthetic-buyer', wp_generate_password() );
	$order    = wc_create_order( array( 'customer_id' => $customer ) );
	$order->set_billing_email( 'synthetic-buyer@example.invalid' );
	$order->add_product( wc_get_product( $product ), 1 );
	$order->payment_complete();

	$shop  = private_user( 'synthetic-shop', 'shop_manager' );
	$admin = private_user( 'synthetic-second-admin', 'administrator' );
	$state = array(
		'book'        => $secret,
		'digest'      => $digest,
		'path'        => Import\edition_directory( $secret ) . '/' . $digest . '.cbz',
		'sold'        => $sold,
		'sold_digest' => $sold_digest,
		'product'     => $product,
		'order'       => $order->get_id(),
		'customer'    => $customer,
		'shop'        => $shop['id'],
	);
	update_option( 'publileaf_private_fixture', $state );
	echo wp_json_encode(
		$state + array(
			'cookie'   => $shop['cookie'],
			'auth'     => 'synthetic-shop:' . $shop['password'],
			'admin'    => 'synthetic-second-admin:' . $admin['password'],
		)
	);
	return;
}
if ( 'link' === $step ) {
	$order = wc_get_order( (int) getenv( 'PUBLILEAF_PRIVATE_ORDER' ) );
	$items = $order ? $order->get_downloadable_items() : array();
	assert_private( 1 === count( $items ), 'The order has no single download.' );
	echo $items[0]['download_url'];
	return;
}
if ( 'purchasable' === $step ) {
	$product = wc_get_product( (int) getenv( 'PUBLILEAF_PRIVATE_PRODUCT' ) );
	echo $product && $product->is_purchasable() ? 'yes' : 'no';
	return;
}
if ( 'spellings' === $step ) {
	// Every spelling under which WooCommerce could end up reading a private file.
	$path = $state['path'];
	$up   = str_repeat( '../', substr_count( rtrim( ABSPATH, '/' ), '/' ) ) . ltrim( $path, '/' );
	$root = realpath( PUBLILEAF_PRIVATE_DIR );
	file_put_contents( $root . '/synthetic-note.txt', 'private' );
	mkdir( $root . '/site-7-book-1', 0700 );
	file_put_contents( $root . '/site-7-book-1/anything-else', 'private' );
	foreach ( array(
		$path,
		'file://' . $path,
		'FILE://' . $path,
		dirname( $path ) . '/./' . basename( $path ),
		str_replace( $root . '/', $root . '/../' . basename( $root ) . '/', $path ),
		$up,
		'compress.zlib://' . $path,
		'compress.zlib://' . dirname( $path ) . '/' . $state['digest'] . '.cover.jpg',
		'php://filter/resource=' . $path,
		$root . '/synthetic-note.txt',
		// Another site of a multisite network keeps its books under the same private root.
		str_replace( '/site-' . get_current_blog_id() . '-book-', '/site-7-book-', $path ),
		$root . '/site-7-book-1/anything-else',
	) as $spelling ) {
		assert_private( Commerce\private_file( $spelling ), 'Not recognised as private: ' . $spelling );
	}
	unlink( $root . '/synthetic-note.txt' );
	unlink( $root . '/site-7-book-1/anything-else' );
	rmdir( $root . '/site-7-book-1' );
	foreach ( array( 'https://example.invalid/book.epub', wp_upload_dir()['baseurl'] . '/book.pdf', ABSPATH . 'index.php', '' ) as $spelling ) {
		assert_private( ! Commerce\private_file( $spelling ), 'Wrongly treated as private: ' . $spelling );
	}
	return;
}
if ( 'forge-proof' === $step ) {
	update_post_meta( $state['book'], '_publileaf_sale_' . (int) getenv( 'PUBLILEAF_PRIVATE_PRODUCT' ), str_repeat( 'a', 64 ) );
	return;
}
if ( 'csv' === $step ) {
	include_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
	foreach ( array( $state['shop'] => false, get_current_user_id() => true ) as $user => $sees_paths ) {
		wp_set_current_user( $user );
		$exporter = new WC_Product_CSV_Exporter();
		$exporter->set_filename( 'publileaf-private-check.csv' );
		$exporter->enable_meta_export( true );
		$exporter->set_page( 1 );
		$exporter->generate_file();
		$csv = $exporter->get_file();
		assert_private( str_contains( $csv, 'Released shop edition' ), 'The product export is empty.' );
		assert_private( $sees_paths === str_contains( $csv, $state['sold_digest'] . '.epub' ), $sees_paths ? 'An administrator lost the file column.' : 'A shop manager exported a private file path.' );
		assert_private( $sees_paths || ! str_contains( $csv, $state['sold_digest'] ), 'A shop manager exported a book checksum.' );
	}
	return;
}
if ( 'other-ways' === $step ) {
	$failed  = array();
	$secrets = array( realpath( PUBLILEAF_PRIVATE_DIR ), $state['sold_digest'], '_publileaf_release' );
	$leaks   = static function ( $data ) use ( $secrets ): bool {
		$text = wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		return (bool) array_filter( $secrets, static fn( string $secret ): bool => str_contains( $text, $secret ) );
	};
	$record = static fn( int $id ): array => (array) wc_get_product( $id )->get_meta( Commerce\RELEASE_META );
	$admin  = get_current_user_id();

	// A webhook of a shop manager sends the product to any address.
	$hook = new WC_Webhook();
	$hook->set_user_id( $state['shop'] );
	$hook->set_topic( 'product.updated' );
	$hook->set_api_version( 'wp_api_v3' );
	$payload = $hook->build_payload( $state['product'] );
	assert_private( ! empty( $payload['downloads'] ), 'The webhook payload holds no downloads, so this checks nothing.' );
	if ( $leaks( $payload ) ) {
		$failed[] = 'a webhook sends private paths away';
	}

	wp_set_current_user( $state['shop'] );
	// The point of sale catalogue writes the fields it is asked for into a file with an address.
	$mapper = wc_get_container()->get( ProductMapper::class );
	$mapper->set_fields( 'id,downloads,meta_data' );
	$row = $mapper->map_product( wc_get_product( $state['product'] ) );
	assert_private( str_contains( wp_json_encode( $row ), '"downloads":[{' ), 'The catalogue row holds no downloads, so this checks nothing.' );
	if ( $leaks( $row ) ) {
		$failed[] = 'the point of sale catalogue holds private paths';
	}

	// WordPress matches routes without regard to case.
	$request  = new WP_REST_Request( 'GET', '/WC/v3/products/' . $state['product'] );
	$response = apply_filters( 'rest_post_dispatch', rest_do_request( $request ), rest_get_server(), $request );
	assert_private( 200 === $response->get_status(), 'The shop manager could not read the product.' );
	if ( $leaks( $response->get_data() ) ) {
		$failed[] = 'a route in capitals shows private paths';
	}
	wp_set_current_user( $admin );

	// A copy made through the shop interface sells what its original sells.
	$response = rest_do_request( new WP_REST_Request( 'POST', '/wc/v3/products/' . $state['product'] . '/duplicate' ) );
	$copy     = (int) ( $response->get_data()['id'] ?? 0 );
	assert_private( $copy > 0, 'Could not copy the product.' );
	if ( ! Commerce\sale_recorded( $copy, $record( $copy ) ) ) {
		$failed[] = 'a copy made through the shop interface cannot be sold';
	}
	// A deleted product leaves no proof behind.
	Commerce\record_sale( $state['sold'], $copy, Commerce\release_files( $record( $copy ) ) );
	wp_delete_post( $copy, true );
	if ( '' !== get_post_meta( $state['sold'], Commerce\SALE_META . $copy, true ) ) {
		$failed[] = 'a deleted product keeps its proof';
	}

	// Before an update, someone wrote an unreleased book into a product an administrator created.
	$file = new WC_Product_Download();
	$file->set_id( wp_generate_uuid4() );
	$file->set_name( 'Forged' );
	$file->set_file( $state['path'] );
	$file->check_is_valid( false );
	$forged = new WC_Product_Simple();
	$forged->set_name( 'Forged before the update' );
	$forged->set_regular_price( '1.00' );
	$forged->set_virtual( true );
	$forged->set_downloadable( true );
	$forged->set_downloads( array( $file ) );
	$forged->update_meta_data(
		Commerce\RELEASE_META,
		array(
			'book'  => $state['book'],
			'files' => array( $file->get_id() => array( 'format' => 'cbz', 'digest' => $state['digest'] ) ),
		)
	);
	$forged->save();

	add_filter( 'woocommerce_is_purchasable', '__return_true', 100 );
	if ( wc_get_product( $forged->get_id() )->is_purchasable() ) {
		$failed[] = 'a later filter makes a hand-built product buyable';
	}
	remove_filter( 'woocommerce_is_purchasable', '__return_true', 100 );

	// The one-time recording after the update. Another plugin's query filter must not empty it.
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE meta_key LIKE %s", $wpdb->esc_like( Commerce\SALE_META ) . '%' ) );
	wp_cache_flush();
	delete_option( Commerce\SALES_RECORDED_OPTION );
	$hide = static function ( WP_Query $query ): void {
		$query->set( 'post__in', array( 0 ) );
	};
	add_action( 'pre_get_posts', $hide );
	Commerce\record_existing_sales();
	remove_action( 'pre_get_posts', $hide );
	if ( ! Commerce\sale_recorded( $state['product'], $record( $state['product'] ) ) ) {
		$failed[] = 'a query filter keeps older sales from being recorded';
	}
	delete_option( Commerce\SALES_RECORDED_OPTION );
	Commerce\record_existing_sales();
	if ( Commerce\sale_recorded( $forged->get_id(), $record( $forged->get_id() ) ) ) {
		$failed[] = 'a release written before the update for an unreleased book counts as a sale';
	}
	wp_delete_post( $forged->get_id(), true );

	assert_private( ! $failed, 'Open: ' . implode( '; ', $failed ) . '.' );
	return;
}
if ( 'before-update' === $step ) {
	// The state an earlier release left behind: products carry their release, books know nothing of them.
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_publileaf\\_sale\\_%'" );
	delete_option( 'publileaf_sales_recorded' );
	wp_cache_flush();
	return;
}
if ( 'archive' === $step ) {
	// The book leaves the shop and the catalogue and is archived.
	foreach ( array( $state['product'], (int) getenv( 'PUBLILEAF_PRIVATE_PRODUCT' ) ) as $id ) {
		$product = wc_get_product( $id );
		$product->set_status( 'draft' );
		$product->save();
	}
	assert_private( Catalogue\withdraw_listing( $state['sold'] ), 'Could not withdraw the listing.' );
	assert_private( '' === Catalogue\archive_book( $state['sold'] ), 'Could not archive the sold book.' );
	return;
}
if ( 'forget-current' === $step ) {
	// What a product put on sale in the shop's own editor leaves on the book: nothing.
	assert_private( delete_post_meta( $state['sold'], Commerce\CURRENT_PRODUCT_META, $state['product'] ), 'The book had no current product.' );
	return;
}
if ( 'key-race' === $step ) {
	// Another request wrote the signing key after this one had seen that there is none.
	global $wpdb;
	// The key of this site stands in for that of the other request, so the proofs here stay valid.
	$other = (string) get_option( 'publileaf_sale_key' );
	assert_private( '' !== $other, 'There is no signing key to start from.' );
	delete_option( 'publileaf_sale_key' );
	get_option( 'publileaf_sale_key' );
	$wpdb->insert(
		$wpdb->options,
		array(
			'option_name'  => 'publileaf_sale_key',
			'option_value' => $other,
			'autoload'     => 'off',
		)
	);
	$files = array(
		array(
			'digest' => $state['sold_digest'],
			'format' => 'epub',
		),
	);
	$proof = Commerce\sale_proof( $state['sold'], $state['product'], $files );
	$key   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'publileaf_sale_key' ) );
	assert_private( $other === $key, 'The signing key of the other request was replaced.' );
	wp_cache_flush();
	assert_private( Commerce\sale_proof( $state['sold'], $state['product'], $files ) === $proof, 'The proof was not signed with the stored key.' );
	return;
}
if ( 'record-by-hand' === $step ) {
	global $wpdb;
	$failed  = array();
	// What record-sale answers, also with the word of the operator that the product is a later one.
	$refusal = static function ( int $id, bool $later = false ): string {
		try {
			return Commerce\record_sale_by_hand( $id, true, $later )['result'];
		} catch ( Import\Epub_Error $error ) {
			return $error->getMessage();
		}
	};
	$product = $state['product'];
	$release = get_post_meta( $product, Commerce\RELEASE_META, true );

	// The operator sees what the product sells before recording it.
	$row   = Commerce\record_sale_by_hand( $product, true );
	$shown = $row['files'] ?? array();
	if ( 'already_recorded' !== $row['result'] || array( 'epub' ) !== array_column( $shown, 'format' )
		|| array( $state['sold_digest'] ) !== array_column( $shown, 'digest' ) || array( true ) !== array_column( $shown, 'current_edition' )
		|| ! preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $shown[0]['stored'] ?? '' ) ) {
		$failed[] = 'format, checksum and edition are not shown';
	}

	// The book was withdrawn from the catalogue, which drops the note of the approved files.
	if ( array( false ) !== array_column( $shown, 'approved_in_catalogue' ) ) {
		$failed[] = 'a file without an approval note is not shown as such';
	}
	update_post_meta( $state['sold'], Catalogue\REVIEWED_FILES_META, array( 'epub:' . $state['sold_digest'] ) );
	if ( array( true ) !== array_column( Commerce\record_sale_by_hand( $product, true )['files'], 'approved_in_catalogue' ) ) {
		$failed[] = 'an approved file is not shown as approved';
	}
	delete_post_meta( $state['sold'], Catalogue\REVIEWED_FILES_META );

	// The recorded product of an administrator is rewritten to sell the unreleased book.
	$changed          = $release;
	$changed['book']  = $state['book'];
	$changed['files'] = array( wp_generate_uuid4() => array( 'format' => 'cbz', 'digest' => $state['digest'] ) );
	update_post_meta( $product, Commerce\RELEASE_META, $changed );
	if ( 'product_changed' !== $refusal( $product ) || 'product_changed' !== $refusal( $product, true ) ) {
		$failed[] = 'a rewritten product is offered for recording (' . $refusal( $product ) . ')';
	}
	update_post_meta( $product, Commerce\RELEASE_META, $release );

	// Written after the update in the name of an administrator, as an import can.
	$late = wp_insert_post(
		array(
			'post_type'   => 'product',
			'post_status' => 'draft',
			'post_title'  => 'Written after the update',
			'post_author' => get_current_user_id(),
		)
	);
	update_post_meta( $late, Commerce\RELEASE_META, $changed );
	if ( 'made_after_update' !== $refusal( $late ) ) {
		$failed[] = 'a product made after the update is offered for recording (' . $refusal( $late ) . ')';
	}
	wp_delete_post( $late, true );

	// A product deleted for good cannot return under its number.
	$forged = (int) getenv( 'PUBLILEAF_PRIVATE_PRODUCT' );
	wp_delete_post( $forged, true );
	$left = get_option( 'publileaf_sales_left' );
	if ( ! is_array( $left ) || isset( $left[ $forged ] ) ) {
		$failed[] = 'no list of the products an operator may still record, or a deleted one stays on it';
	}

	// The update leaves a product of a book that has left the catalogue. It can be recorded as it is.
	$update = static function () use ( $wpdb ): void {
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_publileaf\\_sale\\_%'" );
		delete_option( Commerce\SALES_RECORDED_OPTION );
		wp_cache_flush();
		Commerce\record_existing_sales();
	};
	$hand_to = static function ( int $user ) use ( $wpdb, $product ): void {
		$wpdb->update( $wpdb->posts, array( 'post_author' => $user ), array( 'ID' => $product ) );
		clean_post_cache( $product );
	};
	// A shop account created it. Handing it to an administrator afterwards changes nothing.
	$seller  = (int) get_post_field( 'post_author', $product );
	$manager = private_user( 'synthetic-private-shop-author', 'shop_manager' )['id'];
	$hand_to( $manager );
	$update();
	$hand_to( $seller );
	if ( 'creator_cannot_sell' !== $refusal( $product ) || 'creator_cannot_sell' !== $refusal( $product, true ) ) {
		$failed[] = 'a changed author opens a product (' . $refusal( $product ) . ')';
	}
	// An administrator created it, and the account is deleted after the update.
	$gone = private_user( 'synthetic-private-gone-admin', 'administrator' )['id'];
	$hand_to( $gone );
	$update();
	require_once ABSPATH . 'wp-admin/includes/user.php';
	assert_private( wp_delete_user( $gone, $seller ), 'Could not delete the account.' );
	clean_post_cache( $product );
	if ( 'would_record' !== $refusal( $product ) ) {
		$failed[] = 'a deleted account blocks its product (' . $refusal( $product ) . ')';
	}
	// Its creator loses the role after the update.
	$demoted = private_user( 'synthetic-private-demoted-admin', 'administrator' )['id'];
	$hand_to( $demoted );
	$update();
	get_userdata( $demoted )->set_role( 'shop_manager' );
	if ( 'would_record' !== $refusal( $product ) ) {
		$failed[] = 'a changed role blocks its product (' . $refusal( $product ) . ')';
	}
	$hand_to( $seller );
	$update();
	if ( 'would_record' !== $refusal( $product ) ) {
		$failed[] = 'a product the update left cannot be recorded (' . $refusal( $product ) . ')';
	}
	// Rewritten after the update, it is another product.
	update_post_meta( $product, Commerce\RELEASE_META, $changed );
	if ( 'product_changed' !== $refusal( $product ) || 'product_changed' !== $refusal( $product, true ) ) {
		$failed[] = 'a product rewritten after the update is offered for recording (' . $refusal( $product ) . ')';
	}
	update_post_meta( $product, Commerce\RELEASE_META, $release );
	// A shop account can write fields on a product. They say nothing about the book.
	update_post_meta( $product, Commerce\SALE_META . $product, str_repeat( 'a', 64 ) );
	if ( 'would_record' !== $refusal( $product ) ) {
		$failed[] = 'a field written on a product blocks its recording (' . $refusal( $product ) . ')';
	}
	delete_post_meta( $product, Commerce\SALE_META . $product );

	// An earlier build, gone back to for a while, sold another product. The update cannot know it,
	// and neither what the book links to nor an empty list may decide for the operator.
	$later = wp_insert_post(
		array(
			'post_type'   => 'product',
			'post_status' => 'draft',
			'post_title'  => 'Sold by an earlier build',
			'post_author' => get_current_user_id(),
		)
	);
	update_post_meta( $later, Commerce\RELEASE_META, $release );
	update_post_meta( $state['sold'], Commerce\CURRENT_PRODUCT_META, $later );
	if ( 'made_after_update' !== $refusal( $later ) ) {
		$failed[] = 'a later product is offered for recording because the book links to it (' . $refusal( $later ) . ')';
	}
	if ( 'would_record' !== $refusal( $later, true ) ) {
		$failed[] = 'the operator cannot record a later product (' . $refusal( $later, true ) . ')';
	}
	delete_post_meta( $state['sold'], Commerce\CURRENT_PRODUCT_META );
	// A build before this one recorded the sales without keeping the list.
	$list = get_option( 'publileaf_sales_left' );
	delete_option( 'publileaf_sales_left' );
	if ( 'made_after_update' !== $refusal( $later ) || 'would_record' !== $refusal( $later, true ) ) {
		$failed[] = 'a site without the list does not leave it to the operator (' . $refusal( $later ) . ')';
	}
	update_option( 'publileaf_sales_left', $list, false );
	wp_delete_post( $later, true );

	// A cache that missed the note must not send every later request through the lock again.
	$all = wp_load_alloptions();
	unset( $all[ Commerce\SALES_RECORDED_OPTION ] );
	wp_cache_set( 'alloptions', $all, 'options' );
	wp_cache_delete( Commerce\SALES_RECORDED_OPTION, 'options' );
	wp_cache_set( 'notoptions', array( Commerce\SALES_RECORDED_OPTION => true ), 'options' );
	assert_private( ! get_option( Commerce\SALES_RECORDED_OPTION ), 'The stale cache could not be set up.' );
	Commerce\record_existing_sales();
	if ( ! get_option( Commerce\SALES_RECORDED_OPTION ) ) {
		$failed[] = 'a stale cache stays stale';
	}

	// Without a signing key nothing is signed, and nothing counts as signed.
	$key = get_option( 'publileaf_sale_key' );
	$wpdb->update( $wpdb->options, array( 'option_value' => '' ), array( 'option_name' => 'publileaf_sale_key' ) );
	wp_cache_flush();
	$signed = get_current_blog_id() . "|{$state['sold']}|$product|" . wp_json_encode( array( $state['sold_digest'], 'epub' ) );
	update_post_meta( $state['sold'], Commerce\SALE_META . $product, hash_hmac( 'sha256', $signed, '' ) );
	if ( Commerce\sale_recorded( $product, $release ) ) {
		$failed[] = 'a proof signed with an empty key counts';
	}
	if ( 'signing_key_missing' !== $refusal( $product ) ) {
		$failed[] = 'record-sale works without a signing key (' . $refusal( $product ) . ')';
	}
	delete_option( Commerce\SALES_RECORDED_OPTION );
	Commerce\record_existing_sales();
	if ( get_option( Commerce\SALES_RECORDED_OPTION ) ) {
		$failed[] = 'sales count as recorded without a signing key';
	}
	$wpdb->update( $wpdb->options, array( 'option_value' => $key ), array( 'option_name' => 'publileaf_sale_key' ) );
	wp_cache_flush();
	update_option( Commerce\SALES_RECORDED_OPTION, 1, true );
	Commerce\record_sale( $state['sold'], $product, Commerce\release_files( $release ) );

	assert_private( ! $failed, 'Open: ' . implode( '; ', $failed ) . '.' );
	return;
}
if ( 'later-product' === $step ) {
	// Made after the update by an administrator, selling what the recorded product sells.
	$later = wp_insert_post(
		array(
			'post_type'   => 'product',
			'post_status' => 'draft',
			'post_title'  => 'Sold by an earlier build',
			'post_author' => get_current_user_id(),
		)
	);
	update_post_meta( $later, Commerce\RELEASE_META, get_post_meta( $state['product'], Commerce\RELEASE_META, true ) );
	echo (int) $later;
	return;
}
if ( 'fresh-update' === $step ) {
	// The state right after the update: no proof, no key, no note that the sales were recorded.
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_publileaf\\_sale\\_%'" );
	delete_option( 'publileaf_sales_recorded' );
	delete_option( 'publileaf_sale_key' );
	wp_cache_flush();
	return;
}
if ( 'recorded' === $step ) {
	foreach ( array( $state['product'], (int) getenv( 'PUBLILEAF_PRIVATE_PRODUCT' ) ) as $id ) {
		if ( ! Commerce\sale_recorded( $id, get_post_meta( $id, Commerce\RELEASE_META, true ) ) ) {
			echo 'no';
			return;
		}
	}
	echo 'yes';
	return;
}
WP_CLI::error( 'Unknown private file step.' );
