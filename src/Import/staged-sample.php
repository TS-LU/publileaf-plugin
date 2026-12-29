<?php
/**
 * Resumable private CBZ samples. All state changes run under the edition lock.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

use PubliLeaf\Catalogue;
use PubliLeaf\Localization;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Identify a selection without embedding publication data in the descriptor.
 *
 * @param int    $book_id   Book.
 * @param array  $positions Validated positions in reading order.
 * @param string $format    Edition format.
 */
function sample_generation_digest( int $book_id, array $positions, string $format ): string {
	return hash( 'sha256', serialize( $positions ) . $format . $book_id ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Internal deterministic fingerprint, never unserialized.
}

/**
 * Remove pending runs, or everything except the current run. Caller holds the lock.
 *
 * @param string $directory Private edition directory.
 * @param string $keep      Run to retain, or empty to remove all pending files.
 * @throws Epub_Error When cleanup fails.
 */
function remove_pending_samples( string $directory, string $keep = '' ): void {
	foreach ( new \FilesystemIterator( $directory ) as $file ) {
		if ( preg_match( '/\A\.pending-([a-f0-9]{64})(\.json|-\d+\.jpg)\z/', $file->getFilename(), $match ) && $match[1] !== $keep ) {
			wp_delete_file( $file->getPathname() );
			if ( file_exists( $file->getPathname() ) || is_link( $file->getPathname() ) ) {
				throw new Epub_Error( 'sample_save_failed' );
			}
		}
	}
}

/**
 * Watermark in the publication language, independently of the editor's language.
 *
 * @param array $record Edition.
 */
function sample_mark( array $record ): string {
	$language = $record['metadata']['language'] ?? '';
	if ( '' === $language ) {
		$public   = Localization\public_language();
		$language = '' !== $public ? $public : get_locale();
	}
	$primary = explode( '-', str_replace( '_', '-', strtolower( $language ) ), 2 )[0];
	return match ( $primary ) {
		'de'    => 'LESEPROBE',
		'fr'    => 'EXTRAIT DE LECTURE',
		'lb'    => 'LIESPROUF',
		default => 'READING SAMPLE',
	};
}

/**
 * Read bounded private metadata without following a symlink.
 *
 * @param string $path Descriptor path.
 * @throws Epub_Error When the descriptor is inaccessible or malformed.
 */
function sample_stage_descriptor( string $path ): array {
	if ( is_link( $path ) ) {
		throw new Epub_Error( 'storage_unavailable' );
	}
	if ( ! is_file( $path ) ) {
		return array();
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded private metadata.
	$json = file_get_contents( $path, false, null, 0, 65537 );
	$data = $json && strlen( $json ) <= 65536 ? json_decode( $json, true ) : null;
	if ( ! is_array( $data ) ) {
		throw new Epub_Error( 'sample_save_failed' );
	}
	return $data;
}

/**
 * Check a completed generation so a lost final response can be retried safely.
 *
 * @param string $directory Private directory.
 * @param array  $record    Selected edition.
 * @param string $digest    Selection fingerprint.
 */
function sample_stage_complete( string $directory, array $record, string $digest ): bool {
	$done   = sample_stage_descriptor( $directory . '/' . $record['digest'] . '.sample-stage.json' );
	$path   = sample_path( $directory, $record );
	$source = $directory . '/' . $record['digest'] . '.' . edition_format( $record );
	return ( $done['digest'] ?? '' ) === $digest && ( $done['mark'] ?? '' ) === sample_mark( $record )
		&& is_string( $done['revision'] ?? null ) && ! is_link( $path ) && is_file( $path )
		&& hash_file( 'sha256', $path ) === $done['revision'] && ! is_link( $source ) && is_file( $source )
		&& hash_file( 'sha256', $source ) === $record['digest'];
}

/**
 * Read one already marked page. Never accept a path from the request or descriptor.
 *
 * @param string $path Private pending picture.
 * @throws Epub_Error When the stored picture is unavailable or invalid.
 */
function pending_sample_page( string $path ): array {
	if ( is_link( $path ) || ! is_file( $path ) ) {
		throw new Epub_Error( 'sample_save_failed' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- One bounded private JPEG.
	$bytes = file_get_contents( $path, false, null, 0, 400001 );
	$unit  = array(
		'jpeg'      => base64_encode( false !== $bytes ? $bytes : '' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Existing snapshot encoding.
		'page_type' => 'cbz',
	);
	if ( ! Catalogue\sample_jpeg( $unit ) ) {
		throw new Epub_Error( 'invalid_image' );
	}
	return $unit;
}

/**
 * Generate at most 25 pages and stop proactively within the request's time allowance.
 *
 * @param int    $book_id         Editable draft.
 * @param string $expected_digest Edition fingerprint from the form.
 * @param int[]  $positions       Selected page positions.
 * @return array{done: int, total: int, finished: bool}
 * @throws Epub_Error When authorization, input, time or storage checks fail.
 */
function generate_sample_stage( int $book_id, string $expected_digest, array $positions ): array {
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		throw new Epub_Error( 'forbidden' );
	}
	return with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $book_id, $expected_digest, $positions ): array {
			$start  = microtime( true );
			$budget = min( 10.0, Book_Archive::$seconds / 2 );
			$record = edition( $book_id );
			if ( ( $record['digest'] ?? null ) !== $expected_digest ) {
				throw new Epub_Error( 'edition_changed' );
			}
			$count = count( $record['metadata']['spine'] ?? array() );
			if ( ! $positions || count( $positions ) > $count || ! array_is_list( $positions )
				|| count( array_filter( $positions, 'is_int' ) ) !== count( $positions )
				|| count( array_unique( $positions, SORT_REGULAR ) ) !== count( $positions ) ) {
				throw new Epub_Error( 'invalid_selection' );
			}
			foreach ( $positions as $position ) {
				if ( ! is_int( $position ) || $position < 1 || $position > $count ) {
					throw new Epub_Error( 'invalid_selection' );
				}
			}
			sort( $positions, SORT_NUMERIC );
			$format = edition_format( $record );
			$digest = sample_generation_digest( $book_id, $positions, $format );
			remove_pending_samples( $directory, $digest );
			if ( 'cbz' !== $format ) {
				generate_sample( $book_id, $expected_digest, $positions );
				return array(
					'done'     => count( $positions ),
					'total'    => count( $positions ),
					'finished' => true,
				);
			}
			$source = $directory . '/' . $expected_digest . '.cbz';
			if ( is_link( $source ) || ! is_file( $source ) || hash_file( 'sha256', $source ) !== $expected_digest ) {
				throw new Epub_Error( 'edition_integrity_failed' );
			}
			if ( sample_stage_complete( $directory, $record, $digest ) ) {
				remove_pending_samples( $directory );
				return array(
					'done'     => count( $positions ),
					'total'    => count( $positions ),
					'finished' => true,
				);
			}
			$mark    = sample_mark( $record );
			$path    = $directory . '/.pending-' . $digest . '.json';
			$base    = array(
				'digest'    => $digest,
				'format'    => $format,
				'positions' => $positions,
				'mark'      => $mark,
				'book'      => $book_id,
				'edition'   => $expected_digest,
			);
			$pending = sample_stage_descriptor( $path );
			if ( array_intersect_key( $pending, $base ) !== $base ) {
				remove_pending_samples( $directory );
				$pending = $base + array( 'done' => array() );
			}
			$done = $pending['done'] ?? null;
			if ( ! is_array( $done ) || ! array_is_list( $done ) || count( array_filter( $done, 'is_string' ) ) !== count( $done )
				|| count( array_unique( $done, SORT_REGULAR ) ) !== count( $done ) || array_diff( $done, array_map( 'strval', $positions ) ) ) {
				throw new Epub_Error( 'sample_save_failed' );
			}
			// A request may have stopped between the atomic image write and descriptor write.
			$pending['done'] = array_values(
				array_filter(
					$done,
					static fn( string $position ): bool => is_file( $directory . '/.pending-' . $digest . '-' . $position . '.jpg' )
					&& ! is_link( $directory . '/.pending-' . $digest . '-' . $position . '.jpg' )
				)
			);
			$remaining       = array_values( array_diff( $positions, $pending['done'] ) );
			$pending_bytes   = 0;
			foreach ( $pending['done'] as $position ) {
				$pending_bytes += (int) filesize( $directory . '/.pending-' . $digest . '-' . $position . '.jpg' );
			}
			$made     = 0;
			$longest  = 0.0;
			$previous = microtime( true );
			if ( $remaining ) {
				try {
					Cbz_Inspector::sample(
						$source,
						$remaining,
						$mark,
						static function ( int $position, array $unit ) use ( $directory, $digest, $path, $start, $budget, &$pending, &$pending_bytes, &$made, &$longest, &$previous ): void {
							if ( ! $made && microtime( true ) - $start > $budget ) {
								throw new Epub_Error( 'sample_time_limit' );
							}
							$jpeg = Catalogue\sample_jpeg( $unit );
							if ( ! $jpeg ) {
								throw new Epub_Error( 'invalid_image' );
							}
							$pending_bytes += strlen( $jpeg['bytes'] );
							if ( $pending_bytes * 4 / 3 > SAMPLE_MAX_BYTES ) {
								throw new Epub_Error( 'sample_limit' );
							}
							// Pending files are hidden working files and otherwise excluded from account usage.
							Storage\require_account_space( (int) ceil( $pending_bytes * 4 / 3 ) );
							Catalogue\keep_sample_asset( $directory . '/.pending-' . $digest . '-' . $position . '.jpg', $jpeg['bytes'] );
							$pending['done'][] = (string) $position;
							Catalogue\keep_sample_asset( $path, Catalogue\sample_snapshot( $pending ) );
							++$made;
							$now      = microtime( true );
							$longest  = max( $longest, $now - $previous );
							$previous = $now;
						},
						static function () use ( $start, $budget, &$made, &$longest ): bool {
							return $made >= 25 || microtime( true ) - $start + $longest > $budget;
						}
					);
				} catch ( Epub_Error $error ) {
					if ( ! $made && 'time_limit' === $error->getMessage() ) {
						throw new Epub_Error( 'sample_time_limit' );
					}
					throw $error;
				}
			}
			if ( ! $made && $remaining ) {
				throw new Epub_Error( 'sample_time_limit' );
			}
			$finished = count( $pending['done'] ) === count( $positions );
			if ( $finished && $made && microtime( true ) - $start > $budget / 2 ) {
				// Assembly gets a fresh request when rendering used most of this one's headroom.
				$finished = false;
			}
			if ( $finished ) {
				finish_sample_stage( $book_id, $directory, $record, $pending );
				remove_pending_samples( $directory );
			}
			return array(
				'done'     => count( $pending['done'] ),
				'total'    => count( $positions ),
				'finished' => $finished,
			);
		}
	);
}

/**
 * Assemble the final snapshot once, streaming one JPEG at a time; approval remains separate.
 *
 * @param int    $book_id   Draft.
 * @param string $directory Private directory with its lock held.
 * @param array  $record    Edition.
 * @param array  $pending   Completed descriptor.
 * @throws Epub_Error When an asset cannot be stored.
 */
function finish_sample_stage( int $book_id, string $directory, array $record, array $pending ): void {
	$path        = sample_path( $directory, $record );
	$files       = array();
	$size        = 2;
	$image_bytes = 0;
	foreach ( $pending['positions'] as $position ) {
		$file               = $directory . '/.pending-' . $pending['digest'] . '-' . $position . '.jpg';
		$unit               = pending_sample_page( $file );
		$image_bytes       += (int) filesize( $file );
		$size              += strlen( Catalogue\sample_snapshot( $unit ) ) + strlen( (string) $position ) + 4;
		$files[ $position ] = $file;
	}
	if ( $size > SAMPLE_MAX_BYTES ) {
		throw new Epub_Error( 'sample_limit' );
	}
	Storage\with_room(
		$path,
		$size + $image_bytes,
		static function () use ( $book_id, $directory, $record, $pending, $path, $files ): void {
			$temp = Storage\temporary_file( $directory, 'sample-' );
			if ( false === $temp || is_link( $path ) ) {
				throw new Epub_Error( 'sample_save_failed' );
			}
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream the final private snapshot.
				$stream = fopen( $temp, 'wb' );
				if ( false === $stream ) {
					throw new Epub_Error( 'sample_save_failed' );
				}
				try {
					$prefix = '{';
					foreach ( $files as $position => $file ) {
						$json = $prefix . '"' . $position . '":' . Catalogue\sample_snapshot( pending_sample_page( $file ) );
						if ( strlen( $json ) !== fwrite( $stream, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Checked streaming write.
							throw new Epub_Error( 'sample_save_failed' );
						}
						$prefix = ',';
					}
					if ( 1 !== fwrite( $stream, '}' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Close JSON object.
						throw new Epub_Error( 'sample_save_failed' );
					}
				} finally {
					fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Always close before rename.
				}
				$revision = hash_file( 'sha256', $temp );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Publish the complete private preview atomically.
				if ( ! Storage\owner_only( $temp ) || ! @rename( $temp, $path ) ) {
					throw new Epub_Error( 'sample_save_failed' );
				}
				Catalogue\keep_sample_asset(
					$directory . '/' . $record['digest'] . '.sample-stage.json',
					Catalogue\sample_snapshot(
						array(
							'digest'   => $pending['digest'],
							'mark'     => $pending['mark'],
							'revision' => $revision,
						)
					)
				);
				Catalogue\mark_edited( $book_id );
			} finally {
				if ( is_file( $temp ) ) {
					wp_delete_file( $temp );
				}
			}
		}
	);
}
