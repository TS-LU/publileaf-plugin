<?php
/**
 * What a page or section of an EPUB shows, for the person who chooses the reading sample.
 *
 * Unreleased pages are private: every address is bound to a signed-in person who may edit the
 * book, and nothing is stored in a cache. Pages of comics and PDF files come from the cover preview.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Assistant;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Address of the private preview of one page or section of an EPUB.
 *
 * @param int    $book_id   Draft.
 * @param string $digest    Digest of its stored edition.
 * @param int    $position  Position in reading order, starting at 1.
 * @param bool   $thumbnail Ask for the first picture of a section of text instead of the section.
 */
function page_preview_url( int $book_id, string $digest, int $position, bool $thumbnail = false ): string {
	$args = array(
		'action'   => 'publileaf_page_preview',
		'book_id'  => $book_id,
		'edition'  => $digest,
		'position' => $position,
		'_wpnonce' => wp_create_nonce( 'publileaf_page_preview_' . $book_id ),
	);
	if ( $thumbnail ) {
		$args['thumbnail'] = 1;
	}
	return add_query_arg( $args, admin_url( 'admin-post.php' ) );
}

/**
 * Show a page or section of the stored EPUB to someone who may edit the book: a picture for a
 * fixed page or the card of a section without text, otherwise a small document with the section.
 *
 * @throws Import\Epub_Error Caught here: the answer is then 404.
 */
function serve_page_preview(): never {
	$book_id = filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		wp_die( esc_html__( 'This page or draft is unavailable.', 'publileaf' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'publileaf_page_preview_' . $book_id );

	$record   = Import\edition( $book_id );
	$digest   = (string) ( $record['digest'] ?? '' );
	$profile  = (string) ( $record['metadata']['profile'] ?? '' );
	$position = (int) \PubliLeaf\request_string( INPUT_GET, 'position', 'sanitize_text_field' );
	// A single picture is named by the outline, so that the whole book is not read again for it.
	$single = 'fixed-layout' === $profile || '1' === \PubliLeaf\request_string( INPUT_GET, 'thumbnail', 'sanitize_text_field' );
	try {
		if ( '' === $digest || \PubliLeaf\request_string( INPUT_GET, 'edition', 'sanitize_text_field' ) !== $digest || 'epub' !== Import\edition_format( $record )
			|| $position < 1 || $position > count( $record['metadata']['spine'] ?? array() ) ) {
			throw new Import\Epub_Error( 'invalid_selection' );
		}
		$source = Import\edition_directory( $book_id ) . '/' . $digest . '.epub';
		if ( is_link( $source ) || ! is_file( $source ) || ! Storage\has_checksum( $source, $digest, true ) ) {
			throw new Import\Epub_Error( 'storage_unavailable' );
		}
		if ( $single ) {
			$page = Import\section_outline( $book_id, $record )['pages'][ $position ] ?? null;
			if ( ! $page ) {
				throw new Import\Epub_Error( 'invalid_selection' );
			}
			Catalogue\respond_with_cover( Import\Epub_Inspector::picture( $source, $page[0], $page[1] ) );
		}
		$unit = Import\Epub_Inspector::preview( $source, $position );
	} catch ( Import\Epub_Error ) {
		nocache_headers();
		status_header( 404 );
		exit;
	}
	render_section_preview( $record, $position, $unit );
}

/**
 * Print one section of text as a document of its own, as a reading sample would show it.
 *
 * @param array $record   Edition record of a draft the caller checked.
 * @param int   $position Position in reading order.
 * @param array $unit     The section as a sample holds it, or empty.
 */
function render_section_preview( array $record, int $position, array $unit ): never {
	$language = Catalogue\language_tag( $record['metadata']['language'] ?? '' );
	$name     = section_label( 'reflowable', $position, $unit );
	// Sent along, so that a picture book does not cost one more reading of the file per picture.
	$picture = static function ( int $number, array $found ): string {
		return sprintf( '<img src="data:image/jpeg;base64,%s" alt="%s">', esc_attr( $found['jpeg'] ), esc_attr( $found['alt'] ) );
	};
	$markup  = $unit ? Import\sample_text_markup( $unit, $picture ) : '<p>' . esc_html__( 'This section has no text or picture that a reading sample could show.', 'publileaf' ) . '</p>';

	nocache_headers();
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	Catalogue\reader_inline_style( 'publileaf-section-preview', 'body{margin:0;padding:16px 20px;font:17px/1.6 system-ui,sans-serif;color:#172c27;background:#fff;overflow-wrap:anywhere}h1{font-size:20px;line-height:1.3}img{max-width:100%;height:auto}table{display:block;overflow-x:auto}pre{white-space:pre-wrap}' );
	ob_start();
	wp_print_styles( array( 'publileaf-section-preview' ) );
	$style = (string) ob_get_clean();
	header( "Content-Security-Policy: default-src 'none'; img-src data:; " . Catalogue\style_policy( $style ) . "; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" );
	printf(
		'<!doctype html><html %1$s><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>%2$s</title>%5$s</head><body><main data-publileaf-preview%3$s dir="auto"><h1>%2$s</h1>%4$s</main></body></html>',
		get_language_attributes(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed by WordPress.
		esc_html( $name ),
		'' !== $language ? ' lang="' . esc_attr( $language ) . '"' : '',
		$markup, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped and filtered above.
		$style // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed above.
	);
	exit;
}
