<?php
/**
 * Explicitly approved public metadata, separate from private drafts and EPUB editions.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Embeds;
use PubliLeaf\Import;
use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

const PUBLIC_LISTING_META = '_publileaf_public_listing';
const LISTINGS_PER_PAGE = 12;
// The book files a person had before them when they approved the entry. Private, unlike the entry.
const REVIEWED_FILES_META = '_publileaf_reviewed_files';

/**
 * One book file by its type and content, or an empty string.
 *
 * @param array $edition Edition record.
 */
function file_token( array $edition ): string {
	$digest = $edition['digest'] ?? '';
	return $digest ? Import\edition_format( $edition ) . ':' . $digest : '';
}

/**
 * Whether the entry was approved while this file was the one of the book.
 *
 * @param int    $book_id Book.
 * @param string $format  Publication format.
 * @param string $digest  SHA-256 of the file.
 */
function file_was_reviewed( int $book_id, string $format, string $digest ): bool {
	return in_array( $format . ':' . $digest, (array) get_post_meta( $book_id, REVIEWED_FILES_META, true ), true );
}

/**
 * Whether any file is noted. Approvals from before the note existed have none.
 *
 * @param int $book_id Book.
 */
function has_reviewed_files( int $book_id ): bool {
	return (bool) get_post_meta( $book_id, REVIEWED_FILES_META, true );
}

/**
 * What to say about the book file where a public entry is confirmed again, or an empty string.
 * Approving the entry notes the file as checked, so nobody should do that unawares.
 *
 * @param int $book_id Book.
 */
function file_warning( int $book_id ): string {
	$now = file_token( Import\edition( $book_id ) );
	if ( '' === $now || null === public_listing( $book_id ) ) {
		return '';
	}
	$noted = array_values( array_filter( (array) get_post_meta( $book_id, REVIEWED_FILES_META, true ) ) );
	if ( ! $noted ) {
		return __( 'PubliLeaf has no note of which book file was there at the last approval. Check the file before you confirm.', 'publileaf' );
	}
	return end( $noted ) === $now ? '' : __( 'The book file has changed since the last approval. Check it before you confirm.', 'publileaf' );
}

function public_listing( int $book_id ): ?array {
	$book = $book_id > 0 ? get_post( $book_id ) : null;
	if ( ! $book || BOOK_TYPE !== $book->post_type || 'draft' !== $book->post_status ) {
		return null;
	}
	$record = get_post_meta( $book_id, PUBLIC_LISTING_META, true );
	if ( ! is_array( $record ) || ! isset( $record['title'], $record['author'], $record['summary'] ) || '' === $record['title'] ) {
		return null;
	}
	return $record;
}

/**
 * Publish the catalogue fields.
 *
 * @param int         $book_id Book ID.
 * @param string      $title   Public title.
 * @param string      $author  Public author credit.
 * @param string      $summary Public summary.
 * @param array|null  $details Validated optional details, or null to keep the approved ones.
 * @param string|null $seen    file_token() of the file the person was shown, or null for the file
 *                             the book has now. An empty string notes no file.
 */
function approve_listing( int $book_id, string $title, string $author, string $summary, ?array $details = null, ?string $seen = null ): bool {
	if ( ! current_user_can( PUBLISH_BOOKS ) || ! editable_draft( $book_id ) ) {
		return false;
	}

	$record = listing_fields( $title, $author, $summary );
	if ( null !== $record ) {
		$record += $details ?? array_intersect_key( public_listing( $book_id ) ?? array(), array_flip( DETAIL_KEYS ) );
	}
	if ( null === $record || ! ( update_post_meta( $book_id, PUBLIC_LISTING_META, wp_slash( $record ) ) || $record === public_listing( $book_id ) ) ) {
		return false;
	}
	$seen ??= file_token( Import\edition( $book_id ) );
	if ( preg_match( '/\A(epub|cbz|pdf):[a-f0-9]{64}\z/', $seen ) ) {
		// Without a note there is an empty string, which is dropped with an earlier entry of this file.
		$known = array_values( array_diff( (array) get_post_meta( $book_id, REVIEWED_FILES_META, true ), array( $seen, '' ) ) );
		// Without the note the shop asks to check the file again, so a failure to save stops nothing.
		update_post_meta( $book_id, REVIEWED_FILES_META, array_slice( array_merge( $known, array( $seen ) ), -20 ) );
	}
	return true;
}

function listing_fields( string $title, string $author, string $summary ): ?array {
	// Browsers send a line break as two characters and count it as one.
	$title   = sanitize_text_field( $title );
	$author  = sanitize_text_field( $author );
	$summary = sanitize_textarea_field( str_replace( "\r\n", "\n", $summary ) );
	if ( 1 !== preg_match( '/\A.{1,200}\z/us', $title ) || 1 !== preg_match( '/\A.{0,200}\z/us', $author )
		|| 1 !== preg_match( '/\A.{0,1000}\z/us', $summary ) ) {
		return null;
	}

	return array(
		'title'   => $title,
		'author'  => $author,
		'summary' => $summary,
	);
}

function withdraw_listing( int $book_id ): bool {
	if ( ! current_user_can( PUBLISH_BOOKS ) || ! editable_draft( $book_id ) ) {
		return false;
	}

	// A withdrawn approval covers no file any more.
	delete_post_meta( $book_id, REVIEWED_FILES_META );
	return delete_post_meta( $book_id, PUBLIC_LISTING_META ) || ! metadata_exists( 'post', $book_id, PUBLIC_LISTING_META );
}

/**
 * Keep text from books and visitors from being run as a shortcode.
 *
 * WordPress runs shortcodes over finished page content, attribute values included. Browsers
 * show &#091; as the bracket it stands for. Unlike &#91;, do_shortcode() never turns it back.
 *
 * @param string $markup Escaped public markup, or a text that is stored for a public page.
 */
function without_shortcodes( string $markup ): string {
	return str_replace( '[', '&#091;', $markup );
}

function book_shortcode( array|string $attributes = array() ): string {
	$attributes = (array) $attributes;
	$id         = filter_var( $attributes['id'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	$listing    = is_int( $id ) ? public_listing( $id ) : null;
	if ( ! $listing ) {
		return '';
	}
	wp_enqueue_style( 'publileaf-appearance' );
	return without_shortcodes( listing_markup( $id, $listing, Embeds\normalize_appearance( 'book', $attributes ) ) );
}

function listing_markup( int $id, array $listing, array $appearance, string $heading = 'h2', bool $in_catalogue = false ): string {
	$page_url = 'h1' === $heading ? '' : book_page_url( $id );
	$classes  = 'publileaf-book publileaf-view-' . ( $in_catalogue ? 'card' : $appearance['view'] ) . ' publileaf-style-' . $appearance['style'];
	// The cover at the top of a book page is the first picture a visitor sees: it must not wait.
	// The widths come from appearance.css.
	$space = '(max-width: 26rem) 100vw, 26rem';
	if ( $in_catalogue ) {
		$space = match ( true ) {
			'list' === $appearance['view'] => '5rem',
			'grid' === $appearance['view'] && '1' !== $appearance['columns'] => '(max-width: 35rem) 7rem, 26rem',
			'grid' === $appearance['view'] => $space,
			default => '100vw',
		};
	}
	$cover = cover_markup( $id, 'h1' === $heading, $space );
	ob_start();
	?>
	<article class="<?php echo esc_attr( $classes ); ?>">
		<?php
		$name = esc_html( $listing['title'] );
		if ( 'h1' === $heading ) {
			// The class under which themes style the title of a page.
			echo '<h1 class="wp-block-post-title" dir="auto">' . $name . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		}
		echo $cover; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by its renderer.
		?>
		<div class="publileaf-book-content">
			<?php
			if ( '' !== $page_url ) {
				$name = '<a href="' . esc_url( $page_url ) . '">' . $name . '</a>';
			}
			// The title and its link are escaped above.
			if ( 'h1' !== $heading ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<' . tag_escape( $heading ) . ' dir="auto">' . $name . '</' . tag_escape( $heading ) . '>';
			}
			?>
			<?php if ( '' !== $listing['author'] ) : ?>
				<p class="publileaf-book-author" dir="auto"><?php echo esc_html( $listing['author'] ); ?></p>
			<?php endif; ?>
			<?php if ( $appearance['show_description'] && '' !== $listing['summary'] ) : ?>
				<p class="publileaf-book-summary" dir="auto"><?php echo nl2br( esc_html( $listing['summary'] ) ); ?></p>
			<?php endif; ?>
			<?php
			if ( 'detail' === $appearance['view'] && ! $in_catalogue ) {
				// The renderer escapes every label and value.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo details_markup( $listing );
			}
			$link = $appearance['show_sample'] ? sample_shortcode( array( 'id' => $id ) ) : '';
			if ( '' !== $link ) {
				// The renderer escapes its own URL and link text.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<p>' . $link . '</p>';
			}
			if ( ! $in_catalogue ) {
				// The renderer escapes every address and name.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo retailers_markup( $listing );
			}
			// The sales adapter renders only an available public product and escapes its markup.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo \PubliLeaf\Commerce\purchase_markup( $id );
			if ( 'h1' === $heading ) {
				// The form escapes every value.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo \PubliLeaf\Reservations\form_markup( $id );
			}
			?>
		</div>
	</article>
	<?php
	return ob_get_clean();
}

function catalogue_shortcode( array|string $attributes = array() ): string {
	$attributes = (array) $attributes;
	$appearance = Embeds\normalize_appearance( 'catalog', $attributes );
	// The preview inside wp-admin shows what visitors see. It searches nothing, and its search form, which
	// still reads every field, cannot be used there.
	$preview    = is_admin() && ! wp_doing_ajax();
	$searchable = ( $preview || ! is_admin() ) && ! in_array( strtolower( (string) ( $attributes['filters'] ?? '' ) ), array( 'no', '0', 'false' ), true );
	$requested  = filter_input( INPUT_GET, 'publileaf_page', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 10000 ) ) );
	$page       = is_int( $requested ) ? $requested : 1;
	$query      = $searchable && ! $preview ? catalogue_query() : array_fill_keys( array( 'q', 'language', 'series', 'category', 'sort' ), '' );
	$active     = array_filter( $query, 'strlen' );
	$index      = $searchable ? catalogue_index() : array();

	if ( $active ) {
		$selected = select_listings( $index, $query );
		$total    = count( $selected );
		// A bookmarked page can fall behind the end of the results.
		$page  = min( $page, max( 1, (int) ceil( $total / LISTINGS_PER_PAGE ) ) );
		$shown = array_slice( $selected, ( $page - 1 ) * LISTINGS_PER_PAGE, LISTINGS_PER_PAGE, true );
		$pages = (int) ceil( $total / LISTINGS_PER_PAGE );
	} else {
		// Without a search, only one page of books is loaded.
		$books    = array(
			'post_type'              => BOOK_TYPE,
			'post_status'            => 'draft',
			'meta_key'               => PUBLIC_LISTING_META,
			'posts_per_page'         => LISTINGS_PER_PAGE,
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'update_post_term_cache' => false,
		);
		$listings = new \WP_Query( $books + array( 'paged' => $page ) );
		if ( ! $listings->posts && $page > 1 ) {
			// A bookmarked page can fall behind the end of the catalogue. An empty
			// result does not say how many pages there are, so ask the first one.
			$listings = new \WP_Query( $books + array( 'paged' => 1 ) );
			$page     = max( 1, (int) $listings->max_num_pages );
			if ( $page > 1 ) {
				$listings = new \WP_Query( $books + array( 'paged' => $page ) );
			}
		}
		$shown = array();
		foreach ( $listings->posts as $book ) {
			$listing = public_listing( $book->ID );
			if ( $listing ) {
				$shown[ $book->ID ] = $listing;
			}
		}
		$pages = (int) $listings->max_num_pages;
	}

	$items   = '';
	$heading = catalogue_heading();
	foreach ( $shown as $id => $listing ) {
		$items .= listing_markup( $id, $listing, $appearance, $heading, true );
	}
	if ( '' === $items && ! $active ) {
		return '';
	}

	wp_enqueue_style( 'publileaf-appearance' );
	$classes   = 'publileaf-catalogue publileaf-view-' . $appearance['view'] . ' publileaf-columns-' . $appearance['columns'];
	$base      = catalogue_address();
	$arguments = array();
	foreach ( $active as $key => $value ) {
		$arguments[ 'publileaf_' . $key ] = rawurlencode( $value );
	}
	$filtered = add_query_arg( $arguments, $base );
	$previous = $page > 1 ? add_query_arg( 'publileaf_page', $page - 1, $filtered ) : '';
	$next     = $page < $pages ? add_query_arg( 'publileaf_page', $page + 1, $filtered ) : '';
	ob_start();
	?>
	<div class="<?php echo esc_attr( $classes ); ?>">
		<?php
		if ( $searchable && count( $index ) > 1 ) {
			$form = catalogue_search_form( $index, $query, $base );
			// The form escapes every value.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $preview ? '<div inert>' . $form . '</div>' : $form;
		}
		?>
		<?php if ( '' === $items ) : ?>
			<p<?php echo Localization\ui_language_attribute(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute. ?>><?php esc_html_e( 'No books match your search.', 'publileaf' ); ?></p>
		<?php endif; ?>
		<div class="publileaf-catalogue-items">
			<?php
			// Cards escape their public fields individually.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $items;
			?>
		</div>
		<?php if ( $previous || $next ) : ?>
			<nav<?php echo Localization\ui_language_attribute(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed attribute or nothing. ?> aria-label="<?php esc_attr_e( 'Catalogue pages', 'publileaf' ); ?>">
				<?php if ( $previous ) : ?>
					<a href="<?php echo esc_url( $previous ); ?>"><?php esc_html_e( 'Previous page', 'publileaf' ); ?></a>
				<?php endif; ?>
				<?php if ( $next ) : ?>
					<a href="<?php echo esc_url( $next ); ?>"><?php esc_html_e( 'Next page', 'publileaf' ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	</div>
	<?php
	return without_shortcodes( ob_get_clean() );
}


/**
 * The address a catalogue searches and pages on: its page, or the archive that shows it.
 */
function catalogue_address(): string {
	// The number of a category or an author is not that of a page.
	if ( ( is_archive() || is_search() ) && ! is_feed() && isset( $_SERVER['REQUEST_URI'] ) ) {
		$home    = wp_parse_url( home_url() );
		$port    = isset( $home['port'] ) ? ':' . $home['port'] : '';
		$request = '/' . ltrim( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '/' );
		$own     = array( 'publileaf_q', 'publileaf_language', 'publileaf_series', 'publileaf_category', 'publileaf_sort', 'publileaf_page' );
		return remove_query_arg( $own, $home['scheme'] . '://' . $home['host'] . $port . $request );
	}
	$page = get_queried_object();
	return get_permalink( $page instanceof \WP_Post ? $page->ID : 0 ) ?: home_url( '/' );
}

/**
 * The heading level of the book titles in a catalogue: right after the title of the page, or one
 * level further down when the page text has a subheading above the catalogue.
 */
function catalogue_heading(): string {
	$page = get_queried_object();
	// A catalogue can also come from a saved snippet.
	$embed = '/\[publileaf_(?:catalog|snippet)|<!-- wp:publileaf\/(?:catalog|snippet)/';
	$above = $page instanceof \WP_Post ? preg_split( $embed, $page->post_content )[0] : '';
	return preg_match( '/<h2[\s>]/i', $above ) ? 'h3' : 'h2';
}

/**
 * Make pages with a direct catalogue shortcode revalidate after withdrawal.
 */
function catalogue_cache_headers(): void {
	if ( ! is_singular() ) {
		return;
	}

	$page = get_queried_object();
	if ( $page instanceof \WP_Post && ( has_shortcode( $page->post_content, 'publileaf_catalogue' )
		|| has_shortcode( $page->post_content, 'publileaf_catalog' )
		|| has_shortcode( $page->post_content, 'publileaf_book' )
		|| has_shortcode( $page->post_content, 'publileaf_cover' )
		|| has_shortcode( $page->post_content, 'publileaf_sample' )
		|| has_shortcode( $page->post_content, 'publileaf_snippet' )
		|| has_shortcode( $page->post_content, 'publileaf_notify' )
		|| has_block( 'publileaf/book', $page ) || has_block( 'publileaf/catalog', $page )
		|| has_block( 'publileaf/sample', $page ) || has_block( 'publileaf/snippet', $page ) ) ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}
}
