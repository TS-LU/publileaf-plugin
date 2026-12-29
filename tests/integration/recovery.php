<?php
/**
 * Seed and describe a disposable site for the update and restore checks.
 *
 * The seeding step only uses functions that already exist in the released
 * pilot, so the same data can be created before an update.
 */

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Embeds;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

function assert_recovery( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

function recovery_file( int $book, string $source, string $format ): string {
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.' . $format;
	assert_recovery( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed a private file.' );
	return $digest;
}

function recovery_select( int $book, string $digest, string $format ): void {
	$path = Import\edition_directory( $book ) . '/' . $digest . '.' . $format;
	Import\save_edition( $book, array( 'digest' => $digest, 'format' => $format, 'metadata' => Import\edition_inspector( $format )::inspect( $path ) ) );
}

function recovery_book( string $title, string $source, string $format ): array {
	$book = Catalogue\save_draft( 0, $title );
	assert_recovery( is_int( $book ), 'Could not create a draft.' );
	$digest = recovery_file( $book, $source, $format );
	recovery_select( $book, $digest, $format );
	Import\generate_sample( $book, $digest, array( 1, 2 ) );
	return array( $book, $digest );
}

function recovery_publish( int $book, string $digest, string $title ): void {
	$sample = Import\read_sample( $book, Import\edition( $book ) );
	Catalogue\approve_sample( $book, $digest, hash( 'sha256', Catalogue\sample_snapshot( $sample ) ) );
	assert_recovery( Catalogue\approve_listing( $book, $title, 'Fictional creator', 'Synthetic summary' ), 'Could not approve the listing.' );
	Catalogue\approve_cover( $book, $digest, 'Synthetic cover', 1 );
}

function recovery_seed( string $fixtures ): void {
	$history = null;

	list( $text, $text_digest ) = recovery_book( 'Recovery text draft', $fixtures . '/reflowable.epub', 'epub' );
	// An earlier immutable master and a second sales format stay in the same book.
	$history = recovery_file( $text, $fixtures . '/no-cover.epub', 'epub' );
	$comic   = recovery_file( $text, $fixtures . '/comic.cbz', 'cbz' );
	recovery_publish( $text, $text_digest, 'Recovery text edition' );

	list( $pages, $pages_digest ) = recovery_book( 'Recovery comic draft', $fixtures . '/comic.cbz', 'cbz' );
	recovery_publish( $pages, $pages_digest, 'Recovery comic edition' );

	list( $hidden ) = recovery_book( 'Recovery unpublished draft', $fixtures . '/fixed-layout.epub', 'epub' );

	$register = wc_get_container()->get( Register::class );
	$register->set_mode( Register::MODE_ENABLED );
	$register->add_approved_directory( Storage\verified_directory() );
	update_option( 'woocommerce_file_download_method', 'force' );
	update_option( 'woocommerce_coming_soon', 'no' );

	// Only the main file was looked at before the approval; the pilot ignores the two further values.
	$product = Commerce\save_product( $text, $text_digest, false, array( 'cbz' => $comic ), 0, true );
	$object  = wc_get_product( $product );
	$object->set_regular_price( '4.25' );
	$object->save();
	Commerce\save_product( $text, $text_digest, true, array(), $product );
	$draft_product = Commerce\save_product( $pages, $pages_digest, false );

	$customer = wc_create_new_customer( 'synthetic-recovery@example.invalid', 'synthetic-recovery', wp_generate_password() );
	assert_recovery( is_int( $customer ), 'Could not create the synthetic customer.' );
	$order = wc_create_order( array( 'customer_id' => $customer ) );
	$order->set_billing_email( 'synthetic-recovery@example.invalid' );
	$order->add_product( wc_get_product( $product ), 1 );
	$order->calculate_totals();
	assert_recovery( $order->payment_complete(), 'Test payment could not complete.' );

	$template = Embeds\create_snippet( 'Recovery template', Embeds\snippet_config( array( 'type' => 'book', 'book_id' => $text ) ) );
	assert_recovery( is_int( $template ), 'Could not create the template.' );
	$record = Embeds\snippet_record( $template );
	assert_recovery( Embeds\update_snippet( $template, $record, array( 'active' => $record['draft'] ) ), 'Could not activate the template.' );

	$page = wp_insert_post(
		array(
			'post_title'   => 'Recovery catalogue',
			'post_status'  => 'publish',
			'post_type'    => 'page',
			'post_content' => "[publileaf_catalogue]\n[publileaf_snippet id=\"$template\"]",
		),
		true
	);
	assert_recovery( is_int( $page ), 'Could not create the catalogue page.' );

	update_option(
		'publileaf_recovery_fixture',
		array(
			'text'          => $text,
			'pages'         => $pages,
			'hidden'        => $hidden,
			'history'       => $history,
			'comic'         => $comic,
			'product'       => $product,
			'draft_product' => $draft_product,
			'order'         => $order->get_id(),
			'page'          => $page,
			'template'      => $template,
		)
	);
}

/**
 * Everything that has to survive, without host paths, so two hosts can be compared.
 */
function recovery_fingerprint(): array {
	$state = array( 'books' => array(), 'files' => array(), 'products' => array(), 'orders' => array(), 'roles' => array(), 'templates' => array() );

	foreach ( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $book ) {
		$meta = array();
		foreach ( get_post_meta( $book->ID ) as $key => $values ) {
			// The proof of a sale is added by the update itself; the downloads are checked over HTTP.
			if ( str_starts_with( $key, '_publileaf_' ) && ! str_starts_with( $key, '_publileaf_sale_' ) ) {
				$meta[ $key ] = array_map( 'maybe_unserialize', $values );
			}
		}
		ksort( $meta );
		$history = array_keys( Import\edition_history( $book->ID ) );
		sort( $history );
		$state['books'][ $book->ID ] = array(
			'title'          => $book->post_title,
			'status'         => $book->post_status,
			'author'         => get_userdata( $book->post_author )->user_login,
			'meta'           => $meta,
			'history'        => $history,
			'private_sample' => hash( 'sha256', wp_json_encode( Import\read_sample( $book->ID, Import\edition( $book->ID ) ) ) ),
			'public_sample'  => hash( 'sha256', wp_json_encode( Catalogue\approved_sample( $book->ID ) ) ),
			'public_cover'   => null !== Catalogue\public_cover( $book->ID ),
		);
	}

	$root  = realpath( PUBLILEAF_PRIVATE_DIR );
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
	foreach ( $items as $item ) {
		if ( str_ends_with( $item->getFilename(), '.lock' ) ) {
			continue;
		}
		$name = substr( $item->getPathname(), strlen( $root ) + 1 );
		// Page images, smaller covers and the lazily-migrated public index are derived
		// files; they can be regenerated at any time and are excluded from the state check.
		if ( $item->isFile() && ! $item->isLink() && 0600 === ( $item->getPerms() & 0777 )
			&& ( preg_match( '#\Asite-\d+-book-\d+/[a-f0-9]{64}(\.sample-\d+(-\d+)?|(\.[a-f0-9]{64})?\.cover-\d+)\.jpg\z#', $name )
				|| preg_match( '#\Asite-\d+-book-\d+/[a-f0-9]{64}\.public-index\.json\z#', $name ) ) ) {
			continue;
		}
		$state['files'][ $name ] = array( sprintf( '%o', $item->getPerms() & 0777 ), $item->isDir() ? 'directory' : hash_file( 'sha256', $item->getPathname() ) );
	}
	ksort( $state['files'] );

	foreach ( get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => Commerce\RELEASE_META ) ) as $post ) {
		$product   = wc_get_product( $post->ID );
		$downloads = array();
		foreach ( $product->get_downloads() as $id => $download ) {
			$downloads[ $id ] = array( basename( $download->get_file() ), basename( dirname( $download->get_file() ) ) );
		}
		ksort( $downloads );
		$state['products'][ $post->ID ] = array(
			'status'    => $product->get_status(),
			'price'     => $product->get_price(),
			'release'   => $product->get_meta( Commerce\RELEASE_META ),
			'downloads' => $downloads,
		);
	}

	$fixture = get_option( 'publileaf_recovery_fixture' );
	$order   = wc_get_order( $fixture['order'] );
	$granted = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id(), 'orderby' => 'permission_id', 'order' => 'ASC' ) );
	$state['orders'][ $order->get_id() ] = array(
		'status'      => $order->get_status(),
		'permissions' => array_map(
			static fn( $permission ): array => array( $permission->get_download_id(), $permission->get_downloads_remaining(), (string) $permission->get_access_expires() ),
			$granted
		),
	);

	foreach ( array( 'publileaf_creator', 'administrator' ) as $role ) {
		$capabilities = array_keys( array_filter( get_role( $role )?->capabilities ?? array() ) );
		$capabilities = array_values( array_filter( $capabilities, static fn( string $capability ): bool => str_contains( $capability, 'publileaf' ) ) );
		sort( $capabilities );
		$state['roles'][ $role ] = $capabilities;
	}
	$state['templates'][ $fixture['template'] ] = Embeds\snippet_record( $fixture['template'] );

	return $state;
}

$step = getenv( 'PUBLILEAF_RECOVERY_STEP' );
if ( 'seed' === $step ) {
	$fixtures = getenv( 'PUBLILEAF_RECOVERY_FIXTURES' );
	assert_recovery( is_string( $fixtures ) && is_file( $fixtures . '/reflowable.epub' ), 'Synthetic fixtures are required.' );
	recovery_seed( $fixtures );
	return;
}
if ( 'fingerprint' === $step ) {
	echo wp_json_encode( recovery_fingerprint(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR );
	return;
}
if ( 'addresses' === $step ) {
	$fixture   = get_option( 'publileaf_recovery_fixture' );
	$order     = wc_get_order( $fixture['order'] );
	$release   = Commerce\release_files( wc_get_product( $fixture['product'] )->get_meta( Commerce\RELEASE_META ) );
	$addresses = array(
		'catalogue'     => get_permalink( $fixture['page'] ),
		'sample_text'   => Catalogue\reader_url( $fixture['text'] ),
		'sample_pages'  => Catalogue\reader_url( $fixture['pages'] ),
		'sample_hidden' => Catalogue\reader_url( $fixture['hidden'] ),
		'cover'         => add_query_arg( array( 'action' => 'publileaf_cover_image', 'book_id' => $fixture['text'] ), admin_url( 'admin-post.php' ) ),
	);
	foreach ( $release as $id => $file ) {
		$addresses[ $file['format'] ] = add_query_arg(
			array(
				'download_file' => $fixture['product'],
				'order'         => $order->get_order_key(),
				'email'         => rawurlencode( $order->get_billing_email() ),
				'key'           => $id,
			),
			home_url( '/' )
		);
	}
	echo wp_json_encode( $addresses );
	return;
}
if ( 'approve-directory' === $step ) {
	// The merchant's action in WooCommerce > Settings > Products > Approved download directories.
	wc_get_container()->get( Register::class )->add_approved_directory( Storage\verified_directory() );
	return;
}
if ( 'withdraw' === $step ) {
	$fixture = get_option( 'publileaf_recovery_fixture' );
	Catalogue\withdraw_sample( $fixture['text'] );
	Catalogue\withdraw_cover( $fixture['text'] );
	return;
}
if ( 'refund' === $step ) {
	$fixture = get_option( 'publileaf_recovery_fixture' );
	wc_get_order( $fixture['order'] )->update_status( 'refunded' );
	return;
}
WP_CLI::error( 'Unknown recovery step.' );
