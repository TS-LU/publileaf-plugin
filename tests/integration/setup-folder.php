<?php
/**
 * PubliLeaf makes its private folder itself. One step per call, because the folder is set when PHP starts.
 *
 * Usage: PUBLILEAF_FOLDER_STEP=... wp eval-file tests/integration/setup-folder.php
 * Called by setup-folder.sh on a website without PUBLILEAF_PRIVATE_DIR.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Storage;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

function check_folder( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

$base   = (string) getenv( 'PUBLILEAF_FOLDER_BASE' );
$answer = static function ( callable $reply ): void {
	remove_all_filters( 'pre_http_request' );
	add_filter( 'pre_http_request', static fn( $response, $arguments, $url ) => $reply( $url ), 10, 3 );
};
$page   = static fn( int $code, string $body ): array => array(
	'headers'  => array(),
	'body'     => $body,
	'response' => array( 'code' => $code, 'message' => '' ),
	'cookies'  => array(),
	'filename' => null,
);
$silent = static fn(): WP_Error => new WP_Error( 'http_request_failed', 'No answer' );

if ( 'refusals' === getenv( 'PUBLILEAF_FOLDER_STEP' ) ) {
	check_folder( 'missing' === Storage\configured_directory_status() && ! Storage\uses_stored_folder(), 'the website starts without a folder' );
	$answer( $silent );

	mkdir( $base . '/used', 0700 );
	file_put_contents( $base . '/used/letter.txt', 'fictional' );
	check_folder( 'taken' === Storage\create_folder( $base . '/used' ) && is_file( $base . '/used/letter.txt' ), 'a folder with other things in it is left alone' );
	mkdir( $base . '/other', 0700 );
	file_put_contents( $base . '/other/' . Storage\OWNER_FILE, '{"address":"other.invalid","database":"x"}' );
	check_folder( 'taken' === Storage\create_folder( $base . '/other' ), 'the folder of another website is left alone' );
	mkdir( $base . '/target', 0700 );
	symlink( $base . '/target', $base . '/link' );
	check_folder( 'taken' === Storage\create_folder( $base . '/link' ), 'a link is not followed' );
	mkdir( $base . '/wide' );
	chmod( $base . '/wide', 0755 );
	check_folder( 'failed' === Storage\create_folder( $base . '/wide' ) && 0755 === ( fileperms( $base . '/wide' ) & 0777 ), 'a folder that others may read is neither used nor changed' );
	check_folder( 'failed' === Storage\create_folder( $base . '/none/deep' ) && ! is_dir( $base . '/none' ), 'only one folder is made, not the way to it' );
	check_folder( 'failed' === Storage\create_folder( WP_CONTENT_DIR . '/publileaf-inside' ) && ! file_exists( WP_CONTENT_DIR . '/publileaf-inside' ), 'nothing is made inside the website' );

	// A server that shows the folder.
	$answer(
		static function ( string $url ) use ( $base, $page ): array {
			$file = $base . '/open/' . implode( '/', array_slice( explode( '/', (string) wp_parse_url( $url, PHP_URL_PATH ) ), -2 ) );
			return is_file( $file ) ? $page( 200, (string) file_get_contents( $file ) ) : $page( 404, '' );
		}
	);
	check_folder( 'exposed' === Storage\create_folder( $base . '/open' ) && ! file_exists( $base . '/open' ), 'a folder that the website shows is removed again' );

	// Two clicks at once: the other request is done first, while this one still asks the website.
	$other = false;
	$answer(
		static function () use ( $base, &$other, $silent ): WP_Error {
			if ( ! $other ) {
				$other = true;
				add_site_option( Storage\FOLDER_OPTION, array( 'path' => $base . '/twice', 'confirmed' => false ) );
			}
			return $silent();
		}
	);
	check_folder( 'created' === Storage\create_folder( $base . '/twice' ) && is_dir( $base . '/twice' ), 'two requests at once do not remove the folder' );
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) )[0] );
	$book = PubliLeaf\Catalogue\save_draft( 0, 'Fictional book without files' );
	update_post_meta( $book, PubliLeaf\Import\FOLDER_META, '1' );
	check_folder( ! PubliLeaf\Catalogue\may_leave_files( $book ), 'the folder that PubliLeaf made is looked at before a book is deleted' );
	wp_delete_post( $book, true );
	delete_site_option( Storage\FOLDER_OPTION );

	// This website's own folder with a book in it, after an older database was restored.
	mkdir( $base . '/twice/site-1-book-1', 0700 );
	$answer(
		static function ( string $url ) use ( $base, $page ): array {
			$file = $base . '/twice/' . implode( '/', array_slice( explode( '/', (string) wp_parse_url( $url, PHP_URL_PATH ) ), -2 ) );
			return is_file( $file ) ? $page( 200, (string) file_get_contents( $file ) ) : $page( 404, '' );
		}
	);
	check_folder( 'created' === Storage\create_folder( $base . '/twice' ) && 'exposed' === Storage\configured_directory_status(), 'a folder with books that the website shows keeps its warning' );
	delete_site_option( Storage\FOLDER_OPTION );
	delete_site_option( Storage\EXPOSED_OPTION );

	// A file was there a moment ago and somebody else removed it, which PHP does not notice by itself.
	$answer( $silent );
	file_put_contents( $base . '/before', 'fictional' );
	realpath( $base . '/before' );
	exec( 'rm ' . escapeshellarg( $base . '/before' ) );
	check_folder( 'created' === Storage\create_folder( $base . '/before' ), 'what PHP remembers of the place does not stand in the way' );
	delete_site_option( Storage\FOLDER_OPTION );
	check_folder( false === get_site_option( Storage\FOLDER_OPTION ), 'no refusal leaves a setting behind' );
	WP_CLI::success( 'Folder refusals passed.' );
}

if ( 'state' === getenv( 'PUBLILEAF_FOLDER_STEP' ) ) {
	WP_CLI::log(
		implode(
			' ',
			array(
				Storage\configured_directory_status(),
				Storage\uses_stored_folder() ? 'stored' : 'config',
				Storage\verified_directory() ?? 'closed',
			)
		)
	);
}
