<?php
/**
 * The PDF tools share one time limit, and a stopped operation frees the book.
 * Arguments: a draft whose edition is a PDF of at least two pages.
 */

$id        = (int) ( $args[0] ?? 0 );
$digest    = PubliLeaf\Import\edition( $id )['digest'] ?? '';
$directory = PubliLeaf\Import\edition_directory( $id );
$sample    = $directory . '/' . $digest . '.sample.json';

// Two pages are three runs of the tools. They ask for the limit once, so they share it.
$asked = 0;
$count = static function ( $seconds ) use ( &$asked ) {
	++$asked;
	return $seconds;
};
add_filter( 'publileaf_pdf_time_limit', $count );
PubliLeaf\Import\generate_sample( $id, $digest, array( 1, 2 ) );
remove_filter( 'publileaf_pdf_time_limit', $count );
if ( 1 !== $asked ) {
	WP_CLI::error( "The runs of one operation asked for a time limit $asked times." );
}
$before = hash_file( 'sha256', $sample );

$short = static fn() => 0.001;
add_filter( 'publileaf_pdf_time_limit', $short );
try {
	PubliLeaf\Import\generate_sample( $id, $digest, array( 1 ) );
	WP_CLI::error( 'The PDF tools ran past the time of the operation.' );
} catch ( PubliLeaf\Import\Epub_Error $error ) {
	if ( 'pdf_time_limit' !== $error->getMessage() ) {
		WP_CLI::error( 'Unexpected refusal: ' . $error->getMessage() );
	}
}
remove_filter( 'publileaf_pdf_time_limit', $short );

$lock = fopen( $directory . '/.lock', 'c' );
if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
	WP_CLI::error( 'The stopped operation kept the book locked.' );
}
fclose( $lock );
if ( hash_file( 'sha256', $sample ) !== $before || glob( $directory . '/sample-*' ) ) {
	WP_CLI::error( 'The stopped operation changed the sample or left a temporary file.' );
}
// The next operation has its own time.
PubliLeaf\Import\generate_sample( $id, $digest, array( 1, 2 ) );
WP_CLI::success( 'The PDF tools share one time limit, and a stopped operation frees the book.' );
