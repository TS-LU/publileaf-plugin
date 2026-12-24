<?php
/**
 * Exercise the optional WooCommerce adapter on a disposable shop.
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_commerce( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function fixture_edition( int $book, string $source, string $format ): string {
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.' . $format;
	assert_commerce( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed the edition.' );
	Import\save_edition( $book, array( 'digest' => $digest, 'format' => $format, 'metadata' => Import\edition_inspector( $format )::inspect( $path ) ) );
	return $digest;
}

function commerce_refuses( callable $operation, string $code ): void {
	try {
		$operation();
	} catch ( Import\Epub_Error $error ) {
		assert_commerce( $code === $error->getMessage(), 'Unexpected refusal: ' . $error->getMessage() );
		return;
	}
	throw new RuntimeException( 'Missing refusal: ' . $code );
}

function fixture_order( int $product ): WC_Order {
	wp_set_current_user( 0 );
	wc_load_cart();
	WC()->cart->empty_cart();
	assert_commerce( (bool) WC()->cart->add_to_cart( $product ), 'Native cart rejected the product.' );
	WC()->cart->calculate_totals();
	WC()->checkout()->check_cart_items();
	assert_commerce( 0 === wc_notice_count( 'error' ), 'Native checkout rejected the cart.' );
	$id = WC()->checkout()->create_order(
		array(
			'billing_first_name' => 'Synthetic',
			'billing_last_name'  => 'Reader',
			'billing_email'      => 'synthetic-reader@example.invalid',
			'billing_country'    => 'LU',
			'billing_city'       => 'Luxembourg',
			'billing_postcode'   => '1234',
			'payment_method'     => '',
		)
	);
	$order = is_int( $id ) ? wc_get_order( $id ) : false;
	assert_commerce( $order instanceof WC_Order && $order->has_status( 'pending' ) && ! $order->get_downloadable_items(), 'The checkout did not create an unpaid test order.' );
	return $order;
}

$fixtures = getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
assert_commerce( is_string( $fixtures ) && is_file( $fixtures . '/reflowable.epub' ), 'Synthetic fixtures are required.' );
assert_commerce( version_compare( WC_VERSION, '11.4.1', '=' ), 'Unexpected WooCommerce version.' );
$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $sent, array $mail ) use ( &$mails ): bool {
		$mails[] = $mail;
		return true;
	},
	10,
	2
);

$step = getenv( 'PUBLILEAF_COMMERCE_STEP' );
if ( 'checkout-pages' === $step ) {
	$fixture = get_option( 'publileaf_commerce_fixture' );
	$product = (int) get_post_meta( $fixture['book'], Commerce\CURRENT_PRODUCT_META, true );
	assert_commerce( $product > 0, 'No published bundle for checkout.' );
	update_option( 'woocommerce_coming_soon', 'no' );
	update_option( 'woocommerce_enable_guest_checkout', 'yes' );
	update_option( 'woocommerce_default_country', 'LU' );
	update_option( 'woocommerce_cheque_settings', array( 'enabled' => 'yes', 'title' => 'Synthetic offline payment' ) );
	$pages = array(
		'product'        => $product,
		'block_cart'     => (int) getenv( 'PUBLILEAF_BLOCK_CART' ),
		'block_checkout' => (int) getenv( 'PUBLILEAF_BLOCK_CHECKOUT' ),
	);
	assert_commerce( has_block( 'woocommerce/cart', $pages['block_cart'] ) && has_block( 'woocommerce/checkout', $pages['block_checkout'] ), 'Expected the default WooCommerce cart and checkout blocks.' );
	foreach ( array(
		'classic_cart'     => '[woocommerce_cart]',
		'classic_checkout' => '[woocommerce_checkout]',
	) as $key => $content ) {
		$id = wp_insert_post( array( 'post_title' => 'Synthetic ' . $key, 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $content ), true );
		assert_commerce( is_int( $id ), 'Could not create checkout fixture pages.' );
		$pages[ $key ] = $id;
	}
	echo wp_json_encode( $pages );
	return;
}
if ( 'checkout-paid' === $step ) {
	$fixture  = get_option( 'publileaf_commerce_fixture' );
	$expected = (int) get_post_meta( $fixture['book'], Commerce\CURRENT_PRODUCT_META, true );
	$order    = wc_get_order( wc_get_order_id_by_order_key( getenv( 'PUBLILEAF_CHECKOUT_ORDER_KEY' ) ?: '' ) );
	assert_commerce( $order instanceof WC_Order && $order->has_status( 'on-hold' ) && 'cheque' === $order->get_payment_method(), 'Checkout did not create an unpaid offline order.' );
	assert_commerce( ! $order->get_downloadable_items(), 'The unpaid checkout exposed download permissions.' );
	$items = array_values( $order->get_items() );
	assert_commerce( 1 === count( $items ) && $expected === $items[0]->get_product_id(), 'Checkout did not order the format bundle.' );
	$product = wc_get_product( $expected );
	$release = Commerce\release_files( $product->get_meta( Commerce\RELEASE_META ) );
	$urls    = array( 'unpaid' => add_query_arg(
		array( 'download_file' => $expected, 'order' => $order->get_order_key(), 'email' => $order->get_billing_email(), 'key' => array_key_first( $release ) ),
		home_url( '/' )
	) );
	if ( 'yes' === getenv( 'PUBLILEAF_CHECKOUT_MARK_PAID' ) ) {
		assert_commerce( $order->payment_complete(), 'Simulated offline payment failed.' );
		foreach ( $order->get_downloadable_items() as $item ) {
			$urls[ pathinfo( $item['file']['file'], PATHINFO_EXTENSION ) ] = $item['download_url'];
		}
		assert_commerce( count( $urls ) === count( $release ) + 1, 'Expected one native permission for each bundle format.' );
	}
	echo wp_json_encode( $urls );
	return;
}
if ( 'consent' === $step ) {
	$order = wc_get_order( wc_get_order_id_by_order_key( getenv( 'PUBLILEAF_CHECKOUT_ORDER_KEY' ) ?: '' ) );
	assert_commerce( $order instanceof WC_Order && Commerce\consent_given( $order ), 'The order does not record the consent.' );
	$email         = WC()->mailer()->emails['WC_Email_Customer_On_Hold_Order'];
	$email->object = $order;
	$noted         = Commerce\noted_consent( $order );
	assert_commerce( Commerce\consent_label() === $noted['text'] && Commerce\consent_confirmation() === $noted['note'] && abs( time() - strtotime( $noted['time'] ) ) < HOUR_IN_SECONDS, 'The order does not keep the wording and the time.' );
	$reworded = static fn( string $text, string $source ): string => str_starts_with( $source, 'You expressly agreed' ) ? 'Synthetic new wording' : $text;
	add_filter( 'gettext_publileaf', $reworded, 10, 2 );
	$mail = $email->get_content_html();
	assert_commerce( str_contains( $mail, $noted['note'] ) && ! str_contains( $mail, 'Synthetic new wording' ), 'The order email does not repeat what the buyer agreed to.' );
	remove_filter( 'gettext_publileaf', $reworded );
	// An order from before 1.3.0 keeps no wording. Not saved.
	$early = wc_get_order( $order->get_id() );
	$early->delete_meta_data( Commerce\CONSENT_TEXT_META );
	$email->object = $early;
	$mail          = $email->get_content_html() . $email->get_content_plain();
	assert_commerce( str_contains( $mail, __( 'You asked for the download to start immediately and confirmed that you lose your right of withdrawal once it starts.', 'publileaf' ) ) && ! str_contains( $mail, Commerce\consent_label() ), 'The email of an earlier order changes its wording.' );
	// WooCommerce prints the box of the Block checkout by itself, on the order screen and to the buyer.
	$service = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
	$fields  = $service->get_order_additional_fields_with_values( $early, 'order', 'other', 'view' );
	assert_commerce( ( '1' === (string) $early->get_meta( Commerce\CONSENT_BLOCK_META ) ) === isset( $fields[ Commerce\CONSENT_FIELD ] ), 'The box of the Block checkout is not registered.' );
	assert_commerce( ! isset( $service->filter_fields_for_order_confirmation( $fields )[ Commerce\CONSENT_FIELD ] ), 'The buyer reads the new wording on an earlier order.' );
	assert_commerce( ! isset( apply_filters( 'woocommerce_admin_shipping_fields', $fields, $early, 'view' )[ Commerce\CONSENT_FIELD ] ), 'The order screen shows the new wording on an earlier order.' );
	// The section goes only if it held nothing but the box. The filter runs as for the block of WooCommerce.
	$section = static function ( array $fields, string $inside ) use ( $service ): bool {
		$service->filter_fields_for_order_confirmation( $fields, array( 'caller' => 'AdditionalFields::render_content' ) );
		$html = '<div><h2>Synthetic heading</h2>' . $inside . '</div>';
		$left = apply_filters( 'render_block_woocommerce/order-confirmation-additional-fields-wrapper', $html, array(), null );
		assert_commerce( in_array( $left, array( '', $html ), true ), 'The section of the order confirmation was changed.' );
		return '' !== $left;
	};
	$box     = array(
		Commerce\CONSENT_FIELD => array(
			'id'                         => Commerce\CONSENT_FIELD,
			'show_in_order_confirmation' => true,
		),
	);
	assert_commerce( ! $section( $box, '<dl> </dl>' ), 'An empty heading stays on the order confirmation.' );
	assert_commerce( $section( array(), '' ), 'The section of an order without the consent was removed.' );
	foreach ( array( '<p>Synthetic note</p>', '<table><tr><td></td></tr></table>', '<img src="x.png">', '<dl><dt>A</dt><dd>B</dd></dl>', '<h3>Another heading</h3>' ) as $inside ) {
		assert_commerce( $section( $box, $inside ) && $section( array(), $inside ), 'What another plugin adds to the order confirmation was removed.' );
	}
	include_once WC_ABSPATH . 'includes/class-wc-privacy-exporters.php';
	$export = WC_Privacy_Exporters::order_data_exporter( $order->get_billing_email(), 1 );
	$rows   = array();
	foreach ( $export['data'] as $item ) {
		if ( 'order-' . $order->get_id() === $item['item_id'] ) {
			$rows = wp_list_pluck( $item['data'], 'value', 'name' );
		}
	}
	$stored = (string) $order->get_meta( Commerce\CONSENT_META );
	$said   = $rows[ __( 'PubliLeaf download consent', 'publileaf' ) ] ?? '';
	$words  = sprintf( __( 'Consented to the immediate download on %s.', 'publileaf' ), wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), strtotime( $stored ? $stored : $noted['time'] ) ) ) . ' ' . $noted['text'];
	assert_commerce( $said === $words, 'The export of personal data does not hold the consent.' );
	return;
}
if ( 'consent-label' === $step ) {
	$fields = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class )->get_additional_fields();
	$label  = $fields['publileaf/digital-consent']['label'] ?? '';
	assert_commerce( str_starts_with( $label, 'Ech stëmmen' ), 'The Block checkout label ignores the public PubliLeaf language.' );
	return;
}
if ( 'admin-access' === $step ) {
	// A creator has no editorial rights, so WooCommerce treats the account like a customer's.
	$cookies = array();
	$users   = array();
	$before  = get_current_user_id();
	foreach ( array( 'creator' => 'publileaf_creator', 'customer' => 'customer' ) as $name => $role ) {
		$user = wp_insert_user( array( 'user_login' => 'synthetic-' . $name, 'user_pass' => wp_generate_password(), 'user_email' => 'synthetic-' . $name . '@example.invalid', 'role' => $role ) );
		assert_commerce( is_int( $user ), 'Could not create the synthetic ' . $name . '.' );
		$users[ $name ]   = $user;
		$expires          = time() + HOUR_IN_SECONDS;
		$token            = WP_Session_Tokens::get_instance( $user )->create( $expires );
		$cookies[ $name ] = AUTH_COOKIE . '=' . wp_generate_auth_cookie( $user, $expires, 'auth', $token )
			. '; ' . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $user, $expires, 'logged_in', $token );
	}
	// PubliLeaf only lifts WooCommerce's own default. A block that another plugin sets stays.
	wp_set_current_user( $users['creator'] );
	foreach ( array( 'woocommerce_prevent_admin_access', 'woocommerce_disable_admin_bar' ) as $filter ) {
		assert_commerce( false === apply_filters( $filter, true ), "$filter still shuts out a creator." );
		add_filter( $filter, '__return_true', 5 );
		assert_commerce( true === apply_filters( $filter, false ), "$filter overrules the block of another plugin." );
		remove_filter( $filter, '__return_true', 5 );
	}
	wp_set_current_user( $before );
	$cookies['account'] = wc_get_page_permalink( 'myaccount' );
	// The site owner reads the suggested privacy text under Settings, Privacy.
	$expires          = time() + HOUR_IN_SECONDS;
	$token            = WP_Session_Tokens::get_instance( $before )->create( $expires );
	$cookies['owner'] = AUTH_COOKIE . '=' . wp_generate_auth_cookie( $before, $expires, 'auth', $token )
		. '; ' . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $before, $expires, 'logged_in', $token );
	$cookies['policy'] = esc_html__( 'When an account that created books is deleted, the books stay on this website with their files and everything published about them, even if the content of the account is deleted with it. Ask us if you want them removed.', 'publileaf' );
	echo wp_json_encode( $cookies );
	return;
}
if ( 'sale-form' === $step ) {
	// A book whose approval noted no file, and a signed-in seller for its form.
	$book   = Catalogue\save_draft( 0, 'Private sell form fixture' );
	$digest = fixture_edition( $book, $fixtures . '/reflowable.epub', 'epub' );
	assert_commerce( Catalogue\approve_listing( $book, 'Sell form edition', 'Fictional creator', 'Synthetic summary' ), 'Could not approve the sell form book.' );
	delete_post_meta( $book, Catalogue\REVIEWED_FILES_META );
	$user    = get_current_user_id();
	$expires = time() + HOUR_IN_SECONDS;
	$token   = WP_Session_Tokens::get_instance( $user )->create( $expires );
	echo wp_json_encode(
		array(
			'book'   => $book,
			'digest' => $digest,
			'cookie' => AUTH_COOKIE . '=' . wp_generate_auth_cookie( $user, $expires, 'auth', $token )
				. '; ' . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $user, $expires, 'logged_in', $token ),
		)
	);
	return;
}
if ( 'plain-product' === $step ) {
	$plain = new WC_Product_Simple();
	$plain->set_name( 'Synthetic plain item' );
	$plain->set_regular_price( '1.00' );
	$plain->set_virtual( true );
	$plain->set_status( 'publish' );
	echo (int) $plain->save();
	return;
}
if ( 'copy-mark' === $step ) {
	// With the mark switched on for a product, each paid copy carries the code of its order.
	$seller  = get_current_user_id();
	$fixture = get_option( 'publileaf_commerce_fixture' );
	$book    = $fixture['book'];
	$product = (int) get_post_meta( $book, Commerce\CURRENT_PRODUCT_META, true );
	$set     = static function ( array $settings ) use ( $seller, $book, $product ): WC_Product {
		wp_set_current_user( $seller );
		Commerce\save_sale_settings( $book, $product, $settings );
		return wc_get_product( $product );
	};
	$urls    = static function ( WC_Order $order ): array {
		$found = array();
		foreach ( wc_get_order( $order->get_id() )->get_downloadable_items() as $item ) {
			$found[ pathinfo( $item['file']['file'], PATHINFO_EXTENSION ) ] = $item['download_url'];
		}
		return $found;
	};

	$before = fixture_order( $product );
	assert_commerce( $before->payment_complete() && '' === Commerce\copy_code( $before ), 'An order was marked with marking off.' );

	// An empty field keeps what the product has.
	$expiry = wc_get_product( $product )->get_download_expiry();
	$saved  = $set( array( 'limit' => '4', 'expiry' => '', 'mark' => true ) );
	assert_commerce( 'publish' === $saved->get_status() && 4 === $saved->get_download_limit() && $expiry === $saved->get_download_expiry() && Commerce\marks_copies( $saved ), 'Sale settings were not saved.' );
	assert_commerce( Commerce\has_sale_settings( $saved, array( 'limit' => '4', 'expiry' => (string) $expiry, 'mark' => true ) ) && ! Commerce\has_sale_settings( $saved, array() ), 'A difference in the sale settings goes unnoticed.' );
	$order = fixture_order( $product );
	assert_commerce( '' === Commerce\copy_code( $order ), 'An unpaid order already has a code.' );
	$mails = array();
	assert_commerce( $order->payment_complete(), 'Test payment could not complete.' );
	$code = Commerce\copy_code( $order );
	assert_commerce( 1 === preg_match( '/\A[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}\z/', $code ), 'A paid order has no copy code.' );
	assert_commerce( (bool) array_filter( $mails, static fn( array $mail ): bool => str_contains( $mail['message'], $code ) ), 'No order email names the code.' );
	Commerce\note_order_copy( $order->get_id() );
	assert_commerce( $code === Commerce\copy_code( $order ), 'The code of an order changed.' );
	foreach ( $order->get_downloadable_items() as $item ) {
		assert_commerce( 4 === (int) $item['downloads_remaining'] && ! empty( $item['access_expires'] ), 'The order did not get the limits of the product.' );
	}

	// Switching the mark off changes nothing for this order and leaves new orders unmarked.
	$set( array( 'mark' => false ) );
	Commerce\note_order_copy( $order->get_id() );
	$after = fixture_order( $product );
	assert_commerce( $after->payment_complete() && '' === Commerce\copy_code( $after ), 'An order was marked after marking was switched off.' );

	$search = wc_get_orders( array( 's' => $code, 'limit' => -1, 'return' => 'ids' ) );
	$search = $search ?: wc_order_search( $code );
	assert_commerce( array( $order->get_id() ) === array_map( 'intval', array_values( $search ) ), 'The shop cannot find an order by its code.' );
	if ( Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$search = wc_get_orders( array( 's' => $code, 'search_filter' => Commerce\COPY_SEARCH_FILTER, 'limit' => -1, 'return' => 'ids' ) );
		assert_commerce( array( $order->get_id() ) === array_map( 'intval', array_values( $search ) ), 'The search for a copy code finds another result.' );
	}
	$export = apply_filters( 'woocommerce_privacy_export_order_personal_data', array(), wc_get_order( $order->get_id() ) );
	assert_commerce( in_array( $code, array_column( $export, 'value' ), true ), 'The data export lacks the copy code.' );
	ob_start();
	Commerce\copy_mark_admin_note( wc_get_order( $order->get_id() ) );
	assert_commerce( str_contains( (string) ob_get_clean(), $code ), 'The order screen lacks the copy code.' );

	// A copy that cannot be made sends no file at all.
	$set( array( 'mark' => true ) );
	$broken = fixture_order( $product );
	assert_commerce( $broken->payment_complete(), 'Test payment could not complete.' );
	$broken = wc_get_order( $broken->get_id() );
	$broken->update_meta_data( Commerce\COPY_CODE_META, 'not a code' );
	$broken->save();
	update_option( 'publileaf_commerce_broken_order', $broken->get_id() );

	// A used up download: no copy is written, and the shop answers as it always does.
	$spent = fixture_order( $product );
	assert_commerce( $spent->payment_complete(), 'Test payment could not complete.' );
	foreach ( WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $spent->get_id() ) ) as $permission ) {
		$permission->set_downloads_remaining( 0 );
		$permission->save();
	}
	// A bought file with two downloads, for requests that arrive together.
	$set( array( 'limit' => '2' ) );
	$raced = fixture_order( $product );
	assert_commerce( $raced->payment_complete(), 'Test payment could not complete.' );
	// The same for a file that is sent as it is.
	$set( array( 'limit' => '2', 'mark' => false ) );
	$plain = fixture_order( $product );
	assert_commerce( $plain->payment_complete(), 'Test payment could not complete.' );
	$set( array( 'limit' => '4', 'mark' => true ) );
	// The lock that orders such requests is given back once the shop counted, before it sends.
	global $wpdb;
	assert_commerce( Commerce\lock_download( 999999 ), 'A download could not be locked.' );
	apply_filters( 'woocommerce_file_download_method', 'force', $product, '' );
	assert_commerce( '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', Commerce\download_lock_name( 999999 ) ) ), 'The download stays locked while it is sent.' );
	// With the name switched on as well, the owner page names the buyer and the cart says so before.
	$item  = array( 'data' => $set( array( 'name' => true ) ) );
	$named = fixture_order( $product );
	$named->set_billing_first_name( 'Synthetic' );
	$named->set_billing_last_name( 'Reader & <Friend>' );
	$named->save();
	// The checkout noted on the line that the name was announced; a line without that note gets none.
	$silent = fixture_order( $product );
	foreach ( $silent->get_items() as $line ) {
		$line->delete_meta_data( Commerce\NAME_ANNOUNCED_META );
		$line->save();
	}
	assert_commerce( $silent->payment_complete(), 'Test payment could not complete.' );
	assert_commerce( 'yes' === ( wc_get_order( $silent->get_id() )->get_meta( Commerce\COPY_PRODUCTS_META )[ $product ] ?? '' ), 'A name is shown that was never announced.' );
	assert_commerce( $named->payment_complete(), 'Test payment could not complete.' );
	assert_commerce( 'name' === ( wc_get_order( $named->get_id() )->get_meta( Commerce\COPY_PRODUCTS_META )[ $product ] ?? '' ), 'The checkout did not note the announced name.' );
	assert_commerce( 1 === count( Commerce\copy_mark_cart_note( array(), $item ) ), 'The cart does not announce the name.' );
	// The steps that follow expect the files as they are.
	$item = array( 'data' => $set( array( 'mark' => false, 'name' => false ) ) );
	assert_commerce( array() === Commerce\copy_mark_cart_note( array(), $item ), 'The cart announces a name that is not shown.' );

	echo wp_json_encode(
		array(
			'code'     => $code,
			'named'    => $urls( $named )['epub'],
			'raced'    => $urls( $raced )['cbz'],
			'plain'    => $urls( $plain )['epub'],
			'unmarked' => $urls( $before )['epub'],
			'broken'   => $urls( $broken )['cbz'],
			// WooCommerce no longer lists a used up download, so its address is put together here.
			'spent'    => str_replace( 'order=' . $broken->get_order_key(), 'order=' . $spent->get_order_key(), $urls( $broken )['cbz'] ),
		) + $urls( $order )
	);
	return;
}
if ( 'copy-failure' === $step ) {
	$notes = wc_get_order_notes( array( 'order_id' => get_option( 'publileaf_commerce_broken_order' ) ) );
	$notes = array_filter( $notes, static fn( $note ): bool => str_contains( $note->content, 'marked copy' ) || str_contains( $note->content, 'gekennzeichnetes Exemplar' ) );
	assert_commerce( 1 === count( $notes ), 'The shop was not told exactly once about the failed copy.' );
	return;
}
if ( 'paid' === $step ) {
	$fixture = get_option( 'publileaf_commerce_fixture' );
	$order   = wc_get_order( $fixture['id'] );
	assert_commerce( $order->payment_complete(), 'Test payment could not complete.' );
	$items = $order->get_downloadable_items();
	assert_commerce( 1 === count( $items ) && isset( $items[0]['download_url'] ), 'Expected native WooCommerce download URL.' );
	echo $items[0]['download_url'];
	return;
}
if ( 'replace' === $step ) {
	$fixture = get_option( 'publileaf_commerce_fixture' );
	$book    = $fixture['book'];
	$next    = fixture_edition( $book, $fixtures . '/comic.cbz', 'cbz' );
	$assets  = array( 'epub' => $fixture['digest'] );
	$approve = static fn(): bool => Catalogue\approve_listing( $book, 'Synthetic catalogue edition', 'Fictional creator', 'Synthetic shop summary' );
	commerce_refuses( static fn() => Commerce\save_product( $book, $next, false ), 'file_unchecked' );
	assert_commerce( $approve(), 'Could not approve the replaced file.' );
	if ( Import\Pdf_Process::available() ) {
		$assets['pdf'] = fixture_edition( $book, $fixtures . '/book.pdf', 'pdf' );
		assert_commerce( $approve(), 'Could not approve the PDF.' );
		Import\restore_previous_edition( $book, $assets['pdf'], $next );
	}
	commerce_refuses( static fn() => Commerce\save_product( $book, $next, false, array( 'cbz' => $next ) ), 'release_invalid' );
	$other = Catalogue\save_draft( 0, 'Unrelated private book for verification' );
	assert_commerce( is_int( $other ), 'Could not create unrelated book.' );
	$foreign = fixture_edition( $other, $fixtures . '/no-cover.epub', 'epub' );
	commerce_refuses( static fn() => Commerce\save_product( $book, $next, false, array( 'epub' => $foreign ) ), 'release_invalid' );
	$id = Commerce\save_product( $book, $next, false, $assets );
	assert_commerce( $id !== $fixture['product'] && $id === Commerce\save_product( $book, $next, false, array_reverse( $assets, true ) ), 'Replacement changed or duplicated an existing release.' );
	Import\restore_previous_edition( $book, $next, $fixture['digest'] );
	$alternate = array( 'cbz' => $next ) + array_diff_key( $assets, array( 'epub' => true ) );
	assert_commerce( $id === Commerce\save_product( $book, $fixture['digest'], false, $alternate ), 'Selecting the same files from another primary edition duplicated the product.' );
	Import\restore_previous_edition( $book, $fixture['digest'], $next );
	$latest = wc_get_product( $id );
	$older  = wc_get_product( $fixture['product'] );
	assert_commerce( count( $assets ) + 1 === count( $latest->get_downloads() ), 'Wrong set of formats in product.' );
	assert_commerce( 'draft' === $latest->get_status() && array_column( Commerce\release_files( $older->get_meta( Commerce\RELEASE_META ) ), 'digest' ) === array( $fixture['digest'] ), 'Replacement changed the previous entitlement.' );
	$latest->set_regular_price( '5.25' );
	$latest->set_download_limit( 3 );
	$latest->set_download_expiry( 30 );
	$latest->save();
	Commerce\save_product( $book, $next, true, array(), $id );
	assert_commerce( str_contains( Commerce\purchase_markup( $book ), esc_url( $latest->get_permalink() ) ), 'Public purchase action still points at previous release.' );
	$merchant = get_current_user_id();
	$order    = fixture_order( $id );
	$customer = wc_create_new_customer( 'synthetic-account-' . $order->get_id() . '@example.invalid', 'synthetic-' . $order->get_id(), wp_generate_password() );
	assert_commerce( is_int( $customer ), 'Could not create the synthetic customer.' );
	$order->set_customer_id( $customer );
	$order->set_billing_email( get_userdata( $customer )->user_email );
	$order->save();
	$mails = array();
	assert_commerce( $order->payment_complete(), 'Bundle test payment could not complete.' );
	// The links under test are the ones the buyer receives by email; the shell fetches each and compares bytes.
	$release = Commerce\release_files( wc_get_product( $id )->get_meta( Commerce\RELEASE_META ) );
	$body    = implode( '', array_column( array_filter( $mails, static fn( array $mail ): bool => $mail['to'] === $order->get_billing_email() ), 'message' ) );
	preg_match_all( '/href="([^"]*download_file=[^"]*)"/', $body, $links );
	$files = array();
	foreach ( $links[1] as $link ) {
		$link = html_entity_decode( $link, ENT_QUOTES );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		assert_commerce( (string) $id === $query['download_file'] && $order->get_order_key() === $query['order'] && isset( $release[ $query['key'] ] ), 'The order email links to another download.' );
		$files[ $release[ $query['key'] ]['format'] ] = $link;
	}
	assert_commerce( count( $files ) === count( $release ), 'The order email lacks a download link for a format.' );

	$expected = array_keys( $release );
	$history  = array();
	foreach ( wc_get_customer_available_downloads( $customer ) as $entry ) {
		assert_commerce( $order->get_id() === (int) $entry['order_id'] && $id === (int) $entry['product_id'], 'The account history lists a foreign download.' );
		$history[] = $entry['download_id'];
	}
	sort( $expected );
	sort( $history );
	assert_commerce( $expected === $history, 'The account download history is incomplete.' );

	// Repeated order events must not reset entitlements or create products.
	$store       = WC_Data_Store::load( 'customer-download' );
	$used        = $store->get_downloads( array( 'order_id' => $order->get_id() ) )[0];
	$used->set_downloads_remaining( 2 );
	$used->save();
	$permissions = static fn(): array => array_map(
		static fn( $permission ): array => array( $permission->get_id(), $permission->get_download_id(), $permission->get_downloads_remaining(), (string) $permission->get_access_expires() ),
		$store->get_downloads( array( 'order_id' => $order->get_id(), 'orderby' => 'permission_id', 'order' => 'ASC' ) )
	);
	$products    = static fn(): array => get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID' ) );
	$granted     = $permissions();
	$existing    = $products();
	assert_commerce( count( $release ) === count( $granted ), 'Expected one native permission for each bundle format.' );
	$order->payment_complete();
	do_action( 'woocommerce_order_status_processing', $order->get_id() );
	do_action( 'woocommerce_order_status_completed', $order->get_id() );
	assert_commerce( $granted === $permissions(), 'Repeated order events changed the download permissions.' );
	assert_commerce( $existing === $products(), 'Repeated order events changed the set of products.' );
	wp_set_current_user( $merchant );
	assert_commerce( $id === Commerce\save_product( $book, $next, false, $assets ), 'Saving after the order events chose another product.' );
	echo wp_json_encode( $files );
	return;
}
if ( in_array( $step, array( 'expired', 'cancelled', 'refunded' ), true ) ) {
	$fixture = get_option( 'publileaf_commerce_fixture' );
	$order   = wc_create_order();
	assert_commerce( $order instanceof WC_Order, 'Could not create the negative order fixture.' );
	$order->set_billing_email( 'synthetic-negative@example.invalid' );
	$order->add_product( wc_get_product( $fixture['product'] ), 1 );
	$order->calculate_totals();
	assert_commerce( $order->payment_complete(), 'Test payment could not complete.' );
	$items = $order->get_downloadable_items();
	assert_commerce( 1 === count( $items ), 'Negative case lacks initial permissions.' );
	if ( 'expired' === $step ) {
		$permissions = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) );
		assert_commerce( 1 === count( $permissions ), 'Expected one native permission.' );
		$permissions[0]->set_access_expires( time() - 172800 );
		$permissions[0]->save();
	} else {
		assert_commerce( $order->update_status( $step ), 'Order status fixture did not update.' );
	}
	echo $items[0]['download_url'];
	return;
}

$declared = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_features_for_plugin( 'publileaf/publileaf.php' );
assert_commerce( ! array_diff( array( 'custom_order_tables', 'cart_checkout_blocks' ), $declared['compatible'] ), 'WooCommerce compatibility is not declared.' );

$hpos = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
assert_commerce( $hpos === \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'Wrong order storage mode.' );
$book = Catalogue\save_draft( 0, 'Private commerce fixture' );
assert_commerce( is_int( $book ), 'Could not create the draft.' );
$digest = fixture_edition( $book, $fixtures . '/reflowable.epub', 'epub' );
assert_commerce( Catalogue\approve_listing( $book, 'Synthetic catalogue edition', 'Fictional creator', 'Synthetic shop summary' ), 'Could not approve catalogue fields.' );

$register = wc_get_container()->get( Register::class );
$register->set_mode( Register::MODE_ENABLED );
update_option( 'woocommerce_file_download_method', 'redirect' );
commerce_refuses( static fn() => Commerce\save_product( $book, $digest, false ), 'force_downloads_required' );
assert_commerce( 'attention' === \PubliLeaf\Admin\store_check()[0], 'Setup misses the wrong download method.' );
update_option( 'woocommerce_file_download_method', 'force' );
if ( ! $register->is_valid_path( Import\edition_directory( $book ) . '/' . $digest . '.epub' ) ) {
	commerce_refuses( static fn() => Commerce\save_product( $book, $digest, false ), 'directory_unapproved' );
	$register->add_approved_directory( Storage\verified_directory() );
}
assert_commerce( 'ready' === \PubliLeaf\Admin\store_check()[0], 'Setup does not accept the configured shop.' );
$id      = Commerce\save_product( $book, $digest, false );
$product = wc_get_product( $id );
assert_commerce( $product && $product->is_type( 'simple' ) && $product->is_virtual() && $product->is_downloadable(), 'Wrong product flags.' );
assert_commerce( 'draft' === $product->get_status() && '' === Commerce\purchase_markup( $book ) && '' === Commerce\shop_price( $book ), 'Draft exposed publicly.' );
assert_commerce( 1 === count( $product->get_downloads() ) && $id === Commerce\save_product( $book, $digest, false ), 'Draft creation is not idempotent.' );
assert_commerce( 5 === $product->get_download_limit() && 365 === $product->get_download_expiry(), 'A new book product lacks the default limits.' );
assert_commerce( 5 === Commerce\copy_number( '', 5 ) && 5 === Commerce\copy_number( '-2', 5 ) && 0 === Commerce\copy_number( '0', 5 ) && 3650 === Commerce\copy_number( '999999', 5 ), 'Limit input is not checked.' );
$unlimited = wc_get_product( $id );
Commerce\apply_sale_settings( $unlimited, array( 'limit' => '0', 'expiry' => '7', 'mark' => true ) );
assert_commerce( -1 === $unlimited->get_download_limit() && 7 === $unlimited->get_download_expiry() && Commerce\marks_copies( $unlimited ), 'Chosen limits or mark are not applied.' );
assert_commerce( ! Commerce\marks_copies( $product ), 'A new book product marks copies without being asked to.' );

// R08: the request dies while WooCommerce is still writing the product; the same action again completes it.
$count_products = static fn() => count( get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
$die_at         = static fn( string $written ): array => array(
	'add_post_meta',
	static function ( $object_id, $key ) use ( $written ) {
		if ( $written === $key ) {
			throw new RuntimeException( 'injected' );
		}
	},
);
$failures       = array(
	'before the link is written'     => $die_at( Commerce\RELEASE_META ),
	'between the writes of the link' => $die_at( Commerce\RELEASE_DIGEST_META ),
	'after the post row'        => array( 'save_post_product', static fn() => throw new RuntimeException( 'injected' ) ),
	'while writing downloads'   => array(
		'added_post_meta',
		static function ( $meta_id, $object_id, $key ) {
			if ( '_downloadable_files' === $key ) {
				throw new RuntimeException( 'injected' );
			}
		},
	),
	'after the product is done' => array( 'woocommerce_new_product', static fn() => throw new RuntimeException( 'injected' ) ),
);
foreach ( $failures as $moment => list( $hook, $failure ) ) {
	$partial = Catalogue\save_draft( 0, 'Private retry fixture' );
	$retry_digest = fixture_edition( $partial, $fixtures . '/reflowable.epub', 'epub' );
	Catalogue\approve_listing( $partial, 'Retry edition [gallery]', 'Fictional creator', 'Synthetic retry summary [gallery ids="1"] &#91;gallery&#93; &#38;#91;gallery&amp#93;' );
	$before       = $count_products();
	add_action( $hook, $failure, 10, 3 );
	try {
		Commerce\save_product( $partial, $retry_digest, false );
		throw new LogicException( 'The injected failure did not happen.' );
	} catch ( RuntimeException $error ) {
		assert_commerce( 'injected' === $error->getMessage(), 'Unexpected failure: ' . $error->getMessage() );
	}
	remove_action( $hook, $failure, 10 );
	$retried = wc_get_product( Commerce\save_product( $partial, $retry_digest, false ) );
	assert_commerce( $count_products() === $before + 1, "A retry after a failure {$moment} left a second product." );
	assert_commerce( 'draft' === $retried->get_status() && $retried->is_virtual() && $retried->is_downloadable() && 1 === count( $retried->get_downloads() ), "The product is incomplete after a failure {$moment}." );
	Commerce\checked_downloads( $retried, $retried->get_meta( Commerce\RELEASE_META ), true );
	$copied = $retried->get_name() . $retried->get_short_description() . current( $retried->get_downloads() )->get_name();
	// Editing a product decodes character references, also more than once.
	$decoded = $copied;
	do {
		$before  = $decoded;
		$decoded = html_entity_decode( $before, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	} while ( $decoded !== $before );
	assert_commerce( ! str_contains( $decoded, '[' ) && str_contains( $copied, '(gallery)' ), 'Text of the book can run as a shortcode in the shop.' );
	assert_commerce( metadata_exists( 'post', $retried->get_id(), '_product_version' ) && has_term( 'simple', 'product_type', $retried->get_id() ), "WooCommerce did not finish the product after a failure {$moment}." );
}
// A finished draft whose file a person removed is not an interrupted one: it is refused and keeps its texts.
$retried->set_downloads( array() );
$retried->set_name( 'Merchant title' );
$retried->save();
commerce_refuses( static fn() => Commerce\save_product( $partial, $retry_digest, false ), 'release_invalid' );
assert_commerce( 'Merchant title' === wc_get_product( $retried->get_id() )->get_name(), 'An edited draft was rewritten.' );
// A file that replaced the approved one is not sold without a word.
$swapped = Catalogue\save_draft( 0, 'Private replaced fixture' );
$approve = static fn(): bool => Catalogue\approve_listing( $swapped, 'Replaced edition', 'Fictional creator', 'Synthetic summary' );
fixture_edition( $swapped, $fixtures . '/reflowable.epub', 'epub' );
assert_commerce( $approve(), 'Could not approve the first file.' );
$second = fixture_edition( $swapped, $fixtures . '/no-cover.epub', 'epub' );
commerce_refuses( static fn() => Commerce\save_product( $swapped, $second, false ), 'file_unchecked' );
$sold = wc_get_product( Commerce\save_product( $swapped, $second, false, array(), 0, true ) );
assert_commerce( Commerce\release_marked( Commerce\ACCEPTED_META, $sold->get_id(), $sold->get_meta( Commerce\RELEASE_META ) ), 'The decision to sell an unchecked file was not kept.' );
$sold->set_regular_price( '2.00' );
$sold->save();
assert_commerce( $sold->get_id() === Commerce\save_product( $swapped, $second, true, array(), $sold->get_id() ), 'Publishing asked a second time.' );
// An approval from before files were noted asks too, until the entry is approved again.
delete_post_meta( $swapped, Catalogue\REVIEWED_FILES_META );
$third = fixture_edition( $swapped, $fixtures . '/fixed-layout.epub', 'epub' );
commerce_refuses( static fn() => Commerce\save_product( $swapped, $third, false ), 'file_unchecked' );
assert_commerce( $approve(), 'Could not approve the third file.' );
$checked = wc_get_product( Commerce\save_product( $swapped, $third, false ) );
assert_commerce( ! Commerce\release_marked( Commerce\ACCEPTED_META, $checked->get_id(), $checked->get_meta( Commerce\RELEASE_META ) ), 'A checked file was marked as accepted unchecked.' );
$checked->set_regular_price( '2.00' );
$checked->save();
// Withdrawing the entry withdraws what was checked; a draft product then asks before it goes on sale.
Catalogue\withdraw_listing( $swapped );
fixture_edition( $swapped, $fixtures . '/reflowable.epub', 'epub' );
assert_commerce( $approve(), 'Could not approve again.' );
Import\restore_previous_edition( $swapped, hash_file( 'sha256', $fixtures . '/reflowable.epub' ), $third );
commerce_refuses( static fn() => Commerce\save_product( $swapped, $third, true, array(), $checked->get_id() ), 'file_unchecked' );
assert_commerce( $checked->get_id() === Commerce\save_product( $swapped, $third, true, array(), $checked->get_id(), true ), 'The confirmed product was not published.' );
assert_commerce( $checked->get_id() === Commerce\save_product( $swapped, $third, true, array(), $checked->get_id() ), 'A product on sale asked again.' );
// A draft whose file nobody checked also stays a draft when WooCommerce itself publishes it.
$direct  = Catalogue\save_draft( 0, 'Private direct publishing fixture' );
$approve = static fn(): bool => Catalogue\approve_listing( $direct, 'Direct edition', 'Fictional creator', 'Synthetic summary' );
$current = fixture_edition( $direct, $fixtures . '/reflowable.epub', 'epub' );
assert_commerce( $approve(), 'Could not approve the file of the direct product.' );
$held = wc_get_product( Commerce\save_product( $direct, $current, false ) );
$held->set_regular_price( '2.00' );
$held->save();
// As for an approval from before files were noted.
delete_post_meta( $direct, Catalogue\REVIEWED_FILES_META );
$publish = static function () use ( $held ): string {
	$product = wc_get_product( $held->get_id() );
	$product->set_status( 'publish' );
	$product->save();
	return (string) get_post_status( $held->get_id() );
};
assert_commerce( 'draft' === $publish(), 'WooCommerce published a file that nobody checked.' );
ob_start();
Commerce\render_held_product();
assert_commerce( str_contains( ob_get_clean(), 'data-publileaf-hint="held"' ), 'Nothing says why the product stayed a draft.' );
wp_update_post( array( 'ID' => $held->get_id(), 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), 'edit_date' => true ) );
assert_commerce( 'draft' === get_post_status( $held->get_id() ), 'A file that nobody checked was scheduled.' );
wp_update_post( array( 'ID' => $held->get_id(), 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ), 'edit_date' => true ) );
assert_commerce( $approve() && 'publish' === $publish(), 'The approved file could not be published in WooCommerce.' );
// What has been on sale goes back without a question.
$product_off = wc_get_product( $held->get_id() );
$product_off->set_status( 'draft' );
$product_off->save();
delete_post_meta( $direct, Catalogue\REVIEWED_FILES_META );
assert_commerce( 'publish' === $publish(), 'A product that had been on sale could not go back.' );
delete_transient( Commerce\held_product_key() );
// What the shop manager can write on a product lifts no check; only what the book notes counts.
$forged  = Catalogue\save_draft( 0, 'Private forged note fixture' );
$current = fixture_edition( $forged, $fixtures . '/reflowable.epub', 'epub' );
assert_commerce( Catalogue\approve_listing( $forged, 'Forged edition', 'Fictional creator', 'Synthetic summary' ), 'Could not approve the forged fixture.' );
$target = wc_get_product( Commerce\save_product( $forged, $current, false ) );
$target->set_regular_price( '2.00' );
$target->save();
delete_post_meta( $forged, Catalogue\REVIEWED_FILES_META );
// This step runs once for each way of storing orders, so the login names the book.
$manager = wp_insert_user( array( 'user_login' => 'synthetic-manager-' . $forged, 'user_pass' => wp_generate_password(), 'user_email' => 'synthetic-manager-' . $forged . '@example.invalid', 'role' => 'shop_manager' ) );
assert_commerce( is_int( $manager ), 'Could not create the synthetic shop manager.' );
$before  = get_current_user_id();
// A second book holds the same file, checked.
$other = Catalogue\save_draft( 0, 'Private checked fixture' );
assert_commerce( fixture_edition( $other, $fixtures . '/reflowable.epub', 'epub' ) === $current && Catalogue\approve_listing( $other, 'Checked edition', 'Fictional creator', 'Synthetic summary' ), 'Could not approve the second book.' );
wp_set_current_user( $manager );
$rest = static function ( array $body ) use ( $target ): void {
	$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $target->get_id() );
	$request->set_body_params( $body );
	assert_commerce( 200 === rest_do_request( $request )->get_status(), 'The shop manager could not edit the product.' );
};
$record = $target->get_meta( Commerce\RELEASE_META );
$rest(
	array(
		'meta_data' => array(
			array(
				'key'   => Catalogue\OFF_SALE_META,
				'value' => 1,
			),
			array(
				'key'   => Commerce\RELEASE_META,
				'value' => array( 'accepted' => true ) + $record,
			),
		),
	)
);
assert_commerce( metadata_exists( 'post', $target->get_id(), Catalogue\OFF_SALE_META ) && ! empty( get_post_meta( $target->get_id(), Commerce\RELEASE_META, true )['accepted'] ), 'The forged notes were not written, so this checks nothing.' );
$rest( array( 'status' => 'publish' ) );
assert_commerce( 'draft' === get_post_status( $target->get_id() ), 'Notes written over REST lifted the file check.' );
// Nor does taking the record away, publishing, and putting it back.
$rest(
	array(
		'meta_data' => array(
			array(
				'key'   => Commerce\RELEASE_META,
				'value' => null,
			),
		),
	)
);
assert_commerce( ! metadata_exists( 'post', $target->get_id(), Commerce\RELEASE_META ), 'The record was not removed, so this checks nothing.' );
$rest( array( 'status' => 'publish' ) );
assert_commerce( 'draft' === get_post_status( $target->get_id() ), 'A product without its record could be published.' );
ob_start();
Commerce\render_held_product();
$said = sprintf( __( 'The product “%s” stays a draft, because it no longer matches the book file it was made for, and PubliLeaf cannot sell it like this. Move it to the trash and make a new one from the book in PubliLeaf.', 'publileaf' ), get_the_title( $target->get_id() ) );
assert_commerce( str_contains( ob_get_clean(), esc_html( $said ) ), 'The notice does not say that the product was changed.' );
$rest(
	array(
		'meta_data' => array(
			array(
				'key'   => Commerce\RELEASE_META,
				'value' => array( 'book' => $other ) + $record,
			),
		),
	)
);
$rest( array( 'status' => 'publish' ) );
assert_commerce( 'draft' === get_post_status( $target->get_id() ), 'A product that names the file of another book could be published.' );
$rest(
	array(
		'meta_data' => array(
			array(
				'key'   => Commerce\RELEASE_META,
				'value' => array( 'accepted' => true ) + $record,
			),
		),
	)
);
wp_set_current_user( $before );
commerce_refuses( static fn() => Commerce\save_product( $forged, $current, true, array(), $target->get_id() ), 'file_unchecked' );
// Earlier releases noted both on the product. They are carried over once, for sales PubliLeaf made.
delete_option( Commerce\MARKS_RECORDED_OPTION );
Commerce\record_existing_marks();
assert_commerce( get_option( Commerce\MARKS_RECORDED_OPTION ) && Commerce\release_marked( Commerce\ACCEPTED_META, $target->get_id(), $record ) && Commerce\release_marked( Commerce\LISTED_META, $target->get_id(), $record ), 'The notes of an earlier release were lost.' );
$rest_status = static function () use ( $target ): string {
	$product = wc_get_product( $target->get_id() );
	$product->set_status( 'publish' );
	$product->save();
	return (string) get_post_status( $target->get_id() );
};
assert_commerce( 'publish' === $rest_status(), 'A product from an earlier release could not go back on sale.' );
// A product that the recording of sales left out keeps its notes too, for when it is recorded by hand.
delete_post_meta( $forged, Commerce\SALE_META . $target->get_id() );
delete_post_meta( $forged, Commerce\LISTED_META . $target->get_id() );
delete_option( Commerce\MARKS_RECORDED_OPTION );
Commerce\record_existing_marks();
assert_commerce( Commerce\release_marked( Commerce\LISTED_META, $target->get_id(), $record ), 'A product without a sale proof lost its notes.' );
// Such a product is not published without its record either.
$left = get_option( Commerce\SALES_LEFT_OPTION );
update_option(
	Commerce\SALES_LEFT_OPTION,
	array(
		$target->get_id() => array(
			'release' => Commerce\release_fingerprint( $record ),
			'seller'  => true,
		),
	),
	false
);
$off = wc_get_product( $target->get_id() );
$off->set_status( 'draft' );
$off->save();
delete_post_meta( $target->get_id(), Commerce\RELEASE_META );
assert_commerce( 'draft' === $rest_status(), 'A left out product without its record could be published.' );
update_post_meta( $target->get_id(), Commerce\RELEASE_META, $record );
assert_commerce( 'publish' === $rest_status(), 'A left out product with its record could not go back on sale.' );
update_option( Commerce\SALES_LEFT_OPTION, $left, false );
Commerce\record_sale( $forged, $target->get_id(), Commerce\release_files( $record ) );
// A copy keeps the decision to sell the file, as before.
include_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
$copy = ( new WC_Admin_Duplicate_Product() )->product_duplicate( wc_get_product( $sold->get_id() ) );
assert_commerce( Commerce\release_marked( Commerce\ACCEPTED_META, $copy->get_id(), $copy->get_meta( Commerce\RELEASE_META ) ), 'A copy lost the decision to sell its file.' );
$copy->delete( true );
delete_transient( Commerce\held_product_key() );

commerce_refuses( static fn() => Commerce\save_product( $book, $digest, true ), 'product_not_ready' );
$product->set_regular_price( '4.25' );
$product->set_download_limit( 2 );
$product->set_description( 'Merchant-managed description.' );
$product->save();
assert_commerce( $id === Commerce\save_product( $book, $digest, true ), 'Could not publish the linked product.' );
$product = wc_get_product( $id );
assert_commerce( 'Merchant-managed description.' === $product->get_description(), 'Publishing overwrote merchant data.' );
assert_commerce( str_contains( Commerce\purchase_markup( $book ), 'publileaf-book-purchase' ), 'Published product is unavailable in catalogue.' );
$price = Commerce\shop_price( $book );
assert_commerce( str_contains( $price, wc_format_localized_price( '4.25' ) ) && wp_strip_all_tags( $price ) === $price, 'The library cannot name the shop price: ' . $price );

$release     = $product->get_meta( Commerce\RELEASE_META );
$download_id = array_key_first( Commerce\release_files( $release ) );
if ( ! $hpos ) {
	// Represent a previously saved 0.1.0-alpha.16 single-file release.
	$legacy = array( 'book' => $book, 'filename' => $release['filename'], 'download' => $download_id ) + $release['files'][ $download_id ];
	$product->update_meta_data( Commerce\RELEASE_META, $legacy );
	$product->save();
}
$order = fixture_order( $id );
$url = add_query_arg(
	array(
		'download_file' => $id,
		'order'         => $order->get_order_key(),
		'email'         => $order->get_billing_email(),
		'key'           => $download_id,
	),
	home_url( '/' )
);
$page_id = wp_insert_post(
	array(
		'post_title'   => 'Synthetic shop listing',
		'post_status'  => 'publish',
		'post_content' => '[publileaf_book id="' . $book . '"]',
	),
	true
);
assert_commerce( is_int( $page_id ), 'Could not create the synthetic catalogue page.' );
update_option( 'publileaf_commerce_fixture', array( 'id' => $order->get_id(), 'book' => $book, 'product' => $id, 'digest' => $digest, 'pending' => $url, 'page' => $page_id ) );
echo $url;
