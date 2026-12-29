<?php
/**
 * Books that lack the usual parts: no author, right-to-left text, one-unit editions.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/unusual-books.php <fixtures>
 *
 * @package PubliLeaf
 */

use PubliLeaf\Admin;
use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}
$fixtures = rtrim( $args[0], '/' );
$made     = array();

function check_book( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
}

/** A new draft with this file as its edition, as the upload handler stores it. */
function unusual_book( string $file, string $format ): array {
	$book              = Catalogue\save_draft( 0, 'Fixture ' . basename( $file ) );
	$GLOBALS['made'][] = $book;
	Import\with_edition_lock(
		$book,
		static function ( string $directory ) use ( $book, $file, $format ): void {
			$temporary = tempnam( $directory, 'publication-' );
			try {
				copy( $file, $temporary );
				chmod( $temporary, 0600 );
				Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), $format );
			} finally {
				if ( is_file( $temporary ) ) {
					unlink( $temporary );
				}
			}
		}
	);
	return array( $book, Import\edition( $book ) );
}

/** Make and approve a sample of the first section, then publish the listing. */
function publish_book( int $book, array $edition, string $title, string $author ): array {
	Import\generate_sample( $book, $edition['digest'], array( 1 ) );
	$sample = Import\read_sample( $book, $edition );
	Catalogue\approve_sample( $book, $edition['digest'], hash( 'sha256', Catalogue\sample_snapshot( $sample ) ) );
	check_book( Catalogue\approve_listing( $book, $title, $author, '' ), "$title could not be published" );
	return $sample;
}

// No author, no ISBN.
list( $book, $edition ) = unusual_book( "$fixtures/no-author.epub", 'epub' );
check_book( array() === $edition['metadata']['authors'], 'an author was invented' );
check_book( 'Ohne Autorin' === $edition['metadata']['title'], 'the title is not the one in the file' );
publish_book( $book, $edition, 'Ohne Autorin', '' );
$listing = Catalogue\public_listing( $book );
check_book( '' === $listing['author'] && '' === ( $listing['isbn'] ?? '' ), 'the listing gained an author or ISBN' );
WP_CLI::log( 'PASS a book without author and ISBN is published without invented details' );

// Right-to-left text.
list( $book, $edition ) = unusual_book( "$fixtures/rtl.epub", 'epub' );
check_book( 'he' === $edition['metadata']['language'] && 'ספר לדוגמה' === $edition['metadata']['title'], 'Hebrew metadata changed' );
$sample = publish_book( $book, $edition, 'ספר לדוגמה', 'Example Author' );
check_book( str_contains( reset( $sample )['text'], 'זהו טקסט בדוי לבדיקה.' ), 'Hebrew sample text changed' );
check_book( 'ספר לדוגמה' === Catalogue\public_listing( $book )['title'], 'Hebrew title changed' );
check_book( Catalogue\approve_listing( $book, 'ספר לדוגמה', 'מחברת בדויה', 'תקציר בדוי.' ), 'the Hebrew listing could not be saved' );
$card = do_shortcode( "[publileaf_book id=\"$book\"]" );
foreach ( array( '<h2 dir="auto">', '<p class="publileaf-book-author" dir="auto">', '<p class="publileaf-book-summary" dir="auto">' ) as $tag ) {
	check_book( str_contains( $card, $tag ), "the card of a right-to-left book does not take its direction from the text: $tag" );
}
WP_CLI::log( 'PASS a right-to-left book keeps its text, title and direction' );

// A one-unit edition can be selected and approved in full.
foreach ( array( array( 'single-section.epub', 'epub' ), array( 'single-page.cbz', 'cbz' ) ) as list( $name, $format ) ) {
	list( $book, $edition ) = unusual_book( "$fixtures/$name", $format );
	ob_start();
	Admin\render_sample( $book, $edition, array(), false );
	$empty_screen = ob_get_clean();
	check_book( (bool) preg_match( '/name="units"[^>]*value=""/', $empty_screen ), "$name: the classic editor preselected a whole one-unit edition" );
	Import\generate_sample( $book, $edition['digest'], array( 1 ) );
	$sample = Import\read_sample( $book, $edition );
	check_book( array( 1 ) === array_keys( $sample ), "$name: the entire one-unit sample was not generated" );
	Catalogue\approve_sample( $book, $edition['digest'], hash( 'sha256', Catalogue\sample_snapshot( $sample ) ) );
	check_book( array( 1 ) === array_keys( Catalogue\approved_sample( $book ) ), "$name: the entire sample could not be approved" );
	// A comic is told in pages, a text book in sections.
	$few = 'cbz' === $format ? esc_html__( 'This edition has too few pages for a limited sample.', 'publileaf' ) : esc_html__( 'This edition has too few sections for a limited sample.', 'publileaf' );
	ob_start();
	Admin\render_sample( $book, $edition, $sample, false );
	$screen = ob_get_clean();
	check_book( ! str_contains( $screen, $few ), "$name still reports an obsolete sample restriction" );
	check_book( str_contains( $screen, 'publileaf_make_sample' ), "$name has no sample form" );
	// The sample step of the assistant, which an author sees first.
	ob_start();
	Assistant\render_sample_step(
		array(
			'base'    => admin_url( 'admin.php?page=publileaf' ),
			'done'    => admin_url( 'admin.php?page=publileaf' ),
			'editor'  => '',
			'book'    => $book,
			'title'   => $name,
			'state'   => Assistant\read_state( $book ),
			'step'    => 'sample',
			'reached' => 2,
			'notice'  => '',
		)
	);
	$screen = ob_get_clean();
	check_book( ! str_contains( $screen, $few ), "$name still reports an obsolete assistant restriction" );
	check_book( str_contains( $screen, 'name="publileaf_sections[]" value="1" checked' ), "$name: the assistant does not offer the selected unit" );
}
WP_CLI::log( 'PASS a one-section book and a one-page comic support complete samples in both editors' );

foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
