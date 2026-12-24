<?php
/**
 * Text samples keep allowed formatting and nothing else from the source markup.
 *
 * Run through `wp eval-file` with the generated fixtures directory.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Import\Epub_Inspector;

$fixtures = $args[0];
$expect   = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) {
		WP_CLI::error( "FAIL $label" );
	}
};

foreach ( array( 'calibre', 'word', 'vellum', 'indesign' ) as $tool ) {
	// The first reading-order entry of the Calibre fixture is an image-only cover page.
	$sample = Epub_Inspector::sample( "$fixtures/export-$tool.epub", array( 1, 2 ), 'Sample' );
	$expect( ( 'calibre' === $tool ? array( 2 ) : array( 1, 2 ) ) === array_keys( $sample ), "$tool positions" );
	$unit = $sample[2];
	$expect( str_contains( $unit['text'], 'SAMPLE_SECTION_01 – sehr erfunden und deutlich. Mehr' ), "$tool text" );
	$expect( ! str_contains( $unit['text'], 'STYLE_TEXT' ), "$tool style text" );
	$kept_markup = array( '<h3>Beispielabschnitt 01</h3>', '<em>sehr</em>', '<strong>deutlich</strong>', '<ul><li>Eins</li><li>Zwei</li></ul>', '<blockquote><p>Zitat &lt;script&gt;</p></blockquote>' );
	foreach ( $kept_markup as $kept ) {
		$expect( str_contains( $unit['html'] ?? '', $kept ), "$tool keeps $kept" );
	}
	preg_match_all( '~<[^>]*>~', $unit['html'], $tags );
	foreach ( $tags[0] as $tag ) {
		$expect( 1 === preg_match( '~^</?(h[3-6]|p|div|em|strong|i|b|u|s|sub|sup|small|br|hr|ul|ol|li|dl|dt|dd|blockquote|pre|code|table|thead|tbody|tfoot|tr|th|td)>$~', $tag ), "$tool tag $tag" );
	}
	$expect( ! str_contains( $unit['html'] . $unit['text'], 'HIDDEN_TEXT' ), "$tool hidden content" );
	// One marked figure; the ornament is too small to carry the mark and is left out.
	$expect( 1 === count( $unit['images'] ?? array() ), "$tool figure count" );
	$expect( 'Erfundene Zeichnung' === $unit['images'][0]['alt'], "$tool figure text" );
	$jpeg = getimagesizefromstring( base64_decode( $unit['images'][0]['jpeg'], true ) );
	$expect( 'image/jpeg' === $jpeg['mime'] && 240 === $jpeg[0] && 160 === $jpeg[1], "$tool figure size" );
	$expect( 1 === substr_count( $unit['html'], "\x010\x01" ) && ! str_contains( $unit['html'], 'Schmuck' ) && ! str_contains( $unit['html'], '<p></p>' ), "$tool figure place" );
	$expect( ! str_contains( $unit['html'], 'STYLE_TEXT' ) && ! str_contains( $unit['html'], 'SAMPLE_SECTION_06' ), "$tool omitted content" );
}
WP_CLI::log( 'PASS exporter samples keep only allowed formatting' );

$jit   = ini_get( 'pcre.jit' );
$limit = ini_get( 'pcre.backtrack_limit' );
ini_set( 'pcre.jit', '0' );
ini_set( 'pcre.backtrack_limit', '0' );
$passed = array();
foreach ( array( 'p { content: "x" }', 'p::before { content: "\\41" }', '@namespace a "b"; p {}', 'p { background: url(https://example.invalid/a.png) }' ) as $css ) {
	try {
		PubliLeaf\Import\Style_Check::check( $css, 'Book/styles/book.css', array() );
		$passed[] = $css;
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		unset( $error );
	}
}
ini_set( 'pcre.jit', $jit );
ini_set( 'pcre.backtrack_limit', $limit );
$expect( array() === $passed, 'styles pass while the matcher fails: ' . implode( ' | ', $passed ) );
WP_CLI::log( 'PASS style check rejects when the matcher gives up' );

$message = PubliLeaf\Admin\known_error_message( 'unsupported_reference' );
$expect( ! str_contains( $message, 'unsupported_reference' ) && str_contains( $message, 'outside' ) || 'en_US' !== determine_locale(), 'rejection message' );
WP_CLI::log( 'PASS outside references are explained to the author' );

try {
	Epub_Inspector::inspect( "$fixtures/hostile-css-triple-slash.epub" );
	$expect( false, 'triple slash accepted' );
} catch ( PubliLeaf\Import\Epub_Error $error ) {
	$expect( 'Book/styles/book.css' === $error->source && 'function' === $error->cause && 'image-set' === $error->subject, 'rejection names file and cause' );
	PubliLeaf\Admin\remember_rejection( $error );
}
$message = PubliLeaf\Admin\outside_reference_message();
$expect( str_contains( $message, 'Book/styles/book.css' ) && str_contains( $message, 'image-set' ), 'author sees file and cause' );
WP_CLI::log( 'PASS the author is told which file and construct were rejected' );

// Rarer constructs that EPUBCheck does not know but readers or older tools use.
PubliLeaf\Import\Style_Check::check( '.o { filter: alpha(opacity=50); width: round(1.5em, 1px); color: light-dark(red, blue) } li:-webkit-any(.a) { content: target-counter(attr(href), page) } @footnote { float: bottom } @starting-style { p { opacity: 0 } } #x { color: #fff }', 'Book/styles/book.css', array() );
WP_CLI::log( 'PASS rarer harmless constructs are accepted' );

// Names that a disk can treat as one file, with and without the intl extension.
$collide = array(
	array( 'a/z.css', 'a/Z.css' ),
	array( "a/\u{e4}.css", "a/\u{c4}.css" ),
	array( "a/\u{e9}.css", "a/e\u{301}.css" ),
	array( 'a/s.css', "a/\u{17f}.css" ),
	array( 'a/ss.css', "a/\u{df}.css" ),
	array( "a/\u{3c3}.css", "a/\u{3c2}.css" ),
	array( 'a/fi.css', "a/\u{fb01}.css" ),
);
$distinct = array(
	array( "a/\u{dc}ber.xhtml" ),
	array( "a/U\u{308}ber.xhtml" ),
	array( "a/\u{e4}.png", "a/\u{f6}.png" ),
	array( "a/\u{4e00}.xhtml", "a/\u{4e8c}.xhtml" ),
	array( 'a/resume.xhtml', "a/r\u{e9}sum\u{e9}.xhtml" ),
);
foreach ( array( true, false ) as $intl ) {
	foreach ( array( true, false ) as $mbstring ) {
		foreach ( $collide as $pair ) {
			// Without mbstring only ASCII and simple case pairs can be folded.
			$expected = $mbstring || ! preg_match( '/\x{17f}|\x{df}|\x{fb01}|\x{3c2}/u', $pair[1] );
			if ( $expected && ! PubliLeaf\Import\Book_Archive::names_collide( $pair, $intl, $mbstring ) ) {
				WP_CLI::error( 'Colliding names accepted: ' . wp_json_encode( array( $pair, $intl, $mbstring ) ) );
			}
		}
		foreach ( $distinct as $names ) {
			if ( PubliLeaf\Import\Book_Archive::names_collide( $names, $intl, $mbstring ) ) {
				WP_CLI::error( 'Distinct names refused: ' . wp_json_encode( array( $names, $intl, $mbstring ) ) );
			}
		}
	}
}
WP_CLI::log( 'PASS only names that can collide are refused' );

// EPUB 2 books declare XHTML document types and use named characters.
foreach ( array( 'html5', 'xhtml11', 'xhtml10', 'xhtml10t' ) as $type ) {
	$sample = PubliLeaf\Import\Epub_Inspector::sample( "$fixtures/legacy-doctype-$type.epub", array( 1, 2, 3 ), 'Sample' );
	$text   = implode( ' ', array_column( $sample, 'text' ) );
	if ( 'html5' !== $type && ! preg_match( '/Caf\x{e9}[\s\x{a0}]+\x{2014} & <so> on &nbsp;/u', $text ) ) {
		WP_CLI::error( 'Named characters were lost: ' . $text );
	}
}
foreach ( array( 'subset', 'foreign', 'public', 'none-entity', 'unknown-entity', 'twice' ) as $type ) {
	try {
		PubliLeaf\Import\Epub_Inspector::inspect( "$fixtures/hostile-doctype-$type.epub" );
		WP_CLI::error( "Document type accepted: $type" );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		if ( 'invalid_xml' !== $error->getMessage() ) {
			WP_CLI::error( "Unexpected error for $type: " . $error->getMessage() );
		}
	}
}
WP_CLI::log( 'PASS usual document types are accepted, declarations are not' );

// Unusual but harmless files must stay accepted; inspect() throws otherwise.
foreach ( array( 'large', 'umlaut-name', 'spaced-reference', 'zip64', 'unicode-field', 'zip64-end', 'comment', 'unflagged-name', 'streamed', 'many-attributes', 'long-name', 'template-nodes' ) as $name ) {
	PubliLeaf\Import\Epub_Inspector::inspect( "$fixtures/export-$name.epub" );
}
WP_CLI::log( 'PASS unusual harmless books are accepted' );

// Refused for how the ZIP file is built, before any of its contents are read.
$archives = array(
	'shared-header' => 'invalid_archive',
	'extra-bulk'    => 'archive_limit',
	'second-end'    => 'invalid_archive',
	'zip64-shadow'  => 'invalid_archive',
	'double-zip64'  => 'invalid_archive',
	'local-method'   => 'invalid_archive',
	'unlisted-entry' => 'invalid_archive',
	'comment-record' => 'invalid_archive',
	'comment-long'   => 'invalid_archive',
	'local-unicode'  => 'invalid_path',
	'code-page'      => 'invalid_path',
	'streamed-header' => 'invalid_archive',
	'first-name'      => 'invalid_path',
);
foreach ( $archives as $name => $code ) {
	try {
		Epub_Inspector::inspect( "$fixtures/hostile-$name.epub" );
		WP_CLI::error( "FAIL $name accepted" );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		$expect( $code === $error->getMessage(), "$name: " . $error->getMessage() );
	}
}
WP_CLI::log( 'PASS ambiguous or oversized ZIP directories are refused' );

// Each piece of a section is written once, however deeply the book nests it.
$document = new DOMDocument();
$text     = str_repeat( "'", 4096 );
$document->loadXML( '<body xmlns="http://www.w3.org/1999/xhtml">' . str_repeat( '<div>', 200 ) . "<p>$text</p><p> </p>" . str_repeat( '</div>', 200 ) . '</body>' );
$written = 0;
$shown   = array();
$next    = 1;
$walk    = new ReflectionMethod( Epub_Inspector::class, 'walk' );
$visible = new ReflectionMethod( Epub_Inspector::class, 'visible' );
$visible->setAccessible( true );
$walk->setAccessible( true );
$visible->invokeArgs( null, array( $document->documentElement, &$shown ) );
$walk->invokeArgs(
	null,
	array(
		$document->documentElement,
		$shown,
		&$next,
		true,
		static function ( string $markup, string $words ) use ( &$written ): void {
			$written += strlen( $markup ) + strlen( $words );
		},
	)
);
$expected = strlen( htmlspecialchars( $text, ENT_QUOTES ) ) + strlen( $text );
$expect( $written > $expected && $written < $expected + 4000, "nested text written $written bytes" );
WP_CLI::log( 'PASS nested sections are copied once' );

// Each of these took many seconds, or would on a larger file, before the limits.
$costly = array(
	'long-names'       => 'invalid_path',
	'mark-run'         => 'invalid_path',
	'long-second-name' => 'invalid_path',
	'long-reference'   => 'invalid_reference',
	'attributes'       => 'markup_limit',
	'namespaces'       => 'markup_limit',
	'open-comments'    => 'invalid_xml',
	'huge-entry'       => 'invalid_archive',
	'deep-name'        => 'invalid_path',
	'ncx-entity'       => 'invalid_xml',
	'metainf-entity'   => 'invalid_xml',
	'xml-base'         => 'invalid_manifest',
	'template-unc'     => 'unsupported_reference',
	'template-tab'     => 'unsupported_reference',
	'template-nbsp'    => 'unsupported_reference',
	'ncx-broken'       => 'invalid_xml',
	'ncx-subset'       => 'invalid_xml',
	'metainf-broken'   => 'invalid_xml',
	'same-hash'        => 'unsupported_reference',
	'long-id'          => 'invalid_manifest',
	'many-sections'    => 'archive_limit',
	'references'       => 'markup_limit',
	'tags'             => 'markup_limit',
	'stylesheet-instructions' => 'unsupported_markup',
);
foreach ( $costly as $name => $code ) {
	$started = microtime( true );
	try {
		Epub_Inspector::inspect( "$fixtures/hostile-$name.epub" );
		WP_CLI::error( "FAIL $name accepted" );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		$expect( $code === $error->getMessage(), "$name: " . $error->getMessage() );
	}
	$expect( microtime( true ) - $started < 10, "$name took too long" );
}
WP_CLI::log( 'PASS names, references and attributes are limited before costly work' );

$started = microtime( true );
Epub_Inspector::inspect( "$fixtures/export-template-nodes.epub" );
$expect( microtime( true ) - $started < 10, 'template nodes took too long' );
// Fill bytes in front of the size of a picture are read one at a time by PHP.
$padded = "\xFF\xD8" . str_repeat( "\xFF", 12 * 1048576 ) . "\xC0\x00\x11\x08\x00\x40\x00\x40\x03" . str_repeat( "\x00", 9 );
foreach ( array( 'image/jpeg', 'image/png' ) as $type ) {
	$started = microtime( true );
	try {
		PubliLeaf\Import\Sample_Image::dimensions( $padded, $type );
		WP_CLI::error( 'FAIL padded picture accepted' );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		$expect( 'invalid_image' === $error->getMessage(), $error->getMessage() );
	}
	$expect( microtime( true ) - $started < 0.3, 'padded picture took too long' );
}
$picture = imagecreatetruecolor( 64, 64 );
ob_start();
imagejpeg( $picture );
$jpeg = ob_get_clean();
// A long metadata block and a few fill bytes are ordinary.
$jpeg = "\xFF\xD8" . str_repeat( "\xFF\xE2\xFF\xFF" . str_repeat( 'x', 65533 ), 40 ) . "\xFF\xFF\xFF" . substr( $jpeg, 3 );
$expect( array( 64, 64 ) === PubliLeaf\Import\Sample_Image::dimensions( $jpeg, 'image/jpeg' ), 'ordinary picture refused' );
$names = array();
for ( $index = 0; $index < 2000; ++$index ) {
	// Different letters in one shape, so that without mbstring every pair is compared.
	$names[] = str_repeat( 'a', 900 ) . mb_chr( 0x4E00 + $index, 'UTF-8' );
}
$started = microtime( true );
$expect( PubliLeaf\Import\Book_Archive::names_collide( $names, true, false ), 'too many comparisons accepted' );
$expect( microtime( true ) - $started < 8, 'name comparison without mbstring took too long' );
$nav = new DOMDocument();
$nav->loadXML( '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:e="http://www.idpf.org/2007/ops"><body>' . str_repeat( '<nav e:type="toc">', 50 ) . str_repeat( '<a href="a.xhtml">A</a>', 4000 ) . str_repeat( '</nav>', 50 ) . '</body></html>' );
$started = microtime( true );
$expect( array( 'a.xhtml' => 'A' ) === PubliLeaf\Import\toc_titles( $nav, 'nav.xhtml' ), 'nested table of contents' );
$expect( microtime( true ) - $started < 2, 'nested table of contents took too long' );
WP_CLI::log( 'PASS archive sizes, tree walks, pictures and element counts are bounded' );

// Whatever a limit above misses ends in a refusal, not in a request that hangs.
PubliLeaf\Import\Book_Archive::$seconds = -1.0;
try {
	Epub_Inspector::inspect( "$fixtures/export-word.epub" );
	WP_CLI::error( 'FAIL time limit ignored' );
} catch ( PubliLeaf\Import\Epub_Error $error ) {
	$expect( 'time_limit' === $error->getMessage(), $error->getMessage() );
}
PubliLeaf\Import\Book_Archive::$seconds = 25.0;
Epub_Inspector::inspect( "$fixtures/export-word.epub" );
WP_CLI::log( 'PASS checking a file has a time limit' );

// A JPEG with very many scans keeps the image library busy for minutes.
$picture = imagecreatetruecolor( 64, 64 );
imageinterlace( $picture, true );
ob_start();
imagejpeg( $picture );
$jpeg = ob_get_clean();
$expect( array( 64, 64 ) === PubliLeaf\Import\Sample_Image::dimensions( $jpeg, 'image/jpeg' ), 'progressive picture refused' );
try {
	PubliLeaf\Import\Sample_Image::dimensions( substr( $jpeg, 0, -2 ) . str_repeat( "\xFF\xDA\x00\x02", 100 ) . "\xFF\xD9", 'image/jpeg' );
	WP_CLI::error( 'FAIL picture with very many scans accepted' );
} catch ( PubliLeaf\Import\Epub_Error $error ) {
	$expect( 'invalid_image' === $error->getMessage(), $error->getMessage() );
}
// The names of comic pages are stored with the book.
foreach ( array( 100 => 'archive_limit', 3 => '' ) as $count => $code ) {
	$comic = "$fixtures/names-$count.cbz";
	$zip   = new ZipArchive();
	$zip->open( $comic, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	for ( $index = 0; $index < $count; ++$index ) {
		$zip->addFromString( sprintf( '%04d', $index ) . str_repeat( 'n', 1000 ) . '.jpg', $jpeg );
	}
	$zip->close();
	try {
		PubliLeaf\Import\Cbz_Inspector::inspect( $comic );
		$expect( '' === $code, 'very long page names accepted' );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		$expect( $code === $error->getMessage(), 'comic names: ' . $error->getMessage() );
	}
}
WP_CLI::log( 'PASS stored page names and picture scans are limited' );

$names = array();
for ( $index = 0; $index < 8000; ++$index ) {
	$names[] = str_repeat( 'a', 900 ) . mb_chr( 0x4E00 + $index, 'UTF-8' );
}
$started = microtime( true );
PubliLeaf\Import\Book_Archive::names_collide( $names, false, true );
$expect( microtime( true ) - $started < 20, 'name comparison without intl took too long' );
$nav = new DOMDocument();
$nav->loadXML( '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:e="http://www.idpf.org/2007/ops"><body><nav e:type="toc">' . str_repeat( '<a href="a.xhtml">', 240 ) . str_repeat( 'A ', 500000 ) . str_repeat( '</a>', 240 ) . '</nav></body></html>' );
$started = microtime( true );
PubliLeaf\Import\toc_titles( $nav, 'nav.xhtml' );
$expect( microtime( true ) - $started < 4, 'nested links took too long' );
WP_CLI::log( 'PASS equal hashes, names without intl and nested links' );

// The marked copy decodes pictures too, also those of books stored before the limits.
$picture = imagecreatetruecolor( 64, 64 );
ob_start();
imagejpeg( $picture );
$jpeg  = ob_get_clean();
$comic = "$fixtures/scans.cbz";
$zip   = new ZipArchive();
$zip->open( $comic, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( '1.jpg', substr( $jpeg, 0, -2 ) . str_repeat( "\xFF\xDA\x00\x02", 100 ) . "\xFF\xD9" );
$zip->close();
$copy = "$fixtures/scans-copy.cbz";
copy( $comic, $copy );
try {
	PubliLeaf\Import\Book_Archive::read(
		$comic,
		static function ( $archive ) use ( $copy, $fixtures ): array {
			$images = array(
				'1.jpg' => array(
					'type'     => 'image/jpeg',
					'viewport' => null,
				),
			);
			PubliLeaf\Import\replace_export_images( $archive, $copy, $fixtures, $images, 'x' );
			return array();
		},
		'cbz'
	);
	WP_CLI::error( 'FAIL marked copy decoded a picture with very many scans' );
} catch ( PubliLeaf\Import\Epub_Error $error ) {
	$expect( 'invalid_image' === $error->getMessage(), 'marked copy: ' . $error->getMessage() );
}
unlink( $copy );
WP_CLI::log( 'PASS the marked copy checks pictures before decoding them' );

// A sample is closed markup: no end tag in it can end an element of the page around it.
$found = 0;
for ( $position = 1; $position <= 3; ++$position ) {
	$unit = Epub_Inspector::sample( "$fixtures/export-nesting.epub", array( $position ), 'x' )[ $position ] ?? array();
	if ( str_contains( $unit['text'] ?? '', 'NESTING' ) ) {
		++$found;
		$html = $unit['html'] ?? '';
		$expect( '' === $html || WP_HTML_Processor::normalize( $html ) === $html, 'sample markup is not closed: ' . $html );
	}
}
$expect( 1 === $found, 'nesting section not found' );
$expect( "ab\u{00E9}" === PubliLeaf\Import\Book_Archive::clip( "ab\u{00E9}\u{00E9}", 5 ), 'text cut inside a character' );
WP_CLI::log( 'PASS sample markup is closed and names are cut between characters' );

// The image library unpacks every compressed text block of a PNG, outside the memory limit of PHP.
$picture = imagecreatetruecolor( 64, 64 );
ob_start();
imagepng( $picture );
$png   = ob_get_clean();
$chunk = static function ( string $type, string $data ): string {
	return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
};
$noted = substr( $png, 0, 33 ) . str_repeat( $chunk( 'zTXt', "a\0\0" . gzcompress( 'x' ) ), 3 ) . $chunk( 'iTXt', 'b' ) . $chunk( 'iCCP', 'c' ) . $chunk( 'tEXt', "d\0e" ) . substr( $png, 33 );
$expect( PubliLeaf\Import\Sample_Image::without_text( $noted, 'image/png' ) === $png, 'compressed blocks reach the image library' );
$expect( PubliLeaf\Import\Sample_Image::without_text( $png, 'image/jpeg' ) === $png, 'other formats changed' );
// Only the scans of the picture count, not bytes that look like one in attached data.
imageinterlace( $picture, true );
ob_start();
imagejpeg( $picture );
$jpeg  = ob_get_clean();
$extra = str_repeat( "\xFF\xDA", 200 );
foreach ( array(
	$jpeg . $extra,
	substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $extra ) + 2 ) . $extra . substr( $jpeg, 2 ),
) as $ordinary ) {
	$expect( array( 64, 64 ) === PubliLeaf\Import\Sample_Image::dimensions( $ordinary, 'image/jpeg' ), 'attached data counted as scans' );
}
try {
	PubliLeaf\Import\Sample_Image::dimensions( substr( $jpeg, 0, -2 ) . str_repeat( "\xFF\xDA\x00\x02", 100 ) . "\xFF\xD9", 'image/jpeg' );
	WP_CLI::error( 'FAIL very many scans accepted' );
} catch ( PubliLeaf\Import\Epub_Error $error ) {
	$expect( 'invalid_image' === $error->getMessage(), $error->getMessage() );
}
// The library does not skip a block with a reserved marker: it reads what is inside.
foreach ( array( "\x02", "\x4F", "\xBF", "\x01" ) as $marker ) {
	$hidden = substr( $jpeg, 0, 2 ) . "\xFF$marker" . pack( 'n', strlen( $extra ) + 2 ) . $extra . substr( $jpeg, 2 );
	try {
		PubliLeaf\Import\Sample_Image::dimensions( $hidden, 'image/jpeg' );
		WP_CLI::error( 'FAIL reserved marker accepted: ' . bin2hex( $marker ) );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		$expect( 'invalid_image' === $error->getMessage(), $error->getMessage() );
	}
}
WP_CLI::log( 'PASS only what the image library works on is counted and passed on' );

// A table keeps its heading and its formatting, and the contents list may name its document type.
Epub_Inspector::inspect( "$fixtures/export-ncx-doctype.epub" );
$found = '';
for ( $position = 1; $position <= 3; ++$position ) {
	$unit = Epub_Inspector::sample( "$fixtures/export-caption.epub", array( $position ), 'x' )[ $position ] ?? array();
	if ( str_contains( $unit['text'] ?? '', 'CAPTION' ) ) {
		$found = $unit['html'] ?? '';
	}
}
$expect( str_contains( $found, '<caption>CAPTION</caption>' ), 'table heading lost: ' . $found );
$expect( isset( PubliLeaf\Import\sample_allowed_html()['caption'] ), 'table heading not allowed' );
WP_CLI::log( 'PASS table headings stay and the usual contents list is accepted' );

// Whole characters in a description, no empty section, and the contents list however it is quoted.
Epub_Inspector::inspect( "$fixtures/export-ncx-quoted.epub" );
for ( $position = 1; $position <= 3; ++$position ) {
	$unit = Epub_Inspector::sample( "$fixtures/export-long-alt.epub", array( $position ), 'x' )[ $position ] ?? array();
	foreach ( $unit['images'] ?? array() as $picture ) {
		$expect( (bool) preg_match( '//u', $picture['alt'] ), 'description cut inside a character' );
	}
	try {
		$unit = Epub_Inspector::sample( "$fixtures/export-loose-picture.epub", array( $position ), 'x' )[ $position ] ?? null;
		$expect( null === $unit || '' !== $unit['text'] || isset( $unit['html'] ), 'empty section kept' );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		$expect( 'empty_sample' === $error->getMessage(), $error->getMessage() );
	}
}
WP_CLI::log( 'PASS descriptions stay whole, no section is empty and a quoted document type is read' );

// Italics and bold that come only from simple classes of the stylesheet stay in the sample.
$found = '';
for ( $position = 1; $position <= 3; ++$position ) {
	$unit = Epub_Inspector::sample( "$fixtures/export-emphasis.epub", array( $position ), 'x' )[ $position ] ?? array();
	if ( str_contains( $unit['text'] ?? '', 'ITALIC' ) ) {
		$found = $unit['html'] ?? '';
	}
}
$expect( '<p><em>ITALIC</em> <strong>BOLD</strong> OFF PRINT NEVER PLAIN</p><p><em>LEAD</em></p><p>  END</p>' === $found, 'emphasis: ' . $found );
WP_CLI::log( 'PASS italics and bold from simple classes stay in the sample' );

// A fixed layout page may name the one fill rule in a file, under the same terms as in the page.
Epub_Inspector::inspect( "$fixtures/export-fixed-stylesheet.epub" );
try {
	Epub_Inspector::inspect( "$fixtures/hostile-fixed-stylesheet.epub" );
	WP_CLI::error( 'FAIL another fixed stylesheet accepted' );
} catch ( PubliLeaf\Import\Epub_Error $error ) {
	$expect( 'unsupported_fixed_styles' === $error->getMessage(), $error->getMessage() );
}
WP_CLI::log( 'PASS only the fill rule is accepted as a file of a fixed layout book' );

// Emphasis never costs a section its markup, follows the order of the stylesheet and can be taken back.
$section = static function ( string $name, string $marker ) use ( $fixtures ): array {
	for ( $position = 1; $position <= 6; ++$position ) {
		try {
			$unit = Epub_Inspector::sample( "$fixtures/$name.epub", array( $position ), 'x' )[ $position ] ?? array();
		} catch ( PubliLeaf\Import\Epub_Error $error ) {
			continue;
		}
		if ( str_contains( $unit['text'] ?? '', $marker ) ) {
			return $unit;
		}
	}
	return array();
};
$html = $section( 'export-emphasis-hard', 'NESTA' )['html'] ?? '';
foreach ( array( '<em>NESTA</em>', '<li><em>NESTB</em></li>', '<em>CC </em>DD<em> EE</em>', '<p>FF <em>GG</em> <strong>HH</strong> II <em>JJ</em> KK</p>', '<em>LL</em>' ) as $piece ) {
	$expect( str_contains( $html, $piece ), 'hard emphasis: ' . $piece . ' in ' . $html );
}
$unit = $section( 'export-emphasis-many', 'MANY' );
$expect( str_contains( $unit['html'] ?? '', 'MANY w1 w1' ), 'too much emphasis cost the markup' );
WP_CLI::log( 'PASS nested, reset and excessive emphasis keep the section readable' );

// An EPUB 2 file: names from its own contents list, its cover, a sample, and a marked copy that is still a valid book.
$older   = "$fixtures/older-epub2.epub";
$outline = Epub_Inspector::outline( $older );
$expect( 'Verzeichnis 03' === $outline['names'][1] && 'Verzeichnis 05' === $outline['names'][6], 'EPUB 2 names: ' . wp_json_encode( $outline['names'] ) );
$unit = Epub_Inspector::sample( $older, array( 2 ), 'Sample' )[2];
$expect( 'Verzeichnis 01' === $unit['title'] && str_contains( $unit['html'], '<em>sehr</em>' ) && 1 === count( $unit['images'] ), 'EPUB 2 sample' );
$expect( str_starts_with( Epub_Inspector::cover( $older ), "\xFF\xD8" ), 'EPUB 2 cover' );
$copy = wp_tempnam( 'older.epub' );
PubliLeaf\Import\mark_copy( $older, $copy, 'epub', 'TEST-0001', 'Heading', 'Notice', 'de-DE' );
$marked = Epub_Inspector::inspect( $copy );
$zip    = new ZipArchive();
$zip->open( $copy );
$owner = (string) $zip->getFromName( 'Book/publileaf-owner.xhtml' );
$zip->close();
wp_delete_file( $copy );
$expect( 'publileaf-owner' === end( $marked['spine'] ) && str_contains( $owner, 'DTD XHTML 1.1' ) && str_contains( $owner, 'bilder/cover.png' ) && ! str_contains( $owner, ' lang=' ), 'EPUB 2 marked copy: ' . $owner );
WP_CLI::log( 'PASS an EPUB 2 book gives names, cover, sample and a marked copy' );
