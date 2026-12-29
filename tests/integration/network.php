<?php
/**
 * PubliLeaf on two sites of one network, sharing one private folder. Called by hosts.sh for each site.
 *
 * Usage: wp --url=SITE --user=<network administrator> eval-file tests/integration/network.php FIXTURES STEP
 *
 * @package PubliLeaf
 */

use PubliLeaf\Admin;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() || ! is_multisite() ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress network.' );
}
list( $fixtures, $step ) = $args;
$site = get_current_blog_id();

function check_network( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( 'Site ' . get_current_blog_id() . ': ' . $test );
	}
	WP_CLI::log( 'PASS site ' . get_current_blog_id() . ': ' . $test );
}

// The optional uploads location follows the existing network-wide folder model.
$before = get_current_blog_id();
$prepared = Storage\uploads_folder( true );
check_network( is_dir( dirname( $prepared ) ), 'explicit setup prepares the WordPress upload parent' );
switch_to_blog( get_main_site_id() );
$main_uploads = wp_upload_dir();
restore_current_blog();
$expected = untrailingslashit( $main_uploads['basedir'] ) . '/' . basename( $prepared );
check_network( $expected === Storage\uploads_folder(), 'the uploads storage option has one path throughout the network' );
check_network( Storage\is_uploads_folder( $expected ), 'the shared uploads child is recognized on every site' );
check_network( in_array( $main_uploads['baseurl'] . '/' . basename( $prepared ) . '/fictional/check.pdf', Storage\probe_urls( $expected, 'fictional/check.pdf' ), true ), 'the network storage URL is included in the protection probe' );
check_network( $before === get_current_blog_id(), 'looking up uploads storage restores the current site' );

if ( 'create' === $step ) {
	add_filter( 'pre_http_request', static fn() => new WP_Error( 'http_request_failed', 'No answer' ) );
	check_network( 'missing' === Storage\configured_directory_status(), 'there is no folder yet' );
	check_network( 'created' === Storage\create_folder( '/var/publileaf-network' ), 'the folder is made' );
	check_network( Storage\confirm_folder(), 'and confirmed for the network' );
}
if ( 'book' === $step ) {
	check_network( 'ready' === Storage\configured_directory_status(), 'the folder of the network is ready' );
	check_network( 'mine' === Storage\owner_state( Storage\verified_directory() ), 'the folder belongs to the network' );
	$book = Catalogue\save_draft( 0, "Book of site $site" );
	Import\with_edition_lock(
		$book,
		static function ( string $directory ) use ( $book, $fixtures ): void {
			$file = tempnam( $directory, 'publication-' );
			copy( $fixtures . '/reflowable.epub', $file );
			Import\store_edition( $book, $directory, $file, hash_file( 'sha256', $file ), 'epub' );
		}
	);
	check_network( "site-$site-book-$book" === basename( Import\edition_directory( $book ) ), 'the book has a folder with the number of its site' );
	check_network( 1 === count( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'post_status' => 'any', 'fields' => 'ids' ) ) ), 'no book of the other site is listed' );
	check_network( Admin\can_run_setup(), 'a network administrator may open the setup' );

	$user = wp_insert_user( array( 'user_login' => "manager$site", 'user_pass' => wp_generate_password(), 'user_email' => "manager$site@example.invalid", 'role' => 'administrator' ) );
	wp_set_current_user( $user );
	check_network( current_user_can( Catalogue\PUBLISH_BOOKS ) && ! Admin\can_run_setup(), 'the administrator of one site publishes books but does not open the setup' );
}
