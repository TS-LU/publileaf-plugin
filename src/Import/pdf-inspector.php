<?php
/**
 * Inspect private PDFs and create marked derivatives from selected pages.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

final class Pdf_Inspector {
	private const MAX_PAGES = 400;

	public static function inspect( string $file ): array {
		$source = realpath( $file );
		if ( false === $source || ! is_file( $source ) || ! is_readable( $source ) || filesize( $source ) > Book_Archive::MAX_ARCHIVE_BYTES
			|| ! str_starts_with( @file_get_contents( $source, false, null, 0, 8 ) ?: '', '%PDF-' ) ) {
			throw new Epub_Error( 'invalid_pdf' );
		}
		if ( ! Pdf_Process::available() ) {
			return Browser_Pdf::inspect( $source );
		}
		$info = Pdf_Process::run( 'pdfinfo', array( '-enc', 'UTF-8' ), $source, 65536 );
		if ( 1 !== preg_match_all( '/^Encrypted:[\t ]+([^\r\n]+)$/m', $info, $encrypted ) || 'no' !== trim( $encrypted[1][0] ) ) {
			throw new Epub_Error( 'protected_pdf' );
		}
		if ( 1 !== preg_match_all( '/^Pages:[\t ]+([0-9]+)[\t ]*$/m', $info, $pages ) ) {
			throw new Epub_Error( 'invalid_pdf' );
		}
		$count = (int) $pages[1][0];
		if ( $count < 1 || $count > self::MAX_PAGES ) {
			throw new Epub_Error( 'pdf_page_limit' );
		}
		$author = self::metadata( $info, 'Author' );
		return array(
			'profile'  => 'page-document',
			'title'    => self::metadata( $info, 'Title' ),
			'authors'  => null === $author ? array() : array( $author ),
			'language' => null,
			'cover'    => true,
			'spine'    => range( 1, $count ),
		);
	}

	public static function sample( string $file, array $positions, string $mark ): array {
		if ( ! Pdf_Process::available() ) {
			return Browser_Pdf::sample( $file, $positions, $mark );
		}
		$count = count( self::inspect( $file )['spine'] );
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
				'jpeg'      => Sample_Image::make( self::page( $file, $page ), 'image/png', $mark ),
				'page_type' => 'pdf',
			);
		}
		return $sample;
	}

	public static function cover( string $file, int $page = 1 ): string {
		if ( ! Pdf_Process::available() ) {
			return Browser_Pdf::cover( $file, $page );
		}
		$count = count( self::inspect( $file )['spine'] );
		if ( $page < 1 || $page > $count ) {
			throw new Epub_Error( 'invalid_selection' );
		}
		return Sample_Image::jpeg( self::page( $file, $page ), 'image/png' );
	}

	private static function page( string $file, int $page ): string {
		return Pdf_Process::run(
			'pdftoppm',
			array( '-f', (string) $page, '-l', (string) $page, '-singlefile', '-cropbox', '-hide-annotations', '-scale-to', '960', '-png' ),
			$file,
			4 * 1024 * 1024
		);
	}

	private static function metadata( string $info, string $name ): ?string {
		if ( 1 !== preg_match_all( '/^' . $name . ':[\t ]*([^\r\n]*)$/m', $info, $matches ) ) {
			return null;
		}
		$value = sanitize_text_field( $matches[1][0] );
		return preg_match( '/\A.{1,200}\z/us', $value ) ? $value : null;
	}
}
