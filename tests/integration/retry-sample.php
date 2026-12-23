<?php
/**
 * A reading sample that could not be made: the reason is named, nothing changes, and the same request works later.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/retry-sample.php <fixtures>
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}
$fixtures = rtrim( $args[0], '/' );

function check_retry( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
}

$book      = Catalogue\save_draft( 0, 'Fixture for a second attempt' );
$directory = '';
Import\with_edition_lock(
	$book,
	static function ( string $private ) use ( $book, $fixtures, &$directory ): void {
		$directory = $private;
		$temporary = tempnam( $private, 'publication-' );
		copy( "$fixtures/reflowable.epub", $temporary );
		Import\store_edition( $book, $private, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);
$record = Import\edition( $book );
$digest = $record['digest'];
$master = "$directory/$digest.epub";
$sample = "$directory/$digest.sample.json";

Import\generate_sample( $book, $digest, array( 1 ) );
$first = Import\read_sample( $book, $record );
Catalogue\approve_sample( $book, $digest, hash( 'sha256', Catalogue\sample_snapshot( $first ) ) );
$public = Catalogue\approved_sample( $book );
check_retry( array( 1 ) === array_keys( $first ) && $public, 'the first sample was not made' );

// Each entry: what goes wrong, how it is repaired, the code the author gets.
$held     = null;
$original = file_get_contents( $master );
$troubles = array(
	'another request is still working' => array(
		static function () use ( $directory, &$held ): void {
			$held = fopen( "$directory/.lock", 'c' );
			flock( $held, LOCK_EX );
		},
		static function () use ( &$held ): void {
			fclose( $held );
		},
		'upload_busy',
	),
	'the private folder lost its protection' => array(
		static fn() => chmod( $directory, 0500 ),
		static fn() => chmod( $directory, 0700 ),
		'storage_unavailable',
	),
	'the stored book is damaged' => array(
		static fn() => file_put_contents( $master, 'damaged' ),
		static fn() => file_put_contents( $master, $original ),
		'edition_integrity_failed',
	),
	'the finished sample cannot be saved' => array(
		// A folder in its place lets the working file be written and stops the last step.
		static function () use ( $sample ): void {
			rename( $sample, "$sample.kept" );
			mkdir( $sample, 0700 );
		},
		static function () use ( $sample ): void {
			rmdir( $sample );
			rename( "$sample.kept", $sample );
		},
		'sample_save_failed',
	),
);
$positions = 1;
foreach ( $troubles as $trouble => list( $break, $repair, $expected ) ) {
	$before = Import\read_sample( $book, $record );
	++$positions;
	$break();
	try {
		Import\generate_sample( $book, $digest, array( $positions ) );
		$code = '';
	} catch ( Import\Epub_Error $error ) {
		$code = $error->getMessage();
	}
	$repair();
	clearstatcache();
	check_retry( $expected === $code, "$trouble: expected $expected, got '$code'" );
	check_retry( Import\read_sample( $book, $record ) === $before, "$trouble: the saved sample changed although nothing was made" );
	Import\generate_sample( $book, $digest, array( $positions ) );
	check_retry( array( $positions ) === array_keys( Import\read_sample( $book, $record ) ), "$trouble: the second attempt did not make the sample" );
}

check_retry( Catalogue\approved_sample( $book ) === $public, 'the published sample changed without a new approval' );
check_retry( array( $digest ) === array_keys( Import\edition_history( $book ) ), 'an attempt added an edition' );
check_retry( ! preg_grep( '/\A(sample|approved-sample)-/', scandir( $directory ) ), 'a failed attempt left a working file' );
WP_CLI::log( 'PASS a failed reading sample names its reason, changes nothing and works on the next attempt' );
wp_delete_post( $book, true );
