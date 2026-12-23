<?php
/**
 * Generate large, fictional publications at the upper limits (needs GD and ZIP).
 *
 * Usage: php generate-large.php OUTPUT_DIRECTORY
 *
 * Writes large-comic.cbz (400 pages), large-fixed.epub (200 pages),
 * large-text.epub (400 chapters) and large.pdf (400 scanned pages).
 */

const PAGE_WIDTH  = 1600;
const PAGE_HEIGHT = 2300;
const PAGE_BYTES  = 270000;

/** Ten grainy base pages of realistic size, numbered per use. */
function large_pages( int $count ): array {
	mt_srand( 1 );
	$bases = array();
	for ( $base = 0; $base < 10; $base++ ) {
		$image = imagecreatetruecolor( PAGE_WIDTH, PAGE_HEIGHT );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 235, 230, 220 ) );
		for ( $dot = 0; $dot < 5000; $dot++ ) {
			$shade = mt_rand( 20, 220 );
			$x     = mt_rand( 0, PAGE_WIDTH - 24 );
			$y     = mt_rand( 0, PAGE_HEIGHT - 24 );
			imagefilledrectangle( $image, $x, $y, $x + mt_rand( 2, 22 ), $y + mt_rand( 2, 22 ), imagecolorallocate( $image, $shade, 255 - $shade, mt_rand( 20, 220 ) ) );
		}
		$bases[] = $image;
	}

	$quality = 90;
	do {
		$quality -= 5;
		ob_start();
		imagejpeg( $bases[0], null, $quality );
		$size = strlen( ob_get_clean() );
	} while ( $size > PAGE_BYTES && $quality > 30 );

	$pages = array();
	for ( $page = 1; $page <= $count; $page++ ) {
		$image = $bases[ $page % 10 ];
		imagefilledrectangle( $image, 40, 40, 300, 90, imagecolorallocate( $image, 255, 255, 255 ) );
		imagestring( $image, 5, 60, 55, "SYNTHETIC PAGE $page", imagecolorallocate( $image, 0, 0, 0 ) );
		ob_start();
		imagejpeg( $image, null, $quality );
		$pages[ $page ] = ob_get_clean();
	}
	return $pages;
}

function large_zip( string $path, array $entries, ?string $first = null ): void {
	$zip = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( "Could not write $path" );
	}
	if ( null !== $first ) {
		$zip->addFromString( 'mimetype', $first );
		$zip->setCompressionName( 'mimetype', ZipArchive::CM_STORE );
	}
	foreach ( $entries as $name => $bytes ) {
		$zip->addFromString( $name, $bytes );
		if ( str_ends_with( $name, '.jpg' ) ) {
			$zip->setCompressionName( $name, ZipArchive::CM_STORE );
		}
	}
	$zip->close();
}

function large_xhtml( string $title, string $body, string $head = '' ): string {
	return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
		. '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="de" lang="de">' . "\n"
		. "<head><title>$title</title>$head</head><body>$body</body></html>";
}

function large_epub( string $path, string $title, string $layout, array $units, array $extra_items, array $entries ): void {
	$links = '';
	$items = '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>' . implode( '', $extra_items );
	$spine = '';
	foreach ( $units as $unit => $document ) {
		$name                             = "seiten/abschnitt-$unit.xhtml";
		$links                           .= "<li><a href=\"$name\">Abschnitt $unit</a></li>";
		$items                           .= "<item id=\"unit-$unit\" href=\"$name\" media-type=\"application/xhtml+xml\"/>";
		$spine                           .= "<itemref idref=\"unit-$unit\"/>";
		$entries[ "Book/$name" ]          = $document;
	}
	$entries['META-INF/container.xml'] = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
		. '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">'
		. '<rootfiles><rootfile full-path="Book/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>';
	$entries['Book/nav.xhtml']         = large_xhtml( 'Inhalt', "<nav epub:type=\"toc\" id=\"toc\"><h1>Inhalt</h1><ol>$links</ol></nav>" );
	$entries['Book/package.opf']       = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
		. '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="pub-id">'
		. '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
		. "<dc:identifier id=\"pub-id\">urn:publileaf-fixture:large-$layout</dc:identifier>"
		. "<dc:title>$title</dc:title><dc:language>de</dc:language><dc:creator>Example Author</dc:creator>"
		. "<meta property=\"dcterms:modified\">2026-01-01T00:00:00Z</meta><meta property=\"rendition:layout\">$layout</meta>"
		. "</metadata><manifest>$items</manifest><spine>$spine</spine></package>";
	large_zip( $path, $entries, 'application/epub+zip' );
}

function large_pdf( string $path, array $pages ): void {
	$count   = count( $pages );
	$kids    = implode( ' ', array_map( static fn( int $i ): string => ( 4 + $i * 3 ) . ' 0 R', range( 0, $count - 1 ) ) );
	$objects = array(
		'<< /Type /Catalog /Pages 2 0 R >>',
		"<< /Type /Pages /Count $count /Kids [$kids] >>",
		'<< /Title (Large synthetic PDF) /Author (Example PDF Author) >>',
	);
	$index   = 0;
	foreach ( $pages as $jpeg ) {
		$page      = 4 + $index * 3;
		$content   = "300 0 0 431 0 0 cm /Im0 Do\n";
		$objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 431] /Resources << /XObject << /Im0 ' . ( $page + 2 ) . ' 0 R >> >> /Contents ' . ( $page + 1 ) . ' 0 R >>';
		$objects[] = '<< /Length ' . strlen( $content ) . " >>\nstream\n" . $content . 'endstream';
		$objects[] = '<< /Type /XObject /Subtype /Image /Width ' . PAGE_WIDTH . ' /Height ' . PAGE_HEIGHT
			. ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen( $jpeg ) . " >>\nstream\n" . $jpeg . "\nendstream";
		++$index;
	}

	$file    = fopen( $path, 'wb' );
	$offsets = array();
	fwrite( $file, "%PDF-1.4\n" );
	foreach ( $objects as $number => $object ) {
		$offsets[] = ftell( $file );
		fwrite( $file, ( $number + 1 ) . " 0 obj\n" . $object . "\nendobj\n" );
	}
	$xref = ftell( $file );
	fwrite( $file, "xref\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n" );
	foreach ( $offsets as $offset ) {
		fwrite( $file, sprintf( "%010d 00000 n \n", $offset ) );
	}
	fwrite( $file, 'trailer' . "\n<< /Size " . ( count( $objects ) + 1 ) . " /Root 1 0 R /Info 3 0 R >>\nstartxref\n$xref\n%%EOF\n" );
	fclose( $file );
}

$output = $argv[1] ?? $args[0] ?? null;
if ( ! $output || ( ! is_dir( $output ) && ! mkdir( $output, 0700, true ) ) ) {
	fwrite( STDERR, "Usage: php generate-large.php OUTPUT_DIRECTORY\n" );
	exit( 1 );
}

$pages = large_pages( 400 );

$comic = array();
foreach ( $pages as $number => $jpeg ) {
	$comic[ sprintf( 'page-%03d.jpg', $number ) ] = $jpeg;
}
large_zip( "$output/large-comic.cbz", $comic );

$units = array();
$items = array();
$files = array();
for ( $number = 1; $number <= 200; $number++ ) {
	$unit                          = sprintf( '%03d', $number );
	$items[]                       = "<item id=\"panel-$unit\" href=\"bilder/panel-$unit.jpg\" media-type=\"image/jpeg\"" . ( 1 === $number ? ' properties="cover-image"' : '' ) . '/>';
	$files[ "Book/bilder/panel-$unit.jpg" ] = $pages[ $number ];
	$units[ $unit ]                = large_xhtml(
		"Seite $unit",
		"<img src=\"../bilder/panel-$unit.jpg\" alt=\"Geometrische Testseite $unit\"/>",
		'<meta name="viewport" content="width=' . PAGE_WIDTH . ', height=' . PAGE_HEIGHT . '"/>'
			. '<style>body, html, img { padding: 0; margin: 0; display: block; width: 100%; height: 100% }</style>'
	);
}
large_epub( "$output/large-fixed.epub", 'Large Sample Panels', 'pre-paginated', $units, $items, $files );

$units = array();
for ( $number = 1; $number <= 400; $number++ ) {
	$unit       = sprintf( '%03d', $number );
	// The first chapters stay short enough to be a text sample.
	$paragraphs = str_repeat( '<p>Ein erfundener Absatz über den Beispielgarten, mit genug Wörtern für eine lange Zeile.</p>', $number <= 2 ? 40 : 500 );
	$units[ $unit ] = large_xhtml( "Kapitel $unit", "<h1>Kapitel $unit</h1>" . $paragraphs );
}
large_epub( "$output/large-text.epub", 'Ein langes Beispielbuch', 'reflowable', $units, array(), array() );

large_pdf( "$output/large.pdf", $pages );

foreach ( glob( "$output/large*" ) as $file ) {
	printf( "%s %.1f MiB\n", basename( $file ), filesize( $file ) / 1048576 );
}
