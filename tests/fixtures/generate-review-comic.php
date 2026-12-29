<?php
/**
 * Generate a fictional 400-page CBZ with 1988 x 3056 JPEG pages (GD and ZIP).
 *
 * Usage: php generate-review-comic.php OUTPUT.cbz
 *
 * @package PubliLeaf
 */

$path = $argv[1] ?? '';
if ( '' === $path ) {
	throw new RuntimeException( 'Supply the output CBZ path.' );
}
$zip = new ZipArchive();
if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	throw new RuntimeException( 'Could not create the fictional comic.' );
}
$image = imagecreatetruecolor( 1988, 3056 );
$gray  = imagecolorallocate( $image, 120, 120, 120 );
$black = imagecolorallocate( $image, 0, 0, 0 );
imagefill( $image, 0, 0, $gray );
for ( $page = 1; $page <= 400; ++$page ) {
	imagefilledrectangle( $image, 30, 30, 600, 80, $gray );
	imagestring( $image, 5, 40, 45, "FICTIONAL COMIC PAGE $page", $black );
	ob_start();
	imagejpeg( $image, null, 65 );
	$bytes = ob_get_clean();
	$name  = sprintf( 'page-%03d.jpg', $page );
	if ( ! $bytes || ! $zip->addFromString( $name, $bytes ) || ! $zip->setCompressionName( $name, ZipArchive::CM_STORE ) ) {
		throw new RuntimeException( 'Could not write a fictional page.' );
	}
}
imagedestroy( $image );
if ( ! $zip->close() ) {
	throw new RuntimeException( 'Could not finish the fictional comic.' );
}
