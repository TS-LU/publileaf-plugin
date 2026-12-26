<?php
/**
 * What a shop product shows of its book: the reading sample button and the approved cover.
 *
 * Neither changes anything in the shop. Both are off until the shop switches them on.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

// The book a product or variation shows, chosen in the product.
const SHOWN_BOOK_META      = '_publileaf_shown_book';
const SAMPLE_BUTTON_OPTION = 'publileaf_shop_sample_button';
const PRODUCT_COVER_OPTION = 'publileaf_shop_cover_image';
// On the copy of a cover in the media library: its book, and which approval it was made from.
const COVER_COPY_META   = '_publileaf_cover_copy';
const COVER_SOURCE_META = '_publileaf_cover_source';

/**
 * The book behind a product or variation itself, without its parent. Zero when there is none.
 *
 * The choice made in the product counts first, then the book the product sells, then the book that
 * was imported from it.
 *
 * @param int $product_id Product or variation.
 */
function own_shown_book( int $product_id ): int {
	foreach ( array( SHOWN_BOOK_META, RELEASE_BOOK_META ) as $key ) {
		$book = (int) get_post_meta( $product_id, $key, true );
		if ( $book > 0 && Catalogue\BOOK_TYPE === get_post_type( $book ) ) {
			return $book;
		}
	}
	static $imported = array();
	if ( ! isset( $imported[ $product_id ] ) ) {
		$found                   = get_posts(
			array(
				'post_type'      => Catalogue\BOOK_TYPE,
				'post_status'    => 'draft',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery -- One product, once per request.
				'meta_key'       => LINKED_META,
				'meta_value'     => $product_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$imported[ $product_id ] = (int) ( $found[0] ?? 0 );
	}
	return $imported[ $product_id ];
}

/**
 * The books of a product page: the one of the product and those of its editions.
 *
 * @param \WC_Product $product Product.
 * @return array<int, array{shown: bool, variations: int[]}> Book => whether it is the one to show
 *                                                          first, and the editions it stands for.
 */
function page_books( \WC_Product $product ): array {
	$parent = own_shown_book( $product->get_id() );
	$books  = $parent ? array(
		$parent => array(
			'shown'      => true,
			'variations' => array(),
		),
	) : array();
	if ( ! $product instanceof \WC_Product_Variable ) {
		return $books;
	}
	$chosen = array();
	foreach ( array_keys( $product->get_variation_attributes() ) as $name ) {
		$value = (string) $product->get_variation_default_attribute( $name );
		if ( '' !== $value ) {
			$chosen[ 'attribute_' . sanitize_title( $name ) ] = $value;
		}
	}
	$default = $chosen ? (int) \WC_Data_Store::load( 'product' )->find_matching_product_variation( $product, $chosen ) : 0;
	foreach ( $product->get_visible_children() as $variation_id ) {
		$own  = own_shown_book( (int) $variation_id );
		$book = $own ? $own : $parent;
		if ( ! $book ) {
			continue;
		}
		if ( ! isset( $books[ $book ] ) ) {
			$books[ $book ] = array(
				'shown'      => false,
				'variations' => array(),
			);
		}
		$books[ $book ]['variations'][] = (int) $variation_id;
		if ( $default === (int) $variation_id ) {
			foreach ( array_keys( $books ) as $other ) {
				$books[ $other ]['shown'] = $other === $book;
			}
		}
	}
	return $books;
}

/**
 * The reading sample buttons of a product, or an empty string.
 *
 * @param int $product_id Product.
 */
function product_sample_html( int $product_id ): string {
	$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
	if ( ! $product instanceof \WC_Product ) {
		return '';
	}
	$editions = page_books( $product );
	/**
	 * Filters the books whose sample buttons a product page carries, for example for a theme with
	 * its own choice of editions.
	 *
	 * @param array<int, bool> $books      Book ID => whether its button shows first.
	 * @param int              $product_id Product.
	 */
	$books = (array) apply_filters( 'publileaf_product_sample_books', array_map( static fn( array $entry ): bool => $entry['shown'], $editions ), $product_id );
	$html  = '';
	foreach ( $books as $book => $shown ) {
		// Through the shortcode, so that what filters it elsewhere applies here too.
		$link = do_shortcode( '[publileaf_sample book="' . (int) $book . '" view="link"]' );
		if ( '' === $link ) {
			continue;
		}
		/**
		 * Filters the text of the sample button, for a language the plugin does not ship.
		 *
		 * @param string $label Button text.
		 * @param int    $book  Book.
		 */
		$label = (string) apply_filters( 'publileaf_product_sample_label', __( 'Reading sample', 'publileaf' ), (int) $book );
		$link  = (string) preg_replace_callback( '~>[^<>]*</a>~', static fn(): string => '>' . esc_html( $label ) . '</a>', $link, 1 );
		$link  = str_replace( 'class="publileaf-sample-link"', 'class="publileaf-sample-link wp-block-button__link wp-element-button"', $link );
		$html .= '<div class="publileaf-product-sample wp-block-button is-style-outline" data-publileaf-book="' . (int) $book
			. '" data-publileaf-variations="' . esc_attr( implode( ',', $editions[ $book ]['variations'] ?? array() ) )
			. '" data-publileaf-default="' . ( $shown ? '1' : '0' ) . '"'
			. ( $shown ? '' : ' hidden' ) . '>' . $link . '</div>';
	}
	// A theme that supplies the books switches them itself; two scripts would undo each other.
	if ( '' !== $html && ! has_filter( 'publileaf_product_sample_books' ) && array_filter( array_column( $editions, 'variations' ) ) ) {
		wp_enqueue_script( 'publileaf-product-sample', plugins_url( 'src/Commerce/product-sample.js', dirname( __DIR__, 2 ) . '/publileaf.php' ), array(), \PubliLeaf\VERSION, true );
	}
	return $html;
}

/**
 * Put the button on the product page, when the shop switched it on.
 */
function print_product_sample(): void {
	if ( get_option( SAMPLE_BUTTON_OPTION ) ) {
		// Built from the sample shortcode, which escapes its parts.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo product_sample_html( (int) get_queried_object_id() );
	}
}

/**
 * For a theme that places the button itself; works with the switch off.
 */
function product_sample_shortcode(): string {
	return function_exists( 'is_product' ) && is_product() ? product_sample_html( (int) get_queried_object_id() ) : '';
}

/**
 * The media library copies of the cover of a book.
 *
 * @param int $book_id Book, or 0 for all books.
 * @return int[]
 */
function cover_copies( int $book_id ): array {
	$query = array(
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'meta_key'       => COVER_COPY_META, // phpcs:ignore WordPress.DB.SlowDBQuery
	);
	if ( $book_id ) {
		$query['meta_value'] = $book_id; // phpcs:ignore WordPress.DB.SlowDBQuery
	}
	return array_map( 'intval', get_posts( $query ) );
}

/**
 * Remove the media library copies of one book, or of all books with 0.
 *
 * @param int $book_id Book.
 */
function drop_cover_copies( int $book_id = 0 ): void {
	foreach ( cover_copies( $book_id ) as $id ) {
		// Read first: an unfinished copy does not list its sizes, so they are removed by name.
		$file = (string) get_attached_file( $id );
		if ( wp_delete_attachment( $id, true ) && str_ends_with( $file, '.jpg' ) ) {
			// WordPress names a large copy after the upload, with a suffix.
			delete_cover_files( (string) preg_replace( '/-(?:scaled|rotated)\.jpg$/', '.jpg', $file ) );
		}
	}
	delete_unlisted_cover_files( $book_id );
}

/**
 * Remove files of copies that never got a media library entry. Files of a listed copy stay.
 *
 * @param int $book_id Book, or 0 for all books.
 */
function delete_unlisted_cover_files( int $book_id ): void {
	$uploads = wp_get_upload_dir();
	if ( ! empty( $uploads['error'] ) ) {
		return;
	}
	$listed = array();
	foreach ( cover_copies( $book_id ) as $id ) {
		$listed[] = (string) preg_replace( '/(?:-scaled|-rotated)?\.jpg$/', '', wp_basename( (string) get_attached_file( $id ) ) );
	}
	// The book number is followed by a dash, so that book 12 never matches the files of book 123.
	$prefix = 'publileaf-cover-' . ( $book_id ? $book_id . '-' : '' );
	$ours   = '/^publileaf-cover-' . ( $book_id ? $book_id : '[0-9]+' ) . '-[0-9a-f]{16}(?![0-9a-f])/';
	$paths  = array_merge(
		(array) glob( $uploads['basedir'] . '/' . $prefix . '*' ),
		(array) glob( $uploads['basedir'] . '/[0-9][0-9][0-9][0-9]/[0-9][0-9]/' . $prefix . '*' )
	);
	foreach ( $paths as $path ) {
		$name = wp_basename( $path );
		if ( ! preg_match( $ours, $name ) ) {
			continue;
		}
		foreach ( $listed as $stem ) {
			if ( '' !== $stem && ( str_starts_with( $name, $stem . '.' ) || str_starts_with( $name, $stem . '-' ) ) ) {
				continue 2;
			}
		}
		wp_delete_file( $path );
	}
}

/**
 * For the deactivation hook, which passes its own argument.
 */
function drop_all_cover_copies(): void {
	drop_cover_copies();
}

/**
 * The media library picture of the approved cover of a book, made when first asked for. Zero when
 * there is no approved cover, or while another request makes the copy.
 *
 * A real attachment, so that the shop, the theme and feeds get every size they ask for.
 *
 * @param int $book_id Book.
 */
function cover_attachment( int $book_id ): int {
	static $known = array();
	if ( isset( $known[ $book_id ] ) && get_post( $known[ $book_id ] ) ) {
		return $known[ $book_id ];
	}
	$cover = $book_id ? Catalogue\public_cover( $book_id ) : null;
	if ( ! $cover ) {
		return 0;
	}
	$source = hash( 'sha256', $cover['digest'] . '|' . ( $cover['revision'] ?? '' ) . '|' . $cover['alt'] );
	foreach ( cover_copies( $book_id ) as $id ) {
		if ( get_post_meta( $id, COVER_SOURCE_META, true ) === $source && is_file( (string) get_attached_file( $id ) ) ) {
			$known[ $book_id ] = $id;
			return $id;
		}
	}
	/**
	 * Filters how many cover copies one request may make. Each one costs time.
	 *
	 * @param int $limit Copies.
	 */
	static $made = 0;
	$image       = Catalogue\read_cover( $cover );
	if ( '' === $image || $made >= (int) apply_filters( 'publileaf_cover_copies_per_request', 2 ) ) {
		return 0;
	}
	$lock = 'publileaf_cover_lock_' . $book_id;
	if ( ! add_option( $lock, time(), '', false ) && ! take_over_stale_lock( $lock ) ) {
		return 0;
	}
	try {
		++$made;
		drop_cover_copies( $book_id );
		$upload = wp_upload_bits( 'publileaf-cover-' . $book_id . '-' . substr( $source, 0, 16 ) . '.jpg', null, $image );
		if ( ! empty( $upload['error'] ) ) {
			return 0;
		}
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => (string) ( Catalogue\public_listing( $book_id )['title'] ?? $cover['alt'] ),
				'post_status'    => 'inherit',
				'meta_input'     => array(
					COVER_COPY_META            => $book_id,
					'_wp_attachment_image_alt' => wp_slash( $cover['alt'] ),
				),
			),
			$upload['file']
		);
		if ( ! $id ) {
			wp_delete_file( $upload['file'] );
			return 0;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
		// Withdrawn, replaced or removed while the sizes were made: none of its files may stay.
		clean_post_cache( $id );
		clean_post_cache( $book_id );
		if ( ! get_post( $id ) || ( Catalogue\public_cover( $book_id )['file'] ?? '' ) !== $cover['file'] ) {
			wp_delete_attachment( $id, true );
			delete_cover_files( $upload['file'] );
			return 0;
		}
		// Last, so that a copy cut off halfway is never taken for a finished one.
		update_post_meta( $id, COVER_SOURCE_META, $source );
		$known[ $book_id ] = $id;
		return $id;
	} finally {
		delete_option( $lock );
	}
}

/**
 * Take the lock of a run that was cut off. Only one of several requests gets it.
 *
 * @param string $lock Option that holds the time the lock was taken.
 */
function take_over_stale_lock( string $lock ): bool {
	global $wpdb;
	$held = (int) get_option( $lock );
	if ( $held >= time() - 2 * MINUTE_IN_SECONDS ) {
		return false;
	}
	// Changes the row only while it still holds the old time.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$taken = $wpdb->update(
		$wpdb->options,
		array( 'option_value' => time() ),
		array(
			'option_name'  => $lock,
			'option_value' => $held,
		)
	);
	wp_cache_delete( $lock, 'options' );
	return (bool) $taken;
}

/**
 * Remove a copy and every size made from it, also those without a media library entry.
 *
 * @param string $file The copy.
 */
function delete_cover_files( string $file ): void {
	$stem = substr( $file, 0, -strlen( '.jpg' ) );
	// Also temporary names such as "….jpg.Ab12.tmp.webp", under which a theme may write first.
	foreach ( (array) glob( $stem . '[-.]*' ) as $path ) {
		wp_delete_file( $path );
	}
}

/**
 * The cover that stands for a product or variation, or zero.
 *
 * @param int $product_id Product or variation.
 */
function product_cover( int $product_id ): int {
	return get_option( PRODUCT_COVER_OPTION ) ? cover_attachment( own_shown_book( $product_id ) ) : 0;
}

/**
 * Show the approved cover as the picture of a product. The stored picture stays untouched.
 *
 * @param mixed       $value   Picture of the product.
 * @param \WC_Product $product Product or variation.
 * @return mixed
 */
function product_image_id( $value, $product ) {
	if ( in_shop_api() ) {
		return $value;
	}
	$cover = product_cover( $product->get_id() );
	// The shop falls back to the parent's stored picture without asking again.
	if ( ! $cover && ! $value && $product->get_parent_id() ) {
		$cover = product_cover( $product->get_parent_id() );
	}
	return $cover ? $cover : public_picture( $value );
}

/**
 * A picture that the earlier cover plugin had tied to a book stood only for its approved cover.
 * Without an approved cover the placeholder stands in. While the copy of an approved cover is
 * still missing, the stored picture stays.
 *
 * @param mixed $value Stored picture.
 * @return mixed
 */
function public_picture( $value ) {
	if ( ! $value || ! get_option( PRODUCT_COVER_OPTION ) || ! get_post_meta( (int) $value, '_avarello_publileaf_cover', true ) ) {
		return $value;
	}
	$book = (int) get_post_meta( (int) $value, '_avarello_publileaf_cover', true );
	$copy = cover_attachment( $book );
	if ( $copy ) {
		return $copy;
	}
	return Catalogue\public_cover( $book ) ? $value : (int) get_option( 'woocommerce_placeholder_image', 0 );
}

/**
 * Make every cover copy the shop shows in one run, instead of a few with each page view.
 *
 * @return array{ready: int, missing: int[]} Number of books with a copy, and the books with an
 *                                           approved cover whose copy could not be made.
 */
function make_cover_copies(): array {
	$books = array();
	$query = array(
		'post_type'      => PRODUCT_TYPES,
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	);
	foreach ( get_posts( $query ) as $id ) {
		$books[] = own_shown_book( (int) $id );
		$books[] = (int) get_post_meta( (int) get_post_meta( $id, '_thumbnail_id', true ), '_avarello_publileaf_cover', true );
	}
	$result = array(
		'ready'   => 0,
		'missing' => array(),
	);
	$all    = static fn(): int => PHP_INT_MAX;
	add_filter( 'publileaf_cover_copies_per_request', $all, PHP_INT_MAX );
	foreach ( array_unique( array_filter( $books ) ) as $book ) {
		if ( ! Catalogue\public_cover( $book ) ) {
			continue;
		}
		if ( cover_attachment( $book ) ) {
			++$result['ready'];
		} else {
			$result['missing'][] = $book;
		}
	}
	remove_filter( 'publileaf_cover_copies_per_request', $all, PHP_INT_MAX );
	return $result;
}

/**
 * Note which API routes are running, so that in_shop_api() can tell.
 *
 * @param mixed            $response Response.
 * @param mixed            $handler  Route handler.
 * @param \WP_REST_Request $request  Request.
 * @return mixed
 */
function enter_api_route( $response, $handler, $request ) {
	$GLOBALS['publileaf_api_routes'][] = $request->get_route();
	return $response;
}

/**
 * The route is done.
 *
 * @param mixed $response Response.
 * @return mixed
 */
function leave_api_route( $response ) {
	array_pop( $GLOBALS['publileaf_api_routes'] );
	return $response;
}

/**
 * Whether the shop's management API is answering. What it reads may be saved back, so it gets the
 * stored picture. The Store API, which the cart shows, is not meant.
 */
function in_shop_api(): bool {
	$routes = (array) ( $GLOBALS['publileaf_api_routes'] ?? array() );
	$route  = (string) end( $routes );
	return str_starts_with( $route, '/wc-analytics/' )
		|| ( str_starts_with( $route, '/wc/' ) && ! str_starts_with( $route, '/wc/store' ) );
}

/**
 * The same for themes and feeds that ask WordPress for the featured image of a product.
 * The edit screens keep the stored one, so that saving never writes the copy into the shop.
 *
 * @param mixed                  $value Featured image.
 * @param \WP_Post|int|null|bool $post  Post.
 * @return mixed
 */
function product_thumbnail_id( $value, $post ) {
	if ( is_admin() || wp_is_serving_rest_request() ) {
		return $value;
	}
	$post = get_post( $post );
	if ( ! $post || 'product' !== $post->post_type ) {
		return $value;
	}
	$cover = product_cover( $post->ID );
	return $cover ? $cover : public_picture( $value );
}

/**
 * A changed or withdrawn approval takes its copy along at once.
 *
 * @param mixed  $meta_ids Changed rows.
 * @param int    $post_id  Post.
 * @param string $key      Meta key.
 */
function cover_approval_changed( $meta_ids, $post_id, $key ): void {
	if ( Catalogue\PUBLIC_COVER_META === $key ) {
		drop_cover_copies( (int) $post_id );
	}
}

/**
 * A book that is no longer a draft has no approved cover.
 *
 * @param string   $new_status New status.
 * @param string   $old_status Old status.
 * @param \WP_Post $post       Post.
 */
function cover_book_status( $new_status, $old_status, $post ): void {
	if ( Catalogue\BOOK_TYPE === $post->post_type && 'draft' !== $new_status ) {
		drop_cover_copies( $post->ID );
	}
}

/**
 * Switching the cover off removes the copies.
 */
function cover_switched(): void {
	if ( ! get_option( PRODUCT_COVER_OPTION ) ) {
		drop_cover_copies();
	}
}

/**
 * Where the shop offers a book: the products and variations that show it, published ones first.
 *
 * @param int $book_id Book.
 * @return array{live: bool, url: string}|null Null when no product shows the book.
 */
function shop_state( int $book_id ): ?array {
	if ( ! function_exists( 'wc_get_product' ) ) {
		return null;
	}
	$ids = get_posts(
		array(
			'post_type'      => PRODUCT_TYPES,
			'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => 50,
			'fields'         => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery -- On the book list only, for one book.
			'meta_query'     => array(
				'relation' => 'OR',
				array(
					'key'   => SHOWN_BOOK_META,
					'value' => $book_id,
				),
				array(
					'key'   => RELEASE_BOOK_META,
					'value' => $book_id,
				),
			),
		)
	);
	$ids[] = (int) get_post_meta( $book_id, LINKED_META, true );
	$state = null;
	foreach ( array_filter( array_map( 'intval', $ids ) ) as $id ) {
		$parent = 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : $id;
		// A product that was since given to another book does not count.
		if ( 'product' !== get_post_type( $parent ) || own_shown_book( $id ) !== $book_id || 'trash' === get_post_status( $parent ) ) {
			continue;
		}
		if ( 'publish' === get_post_status( $id ) && 'publish' === get_post_status( $parent ) ) {
			return array(
				'live' => true,
				'url'  => (string) get_permalink( $parent ),
			);
		}
		if ( null === $state && current_user_can( 'edit_post', $parent ) ) {
			$state = array(
				'live' => false,
				'url'  => edit_link( $parent ),
			);
		}
	}
	return $state;
}

/**
 * Copy the connections that the earlier add-on plugins stored, where PubliLeaf has none yet.
 * Their fields stay as they are.
 *
 * @return int Number of products connected.
 */
function take_over_shop_links(): int {
	$count   = 0;
	$connect = static function ( int $product_id, int $book_id ) use ( &$count ): void {
		if ( $book_id > 0 && Catalogue\BOOK_TYPE === get_post_type( $book_id )
			&& ! metadata_exists( 'post', $product_id, SHOWN_BOOK_META ) ) {
			update_post_meta( $product_id, SHOWN_BOOK_META, $book_id );
			++$count;
		}
	};
	$query   = array(
		'post_type'      => PRODUCT_TYPES,
		'post_status'    => array_values( get_post_stati() ),
		'posts_per_page' => -1,
		'fields'         => 'ids',
	);
	foreach ( get_posts( $query + array( 'meta_key' => '_avarello_publileaf_book' ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
		$connect( (int) $id, (int) get_post_meta( $id, '_avarello_publileaf_book', true ) );
	}
	// Products whose picture the earlier cover plugin had tied to a book.
	foreach ( get_posts( $query + array( 'meta_key' => '_thumbnail_id' ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
		$connect( (int) $id, (int) get_post_meta( (int) get_post_meta( $id, '_thumbnail_id', true ), '_avarello_publileaf_cover', true ) );
	}
	return $count;
}
