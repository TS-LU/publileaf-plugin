<?php
/**
 * Verify through Pdf_Process::run() that a tool receives nothing PHP holds open. Needs no sandbox:
 * a disposable stand-in lists its own descriptors in place of pdfinfo.
 */

$tools = sys_get_temp_dir() . '/publileaf-tools-' . bin2hex( random_bytes( 6 ) );
mkdir( $tools, 0700 );
symlink( '/bin/ls', $tools . '/pdfinfo' );

define( 'ABSPATH', __DIR__ );
define( 'PUBLILEAF_PDF_TOOLS_DIR', $tools );
define( 'PUBLILEAF_INTEGRATION_TEST', true );
function wp_get_environment_type() {
	return 'local';
}
function home_url() {
	return 'http://127.0.0.1';
}
function wp_parse_url( $url, $component ) {
	return parse_url( $url, $component );
}
require dirname( __DIR__, 2 ) . '/src/Import/epub-inspector.php';
require dirname( __DIR__, 2 ) . '/src/Import/pdf-process.php';

// What this process holds open, such as a database connection or a lock.
$marker = tempnam( sys_get_temp_dir(), 'publileaf-held-' );
$held   = fopen( $marker, 'c' );
$server = stream_socket_server( 'tcp://127.0.0.1:0' );
$client = stream_socket_client( 'tcp://' . stream_socket_get_name( $server, false ) );

$process = proc_open( array( '/bin/ls', '-l', '/proc/self/fd' ), array( array( 'file', '/dev/null', 'r' ), array( 'pipe', 'w' ), STDERR ), $pipes );
$plain   = (string) stream_get_contents( $pipes[1] );
proc_close( $process );
try {
	$passed = PubliLeaf\Import\Pdf_Process::run( 'pdfinfo', array( '-l', '/proc/self/fd' ), null, 65536 );
} finally {
	unlink( $marker );
	unlink( $tools . '/pdfinfo' );
	rmdir( $tools );
}
if ( ! str_contains( $plain, $marker ) || ! str_contains( $plain, 'socket:' ) ) {
	throw new RuntimeException( 'This check is blind: the held file and connection are not passed on by default.' );
}
if ( ! str_contains( $passed, '/dev/null' ) || str_contains( $passed, $marker ) || str_contains( $passed, 'socket:' ) ) {
	throw new RuntimeException( 'The tool would receive a file or connection that PHP holds open: ' . $passed );
}
echo "PASS the PDF tools receive nothing PHP holds open\n";
