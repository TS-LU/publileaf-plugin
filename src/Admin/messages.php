<?php
/**
 * Plain-language explanations for the reason codes of rejected files.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Say that a file is over the limit, and what helps.
 */
function too_large_message(): string {
	$limit = Import\max_upload_bytes();
	// PubliLeaf has a limit of its own, which no change on the server raises.
	return $limit < Import\Book_Archive::MAX_ARCHIVE_BYTES
		/* translators: %s: Largest file size that can be uploaded. */
		? sprintf( __( 'This file is too large. At most %s can be uploaded. Make it smaller, for example with smaller pictures, or ask the person who manages this website to raise the limit.', 'publileaf' ), size_format( $limit ) )
		/* translators: %s: Largest file size that can be uploaded. */
		: sprintf( __( 'This file is too large. At most %s can be uploaded. Make it smaller, for example with smaller pictures.', 'publileaf' ), size_format( $limit ) );
}

/**
 * Say what went wrong and what the reader of the message can do about it.
 *
 * @param string $code Reason code of an Import\Epub_Error.
 */
function import_error_message( string $code ): string {
	return known_error_message( $code ) ?? sprintf(
		/* translators: %s: A reason code. */
		__( 'That did not work. Check the file and try again. If it keeps happening, tell the person who manages this website this code: %s', 'publileaf' ),
		$code
	);
}

/**
 * The explanation of a reason code, or null for a reason without one.
 *
 * @param string $code Reason code of an Import\Epub_Error.
 */
function known_error_message( string $code ): ?string {
	$limit  = size_format( min( Import\Book_Archive::MAX_ARCHIVE_BYTES, wp_max_upload_size() ) );
	$again  = __( 'The file is damaged or incomplete. Export the book again from your writing program and upload the new file.', 'publileaf' );
	$server = __( 'The server is missing a function needed for this. Ask the person who manages this website to look at PubliLeaf → Setup.', 'publileaf' );
	// These reasons come from books and comics alike, so the next step names both.
	$packed = __( 'The file is damaged or incomplete. Export a book again from your writing program, or pack a comic again, then upload the new file.', 'publileaf' );
	$save   = __( 'Saving did not work. Try again. If it happens again, ask the person who manages this website to check the free disk space.', 'publileaf' );
	$moved  = __( 'The book was changed in the meantime. Reload the page and try again.', 'publileaf' );
	$lost   = __( 'The stored book file is missing or damaged. Upload the book file again. If that does not work, ask the person who manages this website to restore it from a backup.', 'publileaf' );
	$mark   = __( 'The marked copy could not be created. Try again.', 'publileaf' );
	// Intact files can be refused here too, so the text does not call them damaged.
	$unread = __( 'PubliLeaf cannot read part of this file. It may be damaged, or made in a way PubliLeaf does not support yet. Export a book again from your writing program, or pack a comic again, then upload the new file.', 'publileaf' );
	$format = __( 'This file type is not supported. Use EPUB, CBZ or PDF.', 'publileaf' );

	// Where the server renders no PDF, the pages come from the browser and can be missing.
	$browser = __( 'This PDF could not be prepared. Keep JavaScript switched on and upload the PDF file again for this book.', 'publileaf' );

	$messages = array(
		'too_large'                     => too_large_message(),
		/* translators: %s: A file size. */
		'archive_limit'                 => sprintf( __( 'The file is too large or has too many pages or parts. It may be at most %s. Make the pictures smaller and export the book again.', 'publileaf' ), $limit ),
		'image_limit'                   => __( 'A picture in the book is too large. Make the pictures smaller and export the book again.', 'publileaf' ),
		'time_limit'                    => __( 'Checking the file took too long, so it was stopped. Simplify the book, for example with fewer files and less formatting, export it again and upload it.', 'publileaf' ),
		'sample_time_limit'             => __( 'Generating the reading sample took too long. Try again with fewer pages.', 'publileaf' ),
		'markup_limit'                  => __( 'A chapter is too large. Split long chapters and export the book again.', 'publileaf' ),
		'metadata_limit'                => __( 'The title, the author names or the language in the file are too long, or there are too many of them. Shorten them and export the book again.', 'publileaf' ),
		'pdf_page_limit'                => __( 'A PDF may have up to 400 pages. Split this one or upload an EPUB.', 'publileaf' ),
		'invalid_archive'               => $packed,
		'invalid_document'              => $again,
		'invalid_manifest'              => $again,
		'invalid_mimetype'              => $again,
		'invalid_navigation'            => $again,
		'invalid_path'                  => $packed,
		'invalid_spine'                 => $again,
		'invalid_xml'                   => $unread,
		'unsupported_package'           => $again,
		'missing_resource'              => __( 'The book refers to a picture or chapter that is not in the file. Export the book again from your writing program.', 'publileaf' ),
		'invalid_reference'             => __( 'The book links to something outside the file, such as a web address. Remove such links and outside pictures and export the book again.', 'publileaf' ),
		'unsupported_reference'         => outside_reference_message(),
		'invalid_image'                 => __( 'A picture cannot be used. Pictures must be JPG, PNG or WebP, with 32 to 5000 pixels per side and at most 10 megapixels.', 'publileaf' ),
		'invalid_cover'                 => __( 'The cover in the file cannot be used. Set one JPG, PNG or WebP picture as the cover and export the book again.', 'publileaf' ),
		'cover_missing'                 => __( 'This file has no cover picture.', 'publileaf' ),
		'unsupported_version'           => __( 'PubliLeaf does not know the EPUB version of this file. In LibreOffice choose File → Export As → Export as EPUB and keep version 3.0. In Calibre, convert the book to EPUB and set the EPUB version to 3.', 'publileaf' ),
		'unsupported_fixed_styles'      => __( 'This book has a fixed layout with a style file or fonts that PubliLeaf cannot use yet. Export it as a normal flowing book, or upload the pages of a picture book as a CBZ file.', 'publileaf' ),
		'unsupported_format'            => $format,
		'unsupported_resource'          => __( 'The file contains something PubliLeaf cannot use yet, for example scripts, SVG graphics, audio or video. A comic may contain only JPG, PNG or WebP pictures. Export the book without other content.', 'publileaf' ),
		'unsupported_markup'            => unsupported_markup_message(),
		'unsupported_layout'            => __( 'The page layout of this book is not supported yet. Export it as a normal flowing book or with one fixed layout for all pages.', 'publileaf' ),
		'unsupported_fixed_page'        => __( 'In a fixed-layout book, every page needs a page size and must be exactly one picture without text. Export the book again with these settings.', 'publileaf' ),
		'viewport_mismatch'             => __( 'A picture does not have the same shape as its page. Correct the page size in your program and export the book again.', 'publileaf' ),
		'encrypted_archive'             => __( 'The file is copy protected (DRM). Upload a version without copy protection.', 'publileaf' ),
		'protected_pdf'                 => __( 'This PDF is protected. Save it without a password or restrictions and upload it again.', 'publileaf' ),
		'invalid_pdf'                   => __( 'This PDF is damaged or is not a PDF. Save it as a PDF again.', 'publileaf' ),
		'pages_too_large'               => __( 'These pages are too large for this server. Choose fewer pages.', 'publileaf' ),
		'pdf_unavailable'               => $browser,
		'pdf_pages_missing'             => $browser,
		'pdf_processing_failed'         => __( 'The PDF could not be processed. If it asks for a password when you open it, save it without one. Otherwise save it again, with smaller pictures if it is large.', 'publileaf' ),
		'pdf_processing_limit'          => __( 'The PDF could not be processed. Save it again, with smaller pictures if it is large.', 'publileaf' ),
		'pdf_time_limit'                => __( 'Preparing the PDF took too long and was stopped. Try again in a moment. If it happens again, choose fewer pages or save the PDF with smaller pictures.', 'publileaf' ),
		/* translators: %s: A file size. */
		'unreadable_file'               => sprintf( __( 'No complete file arrived. It may be at most %s. Choose the file again.', 'publileaf' ), $limit ),
		/* translators: %s: A file size. */
		'upload_invalid'                => sprintf( __( 'No complete file arrived. It may be at most %s. Choose the file again.', 'publileaf' ), $limit ),
		'upload_busy'                   => __( 'This book is being processed right now. Wait a moment and try again.', 'publileaf' ),
		'missing_extensions'            => $server,
		'missing_freetype'              => $server,
		'missing_image_extension'       => $server,
		'account_full'                  => __( 'There is not enough of your storage space left for this file, so it was not stored. Delete a book you no longer need, or ask the person who manages this website for more space.', 'publileaf' ),
		'disk_full'                     => __( 'The website has too little free disk space for this, so nothing was saved. Ask the person who manages this website to make room.', 'publileaf' ),
		'storage_unavailable'           => __( 'The private folder cannot be used at the moment. Ask the person who manages this website to look at PubliLeaf → Setup.', 'publileaf' ),
		'storage_foreign'               => __( 'The private folder of this book holds files that PubliLeaf cannot match to it. Ask the person who manages this website to look at the folder before you delete or upload anything.', 'publileaf' ),
		'storage_elsewhere'             => __( 'The private folder belongs to another website or an earlier address of this one, so nothing in it was changed. Ask the person who manages this website to look at PubliLeaf → Setup.', 'publileaf' ),
		'cover_save_failed'             => $save,
		'edition_save_failed'           => $save,
		/* translators: 1: Label of a checkbox. 2: Name of the folded part of the upload screen that holds it. */
		'format_ambiguous'              => sprintf( __( 'This book holds this content under two file types, so PubliLeaf cannot tell which one was checked and does not switch to it. To use the file, upload it as a new book and tick “%1$s” under “%2$s”.', 'publileaf' ), __( 'Create a separate draft even if I already uploaded this file', 'publileaf' ), __( 'I do not know which file to take', 'publileaf' ) ),
		'format_mismatch'               => __( 'This book already has a file with exactly this content under another file type. Upload it with the file type it had before.', 'publileaf' ),
		'sample_save_failed'            => $save,
		'save_failed'                   => $save,
		'edition_changed'               => $moved,
		'sample_changed'                => $moved,
		'edition_integrity_failed'      => $lost,
		'edition_missing'               => $lost,
		'empty_sample'                  => __( 'The chosen sections contain no text. Choose sections with text.', 'publileaf' ),
		'invalid_selection'             => __( 'This selection does not work. Choose only numbers that exist in the book.', 'publileaf' ),
		'sample_limit'                  => __( 'This sample exceeds the server resource budget. Choose fewer sections or pages.', 'publileaf' ),
		'invalid_watermark'             => __( 'The watermark text may have up to 60 characters: letters, digits, spaces and . · @ _ -', 'publileaf' ),
		'watermark_failed'              => $mark,
		'export_failed'                 => $mark,
		'export_image_limit'            => __( 'A marked copy needs pictures and works for up to 200 pictures in an EPUB.', 'publileaf' ),
		'unsupported_edition_watermark' => __( 'A marked copy can only be made from comics and books with a fixed layout.', 'publileaf' ),
		'forbidden'                     => __( 'You are not allowed to do this.', 'publileaf' ),
	);

	return $messages[ $code ] ?? null;
}

/**
 * Keep the file and cause of a rejection for the next screen of the same user.
 *
 * @param Import\Epub_Error $error Rejection.
 */
function remember_rejection( Import\Epub_Error $error ): void {
	$key = 'publileaf_rejection_' . get_current_user_id();
	if ( '' === $error->cause ) {
		delete_transient( $key );
		return;
	}
	set_transient( $key, array( $error->source, $error->cause, $error->subject ), 5 * MINUTE_IN_SECONDS );
}

/**
 * Explain a file whose styles cannot be accepted.
 */
function outside_reference_message(): string {
	$detail = get_transient( 'publileaf_rejection_' . get_current_user_id() );
	if ( ! is_array( $detail ) || 3 !== count( $detail ) ) {
		return __( 'The book links to something outside the file, such as a web address. Remove such links and outside pictures and export the book again.', 'publileaf' );
	}
	$message                        = __( 'This file uses styles that cannot be checked safely or that point outside the book. Change them and export the book again.', 'publileaf' );
	list( $file, $cause, $subject ) = $detail;
	$reason                         = match ( $cause ) {
		/* translators: %s: A web address. */
		'remote'   => sprintf( __( 'it loads the web address %s', 'publileaf' ), $subject ),
		/* translators: %s: A file name. */
		'missing'  => sprintf( __( 'it loads %s, which is not part of the book', 'publileaf' ), $subject ),
		'import'   => __( 'it uses @import', 'publileaf' ),
		'charset'  => __( 'the styles are declared in another encoding than UTF-8', 'publileaf' ),
		'size'     => __( 'the styles are too large', 'publileaf' ),
		/* translators: %s: A CSS function name. */
		'function' => sprintf( __( 'the CSS function %s() is not supported', 'publileaf' ), $subject ),
		/* translators: %s: A CSS rule name. */
		'rule'     => sprintf( __( 'the CSS rule %s is not supported', 'publileaf' ), $subject ),
		default    => __( 'the styles are incomplete or damaged', 'publileaf' ),
	};
	/* translators: 1: File inside the book. 2: What is wrong with it. */
	return $message . ' ' . sprintf( __( 'File %1$s: %2$s.', 'publileaf' ), $file, $reason );
}

/**
 * Explain a page that cannot be accepted, and name what to change where it is known.
 */
function unsupported_markup_message(): string {
	$message = __( 'A page of the book uses something PubliLeaf cannot use yet, for example scripts, forms or media. Export the book as simply as possible.', 'publileaf' );
	$detail  = get_transient( 'publileaf_rejection_' . get_current_user_id() );
	if ( ! is_array( $detail ) || 3 !== count( $detail ) ) {
		return $message;
	}
	list( $file, $cause, $subject ) = $detail;
	$reason                         = match ( $cause ) {
		/* translators: 1: File inside the book. 2: Name of an element. */
		'element'     => sprintf( __( 'File %1$s: remove the element <%2$s> or write it in the usual way. If you do not see it, look inside comments.', 'publileaf' ), $file, $subject ),
		/* translators: 1: File inside the book. 2: Name of an attribute. */
		'attribute'   => sprintf( __( 'File %1$s: remove the attribute %2$s.', 'publileaf' ), $file, $subject ),
		/* translators: %s: File inside the book. */
		'comment'     => sprintf( __( 'File %s: remove the comment or processing instruction that could be read as page content.', 'publileaf' ), $file ),
		/* translators: %s: File inside the book. */
		'empty_style' => sprintf( __( 'File %s: remove the empty <style/> element.', 'publileaf' ), $file ),
		default       => '',
	};
	return trim( $message . ' ' . $reason );
}
