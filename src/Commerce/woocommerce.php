<?php
/**
 * Optional WooCommerce products and immutable, private edition delivery.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Localization;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const RELEASE_META = '_publileaf_release';
const RELEASE_BOOK_META = '_publileaf_release_book';
const RELEASE_DIGEST_META = '_publileaf_release_digest';
const CURRENT_PRODUCT_META = '_publileaf_current_product';
// A book is sold by a product of its own or by one variation of a variable product.
const PRODUCT_TYPES = array( 'product', 'product_variation' );

function available(): bool {
	return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '11.4.1', '>=' )
		&& function_exists( 'wc_get_container' ) && class_exists( Register::class );
}

/**
 * A book's text as the shop gets it. The shop runs shortcodes over it, also after a person has
 * edited the product, and saving a product turns character references into their characters. So the
 * brackets become round ones, and a space breaks up whatever could be read as a reference.
 *
 * @param string $text Title or summary of the book.
 */
function shop_text( string $text ): string {
	return strtr( preg_replace( '/&(?=#|amp|[a-z][a-z0-9]*;)/i', '& ', $text ), '[]', '()' );
}

/**
 * Tell WooCommerce which of its storage and checkout features are covered by the shop tests.
 */
function declare_compatibility(): void {
	if ( class_exists( FeaturesUtil::class ) ) {
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			FeaturesUtil::declare_compatibility( $feature, dirname( __DIR__, 2 ) . '/publileaf.php' );
		}
	}
}

function can_manage(): bool {
	return available() && current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_products' );
}

/**
 * Whether a product has a shape a book can be sold in: a simple product, or a variation of a
 * variable one.
 *
 * @param \WC_Product $product Product.
 */
function sellable_shape( \WC_Product $product ): bool {
	if ( $product->is_type( 'simple' ) ) {
		return true;
	}
	$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : null;
	return $parent instanceof \WC_Product && $parent->is_type( 'variable' );
}

/**
 * The status under which the public can buy a product, or else what it has. A variation counts only
 * while the product it belongs to is published too.
 *
 * @param \WC_Product $product Product.
 */
function shop_status( \WC_Product $product ): string {
	$status = $product->get_status();
	if ( 'publish' === $status && $product->is_type( 'variation' ) ) {
		return (string) get_post_status( $product->get_parent_id() );
	}
	return $status;
}

/**
 * Whether the current user may edit a product. A variation is part of its product.
 *
 * @param int $product_id Product or variation.
 */
function can_edit_product( int $product_id ): bool {
	$parent = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : 0;
	return current_user_can( 'edit_product', $parent ? $parent : $product_id ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
}

/**
 * Where a product is edited in the shop. A variation is edited with its product.
 *
 * @param int $product_id Product or variation.
 */
function edit_link( int $product_id ): string {
	$parent = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : 0;
	return (string) get_edit_post_link( $parent ? $parent : $product_id, 'raw' );
}

/**
 * What a line of an order sells: the variation where there is one.
 *
 * @param \WC_Order_Item_Product $item Line.
 */
function line_product_id( \WC_Order_Item_Product $item ): int {
	return $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
}

function linked_product( int $book_id, string $digest ): ?\WC_Product {
	$ids = get_posts(
		array(
			'post_type'              => PRODUCT_TYPES,
			'post_status'            => array( 'draft', 'pending', 'publish', 'private', 'future' ),
			'posts_per_page'         => 5,
			'fields'                 => 'ids',
			'update_post_term_cache' => false,
			'meta_query'             => array(
				array( 'key' => RELEASE_BOOK_META, 'value' => $book_id ),
				array( 'key' => RELEASE_DIGEST_META, 'value' => $digest ),
			),
		)
	);
	// What was sold before the product got variations is not the product of the file any more.
	$ids = array_values( array_filter( $ids, static fn( $id ): bool => ! sold_before_variations( wc_get_product( $id ) ) ) );
	if ( count( $ids ) > 1 ) {
		throw new Import\Epub_Error( 'product_conflict' );
	}
	$product = $ids ? wc_get_product( $ids[0] ) : false;
	return $product instanceof \WC_Product ? $product : null;
}

/**
 * The draft of a request that died while it was creating this product, or null.
 *
 * WordPress writes the row of a post first and its details one by one after it. The mark is part
 * of the row itself, so it is there whenever the product is. A finished product has the version
 * number that WooCommerce writes near the end.
 *
 * @param string $mark Value of the guid column.
 */
function stopped_product( string $mark ): ?\WC_Product {
	global $wpdb;
	// The answer decides whether a second product is created, so it must not be cached.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$id      = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT posts.ID FROM {$wpdb->posts} AS posts
			LEFT JOIN {$wpdb->postmeta} AS finished ON finished.post_id = posts.ID AND finished.meta_key = '_product_version'
			WHERE posts.guid = %s AND posts.post_type = 'product' AND posts.post_status = 'draft' AND finished.post_id IS NULL
			ORDER BY posts.ID LIMIT 1",
			$mark
		)
	);
	$product = $id ? wc_get_product( $id ) : false;
	return $product instanceof \WC_Product ? $product : null;
}

function release_path( array $record, bool $verify_digest, bool $remembered = false ): string {
	$book_id = $record['book'] ?? null;
	$digest  = $record['digest'] ?? null;
	$format  = $record['format'] ?? null;
	if ( ! is_int( $book_id ) || $book_id < 1 || ! is_string( $digest ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $digest )
		|| ! in_array( $format, array( 'epub', 'cbz', 'pdf' ), true ) ) {
		throw new Import\Epub_Error( 'release_invalid' );
	}
	$path = Import\edition_directory( $book_id ) . '/' . $digest . '.' . $format;
	if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) || realpath( $path ) !== $path
		|| preg_match( '/[?#%\x00-\x1f\x7f]/', $path )
		|| ( $verify_digest && ! Storage\has_checksum( $path, $digest, $remembered ) ) ) {
		throw new Import\Epub_Error( 'release_invalid' );
	}
	$register = wc_get_container()->get( Register::class );
	if ( Register::MODE_ENABLED !== $register->get_mode() || ! $register->is_valid_path( $path ) ) {
		throw new Import\Epub_Error( 'directory_unapproved' );
	}
	return $path;
}

function release_files( array $record ): array {
	$files = $record['files'] ?? null;
	if ( null === $files && isset( $record['download'], $record['format'], $record['digest'] ) && is_string( $record['download'] ) ) {
		$files = array( $record['download'] => array( 'format' => $record['format'], 'digest' => $record['digest'] ) );
	}
	if ( ! is_array( $files ) || ! $files || count( $files ) > 3 ) {
		throw new Import\Epub_Error( 'release_invalid' );
	}
	$formats = array();
	foreach ( $files as $id => $file ) {
		if ( ! is_string( $id ) || ! wp_is_uuid( $id, 4 ) || ! is_array( $file ) || ! isset( $file['format'], $file['digest'] )
			|| ! in_array( $file['format'], array( 'epub', 'cbz', 'pdf' ), true ) || isset( $formats[ $file['format'] ] ) ) {
			throw new Import\Epub_Error( 'release_invalid' );
		}
		$formats[ $file['format'] ] = true;
	}
	return $files;
}

function format_label( array $files ): string {
	$formats = strtoupper( implode( ', ', array_column( $files, 'format' ) ) );
	/* translators: %s: Comma-separated file format names. */
	return sprintf( __( 'Included formats: %s', 'publileaf' ), $formats );
}

function checked_downloads( \WC_Product $product, array $record, bool $verify_digest, ?string $requested_id = null, bool $remembered = false ): array {
	$files     = release_files( $record );
	$downloads = $product->get_downloads();
	// A product that got variations after it was sold serves its earlier buyers, and sells nothing itself.
	$earlier = null !== $requested_id && ( $product->is_type( 'variable' ) || $product->meta_exists( CONVERTED_META ) || orphaned_variation( $product ) );
	if ( ! sale_recorded( $product->get_id(), $record ) || ( ! $earlier && ( ! sellable_shape( $product ) || ! $product->is_virtual() || ! $product->is_downloadable() ) )
		|| ( null === $requested_id && count( $files ) !== count( $downloads ) )
		|| ( null !== $requested_id && ! isset( $files[ $requested_id ] ) ) ) {
		throw new Import\Epub_Error( 'release_invalid' );
	}
	if ( null !== $requested_id ) {
		$files = array( $requested_id => $files[ $requested_id ] );
	}
	$paths = array();
	foreach ( $files as $id => $asset ) {
		$path = release_path( array( 'book' => $record['book'] ?? null ) + $asset, $verify_digest, $remembered );
		$file = $downloads[ $id ] ?? null;
		if ( ! $file || ! $file->get_enabled() || $file->get_file() !== $path ) {
			throw new Import\Epub_Error( 'release_invalid' );
		}
		$paths[ $id ] = $path;
	}
	return $paths;
}

function selected_release( int $book_id, array $edition, array $additional ): array {
	$current = Import\edition_format( $edition );
	$assets  = array( $current => $edition['digest'] );
	if ( $additional ) {
		$inventory = Import\edition_inventory( $book_id );
		foreach ( $additional as $format => $digest ) {
			if ( '' === $digest ) {
				continue;
			}
			if ( $current === $format || ! is_string( $digest ) || $format !== ( $inventory[ $digest ]['format'] ?? null ) ) {
				throw new Import\Epub_Error( 'release_invalid' );
			}
			$assets[ $format ] = $digest;
		}
	}
	ksort( $assets );
	return $assets;
}

/**
 * Every product that sells book files.
 *
 * @return int[]
 */
function release_products(): array {
	return get_posts(
		array(
			'post_type'      => PRODUCT_TYPES,
			'post_status'    => array( 'draft', 'pending', 'publish', 'private', 'future', 'trash' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			// Runs only for the setup screen and for an operator.
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_key'       => RELEASE_META,
		)
	);
}

/**
 * The products whose files are named in another folder than the present one. Reads no book file.
 *
 * @return int[]
 */
function stale_products(): array {
	$folder = Storage\verified_directory();
	if ( null === $folder || ! available() ) {
		return array();
	}
	$folder = trailingslashit( wp_normalize_path( $folder ) );
	$stale  = array();
	$ids    = release_products();
	// One query for all of them instead of loading every product.
	update_meta_cache( 'post', $ids );
	foreach ( $ids as $id ) {
		$record    = get_post_meta( $id, RELEASE_META, true );
		$downloads = get_post_meta( $id, '_downloadable_files', true );
		// What still waits for its file gets the right path with the file.
		if ( ! is_array( $record ) || ! is_array( $downloads ) || 'trash' === get_post_status( $id ) || awaits_file( $id, $record ) ) {
			continue;
		}
		try {
			$files = release_files( $record );
		} catch ( Import\Epub_Error ) {
			continue;
		}
		foreach ( array_intersect_key( $downloads, $files ) as $file ) {
			if ( ! str_starts_with( wp_normalize_path( (string) ( $file['file'] ?? '' ) ), $folder ) ) {
				$stale[] = $id;
				break;
			}
		}
	}
	return $stale;
}

/**
 * Repair the products that stale_products() names, for as long as a web request may take.
 *
 * Only these are read, so the next call goes on where this one stopped.
 *
 * @param int $seconds No further product is begun after this time.
 * @return string 'all', 'more' if time ran out, 'approve' if WooCommerce does not allow the folder, or 'files'.
 */
function relink_stale( int $seconds ): string {
	$end    = microtime( true ) + $seconds;
	$done   = 0;
	$result = 'all';
	foreach ( stale_products() as $id ) {
		if ( microtime( true ) >= $end ) {
			// Without progress, the reason helps more than another try.
			return $done || 'all' === $result ? 'more' : $result;
		}
		try {
			relink_product( $id, false );
			++$done;
		} catch ( \Exception $error ) {
			if ( 'approve' !== $result ) {
				$result = 'directory_unapproved' === $error->getMessage() ? 'approve' : 'files';
			}
		}
	}
	return $result;
}

/**
 * The value that names one choice of files: the digest of a single file, otherwise a checksum of all.
 *
 * @param array $assets Digests by format, from selected_release().
 */
function release_key( array $assets ): string {
	return count( $assets ) > 1 ? hash( 'sha256', wp_json_encode( $assets ) ) : (string) reset( $assets );
}

/**
 * The files of a release and the downloads that deliver them. Reads every file once to check it.
 *
 * @param int    $book_id Book.
 * @param string $title   Title in the names of the downloads.
 * @param array  $assets  Digests by format, from selected_release().
 * @return array{0: array, 1: \WC_Product_Download[]} Files by download ID, and the downloads.
 */
function release_downloads( int $book_id, string $title, array $assets ): array {
	$files     = array();
	$downloads = array();
	foreach ( $assets as $format => $digest ) {
		$id    = wp_generate_uuid4();
		$asset = array(
			'format' => $format,
			'digest' => $digest,
		);
		$file  = new \WC_Product_Download();
		$file->set_id( $id );
		$file->set_name( shop_text( $title ) . ' (' . strtoupper( $format ) . ')' );
		$file->set_file( release_path( array( 'book' => $book_id ) + $asset, true ) );
		$file->check_is_valid( false );
		$downloads[]  = $file;
		$files[ $id ] = $asset;
	}
	return array( $files, $downloads );
}

/**
 * Point the downloads of every book product at this host's private directory.
 *
 * WooCommerce stores absolute file paths, which go stale when a restored or
 * moved site uses another private directory. Download IDs stay, so earlier
 * purchases keep their permissions.
 *
 * @param bool $dry_run Report without saving.
 * @return array<int, string> Product ID to 'current', 'outdated', 'relinked' or a reason code.
 * @throws Import\Epub_Error When WooCommerce cannot be used.
 */
function relink_downloads( bool $dry_run ): array {
	if ( ! available() ) {
		throw new Import\Epub_Error( 'woocommerce_unavailable' );
	}
	$results = array();
	foreach ( release_products() as $id ) {
		try {
			$results[ $id ] = relink_product( $id, $dry_run );
		} catch ( \Exception $error ) {
			$results[ $id ] = $error->getMessage();
		}
	}
	return $results;
}

/**
 * Relink one book product, or leave it untouched.
 *
 * @param int  $id      Product ID.
 * @param bool $dry_run Report without saving.
 * @return string 'current', 'outdated' or 'relinked'.
 * @throws Import\Epub_Error When a file is missing, changed, not approved or not the recorded one.
 */
function relink_product( int $id, bool $dry_run ): string {
	$product = wc_get_product( $id );
	$record  = $product ? $product->get_meta( RELEASE_META ) : null;
	if ( ! is_array( $record ) ) {
		throw new Import\Epub_Error( 'release_invalid' );
	}
	if ( awaits_file( $id, $record ) ) {
		return 'current';
	}
	$downloads = $product->get_downloads();
	$paths     = array();
	$outdated  = false;
	foreach ( release_files( $record ) as $download_id => $asset ) {
		$path = release_path( array( 'book' => $record['book'] ?? null ) + $asset, true );
		$file = $downloads[ $download_id ] ?? null;
		// Only the same immutable file in the same book folder may be relinked.
		$identity = '/' . basename( dirname( $path ) ) . '/' . basename( $path );
		if ( ! $file || ! str_ends_with( wp_normalize_path( $file->get_file() ), $identity ) ) {
			throw new Import\Epub_Error( 'release_invalid' );
		}
		$paths[ $download_id ] = $path;
		if ( $file->get_file() !== $path || ! $file->get_enabled() ) {
			// WooCommerce only saves downloads that are new objects.
			$file = clone $file;
			$file->set_file( $path );
			$file->set_enabled( true );
			$file->check_is_valid( false );
			$downloads[ $download_id ] = $file;
			$outdated                  = true;
		}
	}
	if ( ! $outdated ) {
		return 'current';
	}
	if ( $dry_run ) {
		return 'outdated';
	}
	$product->set_downloads( $downloads );
	$product->save();

	// Report success only for what a fresh read confirms.
	$saved = wc_get_product( $id )->get_downloads();
	foreach ( $paths as $download_id => $path ) {
		$file = $saved[ $download_id ] ?? null;
		if ( ! $file || $file->get_file() !== $path || ! $file->get_enabled() ) {
			throw new Import\Epub_Error( 'release_not_saved' );
		}
	}
	return 'relinked';
}

/**
 * Whether one of the files was not the book's when its catalogue entry was approved.
 *
 * @param int   $book_id Book.
 * @param array $files   Files with their 'format' and 'digest'.
 */
function has_unchecked_files( int $book_id, array $files ): bool {
	foreach ( $files as $file ) {
		if ( ! Catalogue\file_was_reviewed( $book_id, $file['format'], $file['digest'] ) ) {
			return true;
		}
	}
	return false;
}

function require_store_settings(): void {
	if ( 'force' !== get_option( 'woocommerce_file_download_method', 'force' ) ) {
		throw new Import\Epub_Error( 'force_downloads_required' );
	}
}

/**
 * Put a product on sale. A variation whose product is still a draft takes that one with it.
 *
 * @param \WC_Product $product Product or variation.
 * @throws Import\Epub_Error 'product_not_ready'.
 */
function publish_product( \WC_Product $product ): void {
	$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : null;
	if ( $parent && 'publish' !== $parent->get_status() ) {
		// Only a plain draft: a scheduled or private product stays as the shop left it.
		if ( 'draft' !== $parent->get_status() || ! can_edit_product( $parent->get_id() ) ) {
			throw new Import\Epub_Error( 'product_not_ready' );
		}
		$parent->set_status( 'publish' );
		$parent->save();
	}
	$product->set_status( 'publish' );
	$product->save();
}

/**
 * Create the product draft of the current file, or publish it.
 *
 * @param int    $book_id     Book.
 * @param string $expected    Digest of the current file as the person was shown it.
 * @param bool   $publish     Publish and link the product.
 * @param array  $additional  Digests of further files, by format.
 * @param int    $selected_id Product to publish.
 * @param bool   $confirmed   The person wants to sell a file that nobody checked.
 * @param array  $settings    Download 'limit', 'expiry' and copy 'mark' of a new product.
 * @throws Import\Epub_Error Among others 'file_unchecked'.
 */
function save_product( int $book_id, string $expected, bool $publish, array $additional = array(), int $selected_id = 0, bool $confirmed = false, array $settings = array() ): int {
	if ( ! can_manage() ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	// The price and the way to the shop appear on the public page of the book.
	if ( $publish && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'publish_right' );
	}
	return Import\with_edition_lock(
		$book_id,
		static function () use ( $book_id, $expected, $publish, $additional, $selected_id, $confirmed, $settings ): int {
			$edition = Import\edition( $book_id );
			if ( $expected !== ( $edition['digest'] ?? null ) ) {
				throw new Import\Epub_Error( 'edition_changed' );
			}
			$listing = Catalogue\public_listing( $book_id );
			if ( ! $listing ) {
				throw new Import\Epub_Error( 'listing_required' );
			}
			require_store_settings();
			// Before anything is created: a product without a proof could not be sold.
			sale_key();
			$assets      = selected_release( $book_id, $edition, $additional );
			$release_key = release_key( $assets );
			$product     = $publish && $selected_id ? wc_get_product( $selected_id ) : linked_product( $book_id, $release_key );
			// Says nothing about the book or the file to whoever sees it, for example in a feed.
			$mark    = 'urn:publileaf:' . wp_hash( "release:$book_id:$release_key" );
			$stopped = $publish ? null : stopped_product( $mark );
			// A request that stopped while WooCommerce was creating the product leaves a draft without
			// the version number WooCommerce writes near the end. Every finished product has one, so a
			// product whose files a person removed later is not mistaken for an interrupted one.
			$unfinished = ! $publish && $product && ( $product->is_type( 'variation' ) ? 'private' : 'draft' ) === $product->get_status()
				&& ! metadata_exists( 'post', $product->get_id(), '_product_version' ) ? $product : null;
			// A request that died before all details were written left a product that is not linked yet.
			$take_stopped = $stopped && ( ! $product || $product->get_id() === $stopped->get_id() );
			$found        = $take_stopped ? $stopped : $product;
			if ( $found && ! can_edit_product( $found->get_id() ) ) {
				throw new Import\Epub_Error( 'forbidden' );
			}
			if ( $take_stopped ) {
				$unfinished = $stopped;
				$product    = null;
			}
			if ( $product ) {
				$record = $product->get_meta( RELEASE_META );
				if ( ! is_array( $record ) || $book_id !== ( $record['book'] ?? null )
					|| ! in_array( $expected, array_column( release_files( $record ), 'digest' ), true ) ) {
					throw new Import\Epub_Error( 'product_conflict' );
				}
			}
			if ( $product && ! $unfinished ) {
				checked_downloads( $product, $record, true );
				if ( $publish ) {
					if ( ! current_user_can( 'publish_products' ) || '' === $product->get_price() || (float) $product->get_price() < 0
						|| ! in_array( $product->get_status(), array( 'draft', 'publish', $product->is_type( 'variation' ) ? 'private' : 'draft' ), true ) ) {
						throw new Import\Epub_Error( 'product_not_ready' );
					}
					// A product that is on sale already stays as it is; linking it again sells nothing new.
					if ( ! $confirmed && 'publish' !== shop_status( $product ) && ! release_marked( ACCEPTED_META, $product->get_id(), $record )
						&& has_unchecked_files( $book_id, release_files( $record ) ) ) {
						throw new Import\Epub_Error( 'file_unchecked' );
					}
					if ( 'publish' !== shop_status( $product ) ) {
						if ( $confirmed && has_unchecked_files( $book_id, release_files( $record ) ) ) {
							// Noted before the status changes, so that keep_unchecked_draft() lets it through.
							mark_release( ACCEPTED_META, $book_id, $product->get_id(), release_files( $record ) );
						}
						publish_product( $product );
					}
					$previous = (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true );
					if ( ! update_post_meta( $book_id, CURRENT_PRODUCT_META, $product->get_id() )
						&& $product->get_id() !== (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true ) ) {
						throw new Import\Epub_Error( 'product_not_ready' );
					}
					retire_variation( $previous, $product, $book_id );
				}
				return $product->get_id();
			}
			if ( $publish ) {
				throw new Import\Epub_Error( 'product_not_ready' );
			}
			$unchecked = false;
			foreach ( $assets as $format => $digest ) {
				$unchecked = $unchecked || has_unchecked_files( $book_id, array( compact( 'format', 'digest' ) ) );
			}
			if ( $unchecked && ! $confirmed ) {
				throw new Import\Epub_Error( 'file_unchecked' );
			}

			list( $files, $downloads ) = release_downloads( $book_id, $listing['title'], $assets );
			$record                    = array(
				'book'     => $book_id,
				'filename' => substr( sanitize_title( $listing['title'] ), 0, 100 ) ?: 'publileaf-book',
				'files'    => $files,
			);
			// A new file of a book that a variation sells gets a variation of its own.
			$sold_by = replaced_variation( $book_id );
			$product = $unfinished ?? ( $sold_by ? new \WC_Product_Variation() : new \WC_Product_Simple() );
			$type    = $product->is_type( 'variation' ) ? 'product_variation' : 'product';
			if ( $unfinished ) {
				record_sale( $book_id, $unfinished->get_id(), $record['files'] );
			}
			if ( 'product' === $type ) {
				$product->set_name( shop_text( $listing['title'] ) );
				$product->set_short_description( shop_text( trim( $listing['summary'] . "\n\n" . format_label( $record['files'] ) ) ) );
			} elseif ( $sold_by ) {
				$product->set_parent_id( $sold_by->get_parent_id() );
				$product->set_attributes( $sold_by->get_attributes( 'edit' ) );
				$product->set_regular_price( $sold_by->get_regular_price( 'edit' ) );
				carry_variation( $sold_by, $product );
				$language = (string) $sold_by->get_meta( VARIATION_LANGUAGE_META );
				if ( '' !== $language ) {
					$product->update_meta_data( VARIATION_LANGUAGE_META, $language );
				}
			}
			$product->set_virtual( true );
			$product->set_downloadable( true );
			if ( $sold_by ) {
				// What the variation before allowed stays, unless something else was chosen.
				apply_sale_settings( $product, $settings + sale_settings( $sold_by ), sale_settings( $sold_by ) );
			} else {
				apply_sale_settings( $product, $settings );
			}
			$product->set_status( 'product' === $type ? 'draft' : 'private' );
			$product->set_downloads( $downloads );
			$meta = array(
				RELEASE_META        => $record,
				RELEASE_BOOK_META   => $book_id,
				RELEASE_DIGEST_META => $release_key,
			);
			// The identity is written right after the post itself, so that a retry finds the product
			// even when the request stops before WooCommerce has finished.
			$identify = static function ( array $data ) use ( $meta, $mark, &$identify ): array {
				// Only for this product, not for one another plugin creates while it is saved.
				remove_filter( current_filter(), $identify );
				$data['meta_input'] = wp_slash( $meta ) + ( $data['meta_input'] ?? array() );
				$data['guid']       = $mark;
				return $data;
			};
			// The proof on the book is written as early as the identity, for the same retry.
			$prove = static function ( int $post_id ) use ( $book_id, $release_key, $record, &$prove ): void {
				if ( (int) get_post_meta( $post_id, RELEASE_BOOK_META, true ) === $book_id
					&& get_post_meta( $post_id, RELEASE_DIGEST_META, true ) === $release_key ) {
					remove_action( current_action(), $prove, 0 );
					record_sale( $book_id, $post_id, $record['files'] );
				}
			};
			if ( $unfinished ) {
				foreach ( $meta as $key => $value ) {
					$product->update_meta_data( $key, $value );
				}
			} else {
				add_filter( "woocommerce_new_{$type}_data", $identify );
				add_action( "save_post_{$type}", $prove, 0 );
			}
			try {
				$id = $product->save();
			} finally {
				remove_filter( "woocommerce_new_{$type}_data", $identify );
				remove_action( "save_post_{$type}", $prove, 0 );
			}
			if ( ! $id ) {
				throw new Import\Epub_Error( 'product_not_ready' );
			}
			record_sale( $book_id, $id, $record['files'] );
			if ( $unchecked ) {
				// The files of a product never change, so publishing it does not ask again.
				mark_release( ACCEPTED_META, $book_id, $id, $record['files'] );
			}
			return $id;
		}
	);
}

/**
 * A draft can be published in WooCommerce itself. One that was never on sale and whose file was
 * not noted stays a draft until the file is checked or its sale confirmed: a draft from before
 * files were noted, or whose approval was withdrawn. What has been on sale goes back as it was.
 *
 * @param array $data    Post fields about to be saved.
 * @param array $postarr Post fields as passed in.
 */
function keep_unchecked_draft( array $data, array $postarr ): array {
	$id     = (int) ( $postarr['ID'] ?? 0 );
	$before = $id ? get_post( $id ) : null;
	if ( ! $before || ! in_array( $data['post_type'] ?? '', PRODUCT_TYPES, true ) || ! in_array( $data['post_status'] ?? '', array( 'publish', 'future' ), true )
		|| 'publish' === $before->post_status ) {
		return $data;
	}
	$record = get_post_meta( $id, RELEASE_META, true );
	// The product's own note can be taken away for a moment in the shop, that of the book cannot.
	$barred = is_user_logged_in() && ! current_user_can( Catalogue\PUBLISH_BOOKS ) && ( is_array( $record ) || waiting_noted( $id ) );
	if ( 'future' === $before->post_status ) {
		// Bringing the date forward is publishing too.
		if ( $barred ) {
			$data = array_merge( $data, array_intersect_key( $before->to_array(), array_flip( array( 'post_status', 'post_date', 'post_date_gmt' ) ) ) );
		}
		return $data;
	}
	// Every way of the shop to publish comes through here. A schedule that is due has no user; it
	// was allowed when it was made.
	if ( $barred ) {
		return hold_back( $data, $id );
	}
	// The book says what was decided; the product's own notes can be rewritten in the shop.
	if ( is_array( $record ) && ( release_marked( ACCEPTED_META, $id, $record ) || release_marked( LISTED_META, $id, $record ) ) ) {
		return $data;
	}
	// A product that no longer names what it was made for stays a draft, so that putting the
	// record back later does not leave it on sale without the question.
	if ( ! release_changed( $id ) && ( is_array( $record ) || ! waiting_noted( $id ) ) ) {
		if ( ! is_array( $record ) ) {
			return $data;
		}
		try {
			if ( ! has_unchecked_files( (int) ( $record['book'] ?? 0 ), release_files( $record ) ) ) {
				return $data;
			}
		} catch ( Import\Epub_Error ) {
			// A product with a damaged record cannot be bought anyway.
			return $data;
		}
	}
	return hold_back( $data, $id );
}

/**
 * Keep a product off sale and remember to say why. A variation is switched off rather than a draft.
 *
 * @param array $data Post fields about to be saved.
 * @param int   $id   Product or variation.
 */
function hold_back( array $data, int $id ): array {
	$data['post_status'] = 'product_variation' === $data['post_type'] ? 'private' : 'draft';
	set_transient( held_product_key(), $id, 5 * MINUTE_IN_SECONDS );
	return $data;
}

function held_product_key(): string {
	return 'publileaf_held_' . get_current_user_id();
}

/**
 * The product editor would otherwise say "published" for a product that stayed a draft.
 *
 * @param string $location Address after saving.
 * @param int    $post_id  Saved post.
 */
function held_product_location( string $location, int $post_id ): string {
	// 10 is the editor's message for a saved draft.
	return (int) get_transient( held_product_key() ) === $post_id ? add_query_arg( 'message', 10, $location ) : $location;
}

/**
 * Say once why a product stayed a draft.
 */
function render_held_product(): void {
	$id = (int) get_transient( held_product_key() );
	if ( ! $id || ! can_edit_product( $id ) ) {
		return;
	}
	delete_transient( held_product_key() );
	$changed = release_changed( $id ) || ( waiting_noted( $id ) && ! is_array( get_post_meta( $id, RELEASE_META, true ) ) );
	$text    = $changed
		/* translators: %s: Product name. */
		? __( 'The product “%s” stays a draft, because it no longer matches the book file it was made for, and PubliLeaf cannot sell it like this. Move it to the trash and make a new one from the book in PubliLeaf.', 'publileaf' )
		/* translators: %s: Product name. */
		: __( 'The product “%s” stays a draft, because nobody checked its book file. Check that file, make sure the book uses it, and approve the catalogue entry again. Then publish the product.', 'publileaf' );
	if ( ! $changed && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		/* translators: %s: Product name. */
		$text = __( 'The product “%s” stays a draft, because only someone who may publish books can put a book on sale.', 'publileaf' );
	}
	echo '<div class="notice notice-error" data-publileaf-hint="held"><p>' . esc_html( sprintf( $text, get_the_title( $id ) ) ) . '</p></div>';
}

function downloadable_mimes( array $mimes ): array {
	return $mimes + array( 'epub' => 'application/epub+zip', 'cbz' => 'application/vnd.comicbook+zip' );
}

function purchasable( bool $purchasable, \WC_Product $product ): bool {
	$record = $product->get_meta( RELEASE_META );
	if ( ! $purchasable || lost_its_book( $product ) ) {
		return false;
	}
	if ( ! is_array( $record ) && ! sells_private_files( $product ) ) {
		return true;
	}
	if ( ! available() || ! is_array( $record ) ) {
		return false;
	}
	if ( held_book( $product ) ) {
		return preorder_release( $product ) > 0;
	}
	// Given another type, such a product still serves its buyers and sells nothing.
	if ( sold_before_variations( $product ) ) {
		return $product->is_type( 'variable' ) && 'publish' === $product->get_status();
	}
	try {
		require_store_settings();
		checked_downloads( $product, $record, false );
		return 'publish' === shop_status( $product );
	} catch ( \Exception ) {
		return false;
	}
}

function verify_download_path( $path, string $email, $order, \WC_Product $product, \WC_Customer_Download $download ) {
	$record = $product->get_meta( RELEASE_META );
	if ( ! is_array( $record ) && ! private_file( (string) $path ) ) {
		return $path;
	}
	try {
		if ( ! available() || ! is_array( $record ) || ! $order instanceof \WC_Order ) {
			throw new Import\Epub_Error( 'release_invalid' );
		}
		$id        = $download->get_download_id();
		$canonical = checked_downloads( $product, $record, true, $id, true )[ $id ];
		if ( $canonical !== $path ) {
			throw new Import\Epub_Error( 'release_invalid' );
		}
		return marked_download( $canonical, $order, $product, $download );
	} catch ( \Exception $error ) {
		if ( 'copy_mark_failed' === $error->getMessage() ) {
			wp_die( esc_html__( 'Your copy of this book could not be prepared. Please try again later or contact the shop.', 'publileaf' ), '', array( 'response' => 503 ) );
		}
		wp_die( esc_html__( 'This book download is currently unavailable. Please contact the shop.', 'publileaf' ), '', array( 'response' => 404 ) );
	}
}

function download_method( string $method, int $product_id ): string {
	return is_array( get_post_meta( $product_id, RELEASE_META, true ) ) ? 'force' : $method;
}

function download_filename( string $filename, int $product_id ): string {
	$record = get_post_meta( $product_id, RELEASE_META, true );
	if ( is_array( $record ) && isset( $record['filename'] ) ) {
		$format = pathinfo( $filename, PATHINFO_EXTENSION );
		if ( in_array( $format, array( 'epub', 'cbz', 'pdf' ), true ) ) {
			return sanitize_file_name( $record['filename'] . '.' . $format );
		}
	}
	return $filename;
}

/**
 * The product readers can buy this book with, if there is one.
 *
 * @param int $book_id Book.
 */
function current_product( int $book_id ): ?\WC_Product {
	if ( ! available() ) {
		return null;
	}
	$id      = (int) get_post_meta( $book_id, CURRENT_PRODUCT_META, true );
	$product = $id ? wc_get_product( $id ) : null;
	$record  = $product instanceof \WC_Product ? $product->get_meta( RELEASE_META ) : null;
	if ( ! is_array( $record ) || $book_id !== ( $record['book'] ?? null ) || 'publish' !== shop_status( $product ) || ! $product->is_purchasable() ) {
		return null;
	}
	return $product;
}

/**
 * What the book page leads to: the product made from the book, otherwise a connected one.
 *
 * @param int $book_id Book.
 */
function sale_product( int $book_id ): ?\WC_Product {
	return current_product( $book_id ) ?? linked_shop_product( $book_id );
}

/**
 * The price of that product as plain text, or an empty string.
 *
 * @param int $book_id Book.
 */
function shop_price( int $book_id ): string {
	$product = sale_product( $book_id );
	return $product ? html_entity_decode( wp_strip_all_tags( wc_price( $product->get_price() ) ), ENT_QUOTES, 'UTF-8' ) : '';
}

function purchase_markup( int $book_id ): string {
	$product = preorder_book( $book_id ) && ! is_released( $book_id ) ? preorder_product( $book_id ) : null;
	$product = $product && preorder_release( $product ) ? $product : sale_product( $book_id );
	if ( ! $product ) {
		return '';
	}
	$time = preorder_release( $product );
	if ( $time ) {
		return '<p class="publileaf-book-purchase"><span class="publileaf-book-price">' . wp_kses_post( $product->get_price_html() ) . '</span>'
			/* translators: %s: Date. */
			. ' <small class="publileaf-book-formats">' . esc_html( sprintf( __( 'Coming out on %s', 'publileaf' ), day_text( $time ) ) ) . '</small>'
			. ' <a class="wp-element-button"' . Localization\ui_language_attribute() . ' href="' . esc_url( $product->get_permalink() ) . '">' . esc_html__( 'Preorder', 'publileaf' ) . '</a></p>';
	}
	// A product that existed before the book says nothing about the files it sells.
	$record  = $product->get_meta( RELEASE_META );
	$formats = '';
	try {
		$formats = is_array( $record ) ? ' <small class="publileaf-book-formats">' . esc_html( format_label( release_files( $record ) ) ) . '</small>' : '';
	} catch ( Import\Epub_Error ) {
		// The page stays readable while a product is being changed or has damaged details.
		$formats = '';
	}
	return '<p class="publileaf-book-purchase"><span class="publileaf-book-price">' . wp_kses_post( $product->get_price_html() ) . '</span>'
		. $formats
		. ' <a class="wp-element-button"' . Localization\ui_language_attribute() . ' href="' . esc_url( $product->get_permalink() ) . '">' . esc_html__( 'View in shop', 'publileaf' ) . '</a></p>';
}

function validate_cart(): void {
	if ( ! available() || ! WC()->cart ) {
		return;
	}
	foreach ( WC()->cart->get_cart() as $item ) {
		$product = $item['data'];
		$record  = $product->get_meta( RELEASE_META );
		if ( ! is_array( $record ) && ! sells_private_files( $product ) ) {
			continue;
		}
		try {
			if ( ! is_array( $record ) ) {
				throw new Import\Epub_Error( 'release_invalid' );
			}
			if ( preorder_release( $product ) ) {
				continue;
			}
			if ( held_book( $product ) ) {
				throw new Import\Epub_Error( 'not_out' );
			}
			require_store_settings();
			checked_downloads( $product, $record, true, null, true );
		} catch ( \Exception ) {
			$message = __( 'A book in your cart is currently unavailable for download. Remove it from the cart to order the rest.', 'publileaf' );
			if ( ! wc_has_notice( $message, 'error' ) ) {
				wc_add_notice( $message, 'error' );
			}
			return;
		}
	}
}
