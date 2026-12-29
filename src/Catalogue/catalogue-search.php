<?php
/**
 * Search, filter and sort the approved catalogue entries.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

const CATALOGUE_SORTS = array( 'newest', 'title', 'series' );

// Search, filters and sorting look at this many of the newest approved entries.
const CATALOGUE_SEARCH_LIMIT = 2000;

/**
 * The public fields of the approved entries, newest draft first.
 *
 * Only the listing records are read, in one query, and their number is bounded:
 * catalogue pages are not cached and anyone can request them.
 *
 * @return array<int, array> Listings keyed by book ID.
 */
function catalogue_index(): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Loading every post and all its meta would cost far more; a withdrawal must apply at once.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT p.ID, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status = 'draft' ORDER BY p.ID DESC LIMIT %d",
			PUBLIC_LISTING_META,
			BOOK_TYPE,
			CATALOGUE_SEARCH_LIMIT
		)
	);

	$listings = array();
	foreach ( (array) $rows as $row ) {
		$listing = maybe_unserialize( $row->meta_value );
		if ( is_array( $listing ) && isset( $listing['title'], $listing['author'], $listing['summary'] ) && '' !== $listing['title'] ) {
			$listings[ (int) $row->ID ] = $listing;
		}
	}
	return $listings;
}

/**
 * What the visitor asked for.
 */
function catalogue_query(): array {
	$query = array();
	foreach ( array( 'q', 'language', 'series', 'category', 'sort' ) as $key ) {
		$value         = \PubliLeaf\request_string( INPUT_GET, 'publileaf_' . $key, 'sanitize_text_field' );
		$value         = is_string( $value ) ? sanitize_text_field( $value ) : '';
		$query[ $key ] = preg_match( '/\A.{1,200}\z/us', $value ) ? $value : '';
	}
	if ( ! in_array( $query['sort'], CATALOGUE_SORTS, true ) ) {
		$query['sort'] = '';
	}
	return $query;
}

/**
 * Apply search, filters and order.
 *
 * @param array $listings Listings keyed by book ID, newest first.
 * @param array $query    Result of catalogue_query().
 */
function select_listings( array $listings, array $query ): array {
	$words    = array_filter( (array) preg_split( '/\s+/u', $query['q'] ), 'strlen' );
	$listings = array_filter(
		$listings,
		static function ( array $listing ) use ( $query, $words ): bool {
			if ( ( '' !== $query['language'] && ( $listing['language'] ?? '' ) !== $query['language'] )
				|| ( '' !== $query['series'] && ( $listing['series'] ?? '' ) !== $query['series'] )
				|| ( '' !== $query['category'] && ! in_array( $query['category'], $listing['categories'] ?? array(), true ) ) ) {
				return false;
			}
			$text = implode(
				"\n",
				array_merge(
					array( $listing['title'], $listing['author'], $listing['summary'], $listing['series'] ?? '', $listing['isbn'] ?? '' ),
					$listing['categories'] ?? array()
				)
			);
			// Every word must appear somewhere; the u flag makes the comparison case-insensitive beyond ASCII.
			foreach ( $words as $word ) {
				// ISBNs are stored without the hyphens that books print.
				$digits = str_replace( '-', '', $word );
				if ( ! preg_match( '/' . preg_quote( $word, '/' ) . '/iu', $text )
					&& ! ( preg_match( '/\A[0-9-]{9,}[0-9Xx]\z/', $word ) && false !== stripos( $listing['isbn'] ?? '', $digits ) ) ) {
					return false;
				}
			}
			return true;
		}
	);

	if ( 'title' === $query['sort'] ) {
		uasort( $listings, static fn( array $a, array $b ): int => compare_names( $a['title'], $b['title'] ) );
	} elseif ( 'series' === $query['sort'] ) {
		// Series first, by volume; single books follow by title.
		uasort( $listings, __NAMESPACE__ . '\\compare_series' );
	}
	return $listings;
}

/**
 * Order by series and volume; books outside a series follow.
 *
 * @param array $a First listing.
 * @param array $b Second listing.
 */
function compare_series( array $a, array $b ): int {
	$order = isset( $b['series'] ) <=> isset( $a['series'] );
	if ( 0 === $order ) {
		$order = compare_names( $a['series'] ?? '', $b['series'] ?? '' );
	}
	if ( 0 === $order ) {
		$order = ( $a['volume'] ?? PHP_INT_MAX ) <=> ( $b['volume'] ?? PHP_INT_MAX );
	}
	return 0 === $order ? compare_names( $a['title'], $b['title'] ) : $order;
}

/**
 * Order names naturally, with accented letters next to their base letter.
 *
 * @param string $a First name.
 * @param string $b Second name.
 */
function compare_names( string $a, string $b ): int {
	return strnatcasecmp( remove_accents( $a ), remove_accents( $b ) );
}

/**
 * The search form. It only offers filters that the approved entries can answer.
 *
 * @param array  $listings All approved entries.
 * @param array  $query    Current request.
 * @param string $base     Address of the catalogue page.
 */
function catalogue_search_form( array $listings, array $query, string $base ): string {
	$languages  = array();
	$series     = array();
	$categories = array();
	foreach ( $listings as $listing ) {
		if ( isset( $listing['language'], book_languages()[ $listing['language'] ] ) ) {
			$languages[ $listing['language'] ] = book_languages()[ $listing['language'] ];
		}
		if ( isset( $listing['series'] ) ) {
			$series[ $listing['series'] ] = $listing['series'];
		}
		foreach ( $listing['categories'] ?? array() as $category ) {
			$categories[ $category ] = $category;
		}
	}
	uasort( $languages, __NAMESPACE__ . '\\compare_names' );
	uasort( $series, __NAMESPACE__ . '\\compare_names' );
	uasort( $categories, __NAMESPACE__ . '\\compare_names' );

	$id      = wp_unique_id( 'publileaf-search-' );
	$selects = array(
		'language' => array( __( 'Language', 'publileaf' ), __( 'All languages', 'publileaf' ), $languages ),
		'series'   => array( __( 'Series', 'publileaf' ), __( 'All series', 'publileaf' ), $series ),
		'category' => array( __( 'Category', 'publileaf' ), __( 'All categories', 'publileaf' ), $categories ),
		'sort'     => array(
			__( 'Sort by', 'publileaf' ),
			__( 'Newest', 'publileaf' ),
			array( 'title' => __( 'Title', 'publileaf' ) ) + ( $series ? array( 'series' => __( 'Series and volume', 'publileaf' ) ) : array() ),
		),
	);
	// A GET form replaces the query string, so arguments of a plain permalink travel as fields.
	$keep = array();
	wp_parse_str( (string) wp_parse_url( $base, PHP_URL_QUERY ), $keep );
	// A list becomes one field for each of its values.
	$keep = array_map( static fn( string $field ): array => array_map( 'urldecode', explode( '=', $field, 2 ) ), array_filter( explode( '&', http_build_query( $keep, '', '&' ) ) ) );

	ob_start();
	?>
	<form class="publileaf-catalogue-search" role="search" method="get" action="<?php echo esc_url( strtok( $base, '?' ) ); ?>"<?php echo Localization\ui_language_attribute(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute. ?>>
		<?php foreach ( $keep as list( $name, $value ) ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
		<?php endforeach; ?>
		<p><label for="<?php echo esc_attr( $id ); ?>-q"><?php esc_html_e( 'Search books', 'publileaf' ); ?></label>
			<input type="search" id="<?php echo esc_attr( $id ); ?>-q" name="publileaf_q" maxlength="200" value="<?php echo esc_attr( $query['q'] ); ?>"></p>
		<?php foreach ( $selects as $key => list( $label, $all, $options ) ) : ?>
			<?php
			if ( ! $options ) {
				continue;
			}
			?>
			<p><label for="<?php echo esc_attr( $id . '-' . $key ); ?>"><?php echo esc_html( $label ); ?></label>
				<select id="<?php echo esc_attr( $id . '-' . $key ); ?>" name="publileaf_<?php echo esc_attr( $key ); ?>">
					<option value=""><?php echo esc_html( $all ); ?></option>
					<?php foreach ( $options as $value => $text ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $query[ $key ], (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select></p>
		<?php endforeach; ?>
		<p><button type="submit" class="wp-element-button"><?php esc_html_e( 'Show books', 'publileaf' ); ?></button>
			<?php if ( array_filter( $query, 'strlen' ) ) : ?>
				<a href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Show all books', 'publileaf' ); ?></a>
			<?php endif; ?>
		</p>
	</form>
	<?php
	return ob_get_clean();
}
