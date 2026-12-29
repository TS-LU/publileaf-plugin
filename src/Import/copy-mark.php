<?php
/**
 * Mark one sold copy of a book with its order code. The stored file is never changed.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

// Comic pages that also get the code, so that reading them into memory stays bounded.
const MAX_MARKED_PAGE_BYTES = 33554432;

/**
 * Make a marked copy next to the file. It is removed when the request ends.
 *
 * @param string $path     Checked file of the edition.
 * @param string $format   'epub' or 'cbz'.
 * @param string $code     Code, only capital letters, digits and hyphens.
 * @param string $heading  Heading of the added page.
 * @param string $notice   Sentences on the added page.
 * @param string $language Language of both, such as 'de-DE'.
 * @throws Epub_Error 'copy_mark_failed', 'missing_freetype' or 'disk_full'.
 */
function marked_copy( string $path, string $format, string $code, string $heading, string $notice, string $language ): string {
	$folder  = dirname( $path );
	$foreign = 'foreign' === Storage\owner_state( dirname( $folder ) );
	if ( $foreign ) {
		// This website has moved, or it is a copy that must not touch the folder of the original.
		$folder = Storage\temporary_directory();
	} else {
		// A copy left by a stopped request may name its buyer; it does not wait for the next edit of the book.
		tidy_up( static fn() => remove_abandoned_files( $folder, '/\Awatermarked-/', HOUR_IN_SECONDS ) );
		// The copy, and the archive that is written anew beside it.
		Storage\require_disk_space( 2 * (int) filesize( $path ) );
	}
	$temporary = null === $folder ? false : Storage\temporary_file( $folder, 'watermarked-' );
	if ( false === $temporary || dirname( $temporary ) !== $folder ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	tidy_up( static fn() => Storage\remove_left_copies( (int) fileowner( $temporary ) ) );
	// The shop takes the name and type of the download from the ending.
	$target = $temporary . '.' . $format;
	register_shutdown_function(
		static function () use ( $target ): void {
			if ( is_file( $target ) ) {
				wp_delete_file( $target );
			}
		}
	);
	mark_copy( $path, $target, $format, $code, $heading, $notice, $language );
	// The target is made by copying, so it needs the same protection as the file.
	Storage\owner_only( $target );
	return $target;
}

/**
 * Remove leftovers if the host allows it. Some hosts switch off functions this needs, and a reader
 * must get the file all the same.
 *
 * @param callable $work Removes them.
 */
function tidy_up( callable $work ): void {
	try {
		$work();
	} catch ( \Throwable ) {
		return;
	}
}

/**
 * Write a marked copy of an EPUB or comic. The same source and code give the same bytes again,
 * so that a download manager can resume.
 *
 * @param string $source   The file of the edition, already checked when it was uploaded.
 * @param string $target   Empty file to write.
 * @param string $format   'epub' or 'cbz'.
 * @param string $code     Order code, only capital letters, digits and hyphens.
 * @param string $heading  Heading of the added page.
 * @param string $notice   Sentences on the added page that name the code.
 * @param string $language Language of heading and notice, such as 'de-DE'.
 * @throws Epub_Error 'copy_mark_failed' or 'missing_freetype'.
 */
function mark_copy( string $source, string $target, string $format, string $code, string $heading, string $notice, string $language ): void {
	if ( ! class_exists( \ZipArchive::class ) || ! preg_match( '/\A[A-Z0-9\-]{4,40}\z/', $code ) || ! copy( $source, $target ) ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	$zip = new \ZipArchive();
	if ( true !== $zip->open( $target ) ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	$done = false;
	try {
		// A time taken from the source, not the time of this request, keeps the bytes stable.
		// Read before any change: libzip can crash on a question about a replaced entry.
		$time    = (int) ( $zip->statIndex( 0 )['mtime'] ?? 0 );
		$changed = 'cbz' === $format ? mark_comic( $zip, $heading, $notice, $code ) : mark_epub( $zip, $heading, $notice, $code, $language );
		foreach ( $changed as $name ) {
			if ( ! $zip->setMtimeName( $name, $time ) ) {
				throw new Epub_Error( 'copy_mark_failed' );
			}
		}
		if ( ! $zip->setArchiveComment( archive_comment( (string) $zip->getArchiveComment(), $code ) ) ) {
			throw new Epub_Error( 'copy_mark_failed' );
		}
		$done = $zip->close();
		if ( ! $done ) {
			throw new Epub_Error( 'copy_mark_failed' );
		}
	} finally {
		if ( ! $done ) {
			$zip->unchangeAll();
			$zip->close();
		}
	}
}

/**
 * The comment of the marked archive. Some comic programs keep their details there, as JSON.
 *
 * @param string $comment Comment of the file.
 * @param string $code    Order code.
 */
function archive_comment( string $comment, string $code ): string {
	$mark = 'publileaf-copy ' . $code;
	if ( '' === $comment ) {
		return $mark;
	}
	// Opaque book metadata is only re-encoded as JSON, never interpreted or rendered.
	$details = json_decode( $comment );
	if ( $details instanceof \stdClass ) {
		$details->{'publileaf-copy'} = $code;
		return (string) wp_json_encode( $details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	return $comment . "\n" . $mark;
}

/**
 * Add an owner page after the last page of a comic and note the code behind the picture data of
 * the pages, which viewers ignore, so that it survives packing the pages anew.
 *
 * @param \ZipArchive $zip     Copy that is being written.
 * @param string      $heading Heading of the page.
 * @param string      $notice  Sentence on the page.
 * @param string      $code    Order code.
 * @return string[] Names of the added entries.
 * @throws Epub_Error 'copy_mark_failed'.
 */
function mark_comic( \ZipArchive $zip, string $heading, string $notice, string $code ): array {
	$pages = array();
	$sizes = array();
	// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	for ( $index = 0; $index < $zip->numFiles; $index++ ) {
		$name = (string) $zip->getNameIndex( $index );
		if ( preg_match( '/\.(jpe?g|png|webp)\z/i', $name ) && ! str_starts_with( $name, '__MACOSX/' ) ) {
			$pages[]        = $name;
			$sizes[ $name ] = (int) ( $zip->statIndex( $index )['size'] ?? 0 );
		}
	}
	if ( ! $pages ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	natcasesort( $pages );
	$first = reset( $pages );
	$cover = $sizes[ $first ] <= MAX_MARKED_PAGE_BYTES ? (string) $zip->getFromName( $first ) : '';
	// The name of the last page with something added sorts right after it.
	$owner = end( $pages ) . '~owner.png';
	if ( ! $zip->addFromString( $owner, owner_picture( $heading, $notice, $code, $cover ) ) ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	$changed = array( $owner );
	$read    = 0;
	foreach ( $pages as $page ) {
		$size = $sizes[ $page ];
		if ( $read + $size > MAX_MARKED_PAGE_BYTES ) {
			continue;
		}
		$bytes = $zip->getFromName( $page );
		// Pictures do not compress further, so they are stored as they are.
		if ( ! is_string( $bytes ) || ! $zip->addFromString( $page, $bytes . "\npublileaf-copy " . $code . "\n" )
			|| ! $zip->setCompressionName( $page, \ZipArchive::CM_STORE ) ) {
			throw new Epub_Error( 'copy_mark_failed' );
		}
		$read     += $size;
		$changed[] = $page;
	}
	return $changed;
}

/**
 * The first page of a comic as a picture, or false where it is not one that can safely be opened.
 * It is checked like a picture of a reading sample: within the size limits, and without the parts
 * that the image library would unpack beside the picture and outside the memory limit of PHP.
 *
 * @param string $bytes First page, or an empty string.
 */
function cover_picture( string $bytes ): \GdImage|false {
	$type = match ( true ) {
		str_starts_with( $bytes, "\xFF\xD8\xFF" ) => 'image/jpeg',
		str_starts_with( $bytes, "\x89PNG" )      => 'image/png',
		str_starts_with( $bytes, 'RIFF' )         => 'image/webp',
		default                                   => '',
	};
	if ( '' === $type ) {
		return false;
	}
	try {
		Sample_Image::dimensions( $bytes, $type );
	} catch ( Epub_Error ) {
		return false;
	}
	// A damaged picture is left out; it does not stop the copy.
	return @imagecreatefromstring( Sample_Image::without_text( $bytes, $type ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}

/**
 * Picture of the owner page.
 *
 * @param string $heading Heading of the page.
 * @param string $notice  Sentence on the page.
 * @param string $code    Order code.
 * @param string $cover   First page of the comic, or an empty string.
 * @throws Epub_Error 'copy_mark_failed' or 'missing_freetype'.
 */
function owner_picture( string $heading, string $notice, string $code, string $cover = '' ): string {
	if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagettftext' ) ) {
		throw new Epub_Error( 'missing_freetype' );
	}
	$font  = __DIR__ . '/fonts/DMSans_700Bold.ttf';
	$image = imagecreatetruecolor( 1200, 1800 );
	imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 255, 255, 255 ) );
	$ink = (int) imagecolorallocate( $image, 22, 38, 29 );
	// A very long word, such as in a name, is broken between characters so that it stays on the page.
	$notice = (string) preg_replace( '/(\S{36})(?=\S)/u', '$1 ', $notice );
	$lines  = array_merge(
		array( array( 56, $heading ) ),
		array_map( static fn( string $line ): array => array( 34, $line ), explode( "\n", wordwrap( $notice, 44 ) ) ),
		array( array( 60, $code ) )
	);
	// The cover above the words ties the page to the book. It gets the room the words leave, so
	// that they and the code always stay on the page.
	$words = 90;
	foreach ( $lines as list( $size ) ) {
		$words += (int) ( $size * 2.2 );
	}
	$room    = min( 800, 1800 - 120 - 130 - $words - 40 );
	$picture = $room >= 200 ? cover_picture( $cover ) : false;
	$top     = 560;
	if ( $picture ) {
		$scale  = min( 600 / imagesx( $picture ), $room / imagesy( $picture ) );
		$width  = max( 1, (int) ( imagesx( $picture ) * $scale ) );
		$height = max( 1, (int) ( imagesy( $picture ) * $scale ) );
		imagecopyresampled( $image, $picture, (int) ( ( 1200 - $width ) / 2 ), 120, 0, 0, $width, $height, imagesx( $picture ), imagesy( $picture ) );
		$top = 120 + $height + 130;
	}
	$last = array_key_last( $lines );
	foreach ( $lines as $line => list( $size, $text ) ) {
		// The code stands apart from the sentences.
		$top += $line === $last ? 90 : 0;
		$box  = imagettfbbox( $size, 0, $font, $text );
		if ( ! $box || false === imagettftext( $image, $size, 0, (int) max( 20, ( 1200 - ( $box[2] - $box[0] ) ) / 2 ), $top, $ink, $font, $text ) ) {
			throw new Epub_Error( 'copy_mark_failed' );
		}
		$top += (int) ( $size * 2.2 );
	}
	ob_start();
	$saved = imagepng( $image );
	$bytes = (string) ob_get_clean();
	if ( ! $saved || '' === $bytes ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	return $bytes;
}

/**
 * Add an owner page at the end of the reading order, name the code among the identifiers and
 * note it in every content document, where readers do not see it.
 *
 * @param \ZipArchive $zip      Copy that is being written.
 * @param string      $heading  Heading of the page.
 * @param string      $notice   Sentences on the page.
 * @param string      $code     Order code.
 * @param string      $language Language of the page.
 * @return string[] Names of the changed and added entries.
 * @throws Epub_Error 'copy_mark_failed'.
 */
function mark_epub( \ZipArchive $zip, string $heading, string $notice, string $code, string $language ): array {
	$container = xml_entry( $zip, 'META-INF/container.xml' );
	$ocf       = 'urn:oasis:names:tc:opendocument:xmlns:container';
	$list      = child_elements( $container->documentElement, $ocf, 'rootfiles' )[0] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	$root      = child_elements( $list, $ocf, 'rootfile' )[0] ?? null;
	$path      = $root instanceof \DOMElement ? Book_Archive::resolve( 'mimetype', $root->getAttribute( 'full-path' ) ) : '';
	$opf       = xml_entry( $zip, $path );
	$space     = 'http://www.idpf.org/2007/opf';
	$package   = $opf->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	$metadata  = child_elements( $package, $space, 'metadata' )[0] ?? null;
	$manifest  = child_elements( $package, $space, 'manifest' )[0] ?? null;
	$spine     = child_elements( $package, $space, 'spine' )[0] ?? null;
	if ( ! $metadata instanceof \DOMElement || ! $manifest instanceof \DOMElement || ! $spine instanceof \DOMElement ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}

	$changed = array();
	$folder  = str_contains( $path, '/' ) ? substr( $path, 0, strrpos( $path, '/' ) + 1 ) : '';
	// Only the entries that were checked when the book was taken in.
	$entries = child_elements( $manifest, $space, 'item' );
	foreach ( $entries as $item ) {
		if ( 'application/xhtml+xml' !== $item->getAttribute( 'media-type' ) ) {
			continue;
		}
		$name  = Book_Archive::resolve( $path, $item->getAttribute( 'href' ) );
		$bytes = $zip->getFromName( $name );
		// A comment may follow the root element. Wide encodings are left alone.
		if ( is_string( $bytes ) && ! str_contains( substr( $bytes, 0, 4 ), "\0" ) && ! str_starts_with( $bytes, "\xFF\xFE" ) && ! str_starts_with( $bytes, "\xFE\xFF" ) ) {
			if ( ! $zip->addFromString( $name, $bytes . "\n<!-- publileaf-copy " . $code . " -->\n" ) ) {
				throw new Epub_Error( 'copy_mark_failed' );
			}
			$changed[] = $name;
		}
	}

	$page  = 'publileaf-owner';
	$taken = element_ids( $opf );
	while ( false !== $zip->locateName( $folder . $page . '.xhtml' ) || isset( $taken[ $page ] ) ) {
		$page .= '-1';
	}
	$item = $opf->createElementNS( $space, 'item' );
	$item->setAttribute( 'id', $page );
	$item->setAttribute( 'href', $page . '.xhtml' );
	$item->setAttribute( 'media-type', 'application/xhtml+xml' );
	$manifest->appendChild( $item );
	$reference = $opf->createElementNS( $space, 'itemref' );
	$reference->setAttribute( 'idref', $page );
	// A page of words among fixed pages needs no page size this way.
	// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	if ( str_contains( $metadata->textContent, 'pre-paginated' ) ) {
		$reference->setAttribute( 'properties', 'rendition:layout-reflowable' );
	}
	$spine->appendChild( $reference );
	$identifier = $opf->createElementNS( 'http://purl.org/dc/elements/1.1/', 'dc:identifier' );
	$identifier->appendChild( $opf->createTextNode( 'urn:publileaf:copy:' . $code ) );
	$metadata->appendChild( $identifier );

	$escape = static fn( string $text ): string => htmlspecialchars( $text, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	// The book's own stylesheets and cover make the page look like a part of it. Styles of fixed
	// pages are made for their size and would not fit a page of words.
	// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	$fixed  = str_contains( $metadata->textContent, 'pre-paginated' );
	$styles = '';
	$cover  = '';
	// An EPUB 2 file names its cover in the metadata and knows only the older page type.
	$older   = '2.0' === $package->getAttribute( 'version' );
	$picture = null;
	// By id, so that each name in the metadata is looked up and not searched for.
	$pictures = array();
	foreach ( $entries as $entry ) {
		if ( in_array( $entry->getAttribute( 'media-type' ), array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			$pictures[ $entry->getAttribute( 'id' ) ] ??= $entry;
		}
		if ( in_array( 'cover-image', preg_split( '/\s+/', $entry->getAttribute( 'properties' ) ), true ) ) {
			$picture = $entry;
		}
	}
	foreach ( $older && ! $picture ? child_elements( $metadata, $space, 'meta' ) : array() as $meta ) {
		$picture = 'cover' === $meta->getAttribute( 'name' ) ? $pictures[ $meta->getAttribute( 'content' ) ] ?? null : null;
		if ( $picture ) {
			break;
		}
	}
	if ( $picture ) {
		$cover = '<p><img src="' . $escape( $picture->getAttribute( 'href' ) ) . '" alt="" style="max-width: 40%; max-height: 16em"/></p>';
	}
	foreach ( $entries as $entry ) {
		if ( ! $fixed && 'text/css' === $entry->getAttribute( 'media-type' ) ) {
			// Written into the book file, not into a page of the website.
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
			$styles .= '<link rel="stylesheet" type="text/css" href="' . $escape( $entry->getAttribute( 'href' ) ) . '"/>';
		}
	}
	$html = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . ( $older ? '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">' : '<!DOCTYPE html>' ) . "\n"
		. '<html xmlns="http://www.w3.org/1999/xhtml"' . ( $older ? '' : ' lang="' . $escape( $language ) . '"' ) . ' xml:lang="' . $escape( $language ) . '"><head><title>' . $escape( $heading ) . '</title>' . $styles . '</head><body style="text-align: center">'
		. $cover . '<h1>' . $escape( $heading ) . '</h1><p>' . $escape( $notice ) . '</p><p style="margin-top: 2em; font-size: 1.6em; font-weight: bold">' . $escape( $code ) . '</p></body></html>' . "\n";
	$xml  = $opf->saveXML();
	if ( ! $xml || ! $zip->addFromString( $path, $xml ) || ! $zip->addFromString( $folder . $page . '.xhtml', $html ) ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	$changed[] = $path;
	$changed[] = $folder . $page . '.xhtml';
	return $changed;
}

/**
 * The direct children of an element with this name.
 *
 * @param ?\DOMElement $parent_element Element, or null for none.
 * @param string       $space          Namespace.
 * @param string       $name           Local name.
 * @return \DOMElement[]
 */
function child_elements( ?\DOMElement $parent_element, string $space, string $name ): array {
	$found = array();
	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM properties.
	for ( $child = $parent_element?->firstChild; $child; $child = $child->nextSibling ) {
		if ( $child instanceof \DOMElement && $space === $child->namespaceURI && $name === $child->localName ) {
			$found[] = $child;
		}
	}
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	return $found;
}

/**
 * All ids that a document uses.
 *
 * @param \DOMDocument $document Document.
 * @return array<string, true> Ids as keys.
 */
function element_ids( \DOMDocument $document ): array {
	$ids = array();
	foreach ( $document->getElementsByTagName( '*' ) as $element ) {
		$ids[ $element->getAttribute( 'id' ) ] = true;
	}
	return $ids;
}

/**
 * Read one XML entry of the archive.
 *
 * @param \ZipArchive $zip  Archive.
 * @param string      $name Entry.
 * @throws Epub_Error 'copy_mark_failed'.
 */
function xml_entry( \ZipArchive $zip, string $name ): \DOMDocument {
	$bytes    = '' === $name ? false : $zip->getFromName( $name );
	$document = new \DOMDocument();
	// A warning printed now would end up inside the download.
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( ! is_string( $bytes ) || '' === $bytes || ! @$document->loadXML( $bytes, LIBXML_NONET ) ) {
		throw new Epub_Error( 'copy_mark_failed' );
	}
	return $document;
}
