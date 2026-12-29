<?php
/**
 * Steps of the fictional full-resolution comic regression; generation uses the real staged AJAX endpoint.
 *
 * Started by large-comic.sh on a disposable site only.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || true !== PUBLILEAF_INTEGRATION_TEST
	|| 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local site.' );
}
$step = $args[0];
if ( 'setup' === $step ) {
	$book = Catalogue\save_draft( 0, 'Fictional 400-page review comic' );
	try {
		Import\with_edition_lock(
			$book,
			static function ( string $directory ) use ( $args, $book ): void {
				$temporary = tempnam( $directory, 'publication-' );
				copy( $args[1], $temporary );
				Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'cbz' );
			}
		);
		echo $book;
	} catch ( Throwable $error ) {
		Catalogue\delete_book( $book );
		throw $error;
	}
	return;
}
$book      = (int) $args[1];
$directory = Import\edition_directory( $book );
$edition   = Import\edition( $book );
if ( 'approve' === $step ) {
	$sample = Import\read_sample( $book, $edition );
	if ( glob( $directory . '/.pending-*' ) ) {
		throw new RuntimeException( 'Completed generation left pending files.' );
	}
	if ( range( 1, 400 ) !== array_keys( $sample ) || 400 !== count( $edition['metadata']['spine'] ) ) {
		throw new RuntimeException( 'The fictional comic or sample is incomplete.' );
	}
	$json     = Catalogue\sample_snapshot( $sample );
	$revision = hash( 'sha256', $json );
	Catalogue\approve_sample( $book, $edition['digest'], $revision );
	if ( 400 !== count( Catalogue\approved_sample( $book ) ) ) {
		throw new RuntimeException( 'All 400 sample pages must be approved.' );
	}
	// The first anonymous HTTP request must restore both missing pictures from the snapshot.
	unlink( $directory . '/' . $revision . '.sample-1.jpg' );
	unlink( $directory . '/' . $revision . '.sample-400.jpg' );
	WP_CLI::log( 'PASS all 400 full-resolution comic pages are selected, marked and approved' );
} elseif ( 'delete' === $step ) {
	Catalogue\delete_book( $book );
} else {
	throw new RuntimeException( 'Unknown comic test step.' );
}
