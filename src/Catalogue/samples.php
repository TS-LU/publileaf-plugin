<?php
/**
 * Immutable public excerpt snapshots and a no-store reader.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Embeds;
use PubliLeaf\Import;
use PubliLeaf\Localization;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const PUBLIC_SAMPLE_META      = '_publileaf_public_sample';
const PUBLIC_SAMPLE_MAX_BYTES = Import\SAMPLE_MAX_BYTES;

function sample_snapshot( array $sample ): string {
	return wp_json_encode( $sample, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE );
}

function public_sample_path( string $directory, string $revision ): string {
	if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $revision ) ) {
		throw new Import\Epub_Error( 'invalid_sample_revision' );
	}
	return $directory . '/' . $revision . '.public-sample.json';
}

function approve_sample( int $book_id, string $edition_digest, string $expected ): void {
	if ( ! current_user_can( PUBLISH_BOOKS ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}

	Import\with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $book_id, $edition_digest, $expected ): void {
			$edition = Import\edition( $book_id );
			if ( $edition_digest !== ( $edition['digest'] ?? null ) ) {
				throw new Import\Epub_Error( 'edition_changed' );
			}

			$sample   = Import\read_sample( $book_id, $edition );
			$json     = sample_snapshot( $sample );
			$revision = hash( 'sha256', $json );
			if ( ! $sample || count( $sample ) > Import\sample_limit( count( $edition['metadata']['spine'] ) )
				|| $expected !== $revision || strlen( $json ) > PUBLIC_SAMPLE_MAX_BYTES ) {
				throw new Import\Epub_Error( 'sample_changed' );
			}

			$path = public_sample_path( $directory, $revision );
			if ( is_link( $path ) ) {
				throw new Import\Epub_Error( 'storage_unavailable' );
			}
			Storage\with_room(
				$path,
				strlen( $json ),
				static function () use ( $directory, $path, $json ): void {
					$temp = Storage\temporary_file( $directory, 'approved-sample-' );
					if ( false === $temp ) {
						throw new Import\Epub_Error( 'sample_save_failed' );
					}
					try {
						if ( dirname( $temp ) !== $directory || strlen( $json ) !== file_put_contents( $temp, $json )
							// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic replace inside the private folder.
							|| ! Storage\owner_only( $temp ) || ! @rename( $temp, $path ) ) {
							throw new Import\Epub_Error( 'sample_save_failed' );
						}
					} finally {
						if ( is_file( $temp ) ) {
							wp_delete_file( $temp );
						}
					}
				}
			);

			$record   = array(
				'revision' => $revision,
				'edition'  => $edition_digest,
				// The pages that are images, so that other requests stop before the snapshot is read.
				'pages'    => array_keys( array_filter( $sample, static fn( array $unit ): bool => isset( $unit['jpeg'] ) ) ),
				// The text sections that have pictures, and how many.
				'figures'  => array_filter( array_map( static fn( array $unit ): int => count( $unit['images'] ?? array() ), $sample ) ),
			);
			$language = language_tag( $edition['metadata']['language'] ?? '' );
			if ( '' !== $language ) {
				$record['language'] = $language;
			}
			if ( ! update_post_meta( $book_id, PUBLIC_SAMPLE_META, $record ) && $record !== get_post_meta( $book_id, PUBLIC_SAMPLE_META, true ) ) {
				throw new Import\Epub_Error( 'sample_save_failed' );
			}
			remove_sample_images( $directory, $revision );
		}
	);
}

/**
 * Remove the page files of earlier approvals. The next request makes what it needs again.
 *
 * @param string $directory Private book directory.
 * @param string $keep      Revision whose files stay.
 */
function remove_sample_images( string $directory, string $keep = '' ): void {
	// Not glob(): a storage path may contain characters that are patterns there.
	foreach ( new \FilesystemIterator( $directory ) as $file ) {
		$name = $file->getFilename();
		if ( preg_match( '/\.sample-\d+(-\d+)?\.jpg\z/', $name ) && ( '' === $keep || ! str_starts_with( $name, $keep . '.' ) ) ) {
			wp_delete_file( $file->getPathname() );
		}
	}
}

function withdraw_sample( int $book_id ): void {
	if ( ! current_user_can( PUBLISH_BOOKS ) || ! editable_draft( $book_id ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}

	$withdraw = static function () use ( $book_id ): void {
		if ( ! delete_post_meta( $book_id, PUBLIC_SAMPLE_META ) && metadata_exists( 'post', $book_id, PUBLIC_SAMPLE_META ) ) {
			throw new Import\Epub_Error( 'sample_save_failed' );
		}
	};
	if ( null === Storage\writable_directory() ) {
		$withdraw();
		return;
	}
	Import\with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $withdraw ): void {
			$withdraw();
			remove_sample_images( $directory );
		}
	);
}

/**
 * A well-formed language tag, or an empty string.
 *
 * @param mixed $language Language from the publication metadata.
 */
function language_tag( mixed $language ): string {
	$language = is_string( $language ) ? str_replace( '_', '-', trim( $language ) ) : '';
	return preg_match( '/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*\z/', $language ) ? $language : '';
}

/**
 * The current approval of a book's sample, or an empty array. Withdrawal removes it at once.
 *
 * @param int $book_id Book ID.
 */
function sample_approval( int $book_id ): array {
	$book = $book_id > 0 ? get_post( $book_id ) : null;
	if ( ! $book || BOOK_TYPE !== $book->post_type || 'draft' !== $book->post_status ) {
		return array();
	}
	$record = get_post_meta( $book_id, PUBLIC_SAMPLE_META, true );
	if ( ! is_array( $record ) || ! preg_match( '/\A[a-f0-9]{64}\z/', (string) ( $record['revision'] ?? '' ) ) ) {
		return array();
	}
	return $record;
}

/**
 * Language of the approved sample, or an empty string when it is unknown.
 *
 * @param int $book_id Book ID.
 */
function sample_language( int $book_id ): string {
	$record = sample_approval( $book_id );
	if ( isset( $record['language'] ) ) {
		return language_tag( $record['language'] );
	}
	// Approvals from before the language was recorded.
	$edition = $record ? Import\edition( $book_id ) : array();
	return ( $edition['digest'] ?? null ) === ( $record['edition'] ?? '' ) ? language_tag( $edition['metadata']['language'] ?? '' ) : '';
}

/**
 * One page image of the approved sample as JPEG bytes, or an empty string.
 *
 * The snapshot holds every page. It is taken apart once, so that a request reads one small file.
 *
 * @param int  $book_id Book ID.
 * @param int  $page    Position in reading order.
 * @param ?int $figure  Number of a picture inside a text section, or null for a page image.
 */
function sample_image( int $book_id, int $page, ?int $figure = null ): string {
	$record = sample_approval( $book_id );
	if ( ! $record ) {
		return '';
	}
	if ( null === $figure ? is_array( $record['pages'] ?? null ) && ! in_array( $page, $record['pages'], true )
		: $figure >= (int) ( $record['figures'][ $page ] ?? 0 ) ) {
		return '';
	}
	try {
		$directory = Import\edition_directory( $book_id );
	} catch ( Import\Epub_Error ) {
		return '';
	}
	// The files sit in private storage, next to the snapshot they come from.
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	$path = $directory . '/' . $record['revision'] . '.sample-' . $page . ( null === $figure ? '' : '-' . $figure ) . '.jpg';
	if ( is_file( $path ) && ! is_link( $path ) ) {
		$bytes = @file_get_contents( $path, false, null, 0, 400001 );
		if ( $bytes && strlen( $bytes ) <= 400000 ) {
			return $bytes;
		}
	}

	$unit = approved_sample( $book_id )[ $page ] ?? array();
	$jpeg = sample_jpeg( null === $figure ? $unit : ( $unit['images'][ $figure ] ?? array() ) );
	if ( ! $jpeg ) {
		return '';
	}
	keep_derived_picture( $path, $jpeg['bytes'], 'sample-image-' );
	// Withdrawn or replaced while the picture was made: it must not stay behind, nor be shown.
	wp_cache_delete( $book_id, 'post_meta' );
	if ( ( sample_approval( $book_id )['revision'] ?? '' ) !== $record['revision'] ) {
		wp_delete_file( $path );
		return '';
	}
	// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	return $jpeg['bytes'];
}

function approved_sample( int $book_id ): array {
	$revision = sample_approval( $book_id )['revision'] ?? '';
	if ( '' === $revision ) {
		return array();
	}

	try {
		$path = public_sample_path( Import\edition_directory( $book_id ), $revision );
		if ( ! is_link( $path ) && is_file( $path ) && is_readable( $path ) ) {
			$json = @file_get_contents( $path, false, null, 0, PUBLIC_SAMPLE_MAX_BYTES + 1 );
			if ( $json && strlen( $json ) <= PUBLIC_SAMPLE_MAX_BYTES && $revision === hash( 'sha256', $json ) ) {
				$sample = json_decode( $json, true );
				return is_array( $sample ) ? $sample : array();
			}
		}
	} catch ( Import\Epub_Error ) {
		// Inaccessible storage exposes no sample.
	}
	return array();
}

/**
 * Public address of the sample reader, or of one page image in it.
 *
 * @param int  $book_id Book ID.
 * @param ?int $page    Position of a page image, or null for the reader.
 */
function reader_url( int $book_id, ?int $page = null ): string {
	$args = array( SAMPLE_VAR => $book_id );
	if ( null !== $page ) {
		$args['image'] = $page;
	}
	return add_query_arg( $args, home_url( '/' ) );
}

function sample_shortcode( array|string $attributes = array() ): string {
	$attributes = (array) $attributes;
	$id         = filter_var( $attributes['book'] ?? $attributes['id'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( false === $id || ! approved_sample( $id ) ) {
		return '';
	}

	$appearance = Embeds\normalize_appearance( 'sample', $attributes );
	$inline     = 'inline' === $appearance['view'];
	$language   = Localization\ui_language_attribute();
	$listing    = public_listing( $id );
	/* translators: %s: Approved book title. */
	$title = $listing ? sprintf( __( 'Reading sample for %s', 'publileaf' ), $listing['title'] ) : __( 'Reading sample', 'publileaf' );
	$link  = sprintf(
		'<a class="publileaf-sample-link"%s href="%s" data-publileaf-sample="%s" data-publileaf-close="%s">%s</a>',
		$language,
		esc_url( reader_url( $id ) ),
		esc_attr( $title ),
		esc_attr__( 'Close', 'publileaf' ),
		esc_html( $inline ? __( 'Open the full sample reader', 'publileaf' ) : __( 'Read the sample', 'publileaf' ) )
	);
	// Without the script the link stays an ordinary link to the reader.
	wp_enqueue_style( 'publileaf-appearance' );
	Embeds\enqueue_lightbox();
	if ( ! $inline && 'theme' === $appearance['style'] ) {
		return without_shortcodes( $link );
	}

	$frame = '';
	if ( $inline ) {
		$frame = sprintf(
			'<iframe class="publileaf-sample-frame"%s src="%s" title="%s" width="640" height="420" loading="lazy" sandbox referrerpolicy="no-referrer"></iframe>',
			$language,
			esc_url( inline_reader_url( $id ) ),
			esc_attr( $title )
		);
	}
	return without_shortcodes( '<div class="publileaf-sample-embed publileaf-style-' . esc_attr( $appearance['style'] ) . '">' . $link . $frame . '</div>' );
}
