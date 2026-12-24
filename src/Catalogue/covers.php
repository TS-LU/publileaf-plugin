<?php
/**
 * An explicitly approved public cover, separate from the draft and its sample.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const PUBLIC_COVER_META = '_publileaf_public_cover';
// The end of the name of a shop product's picture, offered when the book file has no cover. The name
// starts with the digest of the picture, like every file that marks a folder as belonging to a book.
const SHOP_PICTURE = '.shop.jpg';
// Widths a cover is offered in besides its own, for lists and small screens.
const COVER_WIDTHS = array( 240, 480 );

function public_cover( int $book_id ): ?array {
	if ( $book_id < 1 ) {
		return null;
	}
	$book = get_post( $book_id );
	if ( ! $book || BOOK_TYPE !== $book->post_type || 'draft' !== $book->post_status ) {
		return null;
	}
	$record = get_post_meta( $book_id, PUBLIC_COVER_META, true );
	if ( ! is_array( $record ) || ! isset( $record['digest'], $record['alt'], $record['width'], $record['height'] ) ) {
		return null;
	}

	try {
		$file = cover_path( Import\edition_directory( $book_id ), $record['digest'], $record['revision'] ?? '' );
		if ( ! is_link( $file ) && is_file( $file ) && is_readable( $file ) ) {
			return $record + array( 'file' => $file );
		}
	} catch ( Import\Epub_Error ) {
		// If protected storage becomes unavailable, withdraw the image response.
	}

	return null;
}

function cover_path( string $directory, string $digest, string $revision = '' ): string {
	if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $digest ) || ( '' !== $revision && ! preg_match( '/\A[a-f0-9]{64}\z/', $revision ) ) ) {
		throw new Import\Epub_Error( 'edition_missing' );
	}
	return $directory . '/' . $digest . ( '' === $revision ? '' : '.' . $revision ) . '.cover.jpg';
}

/**
 * The private copy of the shop picture, or an empty string.
 *
 * @param int $book_id Book.
 */
function shop_picture( int $book_id ): string {
	try {
		$directory = Import\edition_directory( $book_id );
	} catch ( Import\Epub_Error ) {
		return '';
	}
	// Not glob(): brackets in the path of the private folder would be read as a pattern.
	$found = array_filter(
		is_dir( $directory ) ? (array) scandir( $directory ) : array(),
		static fn( $name ): bool => str_ends_with( (string) $name, SHOP_PICTURE )
	);
	$path  = $found ? $directory . '/' . reset( $found ) : '';
	return ! is_link( $path ) && is_file( $path ) && is_readable( $path ) ? $path : '';
}

/**
 * Whether there is a picture that can be approved as cover.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $edition Current edition record.
 */
function has_cover_picture( int $book_id, array $edition ): bool {
	return ! empty( $edition['metadata']['cover'] ) || '' !== shop_picture( $book_id );
}

/**
 * What a cover is approved for: the book file, or without one the shop picture.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $edition Current edition record.
 */
function cover_digest( int $book_id, array $edition ): string {
	if ( isset( $edition['digest'] ) ) {
		return $edition['digest'];
	}
	$picture = shop_picture( $book_id );
	return '' === $picture ? '' : (string) hash_file( 'sha256', $picture );
}

/**
 * The cover a book file offers, as it would become public.
 *
 * @param int    $book_id    Book.
 * @param string $expected   Checksum of the file the person saw.
 * @param int    $page       Page of a comic or PDF.
 * @param bool   $remembered Whether a remembered checksum is enough. Not for an approval.
 * @throws Import\Epub_Error When there is none, or the file changed.
 */
function cover_candidate( int $book_id, string $expected, int $page = 1, bool $remembered = false ): string {
	if ( ! editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$edition = Import\edition( $book_id );
	if ( '' === $expected || cover_digest( $book_id, $edition ) !== $expected ) {
		throw new Import\Epub_Error( 'edition_changed' );
	}
	$picture = empty( $edition['metadata']['cover'] ) ? shop_picture( $book_id ) : '';
	if ( '' !== $picture ) {
		// The import keeps it small enough to be delivered.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return (string) file_get_contents( $picture );
	}
	$format = Import\edition_format( $edition );
	if ( 'epub' === $format && 1 !== $page ) {
		throw new Import\Epub_Error( 'invalid_selection' );
	}
	$path   = cover_path( Import\edition_directory( $book_id ), $expected );
	$source = dirname( $path ) . '/' . $expected . '.' . $format;
	if ( is_link( $source ) || ! is_file( $source ) || ! Storage\has_checksum( $source, $expected, $remembered ) ) {
		throw new Import\Epub_Error( 'storage_unavailable' );
	}
	return match ( $format ) {
		'cbz' => Import\Cbz_Inspector::cover( $source, $page ),
		'pdf' => Import\Pdf_Inspector::cover( $source, $page ),
		default => Import\Epub_Inspector::cover( $source ),
	};
}

function approve_cover( int $book_id, string $expected, string $alt, int $page = 1, string $seen = '' ): void {
	if ( ! current_user_can( PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$alt = sanitize_text_field( $alt );
	if ( 1 !== preg_match( '/\A.{1,200}\z/us', $alt ) ) {
		throw new Import\Epub_Error( 'cover_alt_required' );
	}

	Import\with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $book_id, $expected, $alt, $page, $seen ): void {
			$jpeg     = cover_candidate( $book_id, $expected, $page );
			$revision = hash( 'sha256', $jpeg );
			// A picture from the browser may have been replaced since the person was shown it.
			$mark = Import\Browser_Pdf::cover_mark( $book_id, $expected );
			if ( '' !== $mark && $seen !== $mark ) {
				throw new Import\Epub_Error( 'edition_changed' );
			}
			$path = cover_path( $directory, $expected, $revision );
			if ( is_link( $path ) ) {
				throw new Import\Epub_Error( 'storage_unavailable' );
			}
			$size = getimagesizefromstring( $jpeg );
			if ( ! $size ) {
				throw new Import\Epub_Error( 'invalid_image' );
			}
			Storage\with_room(
				$path,
				strlen( $jpeg ),
				static function () use ( $directory, $path, $jpeg ): void {
					$temp = Storage\temporary_file( $directory, 'cover-' );
					if ( false === $temp ) {
						throw new Import\Epub_Error( 'cover_save_failed' );
					}
					try {
						if ( dirname( $temp ) !== $directory || strlen( $jpeg ) !== file_put_contents( $temp, $jpeg )
							// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic replace inside the private folder.
							|| ! Storage\owner_only( $temp ) || ! @rename( $temp, $path ) ) {
							throw new Import\Epub_Error( 'cover_save_failed' );
						}
					} finally {
						if ( is_file( $temp ) ) {
							wp_delete_file( $temp );
						}
					}
				}
			);

			$public = array(
				'digest'   => $expected,
				'revision' => $revision,
				'page'     => $page,
				'alt'      => $alt,
				'width'    => $size[0],
				'height'   => $size[1],
			);
			if ( ! update_post_meta( $book_id, PUBLIC_COVER_META, wp_slash( $public ) )
				&& $public !== get_post_meta( $book_id, PUBLIC_COVER_META, true ) ) {
				throw new Import\Epub_Error( 'cover_save_failed' );
			}
			remove_cover_sizes( $directory, basename( $path, '.cover.jpg' ) );
		}
	);
}

/**
 * Remove the smaller copies of earlier covers. The next request makes what it needs again.
 *
 * @param string $directory Private book directory.
 * @param string $keep      Start of the names that stay.
 */
function remove_cover_sizes( string $directory, string $keep = '' ): void {
	foreach ( new \FilesystemIterator( $directory ) as $file ) {
		$name = $file->getFilename();
		if ( preg_match( '/\A([a-f0-9.]+)\.cover-\d+\.jpg\z/', $name, $found ) && $keep !== $found[1] ) {
			wp_delete_file( $file->getPathname() );
		}
	}
}

function withdraw_cover( int $book_id ): void {
	if ( ! current_user_can( PUBLISH_BOOKS ) || ! editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}

	$withdraw = static function () use ( $book_id ): void {
		if ( ! delete_post_meta( $book_id, PUBLIC_COVER_META ) && metadata_exists( 'post', $book_id, PUBLIC_COVER_META ) ) {
			throw new Import\Epub_Error( 'cover_save_failed' );
		}
	};
	if ( null === \PubliLeaf\Storage\writable_directory() ) {
		$withdraw();
		return;
	}
	Import\with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $withdraw ): void {
			$withdraw();
			remove_cover_sizes( $directory );
		}
	);
}

function cover_shortcode( array|string $attributes = array() ): string {
	$attributes = shortcode_atts( array( 'id' => '' ), $attributes );
	$id         = filter_var( $attributes['id'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	return false === $id ? '' : cover_markup( $id );
}

/**
 * The image of an approved cover, or an empty string.
 *
 * @param int    $id    Book.
 * @param bool   $first Whether the image is at the top of its page and must load at once.
 * @param string $space Width the image is shown in, as in the sizes attribute.
 */
function cover_markup( int $id, bool $first = false, string $space = '100vw' ): string {
	$cover = public_cover( $id );
	if ( ! $cover ) {
		return '';
	}

	$smaller = array();
	foreach ( cover_widths( $cover ) as $width ) {
		$smaller[] = esc_url( cover_file_url( $id, $width ) ) . ' ' . $width . 'w';
	}
	if ( $smaller ) {
		$smaller[] = esc_url( cover_file_url( $id ) ) . ' ' . (int) $cover['width'] . 'w';
	}
	return without_shortcodes(
		sprintf(
			'<img class="publileaf-cover" src="%s"%s alt="%s" width="%d" height="%d" %s decoding="async" style="max-width:100%%;height:auto">',
			esc_url( cover_file_url( $id ) ),
			$smaller ? ' srcset="' . implode( ', ', $smaller ) . '" sizes="' . esc_attr( $space ) . '"' : '',
			esc_attr( $cover['alt'] ),
			(int) $cover['width'],
			(int) $cover['height'],
			$first ? 'fetchpriority="high"' : 'loading="lazy"'
		)
	);
}

/**
 * The address of covers in earlier versions. Pages, feeds and mails that still name it keep working.
 */
function serve_cover(): never {
	send_public_cover( filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) );
}

/**
 * Answer with the approved cover of a book, or with 404.
 *
 * @param mixed $id Book as validated by the caller.
 */
function send_public_cover( mixed $id ): never {
	$cover = is_int( $id ) ? public_cover( $id ) : null;
	$width = filter_input( INPUT_GET, 'size', FILTER_VALIDATE_INT );
	$image = $cover && in_array( $width, cover_widths( $cover ), true ) ? smaller_cover( $id, $cover, $width ) : '';
	if ( $cover && '' === $image ) {
		// Asked again: the approval may have ended while a smaller copy was made.
		$cover = public_cover( $id );
		$image = $cover ? read_cover( $cover ) : '';
	}
	if ( '' === $image ) {
		nocache_headers();
		status_header( 404 );
		exit;
	}

	respond_with_public_image( $image );
}

/**
 * The widths in which a cover is offered besides its own.
 *
 * @param array $cover Record from public_cover().
 * @return int[]
 */
function cover_widths( array $cover ): array {
	return function_exists( 'imagecreatefromstring' )
		? array_values( array_filter( COVER_WIDTHS, static fn( int $width ): bool => $width < (int) $cover['width'] ) ) : array();
}

/**
 * A smaller copy of an approved cover, made at the first request. Empty when it cannot be made.
 *
 * @param int   $id    Book.
 * @param array $cover Record from public_cover().
 * @param int   $width One of cover_widths().
 */
function smaller_cover( int $id, array $cover, int $width ): string {
	$path = substr( $cover['file'], 0, -strlen( '.cover.jpg' ) ) . '.cover-' . $width . '.jpg';
	if ( is_file( $path ) && ! is_link( $path ) ) {
		$image = read_cover( array( 'file' => $path ) );
		if ( '' !== $image ) {
			return $image;
		}
	}
	try {
		$image = Import\Sample_Image::narrowed( read_cover( $cover ), $width );
	} catch ( Import\Epub_Error ) {
		return '';
	}
	keep_derived_picture( $path, $image, 'cover-' );
	// Withdrawn or replaced while the copy was made: it must not stay behind, nor be shown.
	wp_cache_delete( $id, 'post_meta' );
	if ( ( public_cover( $id )['file'] ?? '' ) !== $cover['file'] ) {
		wp_delete_file( $path );
		return '';
	}
	return $image;
}

/**
 * Keep a picture that can be made again next to the approved file it comes from.
 *
 * Written whole and then renamed, so that a parallel request never reads half a file.
 * Nothing is added to another installation's folder. A visitor's request never claims one.
 *
 * @param string $path   Where it belongs in the private folder of the book.
 * @param string $bytes  Picture.
 * @param string $prefix Start of the name of the temporary file.
 */
function keep_derived_picture( string $path, string $bytes, string $prefix ): void {
	$directory = dirname( $path );
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	// Without room for it, the picture is made anew for every request.
	$free = Storage\free_disk_space();
	$room = null === $free || $free - strlen( $bytes ) >= Storage\disk_reserve();
	$temp = $room && 'foreign' !== Storage\owner_state( dirname( $directory ) ) ? @tempnam( $directory, $prefix ) : false;
	if ( $temp ) {
		if ( dirname( $temp ) !== $directory || strlen( $bytes ) !== file_put_contents( $temp, $bytes )
			|| ! Storage\owner_only( $temp ) || ! @rename( $temp, $path ) ) {
			wp_delete_file( $temp );
		}
	}
	// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
}

/**
 * Send an approved picture that a browser may keep, but has to ask about before every use.
 *
 * The question reaches this code after a withdrawal too, so a withdrawn picture is gone at once.
 *
 * @param string $image Bounded JPEG generated by the plugin.
 */
function respond_with_public_image( string $image ): never {
	$tag = substr( hash( 'sha256', $image ), 0, 32 );
	// Without the dates of nocache_headers(), which WordPress has already sent for the earlier addresses.
	header_remove( 'Expires' );
	header_remove( 'Pragma' );
	header( 'Cache-Control: private, no-cache, max-age=0, must-revalidate' );
	header( 'ETag: "' . $tag . '"' );
	header( 'X-Content-Type-Options: nosniff' );
	// Servers and proxies may put W/ before the tag or a suffix behind it.
	if ( str_contains( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) ), $tag ) ) {
		status_header( 304 );
		exit;
	}
	send_jpeg( $image );
}

/**
 * The bytes of an approved cover, or an empty string when unreadable or oversized.
 *
 * @param array $cover Record from public_cover().
 */
function read_cover( array $cover ): string {
	$image = @file_get_contents( $cover['file'], false, null, 0, 400001 );
	return $image && strlen( $image ) <= 400000 ? $image : '';
}

/**
 * Send a private preview, which nobody may keep.
 *
 * @param string $image Bounded JPEG generated by the plugin.
 */
function respond_with_cover( string $image ): never {
	nocache_headers();
	header( 'X-Content-Type-Options: nosniff' );
	send_jpeg( $image );
}

/**
 * The picture itself, after the headers that say who may keep it.
 *
 * @param string $image Bounded JPEG generated by the plugin.
 */
function send_jpeg( string $image ): never {
	header( 'Content-Type: image/jpeg' );
	header( 'Content-Length: ' . strlen( $image ) );
	if ( 'head' !== sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
		// The bytes are a bounded JPEG generated by the plugin.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $image;
	}
	exit;
}
