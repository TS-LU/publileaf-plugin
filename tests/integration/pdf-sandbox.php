<?php
/**
 * Verify the normal Linux renderer on a disposable CI runner.
 */

define( 'ABSPATH', __DIR__ );
define( 'PUBLILEAF_PDF_TOOLS_DIR', '/usr/bin' );
require dirname( __DIR__, 2 ) . '/src/Import/epub-inspector.php';
require dirname( __DIR__, 2 ) . '/src/Import/pdf-process.php';

use PubliLeaf\Import\Pdf_Process;
use PubliLeaf\Import\Epub_Error;

$fixture = $argv[1] ?? '';

// What PHP holds open stays out of the tools; a process of its own, as it uses other tools.
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/pdf-descriptors.php' ), $held_status );
if ( 0 !== $held_status ) {
	exit( 1 );
}

$info_args = array( '-enc', 'UTF-8' );
$page_args = array( '-f', '4', '-l', '4', '-singlefile', '-cropbox', '-hide-annotations', '-scale-to', '960', '-png' );
try {
	$info = Pdf_Process::run( 'pdfinfo', $info_args, $fixture, 65536 );
	$page = Pdf_Process::run( 'pdftoppm', $page_args, $fixture, 4194304 );
} catch ( Epub_Error $error ) {
	// Diagnose sandbox setup failures using only this disposable synthetic input.
	$build = new ReflectionMethod( Pdf_Process::class, 'command' );
	foreach ( array( 'pdfinfo' => $info_args, 'pdftoppm' => $page_args ) as $tool => $arguments ) {
		$probe = proc_open( $build->invoke( null, $tool, $arguments, true ), array( array( 'file', $fixture, 'r' ), array( 'file', '/dev/null', 'w' ), STDERR ), $pipes );
		if ( is_resource( $probe ) ) {
			proc_close( $probe );
		}
	}
	throw $error;
}
$size = getimagesizefromstring( $page );
if ( ! preg_match( '/^Pages:\s+6$/m', $info ) || 'image/png' !== ( $size['mime'] ?? null ) || array( $size[0], $size[1] ) !== array( 800, 960 ) ) {
	throw new RuntimeException( 'The isolated renderer did not return the expected synthetic page.' );
}
echo "PASS isolated Linux Poppler renderer on synthetic PDF\n";
