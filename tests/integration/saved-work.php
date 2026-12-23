<?php
/**
 * Saved work moves a book to the front of the library, whatever the step stores.
 *
 * Usage: wp eval-file tests/integration/saved-work.php <reflowable.epub>
 * Needs private storage and the users that foundation.php creates.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

function check_saved_work( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

global $wpdb;
$fixture = (string) $args[0];
wp_set_current_user( get_user_by( 'login', 'admin_test' )->ID );
$book  = Catalogue\save_draft( 0, 'Older fictional work' );
$newer = Catalogue\save_draft( 0, 'Newer fictional work' );
Import\with_edition_lock(
	$book,
	static function ( string $directory ) use ( $book, $fixture ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( $fixture, $temporary );
		Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);
$digest = Import\edition( $book )['digest'];
// The other draft was edited after the older one, but before anything below.
$wpdb->update( $wpdb->posts, array( 'post_modified' => '2021-01-01 00:00:00', 'post_modified_gmt' => '2021-01-01 00:00:00' ), array( 'ID' => $newer ) );
clean_post_cache( $newer );

// Make the book look untouched since 2020, run one action and see whether it counts as work.
$counts_as_work = static function ( callable $action ) use ( $book ): bool {
	global $wpdb;
	$old = '2020-01-01 00:00:00';
	$wpdb->update( $wpdb->posts, array( 'post_modified' => $old, 'post_modified_gmt' => $old ), array( 'ID' => $book ) );
	clean_post_cache( $book );
	$action();
	return $old !== get_post( $book )->post_modified;
};

check_saved_work( $counts_as_work( static fn() => Import\generate_sample( $book, $digest, array( 1 ) ) )
	&& $book === Catalogue\query_drafts( 1, 'offline' )->posts[0]->ID, 'saving a reading sample puts the book in front' );
$sample   = Import\read_sample( $book, Import\edition( $book ) );
$snapshot = hash( 'sha256', Catalogue\sample_snapshot( $sample ) );
check_saved_work( $counts_as_work( static fn() => Catalogue\approve_listing( $book, 'Older fictional work', '', '' ) ), 'publishing the details counts as work' );
check_saved_work( $counts_as_work( static fn() => Catalogue\approve_cover( $book, $digest, 'Fictional cover' ) ), 'approving the cover counts as work' );
check_saved_work( $counts_as_work( static fn() => Catalogue\approve_sample( $book, $digest, $snapshot ) ), 'approving the sample counts as work' );
check_saved_work( $counts_as_work( static fn() => Catalogue\withdraw_sample( $book ) ), 'withdrawing the sample counts as work' );
check_saved_work( $counts_as_work( static fn() => Catalogue\withdraw_cover( $book ) ), 'withdrawing the cover counts as work' );
check_saved_work( $counts_as_work( static fn() => Catalogue\withdraw_listing( $book ) ), 'withdrawing the book counts as work' );
check_saved_work( $counts_as_work( static fn() => update_post_meta( $book, Commerce\CURRENT_PRODUCT_META, 1 ) ), 'linking a shop product counts as work' );
check_saved_work( ! $counts_as_work( static fn() => Import\read_sample( $book, Import\edition( $book ) ) ), 'looking at a book is not work' );

wp_delete_post( $book, true );
wp_delete_post( $newer, true );
