<?php
/**
 * Check section names.
 */

use PubliLeaf\Import;

function assert_name( string $expected, string $actual ): void {
	if ( $expected !== $actual ) {
		throw new RuntimeException( "Expected section name '$expected', got '$actual'." );
	}
}

$number = sprintf( __( 'Section %d', 'publileaf' ), 4 );
assert_name( $number, Import\section_name( array(), 4 ) );
assert_name( $number, Import\section_name( array( 'html' => '<p>Text</p><h3> </h3>' ), 4 ) );
assert_name( 'Der Garten & du', Import\section_name( array( 'html' => '<div><h3>Der <em>Garten</em><br>&amp; du</h3></div><h4>Später</h4>' ), 4 ) );
assert_name( 'Aus dem Verzeichnis', Import\section_name( array( 'title' => " Aus dem\n Verzeichnis ", 'html' => '<h3>Überschrift</h3>' ), 4 ) );
assert_name( str_repeat( 'ä', 119 ) . '…', Import\section_name( array( 'title' => str_repeat( 'ä', 200 ) ), 4 ) );

$nav = new DOMDocument();
$nav->loadXML(
	'<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><body>'
	. '<nav epub:type="landmarks"><a href="text/one.xhtml">Start</a></nav>'
	. '<nav epub:type="toc"><ol><li><a href="text/one.xhtml">Erstes <span>Kapitel</span></a></li>'
	. '<li><a href="text/one.xhtml#part">Unterpunkt</a></li><li><a href="text/two.xhtml#top">Zweites Kapitel</a></li>'
	. '<li><a href="#here">Hier</a></li><li><a href="https://example.test/x">Web</a></li><li><a href="../../out.xhtml">Aussen</a></li></ol></nav></body></html>'
);
$titles = Import\toc_titles( $nav, 'OPS/nav.xhtml' );
if ( array( 'OPS/text/one.xhtml' => 'Erstes Kapitel', 'OPS/text/two.xhtml' => 'Zweites Kapitel' ) !== $titles ) {
	throw new RuntimeException( 'Unexpected table of contents: ' . wp_json_encode( $titles ) );
}

// Normalized markup writes an apostrophe as a named entity, and markup may be missing altogether.
assert_name( "L'\u{e9}t\u{e9}", Import\section_name( array( 'html' => "<h3>L&apos;\u{e9}t\u{e9}</h3>" ), 1 ) );
assert_name( 'Aus dem Titel', Import\section_name( array( 'title' => 'Aus dem Titel', 'text' => 'A' ), 1 ) );

// Invisible characters alone are no name: the next source counts.
assert_name( 'Sichtbar', Import\section_name( array( 'title' => "\u{200b}\u{3164}\u{2800}\u{200d}", 'html' => '<h3>Sichtbar</h3>' ), 1 ) );
if ( Import\has_book_name( array( 'html' => "<h3>\u{feff}\u{00ad}</h3>" ) ) ) {
	throw new RuntimeException( 'An invisible heading counts as a name.' );
}

// Markup saved by an earlier version cannot end an element of the page around it.
if ( '<p>A</p>' !== Import\sample_text_markup( array( 'html' => '</div></main><p>A', 'text' => 'A' ) )
	|| '<p>T</p>' !== Import\sample_text_markup( array( 'html' => '<table><p>A</p></table>', 'text' => 'T' ) ) ) {
	throw new RuntimeException( 'Old sample markup was not closed: ' . Import\sample_text_markup( array( 'html' => '<table><p>A</p></table>', 'text' => 'T' ) ) );
}

// The editor shows the name that the sample will publish.
ob_start();
PubliLeaf\Admin\render_sample_preview( array( 2 => array( 'title' => 'Aus dem Titel', 'text' => 'A' ) ), 'de' );
if ( ! str_contains( (string) ob_get_clean(), '<p lang="de" dir="auto"><strong>Aus dem Titel</strong></p>' ) ) {
	throw new RuntimeException( 'The editor preview does not name the section.' );
}

// Only a name from the book carries the book's language.
ob_start();
PubliLeaf\Assistant\render_section_name( 'h3', 'reflowable', 4, array( 'text' => 'A' ), 'de' );
PubliLeaf\Assistant\render_section_name( 'h3', 'reflowable', 5, array( 'title' => 'Buchname' ), 'de' );
$headings = (string) ob_get_clean();
if ( '<h3>' . esc_html( sprintf( __( 'Section %d', 'publileaf' ), 4 ) ) . '</h3><h3 lang="de" dir="auto">Buchname</h3>' !== $headings ) {
	throw new RuntimeException( 'Unexpected headings: ' . $headings );
}
ob_start();
PubliLeaf\Admin\render_sample_preview( array( 2 => array( 'text' => 'A' ) ), 'de' );
if ( str_contains( (string) ob_get_clean(), '<strong>' ) ) {
	throw new RuntimeException( 'The editor preview names a section that has no name.' );
}

// From a file: every section has a name before it is picked, and the sample keeps it.
$book = tempnam( get_temp_dir(), 'publileaf-names-' );
copy( (string) getenv( 'PUBLILEAF_NAMES_FIXTURE' ), $book );
$zip = new ZipArchive();
$zip->open( $book );
$nav = $zip->getFromName( 'Book/nav.xhtml' );
$zip->addFromString( 'Book/nav.xhtml', preg_replace( '~(<a href="[^"]*">)[^<]*(</a>)~', '${1}Aus dem Verzeichnis${2}', (string) $nav, 1 ) );
$zip->close();
$outline = Import\Epub_Inspector::outline( $book );
$sample  = Import\Epub_Inspector::sample( $book, array( 1 ), 'Synthetic mark' );
unlink( $book );
assert_name( 'Aus dem Verzeichnis', $outline['names'][1] ?? '' );
assert_name( 'Aus dem Verzeichnis', $sample[1]['title'] ?? '' );
if ( true !== ( $sample[1]['closed'] ?? null ) ) {
	throw new RuntimeException( 'A new sample is not marked as closed.' );
}
if ( count( $outline['names'] ) !== count( $outline['sizes'] ) || count( $outline['names'] ) < 2 || in_array( '', $outline['names'], true ) ) {
	throw new RuntimeException( 'Sections without a name: ' . wp_json_encode( $outline['names'] ) );
}
// A picture has its place in the markup; it is printed only where the caller prints it.
$pictured = array(
	'html'   => "<h3>\x010\x01Title</h3><p>A\x010\x01</p>",
	'images' => array( array( 'alt' => 'x' ) ),
	'closed' => true,
);
if ( '<h3>Title</h3><p>A</p>' !== Import\sample_text_markup( $pictured )
	|| '<h3><img>Title</h3><p>A<img></p>' !== Import\sample_text_markup( $pictured, static fn(): string => '<img>' )
	|| 'Title' !== Import\first_heading( $pictured['html'] ) || '' !== Import\first_heading( "<h3>\x010\x01</h3>" ) ) {
	WP_CLI::error( 'Pictures in a sample or in a chapter name are wrong.' );
}

if ( '<p>A &amp; B</p>' !== Import\sample_text_markup( array( 'text' => 'A & B' ) )
	|| '<p>A</p><p>B</p>' !== Import\sample_text_markup( array( 'html' => '<p class="x">A</p><p>B</p>', 'text' => 'A B' ) ) ) {
	throw new RuntimeException( 'Sample text lost its paragraphs or kept an attribute.' );
}

WP_CLI::success( 'PASS section names come from the table of contents, the first heading or the number' );
