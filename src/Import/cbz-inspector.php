<?php
/**
 * Inspect private CBZ comics and render explicitly selected pages.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

final class Cbz_Inspector {
	private const MAX_PAGES = 400;
	private const TYPES = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'webp' => 'image/webp',
	);

	public static function inspect( string $file, int $max_bytes = Book_Archive::MAX_ARCHIVE_BYTES ): array {
		return Book_Archive::read(
			$file,
			static function ( Book_Archive $archive ): array {
				$pages = self::pages( $archive );
				foreach ( $pages as $path ) {
					Book_Archive::check_time();
					Sample_Image::dimensions( $archive->image( $path ), self::type( $path ) );
				}

				$metadata = $archive->has_file( 'ComicInfo.xml' ) ? self::metadata( $archive->xml( 'ComicInfo.xml' ) ) : array();
				return array(
					'profile'  => 'comic-archive',
					'title'    => $metadata['Title'] ?? null,
					'authors'  => isset( $metadata['Writer'] ) ? array( $metadata['Writer'] ) : array(),
					'language' => $metadata['LanguageISO'] ?? null,
					'cover'    => true,
					'spine'    => $pages,
				);
			},
			'cbz',
			$max_bytes
		);
	}

	public static function sample( string $file, array $positions, string $mark ): array {
		return Book_Archive::read(
			$file,
			static function ( Book_Archive $archive ) use ( $positions, $mark ): array {
				$pages = self::pages( $archive );
				if ( ! $positions || count( $positions ) > sample_limit( count( $pages ) ) ) {
					throw new Epub_Error( 'invalid_selection' );
				}
				sort( $positions, SORT_NUMERIC );
				$sample = array();
				foreach ( $positions as $position ) {
					if ( ! is_int( $position ) || $position < 1 || ! isset( $pages[ $position - 1 ] ) || isset( $sample[ $position ] ) ) {
						throw new Epub_Error( 'invalid_selection' );
					}
					Book_Archive::check_time();
					$path = $pages[ $position - 1 ];
					$sample[ $position ] = array(
						'jpeg'      => Sample_Image::make( $archive->image( $path ), self::type( $path ), $mark ),
						'page_type' => 'cbz',
					);
				}
				return $sample;
			},
			'cbz'
		);
	}

	public static function cover( string $file, int $page = 1 ): string {
		if ( $page < 1 ) {
			throw new Epub_Error( 'invalid_selection' );
		}
		$result = Book_Archive::read(
			$file,
			static function ( Book_Archive $archive ) use ( $page ): array {
				$path = self::pages( $archive )[ $page - 1 ] ?? null;
				if ( null === $path ) {
					throw new Epub_Error( 'invalid_selection' );
				}
				return array( 'jpeg' => Sample_Image::jpeg( $archive->image( $path ), self::type( $path ) ) );
			},
			'cbz'
		);
		return $result['jpeg'];
	}

	public static function export_images( Book_Archive $archive ): array {
		$images = array();
		foreach ( self::pages( $archive ) as $path ) {
			$images[ $path ] = array( 'type' => self::type( $path ), 'viewport' => null );
		}
		return $images;
	}

	private static function pages( Book_Archive $archive ): array {
		$pages = array_values( array_diff( $archive->file_names(), array( 'ComicInfo.xml' ) ) );
		// A comic without pages is incomplete, not too large.
		if ( ! $pages ) {
			throw new Epub_Error( 'invalid_archive' );
		}
		if ( count( $pages ) > self::MAX_PAGES ) {
			throw new Epub_Error( 'archive_limit' );
		}
		// The page names are stored with the book, so lists of many books must be able to load them.
		if ( strlen( implode( $pages ) ) > 65536 ) {
			throw new Epub_Error( 'archive_limit' );
		}
		foreach ( $pages as $path ) {
			Book_Archive::check_time();
			self::type( $path );
		}
		usort( $pages, static fn( string $first, string $second ): int => strnatcasecmp( $first, $second ) ?: strcmp( $first, $second ) );
		return $pages;
	}

	private static function type( string $path ): string {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$type      = self::TYPES[ $extension ] ?? null;
		if ( null === $type ) {
			throw new Epub_Error( 'unsupported_resource' );
		}
		if ( ! function_exists( 'imagetypes' ) || ! ( imagetypes() & match ( $type ) {
			'image/jpeg' => IMG_JPG,
			'image/png'  => IMG_PNG,
			'image/webp' => IMG_WEBP,
		} ) ) {
			throw new Epub_Error( 'missing_image_extension' );
		}
		return $type;
	}

	private static function metadata( \DOMDocument $document ): array {
		$root = $document->documentElement;
		if ( ! $root || 'ComicInfo' !== $root->tagName || null !== $root->namespaceURI ) {
			throw new Epub_Error( 'invalid_xml' );
		}
		$fields = array();
		foreach ( $root->childNodes as $node ) {
			if ( $node instanceof \DOMElement && in_array( $node->tagName, array( 'Title', 'Writer', 'LanguageISO' ), true ) ) {
				$value = trim( $node->textContent );
				if ( isset( $fields[ $node->tagName ] ) || 1 !== preg_match( '/\A.{0,200}\z/us', $value ) ) {
					throw new Epub_Error( 'invalid_xml' );
				}
				$fields[ $node->tagName ] = $value;
			}
		}
		return array_filter( $fields, static fn( string $value ): bool => '' !== $value );
	}
}
