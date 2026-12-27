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
// Literal paths still work when brackets in the filename make glob miss the files.
$bracketed = dirname( $file ) . '/publileaf-cover-[synthetic].jpg';
touch( $bracketed );
touch( $bracketed . '.webp' );
$bracketed_size = substr( $bracketed, 0, -4 ) . '-300x400.jpg';
touch( $bracketed_size );
Commerce\delete_cover_files( $bracketed );
assert_display( ! file_exists( $bracketed ) && ! file_exists( $bracketed . '.webp' ) && ! file_exists( $bracketed_size ), 'Literal cover paths depend on glob matching.' );
// Upload roots with brackets are literal too, including the year/month directories.
$scan_root = dirname( $file ) . '/synthetic[uploads]';
assert_display( wp_mkdir_p( $scan_root . '/2026/12' ), 'Could not create the synthetic uploads tree.' );
$scan_name  = 'publileaf-cover-' . $book . '-' . str_repeat( 'a', 16 );
$scan_files = array( $scan_root . '/' . $scan_name . '.jpg', $scan_root . '/2026/12/' . $scan_name . '-300x400.webp' );
array_map( 'touch', $scan_files );
$scan_dir = static function ( array $uploads ) use ( $scan_root ): array {
	$uploads['basedir'] = $scan_root;
	return $uploads;
};
add_filter( 'upload_dir', $scan_dir );
assert_display( ! array_diff( $scan_files, Commerce\cover_copy_paths( $book ) ), 'Cover scans missed literal upload roots or year/month directories.' );
Commerce\delete_unlisted_cover_files( $book );
remove_filter( 'upload_dir', $scan_dir );
assert_display( ! array_filter( $scan_files, 'file_exists' ), 'Cleanup missed files in literal upload directories.' );
rmdir( $scan_root . '/2026/12' );
rmdir( $scan_root . '/2026' );
rmdir( $scan_root );
assert_display( ! Commerce\cover_copies( $book ) && ! $fresh( $id )->get_image_id(), 'A withdrawn cover stays in the shop.' );
Catalogue\approve_cover( $book, Import\edition( $book )['digest'], 'Fictional cover' );
assert_display( (int) $fresh( $id )->get_image_id() > 0, 'A new approval does not show.' );
// Approval withdrawal while locked is deferred, deduplicated and retried after release.
$copy = (int) $fresh( $id )->get_image_id();
$lock = 'publileaf_cover_lock_' . $book;
$held = time() . ':synthetic-busy-cleanup';
wp_clear_scheduled_hook( 'publileaf_cover_cleanup_pending' );
delete_option( Commerce\COVER_CLEANUP_PENDING_OPTION );
assert_display( add_option( $lock, $held, '', false ), 'Could not hold the approval cleanup lock.' );
$before = time();
Catalogue\withdraw_cover( $book );
Commerce\drop_cover_copies( $book );
$pending = json_decode( get_option( Commerce\COVER_CLEANUP_PENDING_OPTION, '[]' ), true );
$when    = wp_next_scheduled( 'publileaf_cover_cleanup_pending' );
assert_display( get_post( $copy ) && array( $book ) === $pending && $when >= $before + 125 && $when <= time() + 125, 'Busy approval cleanup was lost, duplicated or scheduled too early.' );
assert_display( 0 === Commerce\cover_attachment( $book ), 'A cached copy shows after approval withdrawal.' );
// WP-Cron removes a single event before invoking its callback.
wp_clear_scheduled_hook( 'publileaf_cover_cleanup_pending' );
do_action( 'publileaf_cover_cleanup_pending' );
assert_display( get_post( $copy ) && wp_next_scheduled( 'publileaf_cover_cleanup_pending' ), 'A retry lost a still busy book.' );
Commerce\release_cover_lock( $lock, $held );
wp_clear_scheduled_hook( 'publileaf_cover_cleanup_pending' );
Commerce\drop_cover_copies_pending();
assert_display( ! get_post( $copy ) && ! Commerce\cover_copies( $book ) && false === get_option( Commerce\COVER_CLEANUP_PENDING_OPTION ) && ! wp_next_scheduled( 'publileaf_cover_cleanup_pending' ), 'Deferred cleanup did not finish, or scheduled itself forever.' );
Catalogue\approve_cover( $book, Import\edition( $book )['digest'], 'Fictional cover' );

// Changes between the final approval check and lock release must not leave a public copy.
foreach ( array( 'withdraw', 'switch', 'replace', 'uncached-switch' ) as $change ) {
	Commerce\drop_cover_copies( $book );
	$late_file   = '';
	$at_release  = null;
	$at_release  = static function ( string $sql ) use ( $book, $lock, $change, &$late_file, &$at_release ): string {
		global $wpdb;
		if ( str_starts_with( $sql, "DELETE FROM {$wpdb->options} WHERE option_name =" ) && str_contains( $sql, "'$lock'" ) ) {
			remove_filter( 'query', $at_release );
			$late_file = (string) get_attached_file( Commerce\cover_copies( $book )[0] );
			if ( 'uncached-switch' === $change ) {
				// Simulate another request, leaving this request's autoloaded option cache unchanged.
				$wpdb->update( $wpdb->options, array( 'option_value' => '0' ), array( 'option_name' => Commerce\PRODUCT_COVER_OPTION ) );
			} elseif ( 'switch' === $change ) {
				update_option( Commerce\PRODUCT_COVER_OPTION, false );
			} elseif ( 'replace' === $change ) {
				Catalogue\approve_cover( $book, Import\edition( $book )['digest'], 'Synthetic changed approval' );
			} else {
				Catalogue\withdraw_cover( $book );
			}
		}
		return $sql;
	};
	add_filter( 'query', $at_release );
	$late_copy = Commerce\cover_attachment( $book );
	remove_filter( 'query', $at_release );
	assert_display( '' !== $late_file && 0 === $late_copy && ! file_exists( $late_file ) && ! Commerce\cover_copies( $book ), 'A late ' . $change . ' left a copy or returned its deleted attachment.' );
	wp_clear_scheduled_hook( 'publileaf_cover_cleanup_pending' );
	Commerce\drop_cover_copies_pending();
	update_option( Commerce\PRODUCT_COVER_OPTION, true );
	Catalogue\approve_cover( $book, Import\edition( $book )['digest'], 'Fictional cover' );
}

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

// Cleanup must leave a running upload alone, even before its attachment exists.
$running_copy = (int) $fresh( $id )->get_image_id();
$folder       = dirname( (string) get_attached_file( $running_copy ) );
$half_file    = "$folder/publileaf-cover-$book-" . str_repeat( 'c', 16 ) . '.jpg';
$other_file   = "$folder/publileaf-cover-$other-" . str_repeat( 'd', 16 ) . '.jpg';
$other_lock   = 'publileaf_cover_lock_' . $other;
$other_token  = time() . ':synthetic-running-owner';
touch( $half_file );
touch( $other_file );
assert_display( add_option( $lock, time(), '', false ) && add_option( $other_lock, $other_token, '', false ), 'Could not hold the cleanup locks.' );
Commerce\drop_cover_copies( $book );
assert_display( is_file( $half_file ) && get_post( $running_copy ), 'Cleanup deleted an upload or attachment while its book was locked.' );
Commerce\drop_all_cover_copies();
assert_display( is_file( $half_file ) && is_file( $other_file ) && get_post( $running_copy ), 'Global cleanup bypassed a book lock.' );
assert_display( ! wp_next_scheduled( 'publileaf_cover_cleanup_pending' ) && false === get_option( Commerce\COVER_CLEANUP_PENDING_OPTION ), 'Deactivation left or scheduled deferred cleanup.' );
assert_display( $other_token === get_option( $other_lock ), 'A failed lock acquisition replaced the running owner.' );
delete_option( $other_lock );
Commerce\drop_all_cover_copies();
assert_display( ! file_exists( $other_file ) && is_file( $half_file ) && get_post( $running_copy ), 'Global cleanup did not handle each book lock separately.' );
delete_option( $lock );
Commerce\drop_cover_copies( $book );
assert_display( ! file_exists( $half_file ) && ! get_post( $running_copy ) && false === get_option( $lock ), 'Unlocked cleanup did not finish or release its lock.' );

// A stale takeover uploads a new run's name even when an earlier upload is still present.
$old_file = '';
$new_file = '';
$overlap  = null;
$overlap  = static function ( int $attachment ) use ( $book, $lock, &$old_file, &$new_file, &$overlap ): void {
	if ( (int) get_post_meta( $attachment, Commerce\COVER_COPY_META, true ) !== $book ) {
		return;
	}
	remove_action( 'add_attachment', $overlap );
	$old_file = (string) get_attached_file( $attachment );
	update_option( $lock, ( time() - HOUR_IN_SECONDS ) . ':synthetic-overlap', false );
	// Keep the first upload in place to ensure WordPress cannot simply reuse its filename.
	$keep = static fn() => false;
	add_filter( 'pre_delete_attachment', $keep );
	$successor = Commerce\cover_attachment( $book );
	remove_filter( 'pre_delete_attachment', $keep );
	$new_file = (string) get_attached_file( $successor );
	assert_display( $successor && $old_file !== $new_file && preg_replace( '/-[^-]+\.jpg$/', '', $old_file ) === preg_replace( '/-[^-]+\.jpg$/', '', $new_file ), 'A takeover did not use a unique run suffix for the same source.' );
	wp_delete_attachment( $attachment, true );
};
add_action( 'add_attachment', $overlap );
$old_copy = Commerce\cover_attachment( $book );
remove_action( 'add_attachment', $overlap );
assert_display( 0 === $old_copy && ! file_exists( $old_file ) && is_file( $new_file ) && 1 === count( Commerce\cover_copies( $book ) ), 'The first run deleted its successor\'s file during end cleanup.' );
Commerce\drop_cover_copies( $book );

// A stale token is compared in full; releasing an old owner must keep its successor's lock.
$stale_token = ( time() - HOUR_IN_SECONDS ) . ':synthetic-stale-owner';
$new_token   = '';
update_option( $lock, $stale_token, false );
assert_display( Commerce\take_over_stale_lock( $lock, $new_token ) && $new_token !== $stale_token && $new_token === get_option( $lock ), 'A stale owner token was not taken over.' );
$contender = '';
assert_display( ! Commerce\take_over_stale_lock( $lock, $contender ) && $new_token === get_option( $lock ), 'A fresh owner token was taken over.' );
delete_option( $lock );
$successor = time() . ':synthetic-successor';
$replace   = static function ( int $attachment ) use ( $book, $lock, $successor ): void {
	global $wpdb;
	if ( (int) get_post_meta( $attachment, Commerce\COVER_COPY_META, true ) === $book ) {
		// Another process changes the row without clearing this request's local option cache.
		assert_display( (bool) $wpdb->update( $wpdb->options, array( 'option_value' => $successor ), array( 'option_name' => $lock ) ), 'Could not simulate a successor owner.' );
	}
};
add_action( 'add_attachment', $replace );
$copy = Commerce\cover_attachment( $book );
remove_action( 'add_attachment', $replace );
assert_display( $copy && $successor === get_option( $lock ), 'Cover creation released a successor owner\'s lock.' );
delete_option( $lock );
add_action( 'delete_attachment', $replace );
Commerce\drop_cover_copies( $book );
remove_action( 'delete_attachment', $replace );
assert_display( ! get_post( $copy ) && $successor === get_option( $lock ), 'Cover cleanup released a successor owner\'s lock.' );
delete_option( $lock );
assert_display( (int) $fresh( $id )->get_image_id() > 0, 'No copy follows a lock takeover.' );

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
// An ordinary media upload with a cover-copy filename owns its original and derived files.
$media_upload = wp_upload_bits( 'publileaf-cover-' . $book . '-' . str_repeat( 'e', 16 ) . '.jpg', null, (string) file_get_contents( $listed ) );
assert_display( empty( $media_upload['error'] ), 'Could not upload the synthetic media JPEG.' );
$media_file = $media_upload['file'];
$media_id   = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/jpeg',
		'post_title'     => 'Synthetic user cover upload',
		'post_status'    => 'inherit',
	),
	$media_file
);
assert_display( $media_id > 0 && ! get_post_meta( $media_id, Commerce\COVER_COPY_META, true ), 'Could not create an ordinary media attachment.' );
$media_stem  = substr( $media_file, 0, -4 );
$media_sizes = array( $media_stem . '-300x400.jpg', $media_file . '.webp', $media_stem . '-e123456789.jpg', $media_stem . '-1.png' );
array_map( 'touch', $media_sizes );
wp_update_attachment_metadata(
	$media_id,
	array(
		'file'           => get_post_meta( $media_id, '_wp_attached_file', true ),
		'sizes'          => array(
			'thumbnail' => array( 'file' => wp_basename( $media_sizes[0] ) ),
			'webp'      => array( 'file' => wp_basename( $media_sizes[1] ) ),
		),
		'original_image' => wp_basename( $media_sizes[3] ),
	)
);
update_post_meta( $media_id, '_wp_attachment_backup_sizes', array( 'full-orig' => array( 'file' => wp_basename( $media_sizes[2] ) ) ) );
Commerce\delete_unlisted_cover_files( 0 );
Commerce\delete_cover_files( $media_file );
assert_display( is_file( $media_file ) && count( array_filter( $media_sizes, 'file_exists' ) ) === count( $media_sizes ), 'Cleanup deleted files belonging to an ordinary media attachment.' );
assert_display( (bool) wp_delete_attachment( $media_id, true ), 'Could not remove the synthetic media attachment.' );
// Recreate every file left by an interrupted deletion, now without a media owner.
array_map( 'touch', array_merge( array( $media_file ), $media_sizes ) );
Commerce\delete_unlisted_cover_files( 0 );
assert_display( ! file_exists( $media_file ) && ! array_filter( $media_sizes, 'file_exists' ), 'Unowned media files were not cleaned up.' );
// MIME type, duplicate/edit suffixes and non-inherit statuses do not weaken ownership.
foreach ( array( 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf' ) as $extension => $mime ) {
	$owned = "$folder/publileaf-cover-$book-" . str_repeat( 'f', 16 ) . '-e123456789-1.' . $extension;
	touch( $owned );
	$owner = wp_insert_attachment( array( 'post_mime_type' => $mime, 'post_status' => 'private', 'post_title' => 'Synthetic protected media' ), $owned );
	assert_display( $owner > 0, 'Could not create the synthetic ' . $extension . ' attachment.' );
	Commerce\delete_unlisted_cover_files( 0 );
	Commerce\delete_cover_files( $owned );
	assert_display( is_file( $owned ), 'Cleanup deleted an owned ' . $extension . ' file.' );
	wp_delete_attachment( $owner, true );
}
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
