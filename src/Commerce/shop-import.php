<?php
/**
 * Take existing shop products over as books. The product itself is never changed.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

// On the book: the shop product that existed before the book and sells it.
const LINKED_META = '_publileaf_shop_product';
// On the book: the product whose import has not come to its end.
const IMPORT_META      = '_publileaf_shop_import';
const IMPORTS_PER_PAGE = 20;
// Preferred last: the file that is stored last is the one of the book.
const IMPORT_FORMATS    = array( 'pdf', 'cbz', 'epub' );
const PICTURE_MAX_BYTES = 20 * MB_IN_BYTES;

/**
 * Whether the current user may take shop products over.
 */
function can_import(): bool {
	return can_manage() && current_user_can( Catalogue\EDIT_BOOKS );
}

/**
 * The book a product belongs to, or 0.
 *
 * @param int $product_id Product.
 */
function product_book( int $product_id ): int {
	$books = get_posts(
		array(
			'post_type'      => Catalogue\BOOK_TYPE,
			'post_status'    => 'draft',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_key'       => LINKED_META,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'     => $product_id,
		)
	);
	$book  = $books ? (int) $books[0] : (int) get_post_meta( $product_id, RELEASE_BOOK_META, true );
	/**
	 * Lets another plugin say that a product has a book already, so that no second one is made.
	 *
	 * @param int $book       Book ID, or 0.
	 * @param int $product_id Product ID.
	 */
	return (int) apply_filters( 'publileaf_product_book', $book, $product_id );
}

/**
 * The only book of this title that no product is connected to, or 0.
 *
 * @param string $title Product name.
 */
function title_match( string $title ): int {
	static $books = null;
	// WordPress stands in for some mbstring functions, but not for this one.
	$lower = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
	$plain = static fn( string $text ): string => $lower( trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) ) ) );
	if ( null === $books ) {
		$books = get_posts(
			array(
				'post_type'      => Catalogue\BOOK_TYPE,
				'post_status'    => 'draft',
				'posts_per_page' => Catalogue\LIBRARY_SEARCH_LIMIT,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'     => LINKED_META,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => IMPORT_META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}
	$wanted = $plain( $title );
	$found  = array_values(
		array_filter(
			$books,
			static fn( \WP_Post $book ): bool => $plain( $book->post_title ) === $wanted
				&& Catalogue\editable_draft( $book->ID ) && ! metadata_exists( 'post', $book->ID, LINKED_META )
		)
	);
	return 1 === count( $found ) ? $found[0]->ID : 0;
}

/**
 * One page of the products that have no book yet.
 *
 * @param int $page Page number.
 * @return array{products: \WC_Product[], pages: int}
 */
function import_candidates( int $page ): array {
	if ( ! can_import() ) {
		return array(
			'products' => array(),
			'pages'    => 0,
		);
	}
	$ids = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'title',
			'order'          => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array(
				array(
					'key'     => RELEASE_META,
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
	$ids  = array_values( array_filter( $ids, static fn( int $id ): bool => current_user_can( 'edit_product', $id ) && ! product_book( $id ) ) );
	$rows = array_slice( $ids, ( max( 1, $page ) - 1 ) * IMPORTS_PER_PAGE, IMPORTS_PER_PAGE );
	return array(
		'products' => array_values( array_filter( array_map( 'wc_get_product', $rows ) ) ),
		'pages'    => (int) ceil( count( $ids ) / IMPORTS_PER_PAGE ),
	);
}

/**
 * The product, if the current user may connect it to a book and it has none.
 *
 * @param int $product_id Product.
 * @throws Import\Epub_Error 'forbidden', 'product_missing' or 'product_linked'.
 */
function free_product( int $product_id ): \WC_Product {
	// The capability is WooCommerce's.
	// phpcs:ignore WordPress.WP.Capabilities.Unknown
	if ( ! can_import() || ! current_user_can( 'edit_product', $product_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$product = wc_get_product( $product_id );
	if ( ! $product || $product->get_parent_id() || 'trash' === $product->get_status() ) {
		throw new Import\Epub_Error( 'product_missing' );
	}
	if ( $product->get_meta( RELEASE_META ) || product_book( $product_id ) || sale_proven( $product_id ) || release_changed( $product_id ) ) {
		throw new Import\Epub_Error( 'product_linked' );
	}
	return $product;
}

/**
 * Run one import or connection at a time, so that no product or book is connected twice.
 *
 * The database holds the lock and lets it go when a request dies.
 *
 * @param callable $work What to do.
 * @throws Import\Epub_Error 'upload_busy'.
 */
function with_shop_lock( callable $work ): mixed {
	global $wpdb;
	$name = 'publileaf_shop_' . md5( DB_NAME . $wpdb->prefix );
	// A database without named locks answers nothing; that must not stop every import.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, 30 ) ) ) {
		throw new Import\Epub_Error( 'upload_busy' );
	}
	try {
		return $work();
	} finally {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
	}
}

/**
 * Connect a product to a book that exists.
 *
 * @param int $product_id Product.
 * @param int $book_id    Book.
 * @throws Import\Epub_Error Reasons of free_product(), or 'forbidden' and 'product_linked' for the book.
 */
function link_product( int $product_id, int $book_id ): void {
	with_shop_lock(
		static function () use ( $product_id, $book_id ): void {
			// Read what a request that held the lock before has written.
			wp_cache_delete( $book_id, 'post_meta' );
			free_product( $product_id );
			if ( ! Catalogue\editable_draft( $book_id ) ) {
				throw new Import\Epub_Error( 'forbidden' );
			}
			// The price and the way to the shop appear on a public page at once.
			if ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
				throw new Import\Epub_Error( 'publish_right' );
			}
			if ( waiting_products( $book_id ) || metadata_exists( 'post', $book_id, LINKED_META ) || ! add_post_meta( $book_id, LINKED_META, $product_id, true ) ) {
				throw new Import\Epub_Error( 'product_linked' );
			}
		}
	);
}

/**
 * Disconnect a book from its shop product.
 *
 * @param int $book_id Book.
 * @throws Import\Epub_Error 'forbidden'.
 */
function unlink_product( int $book_id ): void {
	if ( ! can_import() || ! Catalogue\editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	if ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'publish_right' );
	}
	delete_post_meta( $book_id, LINKED_META );
}

/**
 * The draft of an import of this product that was cut off, or 0. Whoever started it, it is the
 * one to go on with: a product gets one book.
 *
 * @param int $product_id Product.
 * @throws Import\Epub_Error 'import_started' when the current user may not edit that draft.
 */
function unfinished_import( int $product_id ): int {
	$books = get_posts(
		array(
			'post_type'      => Catalogue\BOOK_TYPE,
			'post_status'    => 'draft',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_key'       => IMPORT_META,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'     => $product_id,
		)
	);
	foreach ( $books as $book ) {
		if ( Catalogue\editable_draft( (int) $book ) ) {
			return (int) $book;
		}
	}
	if ( $books ) {
		throw new Import\Epub_Error( 'import_started' );
	}
	return 0;
}

/**
 * Make a private draft from a shop product.
 *
 * @param int $product_id Product.
 * @return array{book: int, skipped: string[]} The new book and the names of sale files left out.
 * @throws Import\Epub_Error Reasons of free_product(), 'import_started' or 'save_failed'.
 */
function import_product( int $product_id ): array {
	return with_shop_lock(
		static function () use ( $product_id ): array {
			$product = free_product( $product_id );
			$plain   = static fn( string $text ): string => trim( html_entity_decode( wp_strip_all_tags( strip_shortcodes( $text ) ), ENT_QUOTES, 'UTF-8' ) );
			$title   = mb_substr( $plain( $product->get_name() ), 0, 200 );
			// Refused before anything is made, so that the product can be imported later.
			if ( null === Storage\upload_directory() ) {
				throw new Import\Epub_Error( 'storage_unavailable' );
			}
			$book = unfinished_import( $product_id );
			// The price and the way to the shop appear on a public page at once.
			if ( $book && Catalogue\public_listing( $book ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
				throw new Import\Epub_Error( 'publish_right' );
			}
			if ( ! $book ) {
				$book = Import\new_upload_draft( $title );
				add_post_meta( $book, IMPORT_META, $product_id, true );
			}
			$summary = $plain( '' === $product->get_short_description() ? $product->get_description() : $product->get_short_description() );
			$details = Catalogue\listing_fields( $title, '', mb_substr( $summary, 0, 1000 ) );
			if ( null !== $details && ! isset( Assistant\progress( $book )['details'] ) ) {
				foreach ( array( $product->get_global_unique_id(), $product->get_sku() ) as $entry ) {
					$isbn = Catalogue\read_isbn( (string) $entry );
					if ( $isbn ) {
						$details['isbn'] = $isbn;
						break;
					}
				}
				Assistant\store_progress( $book, array( 'details' => $details ) );
			}
			// Only an account with a limit has to wait for its uploads.
			$turn = Storage\account_limit( get_current_user_id() ) ? Storage\account_lock( (string) Storage\upload_directory() ) : null;
			try {
				$skipped = import_sale_files( $book, $product );
				import_picture( $book, (int) $product->get_image_id( 'edit' ) );
			} finally {
				if ( null !== $turn ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					fclose( $turn );
				}
			}
			// Connected last: until then the product stays on the list.
			if ( ! add_post_meta( $book, LINKED_META, $product_id, true ) ) {
				throw new Import\Epub_Error( 'save_failed' );
			}
			delete_post_meta( $book, IMPORT_META );
			return array(
				'book'    => $book,
				'skipped' => $skipped,
			);
		}
	);
}

/**
 * The path of a sale file inside this website's uploads, or an empty string.
 *
 * Nothing else is read: a product can name any path or address.
 *
 * @param string $file Path or address of a download.
 */
function uploaded_file_path( string $file ): string {
	$uploads = wp_get_upload_dir();
	$base    = realpath( $uploads['basedir'] );
	// The same address with either scheme, as shops keep it from before a change.
	$address = set_url_scheme( $uploads['baseurl'], 'https' ) . '/';
	$asked   = set_url_scheme( $file, 'https' );
	if ( str_starts_with( $asked, $address ) ) {
		$file = $uploads['basedir'] . '/' . rawurldecode( substr( $asked, strlen( $address ) ) );
	}
	if ( false === $base || str_contains( $file, '://' ) ) {
		return '';
	}
	$path = realpath( $file );
	return false !== $path && is_file( $path ) && str_starts_with( $path, $base . DIRECTORY_SEPARATOR ) ? $path : '';
}

/**
 * Put private copies of the sale files into the book. The sale keeps its own files.
 *
 * @param int         $book_id Book.
 * @param \WC_Product $product Product.
 * @return string[] Names of the files left out.
 */
function import_sale_files( int $book_id, \WC_Product $product ): array {
	$files   = array();
	$skipped = array();
	foreach ( $product->is_downloadable() ? $product->get_downloads() : array() as $download ) {
		$name   = wp_basename( (string) wp_parse_url( $download->get_file(), PHP_URL_PATH ) );
		$format = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$path   = uploaded_file_path( $download->get_file() );
		if ( '' === $path || ! in_array( $format, IMPORT_FORMATS, true ) || isset( $files[ $format ] )
			|| filesize( $path ) > Import\Book_Archive::MAX_ARCHIVE_BYTES ) {
			$skipped[] = $name;
			continue;
		}
		$files[ $format ] = array( $path, $name );
	}
	// The files of single variations are not copied, only named.
	foreach ( $product->is_type( 'variable' ) ? $product->get_children() : array() as $child ) {
		$variation = wc_get_product( $child );
		foreach ( $variation && $variation->is_downloadable() ? $variation->get_downloads() : array() as $download ) {
			$skipped[] = wp_basename( (string) wp_parse_url( $download->get_file(), PHP_URL_PATH ) );
		}
	}
	// A draft that goes on may hold a file that was uploaded since. That one stays selected.
	$selected = Import\edition( $book_id )['digest'] ?? null;
	if ( null !== $selected && ! array_filter( $files, static fn( array $file ): bool => hash_file( 'sha256', $file[0] ) === $selected ) ) {
		return array_merge( $skipped, array_column( $files, 1 ) );
	}
	foreach ( IMPORT_FORMATS as $format ) {
		if ( ! isset( $files[ $format ] ) ) {
			continue;
		}
		list( $path, $name ) = $files[ $format ];
		try {
			Import\with_edition_lock(
				$book_id,
				static function ( string $directory ) use ( $book_id, $path, $format ): void {
					Storage\require_disk_space( (int) filesize( $path ) );
					$temporary = Storage\temporary_file( $directory, 'publication-' );
					try {
						if ( false === $temporary || dirname( $temporary ) !== $directory || ! copy( $path, $temporary )
							// Private copy.
							|| ! Storage\owner_only( $temporary ) ) {
							throw new Import\Epub_Error( 'storage_unavailable' );
						}
						Import\store_edition( $book_id, $directory, $temporary, hash_file( 'sha256', $temporary ), $format );
					} finally {
						if ( false !== $temporary && is_file( $temporary ) ) {
							wp_delete_file( $temporary );
						}
					}
				}
			);
		} catch ( Import\Epub_Error ) {
			$skipped[] = $name;
		}
	}
	return $skipped;
}

/**
 * Keep a small private JPEG of the product picture, offered as cover when the file has none.
 * Without it the import is complete too.
 *
 * @param int $book_id Book.
 * @param int $image   Attachment.
 */
function import_picture( int $book_id, int $image ): void {
	$source = $image ? get_attached_file( $image ) : '';
	$source = $source ? uploaded_file_path( $source ) : '';
	if ( '' === $source || filesize( $source ) > PICTURE_MAX_BYTES || ! wp_attachment_is_image( $image ) ) {
		return;
	}
	try {
		Import\with_edition_lock(
			$book_id,
			static function ( string $directory ) use ( $source ): void {
				Storage\require_disk_space( (int) filesize( $source ) );
				$editor = wp_get_image_editor( $source );
				if ( is_wp_error( $editor ) ) {
					return;
				}
				$size = $editor->get_size();
				if ( $size['width'] > 900 || $size['height'] > 1350 ) {
					$editor->resize( 900, 1350 );
				}
				$temporary = $directory . '/cover-' . bin2hex( random_bytes( 8 ) ) . '.jpg';
				// Image plugins may turn JPEG into another format; this file is served as JPEG.
				add_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
				foreach ( array( 82, 65, 45 ) as $quality ) {
					$editor->set_quality( $quality );
					$saved = $editor->save( $temporary, 'image/jpeg' );
					if ( is_wp_error( $saved ) || 'image/jpeg' !== $saved['mime-type'] ) {
						break;
					}
					clearstatcache( true, $saved['path'] );
					// The limit of the cover that is delivered later.
					if ( filesize( $saved['path'] ) <= 400000 ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace inside the private folder.
						if ( Storage\owner_only( $saved['path'] ) && rename( $saved['path'], $directory . '/' . hash_file( 'sha256', $saved['path'] ) . Catalogue\SHOP_PICTURE ) ) {
							break;
						}
						break;
					}
				}
				remove_filter( 'image_editor_output_format', '__return_empty_array', PHP_INT_MAX );
				if ( is_file( $temporary ) ) {
					wp_delete_file( $temporary );
				}
			}
		);
	} catch ( Import\Epub_Error ) {
		// The book has no picture then; the person can add a file with a cover.
		return;
	}
}

/**
 * The connected product readers can open, if there is one.
 *
 * @param int $book_id Book.
 */
function linked_shop_product( int $book_id ): ?\WC_Product {
	if ( ! available() ) {
		return null;
	}
	$id      = (int) get_post_meta( $book_id, LINKED_META, true );
	$product = $id ? wc_get_product( $id ) : null;
	if ( ! $product instanceof \WC_Product || 'publish' !== shop_status( $product ) || '' !== get_post( $product->get_parent_id() ? $product->get_parent_id() : $id )->post_password
		|| '' === $product->get_price() || is_array( $product->get_meta( RELEASE_META ) ) ) {
		return null;
	}
	return $product;
}
