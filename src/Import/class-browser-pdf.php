<?php
/**
 * PDFs on hosts without a PDF renderer: the author's browser supplies the facts and page images.
 *
 * Everything received here is as trustworthy as any other upload by that author. The server
 * cannot check that an image was rendered from the PDF, so it validates, re-encodes and marks
 * it like a comic page, and the private review before publication stays required.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Stand-in for the PDF renderer, fed by the upload request and a file beside the edition.
 */
final class Browser_Pdf {
	public const INFO_FIELD   = 'publileaf_pdf';
	public const PAGE_FIELD   = 'publileaf_pdf_page';
	public const BUNDLE_FIELD = 'publileaf_pdf_bundle';
	public const DIGEST_FIELD = 'publileaf_pdf_digest';

	private const MAX_PAGES      = 400;
	private const MAX_PAGE_BYTES = 2 * 1024 * 1024;

	/**
	 * Checked staged page offsets for this request.
	 *
	 * @var array<int,array{string,int,int}>
	 */
	private static array $batch_frames = array();
	/**
	 * Files removed after sample generation.
	 *
	 * @var string[]
	 */
	private static array $batch_files = array();


	/**
	 * Metadata of a stored edition, or of the upload this request delivers.
	 *
	 * @param string $source PDF file.
	 * @throws Epub_Error When neither is known.
	 */
	public static function inspect( string $source ): array {
		$facts = self::facts( $source );
		return array(
			'profile'  => 'page-document',
			'title'    => $facts['title'],
			'authors'  => null === $facts['author'] ? array() : array( $facts['author'] ),
			'language' => null,
			'cover'    => true,
			'spine'    => range( 1, $facts['pages'] ),
		);
	}

	/**
	 * Marked sample images from the pages this request delivers.
	 *
	 * @param string $source    Stored PDF, named after its digest.
	 * @param int[]  $positions Selected pages.
	 * @param string $mark      Sample mark.
	 * @throws Epub_Error When the selection or an image cannot be used.
	 */
	public static function sample( string $source, array $positions, string $mark ): array {
		// The browser states which file it rendered, so another file picked by mistake is noticed.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$rendered = isset( $_POST[ self::DIGEST_FIELD ] ) && is_string( $_POST[ self::DIGEST_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::DIGEST_FIELD ] ) ) : null;
		if ( null === $rendered ) {
			throw new Epub_Error( 'pdf_unavailable' );
		}
		if ( basename( $source, '.pdf' ) !== $rendered ) {
			throw new Epub_Error( 'edition_changed' );
		}
		try {
			self::load_batches( $source );
			// An edition stored while the host still had a renderer has no saved facts yet.
			if ( null === self::saved( $source ) ) {
				self::remember( $source );
			}
			$count = self::facts( $source )['pages'];
			if ( ! $positions || count( $positions ) > $count ) {
				throw new Epub_Error( 'invalid_selection' );
			}
			sort( $positions, SORT_NUMERIC );
			$sample = array();
			foreach ( $positions as $page ) {
				if ( ! is_int( $page ) || $page < 1 || $page > $count || isset( $sample[ $page ] ) ) {
					throw new Epub_Error( 'invalid_selection' );
				}
				$sample[ $page ] = array(
					'jpeg'      => Sample_Image::make( self::uploaded_page( $page ), 'image/jpeg', $mark ),
					'page_type' => 'pdf',
				);
			}
			return $sample;
		} finally {
			foreach ( self::$batch_files as $path ) {
				wp_delete_file( $path );
			}
			self::$batch_frames = array();
			self::$batch_files  = array();
		}
	}

	/**
	 * The cover kept at upload time. Without a renderer only the first page is available.
	 *
	 * @param string $source Stored PDF.
	 * @param int    $page   Requested page.
	 * @throws Epub_Error When there is no image of that page.
	 */
	public static function cover( string $source, int $page ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A stored image, not code.
		$cover = base64_decode( self::facts( $source )['cover'], true );
		if ( 1 !== $page || ! $cover ) {
			throw new Epub_Error( 'invalid_selection' );
		}
		return $cover;
	}

	/**
	 * Bytes that remember() will keep for the PDF of this request.
	 *
	 * @throws Epub_Error When what the browser sent cannot be used.
	 */
	public static function bytes_to_keep(): int {
		$facts = Pdf_Process::available() ? null : self::sent();
		return null === $facts ? 0 : strlen( (string) wp_json_encode( $facts ) );
	}

	/**
	 * Keep what the browser reported next to an edition.
	 *
	 * @param string $master  PDF in the folder of the book, named after its digest. It may follow later.
	 * @param bool   $counted Whether the account was asked for this room already, or a repair needs no asking.
	 * @throws Epub_Error When the facts cannot be saved.
	 */
	public static function remember( string $master, bool $counted = false ): void {
		$facts = self::sent();
		if ( null === $facts ) {
			self::facts( $master );
			return;
		}
		$path = self::facts_path( $master );
		$json = wp_json_encode( $facts );
		if ( ! $json ) {
			throw new Epub_Error( 'storage_unavailable' );
		}
		$write = static function () use ( $path, $json ): void {
			self::write_facts( $path, $json );
		};
		if ( $counted ) {
			Storage\require_disk_space( strlen( $json ) );
			$write();
		} else {
			Storage\with_room( $path, strlen( $json ), $write );
		}
	}

	/**
	 * Put the facts in their place.
	 *
	 * @param string $path Where they are kept.
	 * @param string $json The facts.
	 * @throws Epub_Error 'storage_unavailable'.
	 */
	private static function write_facts( string $path, string $json ): void {
		$temp = is_link( $path ) ? false : Storage\temporary_file( dirname( $path ), 'pages-' );
		if ( false === $temp ) {
			throw new Epub_Error( 'storage_unavailable' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename
			if ( strlen( $json ) !== @file_put_contents( $temp, $json ) || ! Storage\owner_only( $temp ) || ! @rename( $temp, $path ) ) {
				throw new Epub_Error( 'storage_unavailable' );
			}
		} finally {
			if ( is_file( $temp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $temp );
			}
		}
	}

	/**
	 * Whether the facts of a stored edition are known.
	 *
	 * A missing or unusable book folder counts as not known, so that lists still load.
	 *
	 * @param int    $book_id Draft.
	 * @param string $digest  Stored edition.
	 */
	public static function knows( int $book_id, string $digest ): bool {
		try {
			return null !== self::saved( edition_directory( $book_id ) . '/' . $digest . '.pdf' );
		} catch ( Epub_Error $error ) {
			return false;
		}
	}

	/**
	 * Fingerprint of the cover the browser supplied, or an empty string where the server renders
	 * covers itself or none was kept.
	 *
	 * The digest of a PDF says nothing about this picture: another upload of the same file can
	 * replace it. Whatever approves a cover compares this with what the person was shown.
	 *
	 * @param int    $book_id Draft.
	 * @param string $digest  Stored edition.
	 */
	public static function cover_mark( int $book_id, string $digest ): string {
		if ( Pdf_Process::available() ) {
			return '';
		}
		try {
			$facts = self::saved( edition_directory( $book_id ) . '/' . $digest . '.pdf' );
		} catch ( Epub_Error $error ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A stored image, not code.
		return $facts ? hash( 'sha256', (string) base64_decode( $facts['cover'], true ) ) : '';
	}

	/**
	 * Where the facts of an edition are kept.
	 *
	 * @param string $source PDF file.
	 */
	private static function facts_path( string $source ): string {
		return preg_replace( '/\.pdf\z/', '', $source ) . '.pages.json';
	}

	/**
	 * Saved facts of this file, otherwise the ones sent with the current request.
	 *
	 * @param string $source PDF file.
	 * @return array{pages: int, title: ?string, author: ?string, cover: string}
	 * @throws Epub_Error When there are none or they cannot be used.
	 */
	private static function facts( string $source ): array {
		$facts = self::saved( $source ) ?? self::sent();
		if ( null === $facts ) {
			throw new Epub_Error( 'pdf_unavailable' );
		}
		return $facts;
	}

	/**
	 * Facts kept beside a stored edition.
	 *
	 * @param string $source PDF file.
	 */
	private static function saved( string $source ): ?array {
		$path = self::facts_path( $source );
		if ( preg_match( '/\/[a-f0-9]{64}\.pdf\z/', $source ) && ! is_link( $path ) && is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local private file.
			$facts = json_decode( (string) file_get_contents( $path, false, null, 0, self::MAX_PAGE_BYTES ), true );
			return self::clean_facts( $facts );
		}
		return null;
	}

	/**
	 * Validate every stored field. Unknown fields never reach metadata or image delivery.
	 *
	 * @param mixed $facts Decoded private JSON.
	 */
	private static function clean_facts( mixed $facts ): ?array {
		if ( ! is_array( $facts ) || ! is_int( $facts['pages'] ?? null )
			|| $facts['pages'] < 1 || $facts['pages'] > self::MAX_PAGES
			|| ! is_string( $facts['cover'] ?? null ) || strlen( $facts['cover'] ) > self::MAX_PAGE_BYTES ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Stored picture bytes.
		$cover = base64_decode( $facts['cover'], true );
		if ( false === $cover ) {
			return null;
		}
		try {
			Sample_Image::dimensions( $cover, 'image/jpeg' );
		} catch ( Epub_Error ) {
			return null;
		}
		return array(
			'pages'  => $facts['pages'],
			'title'  => self::text( $facts['title'] ?? null ),
			'author' => self::text( $facts['author'] ?? null ),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical stored image.
			'cover'  => base64_encode( $cover ),
		);
	}

	/**
	 * Facts sent with the current request.
	 *
	 * @throws Epub_Error When they cannot be used.
	 */
	private static function sent(): ?array {
		// The upload handlers verify their nonce before a file is inspected.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Individual fields are sanitized after JSON decoding.
		$sent  = isset( $_POST[ self::INFO_FIELD ] ) && is_string( $_POST[ self::INFO_FIELD ] ) ? wp_unslash( $_POST[ self::INFO_FIELD ] ) : null;
		$facts = is_string( $sent ) && strlen( $sent ) <= 4096 ? json_decode( $sent, true ) : null;
		if ( ! is_array( $facts ) || ! is_int( $facts['pages'] ?? null ) ) {
			return null;
		}
		if ( $facts['pages'] < 1 || $facts['pages'] > self::MAX_PAGES ) {
			throw new Epub_Error( 'pdf_page_limit' );
		}
		return array(
			'pages'  => $facts['pages'],
			'title'  => self::text( $facts['title'] ?? null ),
			'author' => self::text( $facts['author'] ?? null ),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- An image kept as JSON.
			'cover'  => base64_encode( Sample_Image::jpeg( self::uploaded_page( 1 ), 'image/jpeg' ) ),
		);
	}

	/**
	 * A short line of text, or nothing.
	 *
	 * @param mixed $value Reported value.
	 */
	private static function text( mixed $value ): ?string {
		$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
		return preg_match( '/\A.{1,200}\z/us', $value ) ? $value : null;
	}

	/**
	 * The bytes of one uploaded page image.
	 *
	 * @param int $page Page number.
	 * @throws Epub_Error When it is missing or too large.
	 */
	private static function uploaded_page( int $page ): string {
		if ( isset( self::$batch_frames[ $page ] ) ) {
			list( $path, $offset, $size ) = self::$batch_frames[ $page ];
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked private batch offset.
			$bytes = file_get_contents( $path, false, null, $offset, $size );
			if ( false === $bytes || strlen( $bytes ) !== $size ) {
				throw new Epub_Error( 'pdf_pages_missing' );
			}
			return $bytes;
		}
		if ( self::$batch_files ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}

		// Each value is checked before the file is read.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$bundle = $_FILES[ self::BUNDLE_FIELD ] ?? null;
		if ( null !== $bundle ) {
			if ( ! is_array( $bundle ) || ! is_string( $bundle['tmp_name'] ?? null )
				|| UPLOAD_ERR_OK !== ( $bundle['error'] ?? null ) || ! is_uploaded_file( $bundle['tmp_name'] ) ) {
				throw new Epub_Error( 'pdf_pages_missing' );
			}
			return self::bundle_page( $bundle['tmp_name'], $page );
		}
		// Older open forms may still submit individual pages.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$files = $_FILES[ self::PAGE_FIELD ] ?? null;
		$file  = $files['tmp_name'][ $page ] ?? null;
		$size  = $files['size'][ $page ] ?? null;
		if ( ! is_string( $file ) || ! is_int( $size ) || UPLOAD_ERR_OK !== ( $files['error'][ $page ] ?? null )
			|| ! is_uploaded_file( $file ) || $size < 1 || $size > self::MAX_PAGE_BYTES ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A checked upload.
		return (string) file_get_contents( $file, false, null, 0, self::MAX_PAGE_BYTES );
	}

	/**
	 * Read one page from a bounded, uncompressed upload bundle, without unpacking it.
	 * Every frame is checked before any image is used. No paths come from the client.
	 *
	 * @param string $path PHP upload file, already authenticated by uploaded_page().
	 * @param int    $page Requested page.
	 * @throws Epub_Error When the bundle is incomplete, duplicated or out of bounds.
	 */
	private static function bundle_page( string $path, int $page ): string {
		$frames = self::bundle_frames( $path );
		if ( ! isset( $frames[ $page ] ) ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Validated upload offset.
		$bytes = file_get_contents( $path, false, null, $frames[ $page ][0], $frames[ $page ][1] );
		if ( false === $bytes || strlen( $bytes ) !== $frames[ $page ][1] ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}
		return $bytes;
	}

	/**
	 * Validate every length-prefixed frame before any of the pictures is processed.
	 *
	 * @param string $path Checked upload or staged private bundle.
	 * @throws Epub_Error When frames are malformed.
	 */
	private static function bundle_frames( string $path ): array {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Read checked local bundle frames.
		$size = is_link( $path ) || ! is_file( $path ) ? false : filesize( $path );
		if ( false === $size || $size < 17 || $size > self::MAX_PAGES * ( self::MAX_PAGE_BYTES + 8 ) + 8 ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}
		try {
			if ( 'PLPDF001' !== fread( $handle, 8 ) ) {
				throw new Epub_Error( 'pdf_pages_missing' );
			}
			$frames = array();
			$offset = 8;
			while ( $offset < $size ) {
				Book_Archive::check_time();
				$header = fread( $handle, 8 );
				$frame  = 8 === strlen( $header ) ? unpack( 'Npage/Nsize', $header ) : false;
				if ( ! $frame || $frame['page'] < 1 || $frame['page'] > self::MAX_PAGES
					|| isset( $frames[ $frame['page'] ] ) || $frame['size'] < 1 || $frame['size'] > self::MAX_PAGE_BYTES
					|| $offset + 8 + $frame['size'] > $size ) {
					throw new Epub_Error( 'pdf_pages_missing' );
				}
				$frames[ $frame['page'] ] = array( $offset + 8, $frame['size'] );
				$offset                  += 8 + $frame['size'];
				if ( 0 !== fseek( $handle, $offset ) ) {
					throw new Epub_Error( 'pdf_pages_missing' );
				}
			}
			return $frames;
		} finally {
			fclose( $handle );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * Names bind batches to the editor, edition and one random browser preparation.
	 *
	 * @param string $source Edition path.
	 * @param string $token  Checked preparation token.
	 * @param int    $number Batch number.
	 */
	private static function batch_path( string $source, string $token, int $number ): string {
		return dirname( $source ) . '/pages-batch-' . get_current_user_id() . '-' . basename( $source, '.pdf' ) . '-' . $token . '-' . $number . '.bin';
	}

	/**
	 * Receive one small batch under the book lock, with account and disk allowances.
	 *
	 * @param int    $book_id Book the caller authorized.
	 * @param string $digest  Expected edition.
	 * @param string $token   Browser preparation token.
	 * @param mixed  $number  Sequential batch number.
	 * @param array  $upload  PHP upload envelope.
	 * @throws Epub_Error When a batch cannot be accepted.
	 */
	public static function stage_batch( int $book_id, string $digest, string $token, mixed $number, array $upload ): void {
		if ( ! preg_match( '/\A[a-f0-9]{32}\z/', $token ) || ! is_int( $number ) || $number < 0 || $number >= self::MAX_PAGES ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}
		list( $file, $size ) = checked_upload( $upload );
		with_edition_lock(
			$book_id,
			static function ( string $directory ) use ( $book_id, $digest, $token, $number, $file, $size ): void {
				$edition = edition( $book_id );
				if ( ( $edition['digest'] ?? null ) !== $digest || 'pdf' !== edition_format( $edition ) ) {
					throw new Epub_Error( 'edition_changed' );
				}
				$frames = self::bundle_frames( $file );
				if ( 15 < count( $frames ) || max( array_keys( $frames ) ) > count( $edition['metadata']['spine'] ) ) {
					throw new Epub_Error( 'invalid_selection' );
				}
				$source = $directory . '/' . $digest . '.pdf';
				$total  = $size;
				for ( $previous = 0; $previous < self::MAX_PAGES; ++$previous ) {
					$path = self::batch_path( $source, $token, $previous );
					if ( is_link( $path ) || ( $previous < $number && ! is_file( $path ) ) ) {
						throw new Epub_Error( 'pdf_pages_missing' );
					}
					if ( $previous !== $number && is_file( $path ) ) {
						$total += (int) filesize( $path );
					}
				}
				if ( $total > SAMPLE_MAX_BYTES ) {
					throw new Epub_Error( 'sample_limit' );
				}
				$path = self::batch_path( $source, $token, $number );
				if ( is_link( $path ) ) {
					throw new Epub_Error( 'storage_unavailable' );
				}
				Storage\with_room(
					$path,
					$size,
					static function () use ( $directory, $file, $size, $path ): void {
						list( $temporary ) = receive_upload( $directory, $file, $size );
						try {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic private stage.
							if ( ! @rename( $temporary, $path ) ) {
								throw new Epub_Error( 'storage_unavailable' );
							}
						} finally {
							if ( is_file( $temporary ) ) {
								wp_delete_file( $temporary );
							}
						}
					}
				);
			}
		);
	}

	/**
	 * Merge the checked frame indexes; image bytes stay on disk until their page is needed.
	 *
	 * @param string $source Selected private edition.
	 * @throws Epub_Error When the final form names missing or conflicting batches.
	 */
	private static function load_batches( string $source ): void {
		$token = \PubliLeaf\request_string( INPUT_POST, 'publileaf_pdf_batch_token', 'sanitize_key' );
		if ( null === $token ) {
			return;
		}
		$count = filter_input( INPUT_POST, 'publileaf_pdf_batch_count', FILTER_VALIDATE_INT );
		if ( ! preg_match( '/\A[a-f0-9]{32}\z/', $token ) || ! is_int( $count ) || $count < 1 || $count > self::MAX_PAGES ) {
			throw new Epub_Error( 'pdf_pages_missing' );
		}
		$total = 0;
		for ( $number = 0; $number < $count; ++$number ) {
			$path                = self::batch_path( $source, $token, $number );
			$frames              = self::bundle_frames( $path );
			self::$batch_files[] = $path;
			$total              += (int) filesize( $path );
			if ( 15 < count( $frames ) || $total > SAMPLE_MAX_BYTES ) {
				throw new Epub_Error( 'pdf_pages_missing' );
			}
			foreach ( $frames as $page => $frame ) {
				if ( isset( self::$batch_frames[ $page ] ) ) {
					throw new Epub_Error( 'pdf_pages_missing' );
				}
				self::$batch_frames[ $page ] = array( $path, $frame[0], $frame[1] );
			}
		}
	}
}
