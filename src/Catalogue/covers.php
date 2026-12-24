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

function cover_candidate( int $book_id, string $expected, int $page = 1 ): string {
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
	if ( is_link( $source ) || ! is_file( $source ) || $expected !== hash_file( 'sha256', $source ) ) {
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
		}
	);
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
	Import\with_edition_lock( $book_id, $withdraw );
}

function cover_shortcode( array|string $attributes = array() ): string {
	$attributes = shortcode_atts( array( 'id' => '' ), $attributes );
	$id         = filter_var( $attributes['id'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	return false === $id ? '' : cover_markup( $id );
}

/**
 * The image of an approved cover, or an empty string.
 *
 * @param int  $id    Book.
 * @param bool $first Whether the image is at the top of its page and must load at once.
 */
function cover_markup( int $id, bool $first = false ): string {
	$cover = public_cover( $id );
	if ( ! $cover ) {
		return '';
	}

	$url = add_query_arg(
		array(
			'action'  => 'publileaf_cover_image',
			'book_id' => $id,
		),
		admin_url( 'admin-post.php' )
	);
	return without_shortcodes(
		sprintf(
			'<img class="publileaf-cover" src="%s" alt="%s" width="%d" height="%d" %s decoding="async" style="max-width:100%%;height:auto">',
			esc_url( $url ),
			esc_attr( $cover['alt'] ),
			(int) $cover['width'],
			(int) $cover['height'],
			$first ? 'fetchpriority="high"' : 'loading="lazy"'
		)
	);
}

function serve_cover(): never {
	nocache_headers();
	$id    = filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	$cover = is_int( $id ) ? public_cover( $id ) : null;
	$image = $cover ? read_cover( $cover ) : '';
	if ( '' === $image ) {
		status_header( 404 );
		exit;
	}

	respond_with_cover( $image );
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

function respond_with_cover( string $image ): never {
	nocache_headers();
	header( 'Content-Type: image/jpeg' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Length: ' . strlen( $image ) );
	if ( 'head' !== sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
		// The bytes are a bounded JPEG generated by the plugin.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $image;
	}
	exit;
}
