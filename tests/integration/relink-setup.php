<?php
/**
 * Point the products at another folder, as after a move. Called by commerce.sh.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Commerce;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Use a disposable local WordPress store.' );
}

if ( 'break' === getenv( 'PUBLILEAF_RELINK_STEP' ) ) {
	if ( array() !== Commerce\stale_products() ) {
		WP_CLI::error( 'A product counts as stale before the move.' );
	}
	$ids   = Commerce\release_products();
	$id    = $ids[0];
	$files = get_post_meta( $id, '_downloadable_files', true );
	// WooCommerce noted a refusal when the product was saved while its folder was not approved. It asks anew for
	// every download, so buyers get the file once the folder is approved, and there is nothing to repair.
	update_post_meta( $id, '_downloadable_files', array_map( static fn( array $file ): array => array( 'enabled' => false ) + $file, $files ) );
	wc_delete_product_transients( $id );
	clean_post_cache( $id );
	if ( ! array_filter( wc_get_product( $id )->get_downloads(), static fn( $file ): bool => $file->get_enabled() ) || array() !== Commerce\stale_products() ) {
		WP_CLI::error( 'Setup warns about a product whose download works.' );
	}
	foreach ( $files as &$file ) {
		$file['file'] = '/earlier-server/' . implode( '/', array_slice( explode( '/', $file['file'] ), -2 ) );
	}
	unset( $file );
	update_post_meta( $id, '_downloadable_files', $files );
	wc_delete_product_transients( $id );
	clean_post_cache( $id );
	if ( array( $id ) !== Commerce\stale_products() ) {
		WP_CLI::error( 'The product with an earlier path is not found.' );
	}
	// A product in the trash sells nothing, so nobody has to repair it.
	wp_trash_post( $id );
	if ( array() !== Commerce\stale_products() ) {
		WP_CLI::error( 'A product in the trash counts as stale.' );
	}
	wp_untrash_post( $id );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );

	// A request that stopped while it put the file in left a product that still waits: the repair passes over it.
	$book = wc_get_product( $id )->get_meta( Commerce\RELEASE_META )['book'];
	$sale = get_post_meta( $book, Commerce\SALE_META . $id, true );
	delete_post_meta( $book, Commerce\SALE_META . $id );
	Commerce\mark_release( Commerce\WAITING_META, $book, $id, array() );
	$offered = Commerce\stale_products();
	delete_post_meta( $book, Commerce\WAITING_META . $id );
	update_post_meta( $book, Commerce\SALE_META . $id, $sale );
	if ( array() !== $offered || array( $id ) !== Commerce\stale_products() ) {
		WP_CLI::error( 'Setup offers to repair a product that waits for its file.' );
	}

	// Stopped by the clock, the repair says that something is left.
	if ( 'more' !== Commerce\relink_stale( 0 ) || array( $id ) !== Commerce\stale_products() ) {
		WP_CLI::error( 'A repair without time does not say that it is not done.' );
	}
	WP_CLI::line( (string) $id );
}
if ( in_array( getenv( 'PUBLILEAF_RELINK_STEP' ), array( 'hide', 'show' ), true ) ) {
	$id     = Commerce\stale_products()[0];
	$record = wc_get_product( $id )->get_meta( Commerce\RELEASE_META );
	foreach ( Commerce\release_files( $record ) as $file ) {
		$path = PubliLeaf\Import\edition_directory( $record['book'] ) . '/' . $file['digest'] . '.' . $file['format'];
		'hide' === getenv( 'PUBLILEAF_RELINK_STEP' ) ? rename( $path, $path . '.away' ) : rename( $path . '.away', $path );
	}
}
if ( 'check' === getenv( 'PUBLILEAF_RELINK_STEP' ) ) {
	WP_CLI::line( count( Commerce\stale_products() ) . ' stale' );
}
