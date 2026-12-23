<?php
/**
 * A processing step whose request died is reported, can be taken up again or dismissed.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/interrupted.php <fixtures>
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

function check_interrupted( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( "PASS $test" );
}

/**
 * Run code in a second request and tell how it ended.
 */
function second_request( string $code ): int {
	$command = array( 'wp', '--path=' . ABSPATH, '--user=' . wp_get_current_user()->user_login, 'eval', $code );
	$process = proc_open(
		$command,
		array(
			1 => array( 'file', '/dev/null', 'w' ),
			2 => array( 'file', '/dev/null', 'w' ),
		),
		$pipes
	);
	return proc_close( $process );
}

function job_of( int $book ): array {
	wp_cache_delete( $book, 'post_meta' );
	return Import\interrupted_job( $book );
}

$book = Catalogue\save_draft( 0, 'Fixture for a stopped request' );
$put  = static function ( string $file ) use ( $book, $fixtures ): void {
	Import\with_edition_lock(
		$book,
		static function ( string $private ) use ( $book, $fixtures, $file ): void {
			$temporary = tempnam( $private, 'publication-' );
			copy( "$fixtures/$file", $temporary );
			Import\store_edition( $book, $private, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
		}
	);
};
$put( 'reflowable.epub' );
$digest = Import\edition( $book )['digest'];
check_interrupted( ! get_post_meta( $book, Import\JOB_META, true ), 'a finished import leaves no note' );

Import\generate_sample( $book, $digest, array( 1 ) );
$before = Import\read_sample( $book, Import\edition( $book ) );
check_interrupted( ! get_post_meta( $book, Import\JOB_META, true ), 'a finished sample leaves no note' );

try {
	Import\generate_sample( $book, $digest, array( 999 ) );
	$refused = false;
} catch ( Import\Epub_Error ) {
	$refused = true;
}
check_interrupted( $refused && ! get_post_meta( $book, Import\JOB_META, true ), 'a refused sample leaves no note' );

// The time limit of PHP ends the request while the sample is being made.
second_request(
	"add_action( 'added_post_meta', static function ( \$id, \$post, \$key ) {
		if ( PubliLeaf\\Import\\JOB_META === \$key ) {
			set_time_limit( 1 );
			while ( true ) { md5( 'x' ); }
		}
	}, 10, 3 );
	PubliLeaf\\Import\\generate_sample( $book, '$digest', array( 2 ) );"
);
$job = job_of( $book );
check_interrupted(
	'sample' === ( $job['step'] ?? '' ) && array( 2 ) === $job['positions'] && Import\read_sample( $book, Import\edition( $book ) ) === $before,
	'a request ended by the time limit leaves the earlier sample and the new choice to take up'
);

// While another request holds the book, nothing is reported as stopped.
$directory = Import\edition_directory( $book );
$held      = fopen( "$directory/.lock", 'c' );
flock( $held, LOCK_EX );
$running = job_of( $book );
try {
	Import\discard_job( $book );
	$busy = false;
} catch ( Import\Epub_Error $error ) {
	$busy = 'upload_busy' === $error->getMessage();
}
fclose( $held );
check_interrupted( ! $running && $busy, 'a book in work is not reported as stopped' );

Import\retry_sample( $book );
$again = Import\read_sample( $book, Import\edition( $book ) );
check_interrupted( array( 2 ) === array_keys( $again ) && ! get_post_meta( $book, Import\JOB_META, true ), 'trying again makes the sample with the same choice' );

// The process is killed; dismissing keeps what was there.
$before = $again;
second_request(
	"add_action( 'added_post_meta', static function ( \$id, \$post, \$key ) {
		if ( PubliLeaf\\Import\\JOB_META === \$key ) {
			posix_kill( getmypid(), 9 );
		}
	}, 10, 3 );
	PubliLeaf\\Import\\generate_sample( $book, '$digest', array( 1 ) );"
);
$killed = 'sample' === ( job_of( $book )['step'] ?? '' );
Import\discard_job( $book );
check_interrupted( $killed && ! job_of( $book ) && $before === Import\read_sample( $book, Import\edition( $book ) ), 'dismissing a killed request keeps the earlier sample' );

// A killed replacement keeps the selected file.
second_request(
	"add_filter( 'update_post_metadata', static function ( \$check, \$id, \$key ) {
		if ( PubliLeaf\\Import\\EDITION_META === \$key ) {
			posix_kill( getmypid(), 9 );
		}
		return \$check;
	}, 10, 3 );
	PubliLeaf\\Import\\with_edition_lock( $book, static function ( \$private ) {
		\$temporary = tempnam( \$private, 'publication-' );
		copy( '$fixtures/no-cover.epub', \$temporary );
		PubliLeaf\\Import\\store_edition( $book, \$private, \$temporary, hash_file( 'sha256', \$temporary ), 'epub' );
	} );"
);
$job = job_of( $book );
check_interrupted( 'import' === ( $job['step'] ?? '' ) && $digest === Import\edition( $book )['digest'], 'a killed replacement is reported and the earlier file stays' );
$put( 'no-cover.epub' );
check_interrupted( ! get_post_meta( $book, Import\JOB_META, true ) && $digest !== Import\edition( $book )['digest'], 'uploading the file again finishes the replacement' );

// A note is only a note: dismissing it removes no book file, also before the folder is confirmed,
// and a folder of another website is left as it is.
$note      = PubliLeaf\Storage\verified_directory() . '/' . PubliLeaf\Storage\OWNER_FILE;
$mine      = file_get_contents( $note );
$directory = Import\edition_directory( $book );
$files     = scandir( $directory );
$stopped   = array(
	'step'    => 'import',
	'edition' => str_repeat( 'a', 64 ),
);
update_post_meta( $book, Import\JOB_META, $stopped );
unlink( $note );
Import\discard_job( $book );
check_interrupted( ! job_of( $book ) && scandir( $directory ) === $files, 'a note is dismissed in an unconfirmed folder and every file stays' );

update_post_meta( $book, Import\JOB_META, $stopped );
file_put_contents( $note, '{"address":"copy.invalid","database":"0"}' );
try {
	Import\discard_job( $book );
	$reason = '';
} catch ( Import\Epub_Error $error ) {
	$reason = $error->getMessage();
}
check_interrupted( 'storage_elsewhere' === $reason && job_of( $book ) && scandir( $directory ) === $files, 'in a folder of another website nothing is changed' );
file_put_contents( $note, $mine );
chmod( $note, 0600 );

// A damaged note counts as none.
$selected = Import\edition( $book )['digest'];
foreach ( array(
	'text',
	array( 'step' => 'sample', 'edition' => $selected ),
	array( 'step' => 'sample', 'edition' => $selected, 'positions' => 'one' ),
	array( 'step' => 'sample', 'edition' => $selected, 'positions' => array( 'one' ) ),
	array( 'step' => 'import' ),
	array( 'step' => array(), 'edition' => $selected ),
) as $damaged ) {
	update_post_meta( $book, Import\JOB_META, $damaged );
	try {
		Import\retry_sample( $book );
		$reason = '';
	} catch ( Import\Epub_Error $error ) {
		$reason = $error->getMessage();
	}
	check_interrupted( ! job_of( $book ) && 'stale' === $reason, 'a damaged note counts as none' );
}

wp_delete_post( $book, true );
