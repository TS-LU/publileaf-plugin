<?php
/**
 * Share previews, structured data and the sitemap for book pages.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

const COVER_FILE_VAR = 'publileaf_cover_file';

/**
 * Connect discovery features to WordPress.
 */
function register_book_discovery_hooks(): void {
	add_filter( 'query_vars', __NAMESPACE__ . '\\cover_file_query_vars' );
	add_action( 'parse_request', __NAMESPACE__ . '\\serve_cover_file' );
	add_action( 'init', __NAMESPACE__ . '\\register_book_sitemap' );
}

/**
 * Allow the public cover query variable.
 *
 * @param array $vars Public query variables.
 */
function cover_file_query_vars( array $vars ): array {
	$vars[] = COVER_FILE_VAR;
	return $vars;
}

/**
 * The approved cover at a front-end address. Crawlers may not fetch wp-admin addresses, and some
 * websites close wp-admin for visitors.
 *
 * @param int $book_id Book ID.
 * @param int $width   One of the smaller widths, or 0 for the cover as approved.
 */
function cover_file_url( int $book_id, int $width = 0 ): string {
	$cover = public_cover( $book_id );
	if ( ! $cover ) {
		return '';
	}
	return add_query_arg(
		array(
			COVER_FILE_VAR => $book_id,
			'v'            => substr( $cover['revision'] ?? $cover['digest'], 0, 12 ),
		) + ( $width ? array( 'size' => $width ) : array() ),
		home_url( '/' )
	);
}

/**
 * Answer a cover file request.
 *
 * @param \WP $request Parsed request.
 */
function serve_cover_file( \WP $request ): void {
	if ( ! isset( $request->query_vars[ COVER_FILE_VAR ] ) ) {
		return;
	}
	keep_out_of_page_cache();
	send_public_cover( filter_var( $request->query_vars[ COVER_FILE_VAR ], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) );
}

/**
 * Print the description, share preview and structured data of a book page.
 */
function book_page_metadata(): void {
	$id      = requested_book();
	$listing = public_listing( $id );
	// Sites whose SEO plugin already prints these tags can switch them off.
	if ( ! $listing || ! apply_filters( 'publileaf_book_page_metadata', true, $id ) ) {
		return;
	}

	$url         = book_page_url( $id );
	$image       = cover_file_url( $id );
	$cover       = public_cover( $id );
	$description = wp_html_excerpt( trim( (string) preg_replace( '/\s+/u', ' ', $listing['summary'] ) ), 300, '…' );

	$names = array(
		'og:type'      => 'book',
		'og:title'     => $listing['title'],
		'og:url'       => $url,
		'og:site_name' => get_bloginfo( 'name', 'display' ),
		'og:locale'    => get_locale(),
	);
	if ( '' !== $description ) {
		$names['og:description'] = $description;
		echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
	}
	if ( '' !== $image ) {
		$names['og:image']        = $image;
		$names['og:image:width']  = (string) $cover['width'];
		$names['og:image:height'] = (string) $cover['height'];
		$names['og:image:alt']    = $cover['alt'];
	}
	if ( ! empty( $listing['isbn'] ) ) {
		$names['book:isbn'] = $listing['isbn'];
	}
	foreach ( $names as $property => $content ) {
		echo '<meta property="' . esc_attr( $property ) . '" content="' . esc_attr( $content ) . '">' . "\n";
	}
	echo '<meta name="twitter:card" content="' . ( '' === $image ? 'summary' : 'summary_large_image' ) . '">' . "\n";

	// Hex escapes keep any entered text from closing the script element.
	wp_print_inline_script_tag(
		(string) wp_json_encode( book_structured_data( $listing, $url, $image ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ),
		array( 'type' => 'application/ld+json' )
	);
}

/**
 * The approved entry as a schema.org Book.
 *
 * @param array  $listing Approved listing.
 * @param string $url     Book page address.
 * @param string $image   Cover address, or an empty string.
 */
function book_structured_data( array $listing, string $url, string $image ): array {
	$data = array(
		'@context' => 'https://schema.org',
		'@type'    => 'Book',
		'name'     => $listing['title'],
		'url'      => $url,
	);
	if ( '' !== $listing['author'] ) {
		$data['author'] = array(
			'@type' => 'Person',
			'name'  => $listing['author'],
		);
	}
	$data += array_filter(
		array(
			'description' => $listing['summary'],
			'image'       => $image,
			'isbn'        => $listing['isbn'] ?? '',
			'inLanguage'  => $listing['language'] ?? '',
			'genre'       => $listing['categories'] ?? array(),
		)
	);
	if ( ! empty( $listing['series'] ) ) {
		$data['isPartOf'] = array(
			'@type' => 'BookSeries',
			'name'  => $listing['series'],
		);
		if ( ! empty( $listing['volume'] ) ) {
			$data['position'] = $listing['volume'];
		}
	}
	return $data;
}

/**
 * Add book pages to the WordPress sitemap.
 */
function register_book_sitemap(): void {
	require_once __DIR__ . '/class-book-sitemap.php';
	wp_register_sitemap_provider( 'books', new Book_Sitemap() );
}
