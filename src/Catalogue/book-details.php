<?php
/**
 * Optional public book details that are approved together with the catalogue entry.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

const DETAIL_KEYS    = array( 'isbn', 'series', 'volume', 'language', 'categories', 'retailers' );
const RETAILER_LIMIT = 6;

/**
 * Publication languages offered for a book.
 */
function book_languages(): array {
	return array(
		'de' => __( 'German', 'publileaf' ),
		'fr' => __( 'French', 'publileaf' ),
		'lb' => __( 'Luxembourgish', 'publileaf' ),
		'en' => __( 'English', 'publileaf' ),
		'nl' => __( 'Dutch', 'publileaf' ),
		'it' => __( 'Italian', 'publileaf' ),
		'es' => __( 'Spanish', 'publileaf' ),
		'pt' => __( 'Portuguese', 'publileaf' ),
		'pl' => __( 'Polish', 'publileaf' ),
	);
}

/**
 * An ISBN-10 or ISBN-13 without separators, or null when the check digit is wrong.
 *
 * @param string $isbn Entered ISBN.
 */
function normalize_isbn( string $isbn ): ?string {
	// As it is often copied: with invisible characters, with its name in front, and with other
	// dashes and spaces than typed.
	$isbn = (string) preg_replace( '/\p{Cf}+/u', '', $isbn );
	$isbn = (string) preg_replace( '/\A[\s\x{00A0}]*ISBN(?:[\s\x{00A0}\p{Pd}]*1[03](?=[\s\x{00A0}:]))?[\s\x{00A0}]*:?/iu', '', $isbn );
	$isbn = strtoupper( (string) preg_replace( '/[\s\x{00A0}\p{Pd}\x{2212}]+/u', '', $isbn ) );
	if ( preg_match( '/\A[0-9]{9}[0-9X]\z/', $isbn ) ) {
		$sum = 0;
		foreach ( str_split( $isbn ) as $position => $digit ) {
			$sum += ( 10 - $position ) * ( 'X' === $digit ? 10 : (int) $digit );
		}
		return 0 === $sum % 11 ? $isbn : null;
	}
	if ( preg_match( '/\A97[89][0-9]{10}\z/', $isbn ) ) {
		$sum = 0;
		foreach ( str_split( $isbn ) as $position => $digit ) {
			$sum += (int) $digit * ( $position % 2 ? 3 : 1 );
		}
		return 0 === $sum % 10 ? $isbn : null;
	}
	return null;
}

/**
 * Read an entry of the ISBN field. Only an empty field means that there is no ISBN.
 *
 * @param string $entry Entered value.
 * @return string|null The ISBN without separators, an empty string when the field is empty, or
 *                     null when the entry cannot be read.
 */
function read_isbn( string $entry ): ?string {
	// Generous for a number with its name in front and some characters copied along.
	if ( strlen( $entry ) > 100 || 1 !== preg_match( '//u', $entry ) ) {
		return null;
	}
	return preg_match( '/\A[\s\x{00A0}\p{Cf}]*\z/u', $entry ) ? '' : normalize_isbn( $entry );
}

/**
 * Validate the optional details. Empty values are left out of the result.
 *
 * @param array $input Entered values keyed like the result.
 * @return array|null Details, or null when a value is invalid.
 */
function detail_fields( array $input ): ?array {
	$text    = static fn( string $key ): string => sanitize_text_field( is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '' );
	$details = array();

	$isbn = read_isbn( is_string( $input['isbn'] ?? null ) ? $input['isbn'] : '' );
	if ( null === $isbn ) {
		return null;
	}
	if ( '' !== $isbn ) {
		$details['isbn'] = $isbn;
	}

	$series = $text( 'series' );
	$volume = $text( 'volume' );
	if ( 1 !== preg_match( '/\A.{0,200}\z/us', $series ) || ( '' !== $volume && ( '' === $series || ! preg_match( '/\A[1-9][0-9]{0,3}\z/', $volume ) ) ) ) {
		return null;
	}
	if ( '' !== $series ) {
		$details['series'] = $series;
	}
	if ( '' !== $volume ) {
		$details['volume'] = (int) $volume;
	}

	$language = $text( 'language' );
	if ( '' !== $language ) {
		if ( ! isset( book_languages()[ $language ] ) ) {
			return null;
		}
		$details['language'] = $language;
	}

	$categories = array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $text( 'categories' ) ) ), 'strlen' ) ) );
	if ( count( $categories ) > 8 || preg_grep( '/\A.{1,60}\z/us', $categories, PREG_GREP_INVERT ) ) {
		return null;
	}
	if ( $categories ) {
		$details['categories'] = $categories;
	}

	$retailers = retailer_fields( is_array( $input['retailers'] ?? null ) ? $input['retailers'] : array() );
	if ( null === $retailers ) {
		return null;
	}
	if ( $retailers ) {
		$details['retailers'] = $retailers;
	}

	return $details;
}

/**
 * Validate shop links. Empty rows are dropped; a missing name falls back to the host.
 *
 * @param array $rows Rows with a name and an address.
 * @return array|null Links, or null when a row is invalid.
 */
function retailer_fields( array $rows ): ?array {
	$links = array();
	foreach ( $rows as $row ) {
		$name = sanitize_text_field( is_string( $row['name'] ?? null ) ? $row['name'] : '' );
		$url  = trim( is_string( $row['url'] ?? null ) ? $row['url'] : '' );
		if ( '' === $name && '' === $url ) {
			continue;
		}
		$parts = wp_parse_url( $url );
		if ( strlen( $url ) > 500 || preg_match( '/[\s<>"\\\\]/', $url ) || ! is_array( $parts )
			|| ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'https', 'http' ), true )
			|| empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		if ( '' === $name ) {
			// A long host is shortened so that the saved row stays valid.
			$name = mb_substr( (string) preg_replace( '/\Awww\./i', '', $parts['host'] ), 0, 80 );
		}
		if ( 1 !== preg_match( '/\A.{1,80}\z/us', $name ) ) {
			return null;
		}
		// Escaping can lengthen an address, so the stored form must pass the limit too.
		$url = esc_url_raw( $url, array( 'https', 'http' ) );
		if ( strlen( $url ) > 500 ) {
			return null;
		}
		$links[] = array(
			'name' => $name,
			'url'  => $url,
		);
	}
	return count( $links ) > RETAILER_LIMIT ? null : $links;
}

/**
 * Links to shops that sell the book, or an empty string.
 *
 * @param array $listing Approved listing.
 */
function retailers_markup( array $listing ): string {
	$items = '';
	foreach ( $listing['retailers'] ?? array() as $link ) {
		$items .= '<li><a href="' . esc_url( $link['url'] ) . '" rel="nofollow noopener">' . esc_html( $link['name'] ) . '</a></li>';
	}
	if ( '' === $items ) {
		return '';
	}
	return '<div class="publileaf-book-retailers"><p' . \PubliLeaf\Localization\ui_language_attribute() . '>'
		. esc_html__( 'Available from', 'publileaf' ) . '</p><ul>' . $items . '</ul></div>';
}

/**
 * The approved details as a description list, or an empty string.
 *
 * @param array $listing Approved listing.
 */
function details_markup( array $listing ): string {
	$rows = array();
	if ( ! empty( $listing['series'] ) ) {
		$rows[ __( 'Series', 'publileaf' ) ] = empty( $listing['volume'] )
			? $listing['series']
			/* translators: 1: series name, 2: volume number. */
			: sprintf( __( '%1$s, volume %2$d', 'publileaf' ), $listing['series'], $listing['volume'] );
	}
	$language = book_languages()[ $listing['language'] ?? '' ] ?? '';
	if ( '' !== $language ) {
		$rows[ __( 'Language', 'publileaf' ) ] = $language;
	}
	if ( ! empty( $listing['isbn'] ) ) {
		$rows['ISBN'] = $listing['isbn'];
	}
	if ( ! empty( $listing['categories'] ) ) {
		$rows[ __( 'Categories', 'publileaf' ) ] = implode( ', ', $listing['categories'] );
	}

	$items = '';
	foreach ( $rows as $label => $value ) {
		$items .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
	}
	return '' === $items ? '' : '<dl class="publileaf-book-details">' . $items . '</dl>';
}
