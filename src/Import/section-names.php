<?php
/**
 * Names for the sections of a book: table of contents, first heading, or number.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Name one section.
 *
 * @param array $unit     Section data: 'title' from the table of contents, 'html' and 'jpeg' as stored in a sample. All optional.
 * @param int   $position Position in reading order, starting at 1.
 * @return string Plain text, never empty. Escape on output.
 */
function section_name( array $unit, int $position ): string {
	$name = clean_section_name( is_string( $unit['title'] ?? null ) ? $unit['title'] : '' );
	$html = is_string( $unit['html'] ?? null ) ? $unit['html'] : '';
	if ( '' === $name ) {
		$name = first_heading( $html );
	}
	if ( '' !== $name ) {
		return $name;
	}
	// A picture is a page of the book.
	/* translators: %d: Position in reading order. */
	return sprintf( isset( $unit['jpeg'] ) ? __( 'Page %d', 'publileaf' ) : __( 'Section %d', 'publileaf' ), $position );
}

/**
 * Whether the book itself names a section, so that the name is in the book's language.
 *
 * @param array $unit See section_name().
 */
function has_book_name( array $unit ): bool {
	return ( is_string( $unit['title'] ?? null ) && '' !== clean_section_name( $unit['title'] ) )
		|| '' !== first_heading( is_string( $unit['html'] ?? null ) ? $unit['html'] : '' );
}

/**
 * The first heading of sample markup, or an empty string.
 *
 * @param string $html Sample markup, which keeps book headings as h3 to h6.
 */
function first_heading( string $html ): string {
	if ( ! preg_match( '~<(h[3-6])>(.*?)</\1>~s', $html, $heading ) ) {
		return '';
	}
	return clean_section_name( html_entity_decode( wp_strip_all_tags( preg_replace( '/\x01\d++\x01/', '', str_replace( '<br>', ' ', $heading[2] ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

/**
 * Collapse white space and shorten a name to 120 characters.
 *
 * @param string $name Raw name.
 */
function clean_section_name( string $name ): string {
	$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
	// Spaces, controls, joiners, marks and blank fillers alone show nothing: that is no name.
	if ( '' === preg_replace( '/[\p{Z}\p{C}\p{M}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]+/u', '', $name ) ) {
		return '';
	}
	return preg_match( '/\A(.{119}).{2,}/u', $name, $start ) ? rtrim( $start[1] ) . '…' : $name;
}

/**
 * Read the table of contents of an EPUB navigation document.
 *
 * @param \DOMDocument $nav      Parsed navigation document.
 * @param string       $nav_path Its path inside the archive.
 * @return array<string, string> First entry name for each content file, keyed by archive path.
 */
function toc_titles( \DOMDocument $nav, string $nav_path ): array {
	$titles = array();
	$links  = array();
	// Only the first table of contents, found without XPath: it sorts nested matches very slowly.
	foreach ( $nav->getElementsByTagNameNS( 'http://www.w3.org/1999/xhtml', 'nav' ) as $list ) {
		$types = preg_split( '/\s+/', $list->getAttributeNS( 'http://www.idpf.org/2007/ops', 'type' ) );
		if ( in_array( 'toc', $types, true ) ) {
			$links = $list->getElementsByTagNameNS( 'http://www.w3.org/1999/xhtml', 'a' );
			break;
		}
	}
	$left = 5000;
	// Bytes of link text read; a link inside a link would be read once for every level.
	$read = 0;
	foreach ( $links as $link ) {
		if ( ! $link->hasAttribute( 'href' ) ) {
			continue;
		}
		$read += strlen( $link->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		if ( --$left < 0 || $read > 262144 ) {
			break;
		}
		$href = strtok( $link->getAttribute( 'href' ), '#' );
		$name = clean_section_name( $link->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		// Links inside the same file, to the web or out of the book name nothing.
		if ( '' === $name || '#' === substr( $link->getAttribute( 'href' ), 0, 1 ) || false === $href || str_contains( $href, ':' ) ) {
			continue;
		}
		try {
			$titles += array( Book_Archive::resolve( $nav_path, $href ) => $name );
		} catch ( Epub_Error ) {
			continue;
		}
	}
	return $titles;
}
