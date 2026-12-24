<?php
/**
 * Build a separate, full-resolution comic copy in private storage.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/** Stays on a book while its latest watermarked copy has not arrived. */
const EXPORT_NOTE_META = '_publileaf_export_unfinished';

/** Held in the book directory by every request that is making or sending a copy. */
const EXPORT_LOCK_FILE = '.export';

/**
 * Build the copy under the lock of the book.
 *
 * @param int           $book_id         Book.
 * @param string        $expected        Digest of the file the form was shown for.
 * @param string        $mark            Watermark text.
 * @param string|null   $expected_format Its format, if the caller already named one.
 * @param callable|null $started         Told the book directory once nothing but the copy itself can fail.
 * @return string The copy. The caller removes it.
 * @throws Epub_Error When no copy can be made.
 */
function watermarked_export( int $book_id, string $expected, string $mark, ?string $expected_format = null, ?callable $started = null ): string {
	$mark = sanitize_text_field( $mark );
	if ( ! preg_match( '/\A[\p{L}\p{N}\p{Zs}.·@_\-]{1,60}\z/u', $mark ) ) {
		throw new Epub_Error( 'invalid_watermark' );
	}

	return with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $book_id, $expected, $mark, $expected_format, $started ): string {
			remove_marked_images( $directory );
			$edition = edition( $book_id );
			$format  = edition_format( $edition );
			if ( $expected !== ( $edition['digest'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $expected )
				|| ( null !== $expected_format && $format !== $expected_format ) ) {
				throw new Epub_Error( 'edition_changed' );
			}
			if ( 'pdf' === $format ) {
				throw new Epub_Error( 'unsupported_edition_watermark' );
			}
			$source = $directory . '/' . $expected . '.' . $format;
			if ( is_link( $source ) || ! is_file( $source ) || $expected !== @hash_file( 'sha256', $source ) ) {
				throw new Epub_Error( 'edition_integrity_failed' );
			}
			// The copy, and the archive that is written from it. The new pictures are asked for one by one.
			Storage\require_disk_space( 2 * (int) filesize( $source ) );
			if ( $started ) {
				$started( $directory );
			}

			$target = Storage\temporary_file( $directory, 'watermarked-' );
			if ( false === $target ) {
				throw new Epub_Error( 'export_failed' );
			}
			$complete = false;
			try {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The copy of a buyer's file must be readable by the server only.
				if ( dirname( $target ) !== $directory || ! @copy( $source, $target ) || ! Storage\owner_only( $target ) ) {
					throw new Epub_Error( 'export_failed' );
				}
				Book_Archive::read(
					$source,
					static function ( Book_Archive $archive ) use ( $target, $directory, $mark, $format ): array {
						$images = 'cbz' === $format ? Cbz_Inspector::export_images( $archive ) : Epub_Inspector::fixed_images( $archive );
						if ( ! $images || ( 'epub' === $format && count( $images ) > 200 ) ) {
							throw new Epub_Error( 'export_image_limit' );
						}
						replace_export_images( $archive, $target, $directory, $images, $mark );
						return array();
					},
					$format
				);
				// A copy of a stored book.
				edition_inspector( $format )::inspect( $target, Book_Archive::MAX_COPY_BYTES, true );
				$complete = true;
				return $target;
			} finally {
				if ( ! $complete && is_file( $target ) ) {
					wp_delete_file( $target );
				}
			}
		}
	);
}

/**
 * Remove the pictures that a stopped export left behind.
 *
 * Only an export writes them, and only under the lock of the book, so none of those found while
 * holding it is still in use. They can be large, so they do not wait a day like other leftovers.
 *
 * @param string $directory Private book directory, whose lock the caller holds.
 */
function remove_marked_images( string $directory ): void {
	foreach ( new \FilesystemIterator( $directory ) as $file ) {
		if ( str_starts_with( $file->getFilename(), 'marked-image-' ) && ( $file->isLink() || $file->isFile() ) ) {
			wp_delete_file( $file->getPathname() );
		}
	}
}

/**
 * Note on the book that a copy is being made, until it has arrived.
 *
 * The lock tells the book screen that the request is still at work. It is shared, so that a second
 * download can start while the first copy is on its way, and it ends with the request however that
 * ends, also when the server stops PHP.
 *
 * @param int    $book_id   Book.
 * @param string $directory Its private directory.
 * @param string $digest    The file the copy is made of.
 * @return array{note: array, lock: resource}|null Keep it until the copy is sent.
 */
function note_export( int $book_id, string $directory, string $digest ): ?array {
	$path = $directory . '/' . EXPORT_LOCK_FILE;
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$lock = is_link( $path ) ? false : @fopen( $path, 'c' );
	// Without the lock the screen could report a copy that is still on its way, so nothing is noted.
	if ( false === $lock || ! flock( $lock, LOCK_SH ) ) {
		return null;
	}
	$note = array(
		'attempt' => bin2hex( random_bytes( 8 ) ),
		'edition' => $digest,
	);
	update_post_meta( $book_id, EXPORT_NOTE_META, $note );
	return array(
		'note' => $note,
		'lock' => $lock,
	);
}

/**
 * Take the note away: the copy was sent.
 *
 * @param int        $book_id Book.
 * @param array|null $export  What note_export() returned.
 */
function settle_export( int $book_id, ?array $export ): void {
	if ( $export ) {
		// A later attempt keeps its own note.
		delete_post_meta( $book_id, EXPORT_NOTE_META, $export['note'] );
	}
}

/**
 * Keep the reason on the book: a web server that gave up passes it to nobody.
 *
 * @param int        $book_id Book.
 * @param array|null $export  What note_export() returned.
 * @param string     $reason  Why no copy was made.
 */
function fail_export( int $book_id, ?array $export, string $reason ): void {
	if ( $export ) {
		// A later attempt keeps its own note. Without any note WordPress would add one, also on a deleted book.
		wp_cache_delete( $book_id, 'post_meta' );
		if ( metadata_exists( 'post', $book_id, EXPORT_NOTE_META ) ) {
			update_post_meta( $book_id, EXPORT_NOTE_META, $export['note'] + array( 'error' => $reason ), $export['note'] );
		}
		// The screen that follows at once must find this request finished.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $export['lock'] );
	}
}

/**
 * The note on a copy of the selected file that did not arrive.
 *
 * @param int   $book_id Book.
 * @param array $record  Its selected file.
 * @return array|null With 'error' if the request said why, without it if it ended without a word.
 */
function export_missed( int $book_id, array $record ): ?array {
	$note = export_note( $book_id, $record );
	// Only a request that is over has a reason. Without one, the copy may still be on its way.
	if ( null === $note || isset( $note['error'] ) ) {
		return $note;
	}
	try {
		$path = edition_directory( $book_id ) . '/' . EXPORT_LOCK_FILE;
	} catch ( Epub_Error ) {
		return null;
	}
	if ( export_running( $path ) ) {
		return null;
	}
	// Read again: the copy may have been sent since the post was loaded.
	wp_cache_delete( $book_id, 'post_meta' );
	return export_note( $book_id, $record );
}

/**
 * The note on the book about a copy of this file, if there is one.
 *
 * @param int   $book_id Book.
 * @param array $record  Its selected file.
 */
function export_note( int $book_id, array $record ): ?array {
	$note = get_post_meta( $book_id, EXPORT_NOTE_META, true );
	return is_array( $note ) && isset( $record['digest'] ) && ( $note['edition'] ?? null ) === $record['digest'] ? $note : null;
}

/**
 * Whether a request is still making or sending a copy. Looking creates and changes no file.
 *
 * @param string $path The lock file of the book's copies.
 */
function export_running( string $path ): bool {
	if ( ! file_exists( $path ) ) {
		return false;
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$lock = is_link( $path ) ? false : @fopen( $path, 'r+' );
	// A lock that cannot be tried counts as held: better no notice than a wrong one.
	$free = false !== $lock && flock( $lock, LOCK_EX | LOCK_NB );
	if ( false !== $lock ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $lock );
	}
	return ! $free;
}

function replace_export_images( Book_Archive $archive, string $target, string $directory, array $images, string $mark ): void {
	if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagettftext' ) ) {
		throw new Epub_Error( 'missing_image_extension' );
	}

	$zip = new \ZipArchive();
	if ( true !== $zip->open( $target ) ) {
		throw new Epub_Error( 'export_failed' );
	}

	$pending = array();
	$closed  = false;
	$total   = 0;
	$before  = (int) filesize( $target );
	try {
		foreach ( $images as $path => $resource ) {
			$bytes = $archive->image( $path );
			// The same limits as for every other picture that gets decoded.
			$size = Sample_Image::dimensions( $bytes, $resource['type'] );
			$view = $resource['viewport'];
			if ( $size[0] < 32 || $size[1] < 32 ) {
				throw new Epub_Error( 'invalid_image' );
			}
			if ( null !== $view && abs( ( $size[0] / $size[1] ) / ( $view[0] / $view[1] ) - 1 ) > 0.02 ) {
				throw new Epub_Error( 'viewport_mismatch' );
			}

			$image = @imagecreatefromstring( Sample_Image::without_text( $bytes, $resource['type'] ) );
			unset( $bytes );
			if ( ! $image || ( ! imageistruecolor( $image ) && ! imagepalettetotruecolor( $image ) ) ) {
				throw new Epub_Error( 'invalid_image' );
			}
			imagesavealpha( $image, true );
			draw_watermark( $image, $mark );

			$temp = Storage\temporary_file( $directory, 'marked-image-' );
			if ( false === $temp ) {
				throw new Epub_Error( 'export_failed' );
			}
			$pending[] = $temp;
			if ( dirname( $temp ) !== $directory ) {
				throw new Epub_Error( 'export_failed' );
			}

			$saved = match ( $resource['type'] ) {
				'image/jpeg' => imagejpeg( $image, $temp, 92 ),
				'image/png'  => imagepng( $image, $temp ),
				'image/webp' => function_exists( 'imagewebp' ) && imagewebp( $image, $temp, 92 ),
				default      => false,
			};
			unset( $image );

			$length = $saved ? filesize( $temp ) : false;
			$total += $length ?: 0;
			$index = $zip->locateName( $path );
			if ( ! $length || $length > 12 * 1024 * 1024 || $total > Book_Archive::MAX_COPY_BYTES
				|| false === $index || ! $zip->replaceFile( $temp, $index )
				// Images do not compress further. Storing them keeps close() short: PHP cannot
				// interrupt it, and kills the process without cleanup if it overruns the time limit.
				|| ! $zip->setCompressionIndex( $index, \ZipArchive::CM_STORE ) ) {
				throw new Epub_Error( 'export_failed' );
			}
			// Marked pictures can be many times larger. Closing writes all of them once more, into a new archive.
			Storage\require_disk_space( $before + $total );
		}
		$saved  = $zip->close();
		$closed = true;
		if ( ! $saved ) {
			throw new Epub_Error( 'export_failed' );
		}
	} finally {
		if ( ! $closed ) {
			$zip->unchangeAll();
			$zip->close();
		}
		foreach ( $pending as $file ) {
			wp_delete_file( $file );
		}
	}
}
