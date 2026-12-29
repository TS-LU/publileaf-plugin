<?php
/**
 * Regression checks for the December 2026 directory review. Fictional data only.
 *
 * Usage: PUBLILEAF_REVIEW_FIXTURES=... wp eval-file tests/integration/wordpress-org-review.php
 * Run before configuring private storage on a disposable site.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || true !== PUBLILEAF_INTEGRATION_TEST
	|| 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST )
	|| defined( 'PUBLILEAF_PRIVATE_DIR' ) || Storage\stored_folder() ) {
	throw new RuntimeException( 'Use a disposable local site without configured storage.' );
}

function review_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	WP_CLI::log( 'PASS ' . $message );
}

$fixtures = (string) getenv( 'PUBLILEAF_REVIEW_FIXTURES' );
$user = get_user_by( 'login', 'admin_test' ) ?: get_user_by( 'login', 'setup_admin' );
wp_set_current_user( $user->ID );
$uploads = wp_upload_dir();
$folder = Storage\uploads_folder( true );
review_check( ! file_exists( $folder ), 'the test starts without the dedicated uploads folder' );
$mode = 'unknown';
$reply = static function ( $response, $arguments, $url ) use ( &$mode, $uploads, $folder ): mixed {
	if ( 'unknown' === $mode ) {
		return new WP_Error( 'http_request_failed', 'Fictional unavailable host' );
	}
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$base = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
	$file = str_starts_with( $path, $base . '/' ) ? $uploads['basedir'] . substr( $path, strlen( $base ) ) : '';
	$guarded = 'protected' === $mode && str_contains( $path, '/' . basename( $folder ) . '/' );
	return array(
		'headers' => array(),
		'body' => ! $guarded && is_file( $file ) ? file_get_contents( $file ) : '',
		'response' => array( 'code' => $guarded ? 403 : ( is_file( $file ) ? 200 : 404 ) ),
	);
};
add_filter( 'pre_http_request', $reply, 10, 3 );
try {
	review_check( 'unprotected' === Storage\create_folder( $folder ) && ! Storage\stored_folder(), 'an inconclusive uploads probe never enables storage' );
	$mode = 'exposed';
	review_check( 'unprotected' === Storage\create_folder( $folder ) && ! Storage\stored_folder(), 'an exposed uploads folder never enables storage' );
	$mode = 'protected';
	review_check( 'created' === Storage\create_folder( $folder ), 'a dedicated uploads folder with a complete protection probe is offered' );
	review_check( Storage\uploads_protected( $folder ) && Storage\confirm_folder() && $folder === Storage\verified_directory(), 'guard files, the HTTP result and administrator confirmation are all required' );
	$note = Storage\place_note( $folder );
	$note['time'] = time() - DAY_IN_SECONDS - 1;
	update_option( Storage\CHECKED_OPTION, $note );
	review_check( Storage\check_due( $folder ), 'completed checks become due after a day' );
	$mode = 'unknown';
	Storage\run_scheduled_probe();
	review_check( $folder === Storage\verified_directory() && ! empty( Storage\place_note( $folder )['retry'] ) && ! Storage\check_due( $folder ), 'a scheduled incomplete check waits before retrying' );
	$note = Storage\place_note( $folder );
	$note['time'] = time() - HOUR_IN_SECONDS - 1;
	update_option( Storage\CHECKED_OPTION, $note );
	review_check( Storage\check_due( $folder ), 'an incomplete check is retried after an hour' );
	$mode = 'protected';
	Storage\run_scheduled_probe();
	review_check( empty( Storage\place_note( $folder )['retry'] ) && ! Storage\check_due( $folder ), 'a completed retry clears the maintenance note' );
	review_check( (bool) preg_match( '/\Apublileaf-storage-[a-f0-9]{24}\z/', basename( $folder ) ) && is_file( $folder . '/index.php' ), 'new storage has its own generated name and index' );
	Storage\record_probe( $folder, array( 'state' => 'unknown', 'url' => '' ) );
	review_check( $folder === Storage\verified_directory() && ! empty( Storage\place_note( $folder )['retry'] ), 'a temporary incomplete follow-up is retried while the completed result stays available' );
	Storage\record_probe( $folder, array( 'state' => 'not_found', 'url' => '' ) );
	unlink( $folder . '/.htaccess' );
	review_check( null === Storage\verified_directory(), 'removing a guard file closes access' );
	file_put_contents( $folder . '/.htaccess', Storage\uploads_guard_files()['.htaccess'] );
	mkdir( $folder . '/nested', 0700 );
	review_check( 'overlap' === Storage\check_directory( $folder . '/nested', ABSPATH ), 'the exception never enables other uploads paths or nested candidates' );
	rmdir( $folder . '/nested' );
	$urls = Storage\probe_urls( $folder, 'fictional/check.pdf' );
	review_check( in_array( $uploads['baseurl'] . '/' . basename( $folder ) . '/fictional/check.pdf', $urls, true ), 'the configured uploads URL is probed explicitly' );
} finally {
	remove_filter( 'pre_http_request', $reply, 10 );
	foreach ( array( Storage\FOLDER_OPTION, Storage\EXPOSED_OPTION, Storage\CONFIRMED_OPTION, Storage\CHECKED_OPTION, Storage\UPLOADS_NAME_OPTION ) as $name ) {
		delete_site_option( $name );
		delete_option( $name );
	}
	if ( is_dir( $folder ) ) {
		foreach ( scandir( $folder ) as $name ) {
			if ( ! in_array( $name, array( '.', '..' ), true ) && is_file( $folder . '/' . $name ) ) {
				unlink( $folder . '/' . $name );
			}
		}
		rmdir( $folder );
	}
}

review_check( range( 1, 400 ) === Import\parse_positions( '1-400', 400 ) && array( 1 ) === Import\parse_positions( '1', 1 ), 'all pages and single-page books can be selected' );
review_check( array() === Import\parse_positions( '1,1', 2 ) && array() === Import\parse_positions( '1-3', 2 ), 'duplicate and out-of-range positions still fail' );
$metadata = Import\Epub_Inspector::inspect( $fixtures . '/reflowable.epub' );
$sample = Import\Epub_Inspector::sample( $fixtures . '/reflowable.epub', range( 1, count( $metadata['spine'] ) ), 'LESEPROBE' );
review_check( count( $sample ) === count( $metadata['spine'] ), 'the entire text is available without the 40-percent or 20000-byte caps' );
$long = Import\Epub_Inspector::sample( $fixtures . '/long-chapters.epub', range( 1, 6 ), 'LESEPROBE' );
review_check( array_sum( array_map( static fn( array $unit ): int => strlen( $unit['text'] ), $long ) ) > 20000, 'a real sample can exceed the former text-byte cap' );
review_check( array( 1 ) === array_keys( Import\Epub_Inspector::sample( $fixtures . '/single-section.epub', array( 1 ), 'LESEPROBE' ) ) && array( 1 ) === array_keys( Import\Cbz_Inspector::sample( $fixtures . '/single-page.cbz', array( 1 ), 'LESEPROBE' ) ), 'single-section EPUB and single-page CBZ samples are generated' );
$many_path = $fixtures . '/review-many.cbz';
$input = new ZipArchive();
$input->open( $fixtures . '/single-page.cbz' );
$page = $input->getFromName( 'page.png' );
$input->close();
$output = new ZipArchive();
$output->open( $many_path, ZipArchive::CREATE );
for ( $number = 1; $number <= 16; ++$number ) {
	$output->addFromString( 'page-' . $number . '.png', $page );
}
$output->close();
review_check( range( 1, 16 ) === array_keys( Import\Cbz_Inspector::sample( $many_path, range( 1, 16 ), 'LESEPROBE' ) ), 'a generated comic sample can exceed twelve pages' );
unlink( $many_path );
$sample = Import\Cbz_Inspector::sample( $fixtures . '/comic.cbz', range( 1, 6 ), 'LESEPROBE' );
review_check( range( 1, 6 ) === array_keys( $sample ), 'a whole comic remains watermarked and contains every selected page' );
$legacy = array( 1 => array( 'jpeg' => $sample[1]['jpeg'], 'alt' => 'Fictional page' ), 2 => array( 'text' => 'Fictional text', 'html' => '<p>Fictional text</p>' ) );
review_check( wp_json_encode( $legacy ) === wp_json_encode( Import\clean_sample( $legacy ) ), 'validation preserves existing sample field order and approval fingerprints' );

$clean = Import\clean_sample( array( 1 => array( 'text' => 'Fictional <words>', 'html' => '<p onclick="bad()">Text</p>' . "\x010\x01", 'closed' => true, 'images' => array( array( 'jpeg' => $sample[1]['jpeg'], 'alt' => '<b>Picture</b>' ) ), 'unknown' => 'omitted' ) ) );
review_check( ! isset( $clean[1]['unknown'] ) && ! str_contains( $clean[1]['html'], 'onclick' ) && str_contains( $clean[1]['html'], "\x010\x01" ) && 'Picture' === $clean[1]['images'][0]['alt'] && 'Fictional <words>' === $clean[1]['text'], 'decoded samples clean each field and preserve literal text and picture placeholders' );
review_check( array() === Import\clean_sample( array( 1 => array( 'text' => array() ) ) ) && array() === Import\clean_sample( array( 1 => array( 'jpeg' => 'unsafe<>' ) ) ), 'malformed decoded samples fail closed' );
$files = PubliLeaf\Copies\link_files( (object) array( 'files' => '{"epub":"' . str_repeat( 'a', 64 ) . '","pdf":[],"cbz":"../bad","unknown":"x"}' ) );
review_check( array( 'epub' => str_repeat( 'a', 64 ) ) === $files, 'decoded copy links accept only supported formats and checked digests' );
$clean_facts = new ReflectionMethod( Import\Browser_Pdf::class, 'clean_facts' );
$facts = $clean_facts->invoke( null, array( 'pages' => 1, 'cover' => $sample[1]['jpeg'], 'title' => '<b>Fictional</b>', 'author' => array(), 'extra' => 'ignored' ) );
review_check( 'Fictional' === $facts['title'] && null === $facts['author'] && ! isset( $facts['extra'] ), 'stored PDF facts sanitize each metadata field and discard unknown keys' );
review_check( null === $clean_facts->invoke( null, array( 'pages' => 401, 'cover' => $sample[1]['jpeg'] ) ) && null === $clean_facts->invoke( null, array( 'pages' => 1, 'cover' => 'not-a-jpeg' ) ), 'stored PDF facts reject invalid page counts and cover bytes' );
WP_CLI::success( 'Directory review regression checks passed.' );

foreach ( array( 'reflowable', 'fixed-layout', 'comic', 'page-document' ) as $profile ) {
	review_check( 0 === Import\sample_suggestion( $profile, 1 ) && array() === Import\suggested_positions( $profile, 1, array( 1 => 100 ), array( 1 ) ), 'single-unit editions have no default suggestion: ' . $profile );
}
