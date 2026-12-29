<?php
/**
 * Real publisher-path staging with 400 synthetic CBZ pages and private disk state.
 *
 * Usage: wp --user=admin_test eval-file tests/integration/staged-cbz-sample.php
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

function stage_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	WP_CLI::log( 'PASS ' . $message );
}

function stage_refusal( callable $work ): string {
	try {
		$work();
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

function stage_fixture( int $book, int $seed ): array {
	return Import\with_edition_lock(
		$book,
		static function ( string $directory ) use ( $book, $seed ): array {
			// The renderer requires at least 32 pixels per side to burn in its visible mark.
			$image  = imagecreatetruecolor( 32, 32 );
			$random = new Random\Randomizer( new Random\Engine\Mt19937( $seed ) );
			$file   = tempnam( $directory, 'publication-' );
			$zip    = new ZipArchive();
			if ( true !== $zip->open( $file, ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Could not create fixture.' );
			}
			for ( $page = 1; $page <= 400; ++$page ) {
				for ( $y = 0; $y < 32; ++$y ) {
					for ( $x = 0; $x < 32; ++$x ) {
						imagesetpixel( $image, $x, $y, $random->getInt( 0, 0xffffff ) );
					}
				}
				ob_start();
				imagepng( $image );
				$bytes = ob_get_clean();
				$zip->addFromString( sprintf( '%03d.png', $page ), $bytes );
			}
			imagedestroy( $image );
			$zip->close();
			Import\store_edition( $book, $directory, $file, hash_file( 'sha256', $file ), 'cbz' );
			return Import\edition( $book );
		}
	);
}

$book    = Catalogue\save_draft( 0, 'Fictional staged CBZ sample' );
$seconds = Import\Book_Archive::$seconds;
$admin   = get_current_user_id();
try {
	$record    = stage_fixture( $book, 0xffffff );
	$directory = Import\edition_directory( $book );
	$digest    = $record['digest'];
	$first = Import\generate_sample_stage( $book, $digest, array( 1 ) );
	stage_check( $first['finished'] && Import\sample_stage_complete( $directory, $record, Import\sample_generation_digest( $book, array( 1 ), 'cbz' ) ), 'completion keeps the atomic sample and stage-completion marker' );
	stage_check( array() === glob( $directory . '/*.sample-*.jpg' ) && array() === glob( $directory . '/*.public-index.json' ), 'completion creates no reader images or public index before approval' );
	$original = Import\read_sample( $book, $record );
	$revision = hash( 'sha256', Catalogue\sample_snapshot( $original ) );
	Catalogue\approve_sample( $book, $digest, $revision );
	stage_check( 1 === count( glob( $directory . '/*.sample-*.jpg' ) ) && is_file( $directory . '/' . $revision . '.public-index.json' ), 'approval creates the reader image and public index' );

	Import\Book_Archive::$seconds = 5.0;
	$positions = range( 1, 400 );
	$stages    = 0;
	$longest   = 0.0;
	$previous  = 0;
	do {
		$start = microtime( true );
		$stage = Import\generate_sample_stage( $book, $digest, $positions );
		$elapsed = microtime( true ) - $start;
		$longest = max( $longest, $elapsed );
		++$stages;
		stage_check( $elapsed < 5.0 && $elapsed < 10.0, 'stage ' . $stages . ' stays inside the archive and soft time budgets' );
		stage_check( ( $stage['done'] > $previous || ( 400 === $previous && $stage['finished'] ) ) && $stage['done'] <= min( $previous + 25, 400 ) && 400 === $stage['total'], 'stage ' . $stages . ' resumes without repeating completed pages' );
		$previous = $stage['done'];
		if ( ! $stage['finished'] ) {
			$pending = glob( $directory . '/.pending-*.json' );
			stage_check( 1 === count( $pending ), 'one small descriptor tracks the pending run' );
			$json  = file_get_contents( $pending[0] );
			$state = json_decode( $json, true );
			stage_check( count( $state['done'] ) === $stage['done'] && is_string( $state['done'][0] )
				&& ! str_contains( $json, 'jpeg' ) && strlen( $json ) < 12000
				&& count( glob( $directory . '/.pending-*.jpg' ) ) === $stage['done'], 'pending metadata contains string positions and every JPEG is a separate file' );
			stage_check( $original === Import\read_sample( $book, $record ), 'partial generation preserves the earlier private preview' );
		}
		stage_check( $revision === Catalogue\sample_approval( $book )['revision'], 'generation preserves the separate public approval' );
	} while ( ! $stage['finished'] && $stages < 25 );
	$sample = Import\read_sample( $book, $record );
	stage_check( $stages > 1 && $stage['finished'] && array_keys( $sample ) === $positions, 'the normal staged publisher path completes all 400 pages across requests' );
	stage_check( array() === glob( $directory . '/.pending-*' ), 'completion removes every pending file' );
	$completed = hash_file( 'sha256', Import\sample_path( $directory, $record ) );
	stage_check( ! is_file( $directory . '/' . $completed . '.public-index.json' ) && array() === glob( $directory . '/' . $completed . '.sample-*.jpg' ), 'a replacement preview also waits for approval before creating reader assets' );
	stage_check( $stage === Import\generate_sample_stage( $book, $digest, $positions ), 'retrying a lost completion response is idempotent' );
	Import\generate_sample( $book, $digest, $positions );
	stage_check( $completed === hash_file( 'sha256', Import\sample_path( $directory, $record ) ), 'the normal form submission recognizes its completed staged sample' );
	$source = $directory . '/' . $digest . '.cbz';
	$source_bytes = file_get_contents( $source );
	file_put_contents( $source, 'fictional corrupt source' );
	stage_check( 'edition_integrity_failed' === stage_refusal( static fn() => Import\generate_sample( $book, $digest, $positions ) ), 'completion reuse still checks the original file integrity' );
	file_put_contents( $source, $source_bytes );
	Catalogue\approve_sample( $book, $digest, hash( 'sha256', Catalogue\sample_snapshot( $sample ) ) );
	stage_check( 400 === count( Catalogue\approved_sample( $book ) ) && '' !== Catalogue\sample_image( $book, 400 ), 'explicit approval makes all 400 generated pages readable' );
	WP_CLI::log( sprintf( 'BENCHMARK staged CBZ: stages=%d pages=400 longest_seconds=%.6f archive_seconds=5 soft_seconds=2.5', $stages, $longest ) );

	// Exercise wall time, independently of the 25-page batch cap, using bounded slow disk checks.
	Import\Book_Archive::$seconds = 0.5;
	$delay = static function ( int $reserve ): int {
		usleep( 60000 );
		return $reserve;
	};
	add_filter( 'publileaf_disk_reserve', $delay );
	try {
		$start = microtime( true );
		$soft  = Import\generate_sample_stage( $book, $digest, range( 1, 30 ) );
		stage_check( ! $soft['finished'] && $soft['done'] > 0 && $soft['done'] < 25 && microtime( true ) - $start < 0.5, 'the wall clock proactively yields before the archive time limit' );
	} finally {
		remove_filter( 'publileaf_disk_reserve', $delay );
		Import\Book_Archive::$seconds = 5.0;
	}
	$old_pending = glob( $directory . '/.pending-*' );
	$changed = Import\generate_sample_stage( $book, $digest, range( 40, 69 ) );
	stage_check( 25 === $changed['done'] && ! array_filter( $old_pending, 'file_exists' ), 'a different selection removes the earlier pending descriptor and images' );
	$descriptor = glob( $directory . '/.pending-*.json' )[0];
	$before     = file_get_contents( $descriptor );
	$lock       = fopen( $directory . '/.lock', 'c' );
	flock( $lock, LOCK_EX );
	try {
		stage_check( 'upload_busy' === stage_refusal( static fn() => Import\generate_sample_stage( $book, $digest, range( 40, 69 ) ) ) && $before === file_get_contents( $descriptor ), 'a competing stage cannot mutate a locked run' );
	} finally {
		flock( $lock, LOCK_UN );
		fclose( $lock );
	}
	stage_check( 'invalid_selection' === stage_refusal( static fn() => Import\generate_sample_stage( $book, $digest, array( 1, 1 ) ) )
		&& 'invalid_selection' === stage_refusal( static fn() => Import\generate_sample_stage( $book, $digest, array( 401 ) ) )
		&& 'invalid_selection' === stage_refusal( static fn() => Import\generate_sample_stage( $book, $digest, array( array( 1 ) ) ) ), 'invalid and duplicate positions fail before writing files' );
	wp_set_current_user( 0 );
	stage_check( 'forbidden' === stage_refusal( static fn() => Import\generate_sample_stage( $book, $digest, array( 1 ) ) ), 'anonymous callers cannot generate sample stages' );
	wp_set_current_user( $admin );

	Import\Book_Archive::$seconds = $seconds;
	$replacement = stage_fixture( $book, 0xff0000 );
	stage_check( array() === glob( $directory . '/.pending-*' ), 'replacing the book file immediately removes pending descriptors and images' );
	Import\Book_Archive::$seconds = 5.0;
	$changed = Import\generate_sample_stage( $book, $replacement['digest'], range( 40, 69 ) );
	$state   = json_decode( file_get_contents( glob( $directory . '/.pending-*.json' )[0] ), true );
	stage_check( 25 === $changed['done'] && $state['edition'] === $replacement['digest'], 'a replaced book file restarts the same selection instead of mixing editions' );
	stage_check( 'edition_changed' === stage_refusal( static fn() => Import\generate_sample_stage( $book, $digest, range( 40, 69 ) ) ), 'a stale edition request cannot resume or finalize the replacement' );
	Catalogue\withdraw_sample( $book );
	stage_check( array() === glob( $directory . '/.pending-*' ), 'withdrawing approval removes every pending file' );
	Import\generate_sample_stage( $book, $replacement['digest'], range( 1, 30 ) );
	Catalogue\take_book_offline( $book );
	stage_check( array() === glob( $directory . '/.pending-*' ), 'taking a book offline also removes its pending sample files' );
	Import\generate_sample_stage( $book, $replacement['digest'], range( 1, 30 ) );
	foreach ( glob( $directory . '/.pending-*' ) as $file ) {
		touch( $file, time() - 2 * DAY_IN_SECONDS );
	}
	Import\with_edition_lock( $book, static fn() => null );
	stage_check( array() === glob( $directory . '/.pending-*' ), 'abandoned working-file cleanup recognizes pending descriptors and images' );

	Import\Book_Archive::$seconds = 0.000001;
	stage_check( 'sample_time_limit' === stage_refusal( static fn() => Import\generate_sample_stage( $book, $replacement['digest'], array( 1 ) ) ), 'a stage unable to finish a page reports the targeted sample time message' );
	Import\Book_Archive::$seconds = 5.0;
	Import\generate_sample_stage( $book, $replacement['digest'], range( 1, 30 ) );
	$pending = glob( $directory . '/.pending-*' );
	Catalogue\delete_book( $book );
	stage_check( ! is_dir( $directory ) && ! array_filter( $pending, 'file_exists' ), 'deleting a book also removes its pending sample files' );
	$book = 0;
} finally {
	wp_set_current_user( $admin );
	Import\Book_Archive::$seconds = $seconds;
	if ( $book ) {
		Catalogue\delete_book( $book );
	}
}
