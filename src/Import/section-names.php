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
	$links = array();
	// Only the first table of contents, found without XPath: it sorts nested matches very slowly.
	foreach ( $nav->getElementsByTagNameNS( 'http://www.w3.org/1999/xhtml', 'nav' ) as $list ) {
		$types = preg_split( '/\s+/', $list->getAttributeNS( 'http://www.idpf.org/2007/ops', 'type' ) );
		if ( in_array( 'toc', $types, true ) ) {
			$links = $list->getElementsByTagNameNS( 'http://www.w3.org/1999/xhtml', 'a' );
			break;
		}
	}
	$named = array();
	foreach ( $links as $link ) {
		if ( $link->hasAttribute( 'href' ) ) {
			$named[] = array( $link->getAttribute( 'href' ), $link );
		}
	}
	return titles_by_file( $named, $nav_path );
}

/**
 * Read the contents list of an EPUB 2 file.
 *
 * @param \DOMDocument $ncx      Parsed contents list.
 * @param string       $ncx_path Its path inside the archive.
 * @return array<string, string> First entry name for each content file, keyed by archive path.
 */
function ncx_titles( \DOMDocument $ncx, string $ncx_path ): array {
	$named = array();
	foreach ( $ncx->getElementsByTagNameNS( 'http://www.daisy.org/z3986/2005/ncx/', 'navPoint' ) as $point ) {
		Book_Archive::check_time();
		$label = null;
		$href  = '';
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties.
		for ( $child = $point->firstChild; $child; $child = $child->nextSibling ) {
			if ( $child instanceof \DOMElement && 'navLabel' === $child->localName ) {
				$label ??= $child;
			} elseif ( $child instanceof \DOMElement && 'content' === $child->localName ) {
				$href = $child->getAttribute( 'src' );
			}
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( $label && '' !== $href ) {
			$named[] = array( $href, $label );
		}
	}
	return titles_by_file( $named, $ncx_path );
}

/**
 * The first name for each file that a contents list leads to.
 *
 * @param array  $named Pairs of a reference and the element with its name, in the order of the list.
 * @param string $from  Path of the list inside the archive.
 * @return array<string, string> Names by archive path.
 */
function titles_by_file( array $named, string $from ): array {
	$titles = array();
	$left   = 5000;
	// Bytes of names read; a link inside a link would be read once for every level.
	$read = 0;
	foreach ( $named as list( $reference, $element ) ) {
		$text  = $element->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		$read += strlen( $text );
		if ( --$left < 0 || $read > 262144 ) {
			break;
		}
		$href = strtok( $reference, '#' );
		$name = clean_section_name( $text );
		// Links inside the same file, to the web or out of the book name nothing.
		if ( '' === $name || '#' === substr( $reference, 0, 1 ) || false === $href || str_contains( $href, ':' ) ) {
			continue;
		}
		try {
			$titles += array( Book_Archive::resolve( $from, $href ) => $name );
		} catch ( Epub_Error ) {
			continue;
		}
	}
	return $titles;
}
