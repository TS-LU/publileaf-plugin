<?php
/**
 * Reader index performance and legacy conversion, using fictional comic pages only.
 *
 * Usage: wp --user=admin_test eval-file tests/integration/sample-index.php
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST
	|| 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local site.' );
}

function index_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	WP_CLI::log( 'PASS ' . $message );
}

// Deterministic noise gives a realistic encoded byte count without any private publication.
mt_srand( 151 );
$image = imagecreatetruecolor( 320, 480 );
for ( $y = 0; $y < 480; ++$y ) {
	for ( $x = 0; $x < 320; ++$x ) {
		imagesetpixel( $image, $x, $y, mt_rand( 0, 0xffffff ) );
	}
}
ob_start();
imagejpeg( $image, null, 80 );
$bytes = ob_get_clean();
imagedestroy( $image );
$encoded = base64_encode( $bytes );

foreach ( 'text' === ( $args[0] ?? '' ) ? array() : array( 150, 400 ) as $count ) {
	$book = Catalogue\save_draft( 0, 'Fictional index benchmark ' . $count );
	try {
		$directory = Import\edition_directory( $book, true );
		$edition   = array(
			'digest'   => hash( 'sha256', 'fictional index fixture ' . $count ),
			'format'   => 'cbz',
			'metadata' => array( 'profile' => 'comic', 'spine' => range( 1, $count ) ),
		);
		Import\save_edition( $book, $edition );
		$sample = array_fill( 1, $count, array( 'jpeg' => $encoded, 'page_type' => 'cbz' ) );
		$json   = Catalogue\sample_snapshot( $sample );
		$size   = strlen( $json );
		index_check( $size <= Import\SAMPLE_MAX_BYTES && $size > 15 * MB_IN_BYTES, "$count pages have a realistic sample byte count" );
		file_put_contents( Import\sample_path( $directory, $edition ), $json );
		$revision = hash( 'sha256', $json );
		Catalogue\approve_sample( $book, $edition['digest'], $revision );
		unset( $sample, $json );
		$original = Catalogue\public_sample_path( $directory, $revision );
		rename( $original, $original . '.held' );
		gc_collect_cycles();
		memory_reset_peak_usage();
		$memory = memory_get_usage();
		$start  = microtime( true );
		$read   = Catalogue\approved_sample( $book );
		$time   = microtime( true ) - $start;
		$used   = memory_get_usage() - $memory;
		$peak   = memory_get_peak_usage() - $memory;
		index_check( $count === count( $read ) && '' === $read[1]['jpeg'] && isset( $read[1]['image']['digest'] ), "$count pages load metadata with the original snapshot unavailable" );
		index_check( $time < 25 && $peak < 8 * MB_IN_BYTES, "$count pages resolve within 25 seconds and 8 MiB of additional peak PHP memory" );
		WP_CLI::log( sprintf( 'BENCHMARK approved_sample: pages=%d snapshot_bytes=%d seconds=%.6f memory_bytes=%d peak_bytes=%d', $count, $size, $time, $used, $peak ) );
		index_check( $bytes === Catalogue\sample_image( $book, $count ), 'only the requested picture is delivered' );
		index_check( '' === Catalogue\sample_image( $book, $count + 1 ), 'an unapproved page stays unavailable' );
		$picture = $directory . '/' . $revision . '.sample-1.jpg';
		file_put_contents( $picture, 'fictional damaged picture' );
		index_check( '' === Catalogue\sample_image( $book, 1 ), 'a damaged image fails its content check' );
		rename( $original . '.held', $original );

		$index_path = $directory . '/' . $revision . '.public-index.json';
		$record     = Catalogue\sample_approval( $book );
		unlink( $picture );
		index_check( $bytes === Catalogue\sample_image( $book, 1 ) && is_file( $picture ), 'a missing 1.8.0 picture is restored despite the fixed approval index' );
		file_put_contents( $index_path, 'fictional corrupt index' );
		index_check( $count === count( Catalogue\approved_sample( $book ) ) && $record['index'] === hash_file( 'sha256', $index_path ), 'a corrupt reader index is rebuilt from the approved snapshot' );
		unlink( $index_path );
		index_check( $count === count( Catalogue\approved_sample( $book ) ) && is_file( $index_path ), 'a missing reader index is rebuilt for a 1.8.0 approval' );
		file_put_contents( $index_path, 'fictional corrupt index' );
		rename( $original, $original . '.held' );
		file_put_contents( $original, 'fictional corrupt original snapshot' );
		index_check( array() === Catalogue\approved_sample( $book ) && '' === Catalogue\sample_image( $book, 1 ), 'recovery rejects an original that fails its approval fingerprint' );
		unlink( $original );
		rename( $original . '.held', $original );
		index_check( $count === count( Catalogue\approved_sample( $book ) ), 'recovery resumes when the checked original returns' );

		if ( 150 === $count ) {
			$record = Catalogue\sample_approval( $book );
			unset( $record['index'] );
			update_post_meta( $book, Catalogue\PUBLIC_SAMPLE_META, $record );
			unlink( $index_path );
			$key  = 'publileaf_sample_index_' . $book . '_' . $revision;
			delete_transient( $key );
			$lock = fopen( $directory . '/.lock', 'c' );
			index_check( flock( $lock, LOCK_EX | LOCK_NB ), 'the migration test holds an independent edition lock' );
			try {
				$legacy = Catalogue\approved_sample( $book );
				index_check( $count === count( $legacy ) && $encoded === $legacy[1]['jpeg'] && ! is_file( $index_path ) && false === get_transient( $key ), 'a busy legacy migration returns the original without writing an index or transient' );
			} finally {
				flock( $lock, LOCK_UN );
				fclose( $lock );
			}
			index_check( $count === count( Catalogue\approved_sample( $book ) ), 'a legacy approval is indexed once' );
			rename( $original, $original . '.held' );
			index_check( $count === count( Catalogue\approved_sample( $book ) ) && $revision === Catalogue\sample_approval( $book )['revision'], 'later legacy requests read only the index and retain the approval' );
			rename( $original . '.held', $original );
			// A guest (not logged in) can trigger the legacy migration; the rights check must not block it.
			delete_transient( $key );
			unlink( $index_path );
			$admin = get_current_user_id();
			wp_set_current_user( 0 );
			try {
				$guest_legacy = Catalogue\approved_sample( $book );
				index_check( $count === count( $guest_legacy ) && is_file( $index_path ), 'a guest triggers the legacy sample migration' );
			} finally {
				wp_set_current_user( $admin );
			}
			delete_transient( 'publileaf_sample_index_' . $book . '_' . $revision );
		}
		Catalogue\withdraw_sample( $book );
		index_check( ! is_file( $index_path ) && array() === glob( $directory . '/*.sample-*.jpg' ), 'withdrawal removes all reader indexes and page images' );
		index_check( array() === Catalogue\approved_sample( $book ) && '' === Catalogue\sample_image( $book, 2 ), 'withdrawal closes metadata and images' );
	} finally {
		Catalogue\delete_book( $book );
	}
}


// A text section's figures also resolve through metadata and individual picture files.
$book = Catalogue\save_draft( 0, 'Fictional text index' );
try {
	$directory = Import\edition_directory( $book, true );
	$edition   = array(
		'digest'   => hash( 'sha256', 'fictional text index' ),
		'format'   => 'epub',
		'metadata' => array( 'profile' => 'reflowable', 'spine' => array( 'chapter' ) ),
	);
	Import\save_edition( $book, $edition );
	$sample = array( 1 => array( 'text' => 'Fictional text', 'html' => "<p>Fictional text</p>\x010\x01", 'closed' => true, 'images' => array( array( 'jpeg' => $encoded, 'alt' => 'Fictional picture' ) ) ) );
	$json = Catalogue\sample_snapshot( $sample );
	file_put_contents( Import\sample_path( $directory, $edition ), $json );
	Catalogue\approve_sample( $book, $edition['digest'], hash( 'sha256', $json ) );
	$read = Catalogue\approved_sample( $book );
	index_check( '' === $read[1]['images'][0]['jpeg'] && isset( $read[1]['images'][0]['image']['width'] ), 'text figures use metadata in the reader index' );
	index_check( $bytes === Catalogue\sample_image( $book, 1, 0 ) && '' === Catalogue\sample_image( $book, 1, 1 ), 'only an approved text figure is delivered' );
	$revision = Catalogue\sample_approval( $book )['revision'];
	$figure = $directory . '/' . $revision . '.sample-1-0.jpg';
	unlink( $figure );
	index_check( $bytes === Catalogue\sample_image( $book, 1, 0 ) && is_file( $figure ), 'a missing text figure is restored directly from the original snapshot' );
	$sample[1]['text'] = 'Replacement fictional text';
	$sample[1]['html'] = "<p>Replacement fictional text</p>\x010\x01";
	$json = Catalogue\sample_snapshot( $sample );
	file_put_contents( Import\sample_path( $directory, $edition ), $json );
	Catalogue\approve_sample( $book, $edition['digest'], hash( 'sha256', $json ) );
	$new_revision = Catalogue\sample_approval( $book )['revision'];
	index_check( ! is_file( $directory . '/' . $revision . '.public-index.json' ) && ! is_file( $figure )
		&& is_file( $directory . '/' . $new_revision . '.public-index.json' ) && is_file( $directory . '/' . $new_revision . '.sample-1-0.jpg' ), 'replacement removes only earlier revision indexes and pictures' );
	$markup = Import\sample_text_markup( $read[1], Catalogue\figure_tag( $book, 1, substr( Catalogue\sample_approval( $book )['revision'], 0, 12 ) ) );
	index_check( str_contains( $markup, '<img ' ) && str_contains( $markup, 'width="320"' ) && ! str_contains( $markup, 'base64' ), 'text reader markup uses figure dimensions and a local image URL' );
} finally {
	Catalogue\delete_book( $book );
}
