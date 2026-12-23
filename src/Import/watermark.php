<?php
/**
 * Draw a centered, translucent diagonal mark into a raster image.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

function draw_watermark( \GdImage $image, string $text ): void {
	if ( ! function_exists( 'imagettfbbox' ) || ! function_exists( 'imagettftext' ) ) {
		throw new Epub_Error( 'missing_freetype' );
	}
	$font   = __DIR__ . '/fonts/DMSans_700Bold.ttf';
	$width  = imagesx( $image );
	$height = imagesy( $image );
	$angle  = rad2deg( atan2( $height * 0.8, $width ) );
	$bounds = imagettfbbox( 40, $angle, $font, $text );
	if ( ! $bounds ) {
		throw new Epub_Error( 'watermark_failed' );
	}

	$x     = array( $bounds[0], $bounds[2], $bounds[4], $bounds[6] );
	$y     = array( $bounds[1], $bounds[3], $bounds[5], $bounds[7] );
	$scale = min( $width * 0.82 / max( 1, max( $x ) - min( $x ) ), $height * 0.82 / max( 1, max( $y ) - min( $y ) ) );
	$size  = max( 1, (int) floor( 40 * $scale ) );
	$box   = imagettfbbox( $size, $angle, $font, $text );
	if ( ! $box ) {
		throw new Epub_Error( 'watermark_failed' );
	}

	$x    = array( $box[0], $box[2], $box[4], $box[6] );
	$y    = array( $box[1], $box[3], $box[5], $box[7] );
	$left = (int) round( ( $width - min( $x ) - max( $x ) ) / 2 );
	$base = (int) round( ( $height - min( $y ) - max( $y ) ) / 2 );
	$offset = max( 1, (int) round( $size / 24 ) );
	imagealphablending( $image, true );
	$highlight = imagecolorallocatealpha( $image, 255, 255, 255, 72 );
	$ink       = imagecolorallocatealpha( $image, 22, 38, 29, 66 );
	if ( false === imagettftext( $image, $size, $angle, $left + $offset, $base + $offset, $highlight, $font, $text )
		|| false === imagettftext( $image, $size, $angle, $left, $base, $ink, $font, $text ) ) {
		throw new Epub_Error( 'watermark_failed' );
	}
}
