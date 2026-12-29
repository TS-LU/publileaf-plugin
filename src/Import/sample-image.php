<?php
/**
 * A bounded fixed-layout image derivative with a burned-in sample mark.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Validate decoded derivatives field by field; originals are never changed.
 *
 * @param mixed $sample Decoded private or approved snapshot.
 * @return array<int,array>
 */
function clean_sample( mixed $sample ): array {
	if ( ! is_array( $sample ) ) {
		return array();
	}
	$clean = array();
	foreach ( $sample as $position => $unit ) {
		if ( ! is_int( $position ) || $position < 1 || ! is_array( $unit ) ) {
			return array();
		}
		$next = array();
		foreach ( array( 'text', 'title', 'alt' ) as $key ) {
			if ( isset( $unit[ $key ] ) ) {
				if ( ! is_string( $unit[ $key ] ) ) {
					return array();
				}
				// Plain book text is escaped on output; preserve literal brackets and line breaks.
				$next[ $key ] = wp_check_invalid_utf8( $unit[ $key ], true );
			}
		}
		if ( isset( $unit['jpeg'] ) ) {
			if ( ! is_string( $unit['jpeg'] ) || ! preg_match( '~\A[A-Za-z0-9+/]*={0,2}\z~D', $unit['jpeg'] ) ) {
				return array();
			}
			$next['jpeg'] = $unit['jpeg'];
			if ( in_array( $unit['page_type'] ?? null, array( 'pdf', 'cbz' ), true ) ) {
				$next['page_type'] = $unit['page_type'];
			}
		} elseif ( ! isset( $next['text'] ) ) {
			return array();
		}
		if ( isset( $unit['html'] ) ) {
			if ( ! is_string( $unit['html'] ) ) {
				return array();
			}
			$next['html'] = implode( "\x01", array_map( static fn( string $part ): string => wp_kses( $part, sample_allowed_html() ), explode( "\x01", $unit['html'] ) ) );
			if ( isset( $unit['closed'] ) ) {
				$next['closed'] = true === $unit['closed'];
			}
		}
		if ( isset( $unit['images'] ) ) {
			if ( ! is_array( $unit['images'] ) || ! array_is_list( $unit['images'] ) ) {
				return array();
			}
			$next['images'] = array();
			foreach ( $unit['images'] as $image ) {
				if ( ! is_array( $image ) || ! is_string( $image['jpeg'] ?? null )
					|| ! preg_match( '~\A[A-Za-z0-9+/]*={0,2}\z~D', $image['jpeg'] ) || ! is_string( $image['alt'] ?? null ) ) {
					return array();
				}
				$next['images'][] = array(
					'jpeg' => $image['jpeg'],
					'alt'  => sanitize_text_field( $image['alt'] ),
				);
			}
		}
		// Preserve field order so validation does not change fingerprints of existing approvals.
		$clean[ $position ] = array_replace( array_intersect_key( $unit, $next ), $next );
	}
	return $clean;
}

function sample_image_alt( array $unit, int $position ): string {
	return match ( $unit['page_type'] ?? null ) {
		/* translators: %d: Position of a page in the comic. */
		'cbz'   => sprintf( __( 'Comic page %d', 'publileaf' ), $position ),
		/* translators: %d: Original page number in the PDF. */
		'pdf'   => sprintf( __( 'PDF page %d', 'publileaf' ), $position ),
		default => $unit['alt'] ?? '',
	};
}

/**
 * Markup a text sample may contain, without any attributes.
 */
function sample_allowed_html(): array {
	return array_fill_keys(
		array( 'h3', 'h4', 'h5', 'h6', 'div', 'p', 'em', 'strong', 'i', 'b', 'u', 's', 'sub', 'sup', 'small', 'br', 'hr', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'blockquote', 'pre', 'code', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td' ),
		array()
	);
}

/**
 * Markup as a browser reads it, so that no end tag in it can end an element of the page around
 * it. XML allows nestings that HTML parses differently. Nothing when that cannot be promised.
 *
 * @param string $markup Markup of a section.
 */
function closed_markup( string $markup ): ?string {
	$html = \WP_HTML_Processor::normalize( $markup );
	return null !== $html && \WP_HTML_Processor::normalize( $html ) === $html ? $html : null;
}

/**
 * The description of a picture as a preview shows it: it becomes public with the sample.
 *
 * @param string $alt Text alternative from the book.
 */
function picture_description( string $alt ): string {
	/* translators: %s: Text alternative of a picture. */
	return '' === $alt ? '' : '<br><span class="description">' . sprintf( esc_html__( 'Image description: %s', 'publileaf' ), esc_html( $alt ) ) . '</span>';
}

/**
 * The words of one section of a text sample as safe markup, with paragraphs where they were kept.
 *
 * @param array     $unit    Sample unit: 'html' where it was small enough to keep, and 'text'.
 *                           Pictures are in 'images', their places marked in 'html'.
 * @param ?callable $picture Gets the number and the data of each picture and returns its markup.
 *                           Without it the pictures are left out.
 */
function sample_text_markup( array $unit, ?callable $picture = null ): string {
	$plain = '<p>' . esc_html( $unit['text'] ?? '' ) . '</p>';
	if ( ! isset( $unit['html'] ) ) {
		return $plain;
	}
	// Samples saved by an earlier version hold markup that may not be closed, and no pictures. Newer
	// ones were closed when they were saved: the public page must not parse them again on every view.
	if ( empty( $unit['closed'] ) ) {
		return closed_markup( wp_kses( preg_replace( '/\x01\d{1,6}\x01/', '', $unit['html'] ), sample_allowed_html() ) ) ?? $plain;
	}
	$markup = '';
	foreach ( preg_split( '/\x01(\d{1,6})\x01/', (string) $unit['html'], -1, PREG_SPLIT_DELIM_CAPTURE ) as $index => $part ) {
		if ( ! ( $index % 2 ) ) {
			$markup .= wp_kses( $part, sample_allowed_html() );
		} elseif ( $picture && isset( $unit['images'][ (int) $part ] ) ) {
			$markup .= $picture( (int) $part, $unit['images'][ (int) $part ] );
		}
	}
	return $markup;
}

final class Sample_Image {
	public static function make( string $bytes, string $type, string $mark, ?array $viewport = null ): string {
		return base64_encode( self::jpeg( $bytes, $type, $mark, $viewport ) );
	}

	public static function dimensions( string $bytes, string $type ): array {
		// PHP takes the format from the bytes, so they are compared with the declared type first.
		$signature = match ( $type ) {
			'image/jpeg' => str_starts_with( $bytes, "\xFF\xD8\xFF" ) && self::has_few_scans( $bytes ) && self::is_plain_jpeg( $bytes ),
			'image/png'  => str_starts_with( $bytes, "\x89PNG\r\n\x1A\n" ),
			'image/webp' => str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ),
			'image/gif'  => str_starts_with( $bytes, 'GIF8' ),
			default      => false,
		};
		$size = $signature ? @getimagesizefromstring( $bytes ) : false;
		if ( ! $size || $size['mime'] !== $type || $size[0] < 1 || $size[1] < 1
			|| $size[0] > 5000 || $size[1] > 5000 || $size[0] * $size[1] > 10000000 ) {
			throw new Epub_Error( 'invalid_image' );
		}
		return array( $size[0], $size[1] );
	}

	/**
	 * A picture without what the image library would unpack and keep besides the picture itself:
	 * the text blocks and the colour profile of a PNG. A redrawn picture loses them anyway.
	 *
	 * @param string $bytes Picture.
	 * @param string $type  Declared media type, already checked against the bytes.
	 */
	public static function without_text( string $bytes, string $type ): string {
		if ( 'image/png' !== $type ) {
			return $bytes;
		}
		$length = strlen( $bytes );
		$kept   = substr( $bytes, 0, 8 );
		$from   = 8;
		for ( $at = 8; $at + 12 <= $length; $at = $end ) {
			$end = $at + 12 + unpack( 'N', substr( $bytes, $at, 4 ) )[1];
			if ( in_array( substr( $bytes, $at + 4, 4 ), array( 'zTXt', 'iTXt', 'tEXt', 'iCCP' ), true ) ) {
				$kept .= substr( $bytes, $from, $at - $from );
				$from  = min( $end, $length );
			}
		}
		return $kept . substr( $bytes, $from );
	}

	/**
	 * Whether a JPEG has at most 64 scans, read block by block as the image library does.
	 * Every scan makes it go over the whole picture again; ordinary files have about ten.
	 *
	 * @param string $bytes File that starts like a JPEG.
	 */
	private static function has_few_scans( string $bytes ): bool {
		$length = strlen( $bytes );
		$scans  = 0;
		$at     = 2;
		for ( $blocks = 0; $blocks < 20000 && $at < $length; ++$blocks ) {
			// The next marker: stuffed bytes, restarts and fill bytes belong to the picture data.
			if ( 1 !== preg_match( '/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $found, PREG_OFFSET_CAPTURE, $at ) ) {
				return true;
			}
			$code = ord( $found[0][0][1] );
			$at   = $found[0][1] + 2;
			if ( 0xD9 === $code ) {
				return true;
			}
			// No ordinary file has a marker below this, and the library would read what follows
			// one instead of skipping it, so nothing behind it could be counted.
			if ( $code < 0xC0 ) {
				return false;
			}
			if ( 0xD8 === $code ) {
				continue;
			}
			if ( 0xDA === $code && ++$scans > 64 ) {
				return false;
			}
			$at += max( 2, unpack( 'n', substr( $bytes, $at, 2 ) . "\0\0" )[1] );
		}
		return $at >= $length;
	}

	/**
	 * Whether PHP finds the size of a JPEG quickly: it reads bytes between the blocks one at a time.
	 *
	 * @param string $bytes File that starts like a JPEG.
	 */
	private static function is_plain_jpeg( string $bytes ): bool {
		$at     = 2;
		$wasted = 0;
		for ( $blocks = 0; $blocks < 1000; ++$blocks ) {
			$marker = strpos( $bytes, "\xFF", $at );
			if ( false === $marker ) {
				return false;
			}
			$fill    = strspn( $bytes, "\xFF", $marker, 65537 );
			$wasted += $marker - $at + $fill - 1;
			if ( $wasted > 65536 ) {
				return false;
			}
			$at   = $marker + $fill;
			$code = ord( $bytes[ $at ] ?? "\0" );
			// PHP stops at the first frame header, at the image data and at the end.
			if ( 0xD9 === $code || 0xDA === $code || ( $code >= 0xC0 && $code <= 0xCF && ! in_array( $code, array( 0xC4, 0xC8, 0xCC ), true ) ) ) {
				return true;
			}
			$length = unpack( 'n', substr( $bytes, $at + 1, 2 ) . "\0\0" )[1];
			if ( $length < 2 ) {
				return false;
			}
			$at += 1 + $length;
			if ( $at >= strlen( $bytes ) ) {
				return false;
			}
		}
		return false;
	}

	/**
	 * A narrower copy of a JPEG this plugin made.
	 *
	 * @param string $jpeg  Picture.
	 * @param int    $width Smaller width.
	 * @throws Epub_Error When it cannot be made.
	 */
	public static function narrowed( string $jpeg, int $width ): string {
		$size = self::dimensions( $jpeg, 'image/jpeg' );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged picture is refused below.
		$source = @imagecreatefromstring( $jpeg );
		$image  = $source ? imagecreatetruecolor( $width, max( 1, (int) round( $size[1] * $width / $size[0] ) ) ) : false;
		if ( ! $image || ! imagecopyresampled( $image, $source, 0, 0, 0, 0, $width, imagesy( $image ), $size[0], $size[1] ) ) {
			throw new Epub_Error( 'invalid_image' );
		}
		return self::encoded( $image );
	}

	public static function jpeg( string $bytes, string $type, string $mark = '', ?array $viewport = null ): string {
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			throw new Epub_Error( 'missing_image_extension' );
		}
		$size = self::dimensions( $bytes, $type );

		if ( null !== $viewport && abs( ( $size[0] / $size[1] ) / ( $viewport[0] / $viewport[1] ) - 1 ) > 0.02 ) {
			throw new Epub_Error( 'viewport_mismatch' );
		}

		$source = @imagecreatefromstring( self::without_text( $bytes, $type ) );
		if ( false === $source ) {
			throw new Epub_Error( 'invalid_image' );
		}

		$scale  = min( 1, 960 / max( $size[0], $size[1] ) );
		$width  = max( 1, (int) round( $size[0] * $scale ) );
		$height = max( 1, (int) round( $size[1] * $scale ) );
		$image  = imagecreatetruecolor( $width, $height );
		if ( ! $image || $width < 32 || $height < 32 ) {
			throw new Epub_Error( 'invalid_image' );
		}
		imagefill( $image, 0, 0, 0xffffff );
		if ( ! imagecopyresampled( $image, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1] ) ) {
			throw new Epub_Error( 'invalid_image' );
		}

		if ( '' !== $mark ) {
			draw_watermark( $image, $mark );
		}
		return self::encoded( $image );
	}

	/**
	 * The bytes of a finished picture.
	 *
	 * @param \GdImage $image Picture.
	 * @throws Epub_Error When it is too large.
	 */
	private static function encoded( \GdImage $image ): string {
		ob_start();
		try {
			$saved = imagejpeg( $image, null, 83 );
			$jpeg  = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		if ( ! $saved || ! $jpeg || strlen( $jpeg ) > 400000 ) {
			throw new Epub_Error( 'image_limit' );
		}
		return $jpeg;
	}
}
