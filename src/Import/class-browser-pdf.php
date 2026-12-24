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
	public const DIGEST_FIELD = 'publileaf_pdf_digest';

	private const MAX_PAGES      = 400;
	private const MAX_PAGE_BYTES = 2 * 1024 * 1024;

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
		$rendered = isset( $_POST[ self::DIGEST_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::DIGEST_FIELD ] ) ) : null;
		if ( null === $rendered ) {
			throw new Epub_Error( 'pdf_unavailable' );
		}
		if ( basename( $source, '.pdf' ) !== $rendered ) {
			throw new Epub_Error( 'edition_changed' );
		}
		// An edition stored while the host still had a renderer has no saved facts yet.
		if ( null === self::saved( $source ) ) {
			self::remember( $source );
		}
		$count = self::facts( $source )['pages'];
		if ( ! $positions || count( $positions ) > sample_limit( $count ) ) {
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
			if ( is_array( $facts ) && is_int( $facts['pages'] ?? null ) && is_string( $facts['cover'] ?? null ) ) {
				return $facts + array(
					'title'  => null,
					'author' => null,
				);
			}
		}
		return null;
	}

	/**
	 * Facts sent with the current request.
	 *
	 * @throws Epub_Error When they cannot be used.
	 */
	private static function sent(): ?array {
		// The upload handlers verify their nonce before a file is inspected.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$sent  = isset( $_POST[ self::INFO_FIELD ] ) ? wp_unslash( $_POST[ self::INFO_FIELD ] ) : null;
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
		// Each value is checked before the file is read.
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
}
