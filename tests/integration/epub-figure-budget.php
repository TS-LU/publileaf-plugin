<?php
/**
 * Check the text-picture budget without allocating a large publication.
 *
 * Usage: wp eval-file tests/integration/epub-figure-budget.php
 *
 * @package PubliLeaf
 */

use PubliLeaf\Import\Book_Archive;
use PubliLeaf\Import\Epub_Inspector;

// An unopened archive makes any attempt to read a later picture fail immediately.
$archive = ( new ReflectionClass( Book_Archive::class ) )->newInstanceWithoutConstructor();
$method  = new ReflectionMethod( Epub_Inspector::class, 'sample_figure' );
$budget  = ( new ReflectionClass( Epub_Inspector::class ) )->getConstant( 'MAX_FIGURE_BYTES' );
$dom     = new DOMDocument();
$dom->loadXML( '<img src="first.jpg" alt="Fictional picture"/>' );
$image   = $dom->documentElement;
$figures = array();
$made    = array( 'Book/first.jpg' => 'fictional picture bytes' );
$used    = $budget - 1;
$invoke  = static function () use ( $method, $image, $archive, &$figures, &$made, &$used ): string {
	return $method->invokeArgs( null, array( $image, $archive, array( 'path' => 'Book/chapter.xhtml' ), array(), 'SAMPLE', &$figures, &$made, &$used ) );
};
if ( '' !== $invoke() || $budget !== $used || $made || $figures ) {
	throw new RuntimeException( 'The picture that crosses the budget was retained.' );
}
$image->setAttribute( 'src', 'unread.jpg' );
if ( '' !== $invoke() || $made || $figures ) {
	throw new RuntimeException( 'A later picture was processed after the budget.' );
}
$deadline = new ReflectionProperty( Book_Archive::class, 'deadline' );
$before   = $deadline->getValue();
try {
	$deadline->setValue( null, microtime( true ) - 1 );
	try {
		$invoke();
		throw new RuntimeException( 'The time budget was ignored.' );
	} catch ( PubliLeaf\Import\Epub_Error $error ) {
		if ( 'time_limit' !== $error->getMessage() ) {
			throw $error;
		}
	}
} finally {
	$deadline->setValue( null, $before );
}
WP_CLI::success( 'Text-picture processing and time budgets are respected.' );
