<?php
/**
 * Run one heavy operation on a large book and report time and memory.
 *
 * Environment: PUBLILEAF_PERF_STEP (upload, sample, publish, export or intact),
 * PUBLILEAF_PERF_FILE (a generate-large.php output), PUBLILEAF_TIME_LIMIT
 * (seconds, default 30) and PUBLILEAF_MEMORY_LIMIT (default 128M), which are
 * the PHP defaults a web request gets without host settings.
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress site.' );
}

$step  = (string) getenv( 'PUBLILEAF_PERF_STEP' );
$file  = (string) getenv( 'PUBLILEAF_PERF_FILE' );
$limit = false === getenv( 'PUBLILEAF_TIME_LIMIT' ) ? 30 : (int) getenv( 'PUBLILEAF_TIME_LIMIT' );
ini_set( 'memory_limit', getenv( 'PUBLILEAF_MEMORY_LIMIT' ) ?: '128M' );

$started = hrtime( true );
$result  = 'killed';
register_shutdown_function(
	static function () use ( $step, $file, $started, &$result ): void {
		$error = error_get_last();
		if ( $error && ( $error['type'] & ( E_ERROR | E_COMPILE_ERROR ) ) ) {
			$result = str_contains( $error['message'], 'Maximum execution time' ) ? 'time_limit'
				: ( str_contains( $error['message'], 'Allowed memory size' ) ? 'memory_limit' : 'fatal' );
		}
		printf(
			"PERF %-7s %-18s %-14s %7.1f s  PHP %4d MiB of %s  process %4d MiB\n",
			$step,
			basename( $file ),
			$result,
			( hrtime( true ) - $started ) / 1e9,
			(int) ( memory_get_peak_usage( true ) / 1048576 ),
			ini_get( 'memory_limit' ),
			(int) ( getrusage()['ru_maxrss'] / 1024 )
		);
	}
);
set_time_limit( $limit );
// WP-CLI's wp_die() exits inside WordPress's fatal error handler and would hide the result line.
add_filter( 'wp_die_handler', static fn() => '__return_null', PHP_INT_MAX );

$key    = 'publileaf_perf_' . sanitize_key( basename( $file ) );
$book   = (int) get_option( $key );
$format = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
$text   = str_contains( basename( $file ), 'text' );

try {
	if ( 'upload' === $step ) {
		$book = Catalogue\save_draft( 0, basename( $file ) );
		update_option( $key, $book );
		Import\with_edition_lock(
			$book,
			static function ( string $directory ) use ( $book, $file, $format ): void {
				// What the upload handler does once PHP has received the file.
				$temporary = tempnam( $directory, 'publication-' );
				try {
					copy( $file, $temporary );
					chmod( $temporary, 0600 );
					Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), $format );
				} finally {
					if ( is_file( $temporary ) ) {
						unlink( $temporary );
					}
				}
			}
		);
	} elseif ( 'sample' === $step ) {
		$edition = Import\edition( $book );
		// A text sample is bounded by bytes, a page sample by pages.
		Import\generate_sample( $book, $edition['digest'], range( 1, $text ? 2 : 12 ) );
	} elseif ( 'publish' === $step ) {
		$digest = Import\edition( $book )['digest'];
		$sample = Import\read_sample( $book, Import\edition( $book ) );
		Catalogue\approve_sample( $book, $digest, hash( 'sha256', Catalogue\sample_snapshot( $sample ) ) );
		Catalogue\approve_listing( $book, basename( $file ), 'Fictional creator', 'Synthetic summary' );
		if ( ! $text ) {
			Catalogue\approve_cover( $book, $digest, 'Synthetic cover', 1 );
		}
	} elseif ( 'export' === $step ) {
		$copy = Import\watermarked_export( $book, Import\edition( $book )['digest'], 'Synthetic reader', $format );
		unlink( $copy );
	} elseif ( 'intact' === $step ) {
		// After a killed request: same draft, same public files, no leftovers.
		$edition = Import\edition( $book );
		$path    = Import\edition_directory( $book );
		$left    = array_values( array_filter( scandir( $path ), static fn( string $name ): bool => (bool) preg_match( '/\A(watermarked|marked-image|sample|publication)-/', $name ) ) );
		if ( $left ) {
			throw new RuntimeException( count( $left ) . ' temporary files left' );
		}
		if ( hash_file( 'sha256', $file ) !== $edition['digest'] || ! Catalogue\approved_sample( $book ) || ( ! $text && ! Catalogue\public_cover( $book ) ) ) {
			throw new RuntimeException( 'draft or public output changed' );
		}
	} else {
		WP_CLI::error( 'Unknown performance step.' );
	}
	$result = 'ok';
} catch ( Import\Epub_Error $error ) {
	$result = $error->getMessage();
} catch ( RuntimeException $error ) {
	$result = $error->getMessage();
}

if ( 'ok' !== $result ) {
	WP_CLI::halt( 1 );
}
