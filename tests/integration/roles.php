<?php
/**
 * Who may do what with somebody else's book: authors, publishers and shop managers.
 *
 * Needs WooCommerce for the shop manager role.
 * Usage: wp --user=<administrator> eval-file tests/integration/roles.php <fixtures>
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
$fixtures = rtrim( $args[0], '/' );

function check_role( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
}

/** The refusal code of a step, or an empty string when it went through. */
function role_refusal( callable $step ): string {
	try {
		$step();
		return '';
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
}

/** A new user with this role and these extra permissions. */
function role_user( string $login, string $role, array $extra = array() ): int {
	$user = wp_insert_user(
		array(
			'user_login' => "role-$login",
			'user_pass'  => wp_generate_password(),
			'user_email' => "role-$login@example.invalid",
			'role'       => $role,
		)
	);
	check_role( is_int( $user ), "Could not create the synthetic $login." );
	foreach ( $extra as $capability ) {
		( new WP_User( $user ) )->add_cap( $capability );
	}
	return $user;
}

$owner = role_user( 'owner', 'publileaf_creator', array( Catalogue\PUBLISH_BOOKS ) );
wp_set_current_user( $owner );
$book = Catalogue\save_draft( 0, 'Private book of one author' );
Import\with_edition_lock(
	$book,
	static function ( string $directory ) use ( $book, $fixtures ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( "$fixtures/fixed-layout.epub", $temporary );
		Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);
$digest = Import\edition( $book )['digest'];
Import\generate_sample( $book, $digest, array( 1 ) );
$snapshot = hash( 'sha256', Catalogue\sample_snapshot( Import\read_sample( $book, Import\edition( $book ) ) ) );
Catalogue\approve_sample( $book, $digest, $snapshot );
check_role( Catalogue\approve_listing( $book, 'Private book of one author', '', '' ), 'the owner could not publish the listing' );
$listing = Catalogue\public_listing( $book );

$others = array(
	'another author'           => role_user( 'author', 'publileaf_creator' ),
	'a publisher of own books' => role_user( 'publisher', 'publileaf_creator', array( Catalogue\PUBLISH_BOOKS ) ),
	'a shop manager'           => role_user( 'merchant', 'shop_manager' ),
	'a shop manager who also writes and publishes' => role_user( 'merchant-author', 'shop_manager', array( Catalogue\EDIT_BOOKS, Catalogue\PUBLISH_BOOKS ) ),
);
foreach ( $others as $who => $user ) {
	wp_set_current_user( $user );
	check_role( null === Catalogue\editable_draft( $book ), "$who may edit the book" );
	check_role( is_wp_error( Catalogue\save_draft( $book, 'Taken over' ) ), "$who saved over the book" );
	check_role( ! in_array( $book, wp_list_pluck( Catalogue\query_drafts( 1 )->posts, 'ID' ), true ), "$who sees the book in the list" );
	check_role( ! current_user_can( 'read_post', $book ), "$who may read the draft" );
	check_role( ! Catalogue\approve_listing( $book, 'Taken over', '', '' ) && ! Catalogue\withdraw_listing( $book ), "$who changed the listing" );

	$steps = array(
		'sample'          => static fn() => Import\generate_sample( $book, $digest, array( 2 ) ),
		'approval'        => static fn() => Catalogue\approve_sample( $book, $digest, $snapshot ),
		'withdrawal'      => static fn() => Catalogue\withdraw_sample( $book ),
		'cover'           => static fn() => Catalogue\approve_cover( $book, $digest, 'Fixture' ),
		'cover withdraw'  => static fn() => Catalogue\withdraw_cover( $book ),
		'marked copy'     => static fn() => Import\watermarked_export( $book, $digest, 'Fixture' ),
		'earlier edition' => static fn() => Import\restore_previous_edition( $book, $digest, str_repeat( '0', 64 ) ),
		'product'         => static fn() => Commerce\save_product( $book, $digest, false ),
	);
	foreach ( $steps as $name => $step ) {
		$code = role_refusal( $step );
		check_role( 'forbidden' === $code, "$who was not refused for the $name, got '$code'" );
	}
}
wp_set_current_user( $owner );
check_role( $listing === Catalogue\public_listing( $book ) && 'Private book of one author' === get_the_title( $book ), 'the book changed' );
check_role( 'forbidden' === role_refusal( static fn() => Commerce\save_product( $book, $digest, false ) ), 'an author without shop rights made a product' );
WP_CLI::log( 'PASS other authors, publishers and shop managers can neither see nor change a book; an author cannot sell it alone' );

// Books have no trash, also where WordPress would accept it, such as over XML-RPC.
( new WP_User( $owner ) )->remove_cap( Catalogue\PUBLISH_BOOKS );
wp_set_password( 'disposable-xmlrpc-password', $owner );
require_once ABSPATH . WPINC . '/class-IXR.php';
require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
$answer = ( new wp_xmlrpc_server() )->wp_editPost( array( 1, 'role-owner', 'disposable-xmlrpc-password', $book, array( 'post_status' => 'trash' ) ) );
check_role( true === $answer, 'the XML-RPC call did not reach the book, so this checks nothing' );
wp_set_current_user( $owner );
check_role( 'draft' === get_post_status( $book ) && $listing === Catalogue\public_listing( $book ), 'an author could move a published book to the trash' );
wp_trash_post( $book );
check_role( 'draft' === get_post_status( $book ), 'the book went to the trash' );
WP_CLI::log( 'PASS books cannot be moved to the trash' );
wp_delete_post( $book, true );
