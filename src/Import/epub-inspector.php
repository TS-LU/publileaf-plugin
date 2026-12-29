<?php
/**
 * Inspect the metadata of EPUB 3 and EPUB 2 files and two deliberately narrow content profiles.
 *
 * Styling of reflowable books is accepted and then discarded, apart from simple classes that
 * stand for italics or bold in text samples: it is never copied,
 * rendered or copied into a sample.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP's DOM property names.

final class Epub_Error extends \RuntimeException {
	/**
	 * Creates a rejection.
	 *
	 * @param string $message Reason code.
	 * @param string $source  Book file that caused it, when known.
	 * @param string $cause   Cause code, when known.
	 * @param string $subject Rejected name or address.
	 */
	public function __construct( string $message, public readonly string $source = '', public readonly string $cause = '', public readonly string $subject = '' ) {
		parent::__construct( $message );
	}
}

final class Epub_Inspector {
	/**
	 * Bytes of styles checked in the current book.
	 *
	 * @var int
	 */
	private static int $style_bytes = 0;

	/**
	 * Bytes of page templates checked in the current book.
	 *
	 * @var int
	 */
	private static int $template_bytes = 0;

	/**
	 * Styles already checked, by folder and text.
	 *
	 * @var array<string, bool>
	 */
	private static array $checked_styles = array();

	/**
	 * Links and pictures checked in the current book.
	 *
	 * @var int
	 */
	private static int $references = 0;

	private const OCF             = 'urn:oasis:names:tc:opendocument:xmlns:container';
	private const NCX             = 'http://www.daisy.org/z3986/2005/ncx/';
	private const OPF             = 'http://www.idpf.org/2007/opf';
	private const DC              = 'http://purl.org/dc/elements/1.1/';
	private const XHTML           = 'http://www.w3.org/1999/xhtml';
	private const FIXED_IMAGE_CSS = 'body,html,img{padding:0;margin:0;display:block;width:100%;height:100%}';

	// The declarations that make text italic or bold, or take that back.
	private const EMPHASIS = array(
		'em'     => '~(?:\A|;)\s*font-style\s*:\s*(italic|oblique|normal)\b(\s*!\s*important)?~i',
		'strong' => '~(?:\A|;)\s*font-weight\s*:\s*(bold|bolder|[6-9]00|normal|[1-5]00)\b(\s*!\s*important)?~i',
	);

	private const IMAGES      = array( 'image/jpeg', 'image/png', 'image/webp' );
	private const TYPES       = array( 'application/xhtml+xml', 'application/x-dtbncx+xml', ...self::IMAGES );
	private const STYLE_TYPES = array( 'text/css', 'application/vnd.adobe-page-template+xml' );
	private const PAINT       = array( 'clip-path', 'color-profile', 'cursor', 'fill', 'filter', 'marker', 'marker-end', 'marker-mid', 'marker-start', 'mask', 'stroke' );
	// Styles are read token by token, so their size bounds the time an import takes.
	private const MAX_STYLE_BYTES = 1048576;
	// Elements that run, load or move something, by the names an HTML reader knows.
	private const ACTIVE_HTML        = array( 'animate', 'animatemotion', 'animatetransform', 'applet', 'audio', 'base', 'embed', 'foreignobject', 'form', 'frame', 'frameset', 'iframe', 'input', 'math', 'noscript', 'object', 'plaintext', 'script', 'select', 'set', 'source', 'video', 'xmp' );
	private const MAX_TEMPLATE_BYTES = 262144;
	private const MAX_REFERENCES     = 100000;
	// Section ids are stored with the book, so lists of many books must be able to load them.
	private const MAX_ID_BYTES     = 255;
	private const MAX_SPINE_BYTES  = 65536;
	private const MAX_AUTHOR_BYTES = 4096;
	private const EXTENSIONS       = array(
		'application/xhtml+xml'                   => array( 'xhtml', 'html', 'htm', 'xht', 'xml' ),
		'text/css'                                => array( 'css' ),
		'application/vnd.adobe-page-template+xml' => array( 'xpgt' ),
	);
	private const FONT_TYPES       = array(
		'font/otf',
		'font/ttf',
		'font/woff',
		'font/woff2',
		'application/vnd.ms-opentype',
		'application/font-sfnt',
		'application/font-woff',
		'application/x-font-otf',
		'application/x-font-ttf',
		'application/x-font-opentype',
		'application/x-font-truetype',
	);
	// Drawing elements an inline SVG, such as a wrapped cover, may use. None can run code or load HTML.
	private const SVG_ELEMENTS    = array( 'svg', 'g', 'defs', 'title', 'desc', 'style', 'image', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'clipPath', 'linearGradient', 'radialGradient', 'stop' );
	private const HEADINGS        = array(
		'h1' => 'h3',
		'h2' => 'h4',
		'h3' => 'h5',
		'h4' => 'h6',
		'h5' => 'h6',
		'h6' => 'h6',
	);
	private const CONTAINERS      = array( 'div', 'section', 'article', 'aside', 'header', 'footer', 'main', 'figure', 'figcaption' );
	private const SAMPLE_TAGS     = array( 'p', 'em', 'strong', 'i', 'b', 'u', 's', 'sub', 'sup', 'small', 'br', 'hr', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'blockquote', 'pre', 'code', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td' );
	private const INLINE_TAGS     = array( 'em', 'strong', 'i', 'b', 'u', 's', 'sub', 'sup', 'small', 'code' );
	private const MAX_UNIT_MARKUP = 100000;
	// Figures of a text sample. Smaller pictures cannot carry a legible mark.
	private const MAX_FIGURE_BYTES = 32 * 1024 * 1024;
	private const MIN_FIGURE_SIDE  = 64;

	public static function inspect( string $file, int $max_bytes = Book_Archive::MAX_ARCHIVE_BYTES, bool $stored = false ): array {
		return Book_Archive::read(
			$file,
			static fn( Book_Archive $archive ): array => self::inspect_archive( $archive, array(), '', false, false, false, false, $stored ),
			'epub',
			$max_bytes
		);
	}

	public static function sample( string $file, array $positions, string $mark ): array {
		return Book_Archive::read(
			$file,
			static fn( Book_Archive $archive ): array => self::inspect_archive( $archive, $positions, $mark )['sample']
		);
	}

	/**
	 * Whether a page shows a picture that a text sample can show: the same kinds and sizes as
	 * figure() takes.
	 *
	 * @param Book_Archive $archive Book.
	 * @param \DOMElement  $body    Body of the page.
	 * @param string       $path    Path of the page in the book.
	 * @param array        $by_path Manifest entries by path.
	 * @param bool[]       $usable  Pictures looked at so far, by path. Each is read once.
	 */
	private static function has_picture( Book_Archive $archive, \DOMElement $body, string $path, array $by_path, array &$usable ): bool {
		$found = false;
		self::reading_content(
			$body,
			static function ( \DOMElement $image ) use ( $archive, $path, $by_path, &$usable, &$found ): string {
				$source = $image->hasAttribute( 'src' ) ? Book_Archive::resolve( $path, $image->getAttribute( 'src' ) ) : '';
				$type   = $by_path[ $source ]['type'] ?? '';
				if ( ! $found && in_array( $type, self::IMAGES, true ) ) {
					if ( ! isset( $usable[ $source ] ) ) {
						try {
							$usable[ $source ] = min( Sample_Image::dimensions( $archive->image( $source ), $type ) ) >= self::MIN_FIGURE_SIDE;
						} catch ( Epub_Error ) {
							$usable[ $source ] = false;
						}
					}
					$found = $usable[ $source ];
				}
				return '';
			}
		);
		return $found;
	}

	/**
	 * How much text each section of the reading order holds, in bytes, and what it is called.
	 *
	 * @param string $file EPUB file.
	 * @return array{sizes: array<int, int>, names: array<int, string>, pictured: int[]} Sizes and
	 *                    names by position; a name is empty where neither the table of contents nor a
	 *                    heading gives one. 'pictured' lists the sections with a picture and no text.
	 */
	public static function outline( string $file ): array {
		return Book_Archive::read(
			$file,
			static fn( Book_Archive $archive ): array => self::inspect_archive( $archive, array(), '', false, false, true )
		);
	}

	public static function cover( string $file ): string {
		$result = Book_Archive::read(
			$file,
			static fn( Book_Archive $archive ): array => self::inspect_archive( $archive, array(), '', true )
		);
		return $result['jpeg'];
	}

	/**
	 * One section as a sample would hold it, without the limits of a sample: only for the person
	 * who chooses what goes into it. Nothing when it has neither text nor a picture to show.
	 *
	 * @param string $file     Stored book.
	 * @param int    $position Position in reading order.
	 */
	public static function preview( string $file, int $position ): array {
		$result = Book_Archive::read(
			$file,
			static fn( Book_Archive $archive ): array => self::inspect_archive( $archive, array( $position ), '', false, false, false, true )
		);
		return $result['sample'][ $position ] ?? array();
	}

	/**
	 * A small copy of one picture of a stored book, named by the outline of the same file.
	 *
	 * @param string $file Stored book.
	 * @param string $path Book path of the picture.
	 * @param string $type Declared media type.
	 */
	public static function picture( string $file, string $path, string $type ): string {
		$result = Book_Archive::read(
			$file,
			static fn( Book_Archive $archive ): array => array( 'jpeg' => Sample_Image::jpeg( $archive->image( $path ), $type ) )
		);
		return $result['jpeg'];
	}

	public static function fixed_images( Book_Archive $archive ): array {
		return self::inspect_archive( $archive, array(), '', false, true );
	}

	private static function inspect_archive( Book_Archive $archive, array $positions = array(), string $mark = '', bool $cover_only = false, bool $watermark_edition = false, bool $measure = false, bool $preview = false, bool $stored = false ): array {
		$container = self::root( $archive->xml( 'META-INF/container.xml' ), self::OCF, 'container' );
		$roots     = self::children( self::one( $container, self::OCF, 'rootfiles' ), self::OCF, 'rootfile' );
		if ( 1 !== count( $roots ) || 'application/oebps-package+xml' !== $roots[0]->getAttribute( 'media-type' ) ) {
			throw new Epub_Error( 'unsupported_package' );
		}

		$path = Book_Archive::resolve( 'mimetype', $roots[0]->getAttribute( 'full-path' ) );
		$opf  = self::root( $archive->xml( $path ), self::OPF, 'package' );
		if ( ! in_array( $opf->getAttribute( 'version' ), array( '3.0', '2.0' ), true ) ) {
			throw new Epub_Error( 'unsupported_version' );
		}
		// The older version differs in its contents list and in how it names the cover. Everything
		// else about it is checked by the same rules.
		$older = '2.0' === $opf->getAttribute( 'version' );

		$metadata = self::one( $opf, self::OPF, 'metadata' );
		$layout   = self::layout( $metadata );
		if ( $older && 'reflowable' !== $layout ) {
			throw new Epub_Error( 'unsupported_layout' );
		}
		self::$style_bytes    = 0;
		self::$template_bytes = 0;
		self::$checked_styles = array();
		self::$references     = 0;
		$manifest             = self::manifest( $archive, $path, self::one( $opf, self::OPF, 'manifest' ), 'reflowable' === $layout, $older );
		if ( $older ) {
			$manifest = self::with_older_cover( $manifest, $metadata );
		}
		$files = array_column( $manifest, null, 'path' );
		if ( $older ) {
			self::check_guide( $opf, $path );
		}
		foreach ( self::nodes( $opf->ownerDocument ) as $node ) {
			// It would move every reference of the package somewhere else.
			if ( $node instanceof \DOMElement && $node->hasAttributeNS( 'http://www.w3.org/XML/1998/namespace', 'base' ) ) {
				throw new Epub_Error( 'invalid_manifest' );
			}
		}
		// The contents list of older readers and other files about the book are not otherwise read.
		$unread   = preg_grep( '~\AMETA-INF/.*\.xml\z~i', $archive->file_names() );
		$contents = array();
		foreach ( $manifest as $resource ) {
			if ( 'application/x-dtbncx+xml' !== $resource['type'] ) {
				continue;
			}
			if ( $older ) {
				// Readers of an EPUB 2 file follow it, so its links obey the rules for links in a page.
				Book_Archive::check_time();
				$list = $archive->xml( $resource['path'] );
				self::check_contents( $list, $resource['path'], $files );
				if ( $positions || $measure ) {
					$contents += ncx_titles( $list, $resource['path'] );
				}
				// Only the names are kept: a parsed file takes many times its size.
				unset( $list );
			} else {
				$unread[] = $resource['path'];
			}
		}
		foreach ( $unread as $file ) {
			Book_Archive::check_time();
			// Parsed like every other XML file of a book: well-formed and without declarations.
			if ( '' !== $archive->text( $file ) ) {
				$archive->xml( $file );
			}
		}
		$sheets = array();
		foreach ( $manifest as $resource ) {
			if ( in_array( $resource['type'], self::STYLE_TYPES, true ) ) {
				if ( 'text/css' === $resource['type'] ) {
					$css = $archive->text( $resource['path'] );
					self::check_styles( $css, $resource['path'], $files, true );
					// Kept for samples: reading a file twice counts it twice against the limit.
					if ( $positions && 'reflowable' === $layout ) {
						$sheets[ $resource['path'] ] = $css;
					}
				} else {
					self::$template_bytes += strlen( $archive->text( $resource['path'] ) );
					if ( self::$template_bytes > self::MAX_TEMPLATE_BYTES ) {
						self::reject_size( $resource['path'] );
					}
					self::check_template( $archive->xml( $resource['path'] ), $resource['path'], $files );
				}
			}
		}
		if ( $watermark_edition ) {
			$known = array_merge( array( 'mimetype', 'META-INF/container.xml', $path ), array_column( $manifest, 'path' ) );
			if ( 'pre-paginated' !== $layout || array_diff( $archive->file_names(), $known ) ) {
				throw new Epub_Error( 'unsupported_edition_watermark' );
			}
		}

		$spine = self::one( $opf, self::OPF, 'spine' );
		$items = self::children( $spine, self::OPF, 'itemref' );
		if ( ! $items ) {
			throw new Epub_Error( 'invalid_spine' );
		}

		$units = array();
		$seen  = array();
		foreach ( $items as $item ) {
			$id       = $item->getAttribute( 'idref' );
			$resource = $manifest[ $id ] ?? null;
			if ( ! $resource || 'application/xhtml+xml' !== $resource['type'] || isset( $seen[ $id ] ) ) {
				throw new Epub_Error( 'invalid_spine' );
			}
			if ( str_contains( $item->getAttribute( 'properties' ), 'rendition:layout-' ) ) {
				throw new Epub_Error( 'unsupported_layout' );
			}

			$seen[ $id ] = true;
			if ( 'no' !== $item->getAttribute( 'linear' ) ) {
				$units[] = $id;
			}
		}
		if ( ! $units ) {
			throw new Epub_Error( 'invalid_spine' );
		}
		if ( strlen( implode( $units ) ) > self::MAX_SPINE_BYTES ) {
			throw new Epub_Error( 'archive_limit' );
		}

		$selected = array();
		if ( $positions ) {
			if ( count( $positions ) > count( $units ) ) {
				throw new Epub_Error( 'invalid_selection' );
			}
			sort( $positions, SORT_NUMERIC );
			foreach ( $positions as $position ) {
				if ( ! is_int( $position ) || ! isset( $units[ $position - 1 ] ) ) {
					throw new Epub_Error( 'invalid_selection' );
				}
				$selected[ $units[ $position - 1 ] ] = $position;
			}
			if ( count( $selected ) !== count( $positions ) ) {
				throw new Epub_Error( 'invalid_selection' );
			}
		}

		$by_path = array_column( $manifest, null, 'path' );
		$images  = array();
		if ( $watermark_edition ) {
			foreach ( $by_path as $image_path => $resource ) {
				if ( in_array( $resource['type'], self::IMAGES, true ) ) {
					$images[ $image_path ] = $resource + array( 'viewport' => null );
				}
			}
		}

		// Books that are stored already stay usable: rules added later hold only for a file that is taken in.
		$taking_in = ! $stored && ! $positions && ! $cover_only && ! $watermark_edition && ! $measure && ! $preview;
		$sample    = array();
		$linear    = array_fill_keys( $units, true );
		// Marked pictures by path, how many the sample holds and their size.
		$made         = array();
		$figure_bytes = 0;
		$styles       = array();
		$order        = array_flip( $units );
		$sizes        = array();
		$names        = array();
		$pictured     = array();
		$excerpts     = array();
		$pages        = array();
		$usable       = array();
		$toc          = array();
		$parsed       = array();
		if ( 'reflowable' === $layout && ( $positions || $measure ) ) {
			foreach ( $manifest as $resource ) {
				if ( in_array( 'nav', $resource['properties'], true ) ) {
					// Kept for the loop below: reading a file twice counts it twice against the limit.
					$parsed[ $resource['path'] ] = $archive->xml( $resource['path'] );
					$toc                         = toc_titles( $parsed[ $resource['path'] ], $resource['path'] );
				}
			}
			$toc += $contents;
		}
		foreach ( $manifest as $id => $resource ) {
			if ( 'application/xhtml+xml' !== $resource['type'] ) {
				continue;
			}
			$fixed                   = 'pre-paginated' === $layout;
			list( $body, $viewport ) = self::inspect_page( $archive, $resource['path'], $by_path, $fixed && isset( $seen[ $id ] ), ! $fixed, $parsed[ $resource['path'] ] ?? null, $taking_in );
			if ( $watermark_edition && isset( $seen[ $id ] ) ) {
				$image    = $body->getElementsByTagNameNS( self::XHTML, 'img' )->item( 0 );
				$source   = Book_Archive::resolve( $resource['path'], $image->getAttribute( 'src' ) );
				$previous = $images[ $source ]['viewport'];
				if ( $previous && $previous[0] * $viewport[1] !== $viewport[0] * $previous[1] ) {
					throw new Epub_Error( 'unsupported_edition_watermark' );
				}
				$images[ $source ]['viewport'] = $viewport;
			}
			if ( $measure && ! $fixed && isset( $linear[ $id ] ) ) {
				list( $markup, $text ) = self::reading_content( $body );
				$position              = $order[ $id ] + 1;
				$sizes[ $position ]    = strlen( self::collapsed( $text ) );
				$names[ $position ]    = $toc[ $resource['path'] ] ?? first_heading( $markup );
				$excerpts[ $position ] = Book_Archive::clip( self::collapsed( str_replace( "\x02", '', $text ) ), 220 );
				// Told apart from an empty page, since a sample shows pictures without any text.
				if ( ! $sizes[ $position ] && self::has_picture( $archive, $body, $resource['path'], $by_path, $usable ) ) {
					$pictured[] = $position;
					foreach ( $body->getElementsByTagNameNS( self::XHTML, 'img' ) as $image ) {
						// Only a picture that made the section count as pictured can stand for it.
						$found = $image->hasAttribute( 'src' ) ? Book_Archive::resolve( $resource['path'], $image->getAttribute( 'src' ) ) : '';
						if ( ! empty( $usable[ $found ] ) ) {
							$pages[ $position ] = array( $found, $by_path[ $found ]['type'] );
							break;
						}
					}
				}
			}
			if ( $measure && $fixed && isset( $linear[ $id ] ) ) {
				$image = $body->getElementsByTagNameNS( self::XHTML, 'img' )->item( 0 );
				$found = $image ? Book_Archive::resolve( $resource['path'], $image->getAttribute( 'src' ) ) : '';
				if ( isset( $by_path[ $found ] ) ) {
					$pages[ $order[ $id ] + 1 ] = array( $found, $by_path[ $found ]['type'] );
				}
			}
			if ( ! $positions || ! isset( $linear[ $id ] ) ) {
				continue;
			}

			if ( ! $fixed ) {
				$figures               = array();
				$figure                = static function ( \DOMElement $image ) use ( $archive, $resource, $by_path, $mark, &$figures, &$made, &$figure_bytes ): string {
					return self::sample_figure( $image, $archive, $resource, $by_path, $mark, $figures, $made, $figure_bytes );
				};
				$emphasis              = isset( $selected[ $id ] ) ? self::emphasis( $body, $resource['path'], $sheets, $styles ) : array();
				list( $markup, $text ) = self::reading_content( $body, isset( $selected[ $id ] ) ? $figure : null, $emphasis );
				$text                  = self::collapsed( $text );
				// A selected page without text, such as a wrapped cover, is left out.
				// Markup that cannot be kept takes its pictures with it, and then nothing may be left.
				$html = null;
				if ( isset( $selected[ $id ] ) ) {
					// Emphasis from classes is marked, so that it can be left out where it takes too much room.
					$plain  = (string) preg_replace( '~\x02</?(?:em|strong)>~', '', $markup );
					$markup = str_replace( "\x02", '', $markup );
					foreach ( array_unique( array( $markup, $plain ) ) as $candidate ) {
						$html ??= strlen( $candidate ) <= self::MAX_UNIT_MARKUP ? closed_markup( trim( $candidate ) ) : null;
					}
				}
				if ( isset( $selected[ $id ] ) && ( '' !== $text || ( null !== $html && $figures ) ) ) {
					$unit = array( 'text' => $text );
					// Kept with the unit, so that it survives where the markup is too large to keep.
					$name = $toc[ $resource['path'] ] ?? first_heading( $markup );
					if ( '' !== $name ) {
						$unit['title'] = $name;
					}
					if ( null !== $html ) {
						$unit['html']   = $html;
						$unit['closed'] = true;
						if ( $figures ) {
							$unit['images'] = $figures;
						}
					}
					$sample[ $selected[ $id ] ] = $unit;
				}
			} elseif ( isset( $selected[ $id ] ) ) {
				$image                      = $body->getElementsByTagNameNS( self::XHTML, 'img' )->item( 0 );
				$source                     = Book_Archive::resolve( $resource['path'], $image->getAttribute( 'src' ) );
				$sample[ $selected[ $id ] ] = array(
					'jpeg' => Sample_Image::make( $archive->image( $source ), $by_path[ $source ]['type'], $mark, $viewport ),
					'alt'  => Book_Archive::clip( $image->getAttribute( 'alt' ), 1000 ),
				);
			}
		}

		if ( $watermark_edition ) {
			return $images;
		}
		if ( $measure ) {
			ksort( $sizes );
			ksort( $names );
			sort( $pictured );
			return array(
				'sizes'    => $sizes,
				'names'    => $names,
				'pictured' => $pictured,
				'excerpts' => $excerpts,
				'pages'    => $pages,
			);
		}

		if ( $positions ) {
			if ( ! $sample && ! $preview ) {
				throw new Epub_Error( 'empty_sample' );
			}
			ksort( $sample, SORT_NUMERIC );
			return array( 'sample' => $sample );
		}

		$cover = array_filter( $manifest, static fn( array $resource ): bool => in_array( 'cover-image', $resource['properties'], true ) );
		if ( $cover_only ) {
			$item = reset( $cover );
			if ( ! $item ) {
				throw new Epub_Error( 'cover_missing' );
			}
			return array( 'jpeg' => Sample_Image::jpeg( $archive->image( $item['path'] ), $item['type'] ) );
		}

		return array(
			'profile'  => 'pre-paginated' === $layout ? 'fixed-layout' : 'reflowable',
			'title'    => self::metadata( $metadata, 'title' )[0] ?? null,
			'authors'  => self::authors( $metadata ),
			'language' => self::metadata( $metadata, 'language' )[0] ?? null,
			'cover'    => (bool) $cover,
			'spine'    => $units,
		);
	}

	/**
	 * Text of a section as a sample counts it.
	 *
	 * @param string $text Plain text of the section.
	 */
	private static function collapsed( string $text ): string {
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	private static function manifest( Book_Archive $archive, string $path, \DOMElement $node, bool $reflowable, bool $older ): array {
		$types     = $reflowable ? array( ...self::TYPES, 'image/gif', ...self::STYLE_TYPES, ...self::FONT_TYPES ) : self::TYPES;
		$refused   = $reflowable ? array( 'scripted', 'remote-resources', 'mathml' ) : array( 'scripted', 'remote-resources', 'svg', 'mathml' );
		$resources = array();
		$paths     = array();
		$covers    = 0;
		$navs      = 0;
		foreach ( self::children( $node, self::OPF, 'item' ) as $item ) {
			$id         = $item->getAttribute( 'id' );
			$type       = $item->getAttribute( 'media-type' );
			$target     = Book_Archive::resolve( $path, $item->getAttribute( 'href' ) );
			$properties = preg_split( '/\s+/', trim( $item->getAttribute( 'properties' ) ), -1, PREG_SPLIT_NO_EMPTY );
			if ( '' === $id || strlen( $id ) > self::MAX_ID_BYTES || isset( $resources[ $id ] ) || isset( $paths[ $target ] ) || ! $archive->has_file( $target ) ) {
				throw new Epub_Error( 'invalid_manifest' );
			}
			// A reader may decide by the file name how to read a file, so name and type must agree.
			$extension = strtolower( pathinfo( $target, PATHINFO_EXTENSION ) );
			$expected  = self::EXTENSIONS[ $type ] ?? null;
			$misnamed  = $expected ? ! in_array( $extension, $expected, true ) : in_array( $extension, array( 'xhtml', 'html', 'htm', 'xht', 'xml', 'css', 'xpgt', 'svg', 'svgz' ), true );
			// An image page may name its one fill rule in a file, under the same terms as in the page.
			$fill = ! $reflowable && 'text/css' === $type && self::FIXED_IMAGE_CSS === preg_replace( '/\s+/', '', $archive->text( $target ) );
			if ( ! $reflowable && ! $fill && in_array( $type, array( ...self::STYLE_TYPES, ...self::FONT_TYPES ), true ) ) {
				throw new Epub_Error( 'unsupported_fixed_styles' );
			}
			if ( ( ! $fill && ! in_array( $type, $types, true ) ) || array_intersect( $properties, $refused ) || ( $misnamed && 'image/svg+xml' !== $type ) ) {
				throw new Epub_Error( 'unsupported_resource' );
			}
			if ( in_array( 'cover-image', $properties, true ) && ( ++$covers > 1 || ! in_array( $type, self::IMAGES, true ) ) ) {
				throw new Epub_Error( 'invalid_cover' );
			}
			if ( in_array( 'nav', $properties, true ) && ( ++$navs > 1 || 'application/xhtml+xml' !== $type ) ) {
				throw new Epub_Error( 'invalid_navigation' );
			}
			$resources[ $id ] = array(
				'path'       => $target,
				'type'       => $type,
				'properties' => $properties,
			);
			$paths[ $target ] = true;
		}
		// An EPUB 2 file has its contents list in a file of its own kind.
		if ( 1 !== $navs && ! ( $older && in_array( 'application/x-dtbncx+xml', array_column( $resources, 'type' ), true ) ) ) {
			throw new Epub_Error( 'invalid_navigation' );
		}

		return $resources;
	}

	/**
	 * Marks the cover that an EPUB 2 file names in its metadata, as EPUB 3 does in the manifest.
	 * A name that leads to no picture is left alone: the book then has no cover.
	 *
	 * @param array       $manifest Resources of the book, by id.
	 * @param \DOMElement $metadata Metadata of the package.
	 */
	private static function with_older_cover( array $manifest, \DOMElement $metadata ): array {
		if ( array_filter( $manifest, static fn( array $item ): bool => in_array( 'cover-image', $item['properties'], true ) ) ) {
			return $manifest;
		}
		foreach ( self::children( $metadata, self::OPF, 'meta' ) as $meta ) {
			$id = $meta->getAttribute( 'content' );
			if ( 'cover' === $meta->getAttribute( 'name' ) && in_array( $manifest[ $id ]['type'] ?? '', self::IMAGES, true ) ) {
				$manifest[ $id ]['properties'][] = 'cover-image';
				break;
			}
		}
		return $manifest;
	}

	/**
	 * Checks the contents list of an EPUB 2 file: it leads to pages of the book and nowhere else.
	 *
	 * @param \DOMDocument $document Contents list.
	 * @param string       $path     Its book path.
	 * @param array        $files    Resources of the book, by path.
	 * @throws Epub_Error When it is no contents list or leads elsewhere.
	 */
	private static function check_contents( \DOMDocument $document, string $path, array $files ): void {
		self::root( $document, self::NCX, 'ncx' );
		foreach ( self::nodes( $document ) as $node ) {
			Book_Archive::check_time();
			// Neither styles nor markup of another kind belongs in it.
			if ( ( $node instanceof \DOMProcessingInstruction && 'xml-stylesheet' === $node->target )
				|| ( $node instanceof \DOMElement && self::NCX !== $node->namespaceURI ) ) {
				throw new Epub_Error( 'unsupported_markup' );
			}
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$content = 'content' === $node->localName;
			foreach ( $node->attributes as $attribute ) {
				$name = strtolower( $attribute->localName );
				if ( 'style' === $name || str_starts_with( $name, 'on' ) ) {
					throw new Epub_Error( 'unsupported_markup' );
				}
				if ( $content && 'src' === $attribute->nodeName ) {
					self::validate_page_reference( $path, 'a', 'href', $attribute->value, $files, false, false );
				} elseif ( in_array( $name, array( 'src', 'href', 'base' ), true ) ) {
					// Pictures and sound in a contents list, or another place to start from.
					throw new Epub_Error( 'unsupported_reference' );
				}
			}
		}
	}

	/**
	 * Checks the list of important pages that an EPUB 2 package can hold: no address outside the book.
	 *
	 * @param \DOMElement $opf  Package.
	 * @param string      $path Its book path.
	 * @throws Epub_Error When an entry leads out of the book.
	 */
	private static function check_guide( \DOMElement $opf, string $path ): void {
		foreach ( array( 'reference', 'site' ) as $name ) {
			foreach ( $opf->getElementsByTagNameNS( self::OPF, $name ) as $entry ) {
				$target = explode( '#', $entry->getAttribute( 'href' ), 2 )[0];
				if ( '' !== $target ) {
					Book_Archive::resolve( $path, $target );
				}
			}
		}
	}

	private static function layout( \DOMElement $metadata ): string {
		$layouts = array();
		foreach ( self::children( $metadata, self::OPF, 'meta' ) as $meta ) {
			if ( 'rendition:layout' === $meta->getAttribute( 'property' ) && ! $meta->hasAttribute( 'refines' ) ) {
				$layouts[] = trim( $meta->textContent );
			}
		}

		$layout = $layouts[0] ?? 'reflowable';
		if ( count( $layouts ) > 1 || ! in_array( $layout, array( 'reflowable', 'pre-paginated' ), true ) ) {
			throw new Epub_Error( 'unsupported_layout' );
		}

		return $layout;
	}

	/**
	 * Whether an element of a fixed layout page is nothing but the link to its fill rule. The file
	 * it names passed the manifest, where only that rule is accepted.
	 *
	 * @param \DOMElement $element   Element of the head.
	 * @param string      $path      Book path of the page.
	 * @param array       $resources Manifest entries by path.
	 */
	private static function is_fill_link( \DOMElement $element, string $path, array $resources ): bool {
		if ( self::XHTML !== $element->namespaceURI || 'link' !== $element->localName || 'stylesheet' !== $element->getAttribute( 'rel' ) ) {
			return false;
		}
		foreach ( $element->attributes as $attribute ) {
			if ( ! in_array( $attribute->nodeName, array( 'rel', 'type', 'href' ), true ) ) {
				return false;
			}
		}
		return 'text/css' === ( $resources[ Book_Archive::resolve( $path, $element->getAttribute( 'href' ) ) ]['type'] ?? '' );
	}

	/**
	 * The classes of a page that stand for italics or bold. Only rules of the form `.name` or
	 * `element.name` outside any condition count; everything else of the styles stays unread.
	 *
	 * @param \DOMElement $body   Body of the page.
	 * @param string      $path   Book path of the page.
	 * @param array       $sheets Text of the stylesheets of the book, by path.
	 * @param array       $parsed Rules of the stylesheets read so far, by path.
	 * @return array By selector and tag: whether important, whether it names the element, order, on.
	 */
	private static function emphasis( \DOMElement $body, string $path, array $sheets, array &$parsed ): array {
		$rules   = array();
		$sources = 0;
		$order   = 0;
		foreach ( $body->ownerDocument->getElementsByTagNameNS( self::XHTML, '*' ) as $element ) {
			Book_Archive::check_time();
			$link = 'link' === $element->localName && 'stylesheet' === strtolower( $element->getAttribute( 'rel' ) );
			if ( ( ! $link && 'style' !== $element->localName ) || ! in_array( strtolower( trim( $element->getAttribute( 'media' ) ) ), array( '', 'all', 'screen' ), true ) ) {
				continue;
			}
			// Real pages name a few stylesheets.
			if ( ++$sources > 20 ) {
				break;
			}
			if ( $link ) {
				$file = Book_Archive::resolve( $path, $element->getAttribute( 'href' ) );
				if ( ! isset( $sheets[ $file ] ) ) {
					continue;
				}
				$parsed[ $file ] ??= self::emphasis_rules( $sheets[ $file ] );
				$sheet             = $parsed[ $file ];
			} else {
				$sheet = self::emphasis_rules( $element->textContent );
			}
			foreach ( $sheet as list( $selector, $tag, $important, $on ) ) {
				if ( $important >= ( $rules[ $selector ][ $tag ][0] ?? 0 ) && ( isset( $rules[ $selector ] ) || count( $rules ) < 2000 ) ) {
					$rules[ $selector ][ $tag ] = array( $important, '.' === $selector[0] ? 0 : 1, ++$order, $on );
				}
			}
		}
		return $rules;
	}

	/**
	 * Reads the simple rules about italics and bold from one stylesheet, in one pass.
	 *
	 * @param string $css Style text.
	 * @return array Selector, tag, whether important and whether on, in the order of the text.
	 */
	private static function emphasis_rules( string $css ): array {
		if ( str_starts_with( $css, "\xEF\xBB\xBF" ) ) {
			$css = substr( $css, 3 );
		}
		// Braces and commas inside comments and strings mean nothing.
		$css    = preg_replace( '~/\*.*?(?:\*/|\z)|"(?:[^"\\\\\n]++|\\\\.)*+"?|\'(?:[^\'\\\\\n]++|\\\\.)*+\'?~s', ' ', $css ) ?? '';
		$length = strlen( $css );
		$found  = array();
		$depth  = 0;
		$names  = '';
		$body   = '';
		for ( $at = 0; $at < $length; ++$at ) {
			Book_Archive::check_time();
			// More simple rules than a book has use for.
			if ( isset( $found[3999] ) ) {
				break;
			}
			$run   = strcspn( $css, '{}', $at );
			$piece = substr( $css, $at, $run );
			$at   += $run;
			$brace = $css[ $at ] ?? '';
			if ( 0 === $depth ) {
				// Statements such as @import end with a semicolon before the next rule.
				$start = strrpos( $piece, ';' );
				$names = false === $start ? $piece : substr( $piece, $start + 1 );
			} elseif ( 1 === $depth ) {
				$body = $piece;
			}
			if ( '{' === $brace ) {
				++$depth;
				continue;
			}
			if ( '}' !== $brace ) {
				break;
			}
			// Lists with a condition, such as :not(), are left out as a whole.
			if ( 1 === $depth && strlen( $names ) <= 1000 && strlen( $body ) <= 4000 && false === strpbrk( $names, '([' ) ) {
				$set = array();
				foreach ( self::EMPHASIS as $tag => $pattern ) {
					if ( preg_match_all( $pattern, $body, $values, PREG_SET_ORDER ) ) {
						$important   = array_values( array_filter( $values, static fn( array $value ): bool => isset( $value[2] ) ) );
						$value       = $important ? end( $important ) : end( $values );
						$set[ $tag ] = array( $important ? 1 : 0, ! preg_match( '~\A(?:normal|[1-5]00)\z~i', $value[1] ) );
					}
				}
				foreach ( $set ? explode( ',', $names ) : array() as $name ) {
					if ( preg_match( '~\A\s*+([a-zA-Z][a-zA-Z0-9]*+)?+\.(-?[_a-zA-Z\x80-\xff][_a-zA-Z0-9\x80-\xff-]*+)\s*+\z~', $name, $parts ) ) {
						foreach ( $set as $tag => list( $weight, $on ) ) {
							$found[] = array( strtolower( $parts[1] ) . '.' . $parts[2], $tag, $weight, $on );
						}
					}
				}
			}
			$depth = max( 0, $depth - 1 );
		}
		return $found;
	}

	/**
	 * Italics and bold inside an element: what its classes say, else what holds around it.
	 *
	 * @param \DOMElement $element  Element of a page.
	 * @param array       $emphasis Rules from emphasis().
	 * @param bool[]      $around   What holds around the element, by tag.
	 * @return bool[]
	 */
	private static function emphasis_state( \DOMElement $element, array $emphasis, array $around ): array {
		if ( ! $emphasis || ! $element->hasAttribute( 'class' ) ) {
			return $around;
		}
		$classes = array_slice( preg_split( '/\s+/', $element->getAttribute( 'class' ), 21, PREG_SPLIT_NO_EMPTY ), 0, 20 );
		$best    = array();
		foreach ( array( '', $element->localName ) as $prefix ) {
			foreach ( $classes as $name ) {
				foreach ( $emphasis[ "$prefix.$name" ] ?? array() as $tag => $rule ) {
					if ( ! isset( $best[ $tag ] ) || $rule > $best[ $tag ] ) {
						$best[ $tag ] = $rule;
					}
				}
			}
		}
		foreach ( $best as $tag => $rule ) {
			$around[ $tag ] = $rule[3];
		}
		return $around;
	}

	/**
	 * Add one picture while the text sample has room, stopping before reading later images.
	 *
	 * @param \DOMElement  $image        Picture element.
	 * @param Book_Archive $archive      Open book.
	 * @param array        $section      Current section.
	 * @param array        $by_path      Manifest resources.
	 * @param string       $mark         Visible sample mark.
	 * @param array        $figures      Pictures in this section.
	 * @param array        $made         Encoded pictures already made.
	 * @param int          $figure_bytes Combined encoded picture bytes.
	 */
	private static function sample_figure( \DOMElement $image, Book_Archive $archive, array $section, array $by_path, string $mark, array &$figures, array &$made, int &$figure_bytes ): string {
		Book_Archive::check_time();
		if ( $figure_bytes >= self::MAX_FIGURE_BYTES || ! $image->hasAttribute( 'src' ) ) {
			return '';
		}
		$source = Book_Archive::resolve( $section['path'], $image->getAttribute( 'src' ) );
		// A picture that is used again is not read and marked again.
		if ( ! array_key_exists( $source, $made ) ) {
			$made[ $source ] = self::figure( $archive, $source, $by_path[ $source ]['type'] ?? '', $mark );
		}
		if ( null === $made[ $source ] ) {
			return '';
		}
		if ( $figure_bytes + strlen( $made[ $source ] ) > self::MAX_FIGURE_BYTES ) {
			unset( $made[ $source ] );
			$figure_bytes = self::MAX_FIGURE_BYTES;
			return '';
		}
		$figure_bytes += strlen( $made[ $source ] );
		$figures[]     = array(
			'jpeg' => $made[ $source ],
			'alt'  => Book_Archive::clip( $image->getAttribute( 'alt' ), 1000 ),
		);
		// XML cannot contain this control character, so book text cannot forge a placeholder.
		return "\x01" . ( count( $figures ) - 1 ) . "\x01";
	}

	/**
	 * A marked copy of one picture, or nothing when it cannot be published safely.
	 *
	 * @param Book_Archive $archive Book.
	 * @param string       $path    Book path of the picture.
	 * @param string       $type    Declared media type.
	 * @param string       $mark    Text burned into the copy.
	 */
	private static function figure( Book_Archive $archive, string $path, string $type, string $mark ): ?string {
		if ( ! in_array( $type, self::IMAGES, true ) ) {
			return null;
		}
		try {
			$bytes = $archive->image( $path );
			if ( min( Sample_Image::dimensions( $bytes, $type ) ) < self::MIN_FIGURE_SIDE ) {
				return null;
			}
			$picture = Sample_Image::make( $bytes, $type, $mark );
		} catch ( Epub_Error ) {
			return null;
		}
		// The reader serves pictures up to 400,000 bytes.
		return strlen( $picture ) <= 533332 ? $picture : null;
	}

	/**
	 * Rebuild the readable content from an allowlist: no attributes, links or styling.
	 *
	 * @param \DOMElement $element Element whose content is read.
	 * @param ?\Closure   $figure  Turns a picture into a placeholder, or null to leave pictures out.
	 * @param array       $emphasis Rules from emphasis().
	 * @return array{string, string} Escaped markup and plain text.
	 */
	private static function reading_content( \DOMElement $element, ?\Closure $figure = null, array $emphasis = array() ): array {
		$markup   = '';
		$text     = '';
		$shown    = array();
		$next     = 1;
		$pictures = array();
		self::visible( $element, $shown, $figure, $pictures );
		self::walk(
			$element,
			$shown,
			$next,
			true,
			static function ( string $tags, string $words ) use ( &$markup, &$text ): void {
				$markup .= $tags;
				$text   .= $words;
			},
			$pictures,
			$emphasis,
			self::emphasis_state( $element, $emphasis, array() )
		);
		return array( $markup, $text );
	}

	/**
	 * Whether a sample reads an element and its content.
	 *
	 * @param \DOMNode $node Node.
	 */
	private static function is_read( \DOMNode $node ): bool {
		if ( ! $node instanceof \DOMElement || self::XHTML !== $node->namespaceURI ) {
			return false;
		}
		$name = $node->localName;
		return 'nav' !== $name && 'style' !== $name && 'template' !== $name && ! $node->hasAttribute( 'hidden' );
	}

	/**
	 * Whether a sample may show an element as a picture.
	 *
	 * @param \DOMNode $node Node.
	 */
	private static function is_picture( \DOMNode $node ): bool {
		return null === $node->firstChild && self::is_read( $node ) && 'img' === $node->localName;
	}

	/**
	 * Notes for each element with content, in reading order, whether it holds visible text or a
	 * picture, and collects the placeholders of the pictures.
	 *
	 * @param \DOMElement $element  Element.
	 * @param bool[]      $shown    Collected answers.
	 * @param ?\Closure   $figure   Turns a picture into a placeholder.
	 * @param string[]    $pictures Collected placeholders, one for each picture.
	 */
	private static function visible( \DOMElement $element, array &$shown, ?\Closure $figure = null, array &$pictures = array() ): bool {
		$index           = count( $shown );
		$shown[ $index ] = false;
		$found           = false;
		for ( $child = $element->firstChild; $child; $child = $child->nextSibling ) {
			Book_Archive::check_time();
			if ( $child instanceof \DOMText ) {
				$found = $found || '' !== trim( $child->nodeValue );
			} elseif ( $figure && self::is_picture( $child ) ) {
				$placeholder = $figure( $child );
				$pictures[]  = $placeholder;
				$found       = $found || '' !== $placeholder;
			} elseif ( null !== $child->firstChild && self::is_read( $child ) && 'br' !== $child->localName && 'hr' !== $child->localName ) {
				$found = self::visible( $child, $shown, $figure, $pictures ) || $found;
			}
		}
		$shown[ $index ] = $found;
		return $found;
	}

	/**
	 * Hands each piece of an element to the caller once, in reading order.
	 *
	 * @param \DOMElement $element  Element whose content is read.
	 * @param bool[]      $shown    Answers of visible().
	 * @param int         $next     Index of the next element in the answers.
	 * @param bool        $keep     Whether markup is wanted here.
	 * @param \Closure    $write    Takes markup and plain text.
	 * @param string[]    $pictures Placeholders of visible(), taken from the front.
	 * @param array       $emphasis Rules from emphasis().
	 * @param bool[]      $on       Which emphasis holds here, by tag.
	 */
	private static function walk( \DOMElement $element, array $shown, int &$next, bool $keep, \Closure $write, array &$pictures = array(), array $emphasis = array(), array $on = array() ): void {
		for ( $child = $element->firstChild; $child; $child = $child->nextSibling ) {
			Book_Archive::check_time();
			if ( $child instanceof \DOMText ) {
				$piece = $keep ? htmlspecialchars( $child->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) : '';
				// Around text only, so that no added tag can end up across other elements.
				if ( '' !== trim( $piece ) ) {
					foreach ( array( 'strong', 'em' ) as $emphasized ) {
						if ( ! empty( $on[ $emphasized ] ) ) {
							$piece = "\x02<$emphasized>$piece\x02</$emphasized>";
						}
					}
				}
				$write( $piece, $child->nodeValue );
				continue;
			}
			if ( ! self::is_read( $child ) ) {
				continue;
			}
			// Both passes meet the pictures in the same order.
			if ( $pictures && self::is_picture( $child ) ) {
				$placeholder = array_shift( $pictures );
				$write( $keep ? $placeholder : '', '' );
				continue;
			}
			$name = $child->localName;
			$tag  = self::HEADINGS[ $name ] ?? ( in_array( $name, self::CONTAINERS, true ) ? 'div' : ( in_array( $name, self::SAMPLE_TAGS, true ) ? $name : null ) );
			if ( 'br' === $name || 'hr' === $name ) {
				$write( $keep ? "<$tag>" : '', ' ' );
				continue;
			}
			// An element without visible text is left out, apart from table cells.
			$empty = null === $child->firstChild;
			$index = $empty ? 0 : $next++;
			$kept  = $keep && ( null === $tag || ( ! $empty && $shown[ $index ] ) || 'tr' === $tag || 'th' === $tag || 'td' === $tag );
			$edge  = null === $tag || in_array( $tag, self::INLINE_TAGS, true ) ? '' : ' ';
			if ( null !== $tag ) {
				$write( $kept ? "<$tag>" : '', $edge );
			}
			if ( ! $empty ) {
				self::walk( $child, $shown, $next, $kept, $write, $pictures, $emphasis, self::emphasis_state( $child, $emphasis, $on ) );
			}
			if ( null !== $tag ) {
				$write( $kept ? "</$tag>" : '', $edge );
			}
		}
	}

	private static function inspect_page( Book_Archive $archive, string $path, array $resources, bool $fixed, bool $reflowable, ?\DOMDocument $document = null, bool $strict = true ): array {
		$html = self::root( $document ?? $archive->xml( $path ), self::XHTML, 'html' );
		$head = self::one( $html, self::XHTML, 'head' );
		$body = self::one( $html, self::XHTML, 'body' );
		$seen = self::$references;

		foreach ( self::nodes( $html->ownerDocument ) as $node ) {
			Book_Archive::check_time();
			if ( $node instanceof \DOMProcessingInstruction && 'xml-stylesheet' === $node->target ) {
				throw new Epub_Error( 'unsupported_markup' );
			}
			// An HTML reader ends an instruction at its first ">", and a short comment at once.
			if ( $strict && ( ( $node instanceof \DOMProcessingInstruction && str_contains( $node->data, '<' ) )
				|| ( $node instanceof \DOMComment && 0 !== preg_match( '~\A-?>|\A(?=.*</(?:style|title)).*<(?:svg|math)~is', $node->data ) )
				|| ( $node instanceof \DOMCdataSection && 0 !== preg_match( '~<(?:svg|math)~i', $node->data ) ) ) ) {
				self::refuse_markup( $path, 'comment' );
			}
		}

		foreach ( $html->ownerDocument->getElementsByTagName( '*' ) as $element ) {
			Book_Archive::check_time();
			// A browser reads only the text of a style element, so nothing else may hide in it.
			$comments = array();
			if ( 'style' === $element->localName ) {
				foreach ( $element->childNodes as $child ) {
					if ( $child instanceof \DOMComment ) {
						$comments[] = $child->data;
					} elseif ( ! $child instanceof \DOMText ) {
						throw new Epub_Error( 'unsupported_markup' );
					}
				}
			}
			if ( $strict ) {
				self::check_spelling( $element, $head, $path );
			}
			// This static fill rule is recognized but never rendered or copied to a derivative.
			$fill_style = $fixed && 'style' === $element->localName && $element->parentNode === $head
				&& 0 === $element->attributes->length
				&& self::FIXED_IMAGE_CSS === preg_replace( '/\s+/', '', $element->textContent );
			if ( $fill_style || ( ! $reflowable && $element->parentNode === $head && self::is_fill_link( $element, $path, $resources ) ) ) {
				continue;
			}
			$svg = $reflowable && 'http://www.w3.org/2000/svg' === $element->namespaceURI && in_array( $element->localName, self::SVG_ELEMENTS, true );
			if ( ! $svg && ( self::XHTML !== $element->namespaceURI || in_array( $element->localName, array( 'script', 'iframe', 'object', 'embed', 'audio', 'video', 'source', 'form', 'base', 'input' ), true )
				|| ( ! $reflowable && in_array( $element->localName, array( 'style', 'link' ), true ) )
				|| ( $element->hasAttribute( 'http-equiv' ) && ! ( $reflowable && self::is_encoding_declaration( $element->getAttribute( 'http-equiv' ), $element->getAttribute( 'content' ) ) ) ) ) ) {
				self::refuse_markup( $path, 'element', $element->nodeName );
			}
			$stylesheet = ! $svg && 'link' === $element->localName;
			if ( $stylesheet ) {
				foreach ( $element->attributes as $attribute ) {
					// A charset would make a reader see other characters than the check did.
					if ( ! in_array( $attribute->nodeName, array( 'rel', 'type', 'href', 'media' ), true ) ) {
						throw new Epub_Error( 'unsupported_markup' );
					}
				}
				if ( 'stylesheet' !== $element->getAttribute( 'rel' ) ) {
					throw new Epub_Error( 'unsupported_markup' );
				}
				$target = Book_Archive::resolve( $path, $element->getAttribute( 'href' ) );
				if ( ! in_array( $resources[ $target ]['type'] ?? null, self::STYLE_TYPES, true ) ) {
					throw new Epub_Error( 'unsupported_reference' );
				}
				// A browser ignores a template only if the link names its type.
				if ( 'text/css' !== $resources[ $target ]['type'] && $element->getAttribute( 'type' ) !== $resources[ $target ]['type'] ) {
					throw new Epub_Error( 'unsupported_reference' );
				}
			}
			if ( $reflowable && 'style' === $element->localName ) {
				// A reader that treats the page as HTML also reads what XML calls a comment.
				foreach ( array( $element->textContent, ...$comments ) as $css ) {
					self::check_styles( $css, $path, $resources );
				}
			}
			foreach ( $element->attributes as $attribute ) {
				$name = strtolower( $attribute->localName );
				// Only these attributes are read as CSS.
				if ( $reflowable && ( 'style' === $name || ( $svg && in_array( $name, self::PAINT, true ) ) ) ) {
					self::check_styles( $attribute->value, $path, $resources );
				}
				if ( in_array( $name, array( 'srcset', 'base', 'background', 'action', 'formaction', 'ping', 'poster', 'data' ), true )
					|| ( 'style' === $name && ! $reflowable ) || str_starts_with( $name, 'on' ) ) {
					self::refuse_markup( $path, 'attribute', $attribute->nodeName );
				}
				if ( ! $stylesheet && in_array( $name, array( 'src', 'href' ), true ) ) {
					self::validate_page_reference( $path, $element->localName, $name, $attribute->value, $resources, $reflowable, $svg );
				}
			}
		}
		if ( $strict ) {
			// The same links again, so they do not count twice against the limit.
			$counted          = self::$references;
			self::$references = $seen;
			self::check_as_html( $archive->source( $path ), $path, $resources, $reflowable );
			self::$references = $counted;
		}
		if ( ! $fixed ) {
			return array( $body, null );
		}

		$viewports = array_filter(
			self::children( $head, self::XHTML, 'meta' ),
			static fn( \DOMElement $meta ): bool => 'viewport' === $meta->getAttribute( 'name' )
		);
		$viewport  = reset( $viewports );
		$images    = $body->getElementsByTagNameNS( self::XHTML, 'img' );
		if ( 1 !== count( $viewports ) || ! preg_match( '/^width\s*=\s*([1-9]\d{0,4})\s*,\s*height\s*=\s*([1-9]\d{0,4})$/D', trim( $viewport->getAttribute( 'content' ) ), $dimensions )
			|| 1 !== $images->length || ! $images->item( 0 )->hasAttribute( 'src' ) || '' !== trim( $body->textContent ) ) {
			throw new Epub_Error( 'unsupported_fixed_page' );
		}

		return array( $body, array( (int) $dimensions[1], (int) $dimensions[2] ) );
	}

	/**
	 * Refuses a page and says what to change in it.
	 *
	 * @param string $path    Book path of the page.
	 * @param string $cause   Kind of thing that is refused.
	 * @param string $subject Its name.
	 * @throws Epub_Error Always.
	 */
	private static function refuse_markup( string $path, string $cause, string $subject = '' ): never {
		// Shown only through esc_html().
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new Epub_Error( 'unsupported_markup', $path, $cause, Book_Archive::clip( $subject, 80 ) );
	}

	/**
	 * HTML ignores the case of names and the namespace, so only the spelling and place that the
	 * checks here read are allowed.
	 *
	 * @param \DOMElement $element Element of a page.
	 * @param \DOMElement $head    Head of the page.
	 * @param string      $path    Book path of the page.
	 * @throws Epub_Error When an HTML reader could read it otherwise.
	 */
	private static function check_spelling( \DOMElement $element, \DOMElement $head, string $path ): void {
		$svg    = 'http://www.w3.org/2000/svg';
		$name   = $element->localName;
		$parent = $element->parentNode;
		if ( self::XHTML === $element->namespaceURI ) {
			// An HTML reader leaves a drawing at markup of the page, and reads some elements as text.
			$refused = strtolower( $name ) !== $name || 'svg' === $name || self::inside_drawing( $element )
				|| in_array( $name, array( 'noembed', 'noframes', 'textarea' ), true )
				|| ( 'title' === $name && $parent !== $head )
				|| ( 'col' === $name && ! in_array( $parent->localName, array( 'colgroup', 'table' ), true ) );
		} else {
			$refused = $svg === $element->namespaceURI && ( ( 'svg' !== $name && $svg !== $parent->namespaceURI )
				|| ( in_array( $name, array( 'title', 'desc' ), true ) && $element->firstElementChild ) );
		}
		if ( $refused ) {
			self::refuse_markup( $path, 'element', $element->nodeName );
		}
		foreach ( $element->attributes as $attribute ) {
			if ( 0 === strcasecmp( $attribute->nodeName, 'http-equiv' ) && 'http-equiv' !== $attribute->nodeName ) {
				self::refuse_markup( $path, 'attribute', $attribute->nodeName );
			}
			// A reader that takes the page for HTML would switch to the encoding named here.
			if ( 'meta' === $name && 0 === strcasecmp( $attribute->localName, 'charset' ) && 0 !== strcasecmp( trim( $attribute->value ), 'utf-8' ) ) {
				self::refuse_markup( $path, 'attribute', $attribute->nodeName );
			}
		}
	}

	/**
	 * Whether an element lies inside an SVG drawing.
	 *
	 * @param \DOMElement $element Element.
	 */
	private static function inside_drawing( \DOMElement $element ): bool {
		for ( $parent = $element->parentNode; $parent instanceof \DOMElement; $parent = $parent->parentNode ) {
			if ( 'http://www.w3.org/2000/svg' === $parent->namespaceURI ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Some readers take a page for HTML. Reads it that way, with WordPress' HTML tokenizer, and
	 * applies the rules of the page to what such a reader would find.
	 *
	 * @param string $source    Page as it is in the book.
	 * @param string $path      Book path of the page.
	 * @param array  $resources Files of the book, keyed by path.
	 * @param bool   $reflowable Whether the book is reflowable.
	 * @throws Epub_Error When the page holds something that is not allowed in that reading.
	 */
	private static function check_as_html( string $source, string $path, array $resources, bool $reflowable ): void {
		// A style that closes itself takes the rest of an HTML page as its text.
		if ( 0 !== preg_match( '~<style(?=[\s/>])(?:"[^"]*+"|\'[^\']*+\'|[^>"\'/]|/(?!>))*+/>~i', $source ) ) {
			self::refuse_markup( $path, 'empty_style' );
		}
		$depth    = 0;
		$template = 0;
		$tags     = new \WP_HTML_Tag_Processor( $source );
		while ( $tags->next_token() ) {
			Book_Archive::check_time();
			if ( '#tag' !== $tags->get_token_type() ) {
				continue;
			}
			$tag = strtolower( (string) $tags->get_tag() );
			// An HTML reader leaves a drawing at markup of the page, also at an end tag.
			if ( $depth && ! str_contains( $tag, ':' ) && ! in_array( $tag, array_map( 'strtolower', self::SVG_ELEMENTS ), true ) && 'a' !== $tag ) {
				self::refuse_markup( $path, 'element', $tag );
			}
			if ( 'template' === $tag ) {
				$template = max( 0, $template + ( $tags->is_tag_closer() ? -1 : 1 ) );
			}
			// A <col> in a template makes an HTML reader skip tags this reading takes as text.
			if ( $template && 'col' === $tag ) {
				self::refuse_markup( $path, 'element', $tag );
			}
			if ( $tags->is_tag_closer() ) {
				if ( 'svg' === $tag && $depth && ! --$depth ) {
					$tags->change_parsing_namespace( 'html' );
				}
				continue;
			}
			$svg = $depth > 0 || 'svg' === $tag;
			if ( 'svg' === $tag && ! $tags->has_self_closing_flag() ) {
				++$depth;
				$tags->change_parsing_namespace( 'svg' );
			}
			// HTML reads <image> as a picture; its reference is checked like the one of a drawing.
			self::check_html_tag( $tags, $tag, $svg || 'image' === $tag, $path, $resources, $reflowable );
		}
	}

	/**
	 * Checks one start tag of a page as an HTML reader sees it.
	 *
	 * @param \WP_HTML_Tag_Processor $tags Tokenizer at the tag.
	 * @param string                 $tag  Name in lower case.
	 * @param bool                   $svg  Whether the tag is part of a drawing.
	 * @param string                 $path Book path of the page.
	 * @param array                  $resources Files of the book, keyed by path.
	 * @param bool                   $reflowable Whether the book is reflowable.
	 * @throws Epub_Error When the tag is not allowed.
	 */
	private static function check_html_tag( \WP_HTML_Tag_Processor $tags, string $tag, bool $svg, string $path, array $resources, bool $reflowable ): void {
		if ( in_array( $tag, self::ACTIVE_HTML, true ) ) {
			self::refuse_markup( $path, 'element', $tag );
		}
		$value = static function ( string $name ) use ( $tags ): string {
			$found = $tags->get_attribute( $name );
			return is_string( $found ) ? $found : '';
		};
		if ( 'style' === $tag && ! $svg ) {
			self::check_styles( $tags->get_modifiable_text(), $path, $resources );
		}
		$stylesheet = 'link' === $tag && ! $svg;
		if ( $stylesheet && ( 'stylesheet' !== $value( 'rel' )
			|| ! in_array( $resources[ Book_Archive::resolve( $path, $value( 'href' ) ) ]['type'] ?? null, self::STYLE_TYPES, true ) ) ) {
			self::refuse_markup( $path, 'element', $tag );
		}
		foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
			if ( 'style' === $name || ( $svg && in_array( $name, self::PAINT, true ) ) ) {
				self::check_styles( $value( $name ), $path, $resources );
			}
			if ( 'http-equiv' === $name && $reflowable && self::is_encoding_declaration( $value( $name ), $value( 'content' ) ) ) {
				continue;
			}
			if ( 'meta' === $tag && 'charset' === $name && 0 !== strcasecmp( trim( $value( $name ) ), 'utf-8' ) ) {
				self::refuse_markup( $path, 'attribute', $name );
			}
			if ( in_array( $name, array( 'http-equiv', 'srcset', 'background', 'action', 'formaction', 'ping', 'poster', 'data' ), true ) || str_starts_with( $name, 'on' ) ) {
				self::refuse_markup( $path, 'attribute', $name );
			}
			// A name with a prefix means nothing to an HTML reader, so it holds no link.
			if ( ! $stylesheet && ! str_contains( $tag, ':' ) && ( 'src' === $name || 'href' === $name || ( $svg && 'xlink:href' === $name ) ) ) {
				self::validate_page_reference( $path, $tag, 'src' === $name ? 'src' : 'href', $value( $name ), $resources, $reflowable, $svg );
			}
		}
	}

	/**
	 * Checks styles once per folder and keeps their total size bounded.
	 *
	 * @param string $css   Style text.
	 * @param string $path  Book path of the file the styles are in.
	 * @param array  $files   Files of the book, keyed by path.
	 * @param bool   $is_file Whether the text is a whole stylesheet file.
	 */
	private static function check_styles( string $css, string $path, array $files, bool $is_file = false ): void {
		// A hash, so that a long folder name is not stored once for every style.
		// It must not be possible to construct a second text with the same value.
		$key = (int) $is_file . hash( 'sha256', dirname( $path ) . "\x00" . $css, true );
		if ( isset( self::$checked_styles[ $key ] ) ) {
			return;
		}
		self::$style_bytes += strlen( $css );
		if ( self::$style_bytes > self::MAX_STYLE_BYTES ) {
			self::reject_size( $path );
		}
		Style_Check::check( $css, $path, $files, $is_file );
		self::$checked_styles[ $key ] = true;
	}

	/**
	 * Stops the import because the styles are too large.
	 *
	 * @param string $path Book file that went over the limit.
	 * @throws Epub_Error Always.
	 */
	private static function reject_size( string $path ): never {
		// Shown only through esc_html().
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new Epub_Error( 'unsupported_reference', $path, 'size' );
	}

	/**
	 * Checks an Adobe page template as XML, so namespaces and comments are not mistaken for references.
	 *
	 * @param \DOMDocument $template Parsed template.
	 * @param string       $path     Book path of the template.
	 * @param array        $files    Files of the book, keyed by path.
	 * @throws Epub_Error When the template points outside the book.
	 */
	private static function check_template( \DOMDocument $template, string $path, array $files ): void {
		foreach ( self::nodes( $template ) as $node ) {
			Book_Archive::check_time();
			if ( $node instanceof \DOMProcessingInstruction ) {
				throw new Epub_Error( 'unsupported_markup' );
			}
			// Comments are prose, so only refuse what a CSS reader could act on.
			if ( $node instanceof \DOMComment && 0 !== preg_match( '~@import|url\s*+\(|\\\\~i', $node->nodeValue ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new Epub_Error( 'unsupported_reference', $path, 'import' );
			}
			if ( $node instanceof \DOMText ) {
				self::check_template_value( $node->nodeValue, $path, $files );
			} elseif ( $node instanceof \DOMElement ) {
				foreach ( $node->attributes as $attribute ) {
					self::check_template_value( $attribute->value, $path, $files );
				}
			}
		}
	}

	/**
	 * Checks one text or attribute of a page template.
	 *
	 * @param string $value Value.
	 * @param string $path  Book path of the template.
	 * @param array  $files Files of the book, keyed by path.
	 * @throws Epub_Error When it points outside the book.
	 */
	private static function check_template_value( string $value, string $path, array $files ): void {
		self::check_styles( $value, $path, $files );
		// Browsers drop tabs and line breaks inside an address; a space of any kind may precede it.
		$address = preg_replace( '/[\t\r\n]+/', '', $value );
		if ( 0 !== preg_match( '~\A[\x00-\x20\x{A0}]*+(?:(?:https?|ftps?|wss?|file|smb):|[/\\\\]{2})~iu', $address ) ) {
			// Shown only through esc_html().
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new Epub_Error( 'unsupported_reference', $path, 'remote', Book_Archive::clip( $value, 80 ) );
		}
	}

	/**
	 * All nodes of a document in reading order, in time that grows with their number.
	 * XPath sorts what it finds by walking from sibling to sibling.
	 *
	 * @param \DOMDocument $document Document.
	 */
	private static function nodes( \DOMDocument $document ): \Generator {
		$node = $document->firstChild;
		while ( $node ) {
			yield $node;
			if ( $node instanceof \DOMElement && $node->firstChild ) {
				$node = $node->firstChild;
				continue;
			}
			while ( $node && ! $node->nextSibling ) {
				$node = $node->parentNode instanceof \DOMElement ? $node->parentNode : null;
			}
			$node = $node?->nextSibling;
		}
	}

	private static function is_encoding_declaration( string $equiv, string $content ): bool {
		return 0 === strcasecmp( $equiv, 'content-type' )
			&& 1 === preg_match( '~\A\s*(?:text/html|application/xhtml\+xml)\s*;\s*charset\s*=\s*utf-8\s*\z~i', $content );
	}

	private static function validate_page_reference( string $path, string $tag, string $attribute, string $value, array $resources, bool $reflowable, bool $svg ): void {
		if ( ++self::$references > self::MAX_REFERENCES ) {
			throw new Epub_Error( 'markup_limit' );
		}
		if ( $svg && str_starts_with( $value, '#' ) ) {
			return;
		}
		// Web and mail links stay text in a sample; nothing is fetched from them.
		if ( $reflowable && ! $svg && 'href' === $attribute && 'a' === $tag && preg_match( '~\A(?:https?://|mailto:)~i', $value ) ) {
			return;
		}
		if ( 'href' === $attribute && 'a' === $tag && ! $svg ) {
			$reference = explode( '#', $value, 2 )[0];
			if ( '' === $reference || 'application/xhtml+xml' === ( $resources[ Book_Archive::resolve( $path, $reference ) ]['type'] ?? null ) ) {
				return;
			}
		}
		if ( ( ! $svg && 'src' === $attribute && 'img' === $tag ) || ( $svg && 'href' === $attribute && 'image' === $tag ) ) {
			$target = Book_Archive::resolve( $path, $value );
			$types  = $reflowable ? array( ...self::IMAGES, 'image/gif' ) : self::IMAGES;
			if ( isset( $resources[ $target ] ) && in_array( $resources[ $target ]['type'], $types, true ) ) {
				return;
			}
		}
		throw new Epub_Error( 'unsupported_reference' );
	}

	private static function root( \DOMDocument $document, string $namespace, string $name ): \DOMElement {
		$element = $document->documentElement;
		if ( ! $element || $namespace !== $element->namespaceURI || $name !== $element->localName ) {
			throw new Epub_Error( 'invalid_document' );
		}
		return $element;
	}

	private static function one( \DOMElement $parent, string $namespace, string $name ): \DOMElement {
		$children = self::children( $parent, $namespace, $name );
		if ( 1 !== count( $children ) ) {
			throw new Epub_Error( 'invalid_document' );
		}
		return $children[0];
	}

	private static function children( \DOMElement $parent, string $namespace, string $name ): array {
		$children = array();
		foreach ( $parent->childNodes as $child ) {
			if ( $child instanceof \DOMElement && $namespace === $child->namespaceURI && $name === $child->localName ) {
				$children[] = $child;
			}
		}
		return $children;
	}

	/**
	 * The author names, together at most about 4 KB. Lists of books load and search them for
	 * many books at once. An ellipsis says that further names were left out.
	 *
	 * @param \DOMElement $metadata Metadata of the package.
	 * @return string[]
	 */
	private static function authors( \DOMElement $metadata ): array {
		$names = array();
		$bytes = 0;
		foreach ( self::metadata( $metadata, 'creator' ) as $name ) {
			$bytes += strlen( $name );
			if ( $bytes > self::MAX_AUTHOR_BYTES ) {
				$names[] = '…';
				break;
			}
			$names[] = $name;
		}
		return $names;
	}

	private static function metadata( \DOMElement $parent, string $name ): array {
		$values = array();
		foreach ( self::children( $parent, self::DC, $name ) as $child ) {
			$value = trim( $child->textContent );
			if ( '' !== $value ) {
				if ( strlen( $value ) > 4096 || count( $values ) >= 100 ) {
					throw new Epub_Error( 'metadata_limit' );
				}
				$values[] = $value;
			}
		}

		return $values;
	}
}
