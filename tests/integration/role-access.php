<?php
/**
 * Seed a book and list its preview and download addresses, for its author and for other
 * people who are signed in: a publisher of own books and shop managers.
 *
 * Every person gets addresses that are valid for their own session, so a refusal is about
 * the book and not about an expired form.
 *
 * Needs WooCommerce for the shop manager role.
 * Usage: wp --user=<administrator> eval-file tests/integration/role-access.php <fixtures> <list>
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
$list     = $args[1];

/** A new signed-in person with this role and these extra permissions. */
function access_user( string $login, string $role, array $extra = array() ): array {
	$user = wp_insert_user(
		array(
			'user_login' => "access-$login",
			'user_pass'  => wp_generate_password(),
			'user_email' => "access-$login@example.invalid",
			'role'       => $role,
		)
	);
	if ( ! is_int( $user ) ) {
		WP_CLI::error( "Could not create the synthetic $login." );
	}
	foreach ( $extra as $capability ) {
		( new WP_User( $user ) )->add_cap( $capability );
	}
	$expires   = time() + HOUR_IN_SECONDS;
	$token     = WP_Session_Tokens::get_instance( $user )->create( $expires );
	$logged_in = wp_generate_auth_cookie( $user, $expires, 'logged_in', $token );
	return array(
		'id'        => $user,
		'logged_in' => $logged_in,
		'cookie'    => AUTH_COOKIE . '=' . wp_generate_auth_cookie( $user, $expires, 'auth', $token ) . '; ' . LOGGED_IN_COOKIE . '=' . $logged_in,
	);
}

$owner = access_user( 'owner', 'publileaf_creator', array( Catalogue\PUBLISH_BOOKS ) );
wp_set_current_user( $owner['id'] );
$book = Catalogue\save_draft( 0, 'Private preview fixture' );
Import\with_edition_lock(
	$book,
	static function ( string $directory ) use ( $book, $fixtures ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( "$fixtures/fixed-layout.epub", $temporary );
		Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);
$digest = Import\edition( $book )['digest'];

$people = array(
	'the author'                                 => $owner,
	'a publisher of own books'                   => access_user( 'publisher', 'publileaf_creator', array( Catalogue\PUBLISH_BOOKS ) ),
	'a shop manager'                             => access_user( 'merchant', 'shop_manager' ),
	'a shop manager who also writes and publishes' => access_user( 'merchant-author', 'shop_manager', array( Catalogue\EDIT_BOOKS, Catalogue\PUBLISH_BOOKS ) ),
);
$lines  = '';
foreach ( $people as $who => $person ) {
	$_COOKIE[ LOGGED_IN_COOKIE ] = $person['logged_in'];
	wp_set_current_user( $person['id'] );
	$address = static fn( string $action, array $query = array() ): string => add_query_arg(
		array(
			'action'   => "publileaf_$action",
			'book_id'  => $book,
			'_wpnonce' => wp_create_nonce( "publileaf_{$action}_$book" ),
		) + $query,
		admin_url( 'admin-post.php' )
	);
	// What the author gets shows that the address is complete. This book has no sample picture
	// and no PDF, so those two answer the author with "not found". Everyone else is refused.
	$requests = array(
		array( '200', 'preview of the book', admin_url( "admin.php?page=publileaf&publileaf_book=$book&publileaf_step=sample" ), '' ),
		array(
			'200',
			'preview of the cover',
			$address(
				'preview_cover',
				array(
					'edition'    => $digest,
					'cover_page' => 1,
				)
			),
			'',
		),
		array( '404', 'picture of the private sample', $address( 'sample_image', array( 'position' => 1 ) ), '' ),
		array( '404', 'download of the original PDF', $address( 'pdf_source', array( 'edition' => $digest ) ), '' ),
		array(
			'200',
			'download of a marked copy',
			admin_url( 'admin-post.php' ),
			http_build_query(
				array(
					'action'         => 'publileaf_export_watermarked',
					'book_id'        => $book,
					'_wpnonce'       => wp_create_nonce( "publileaf_export_watermarked_$book" ),
					'export_edition' => $digest,
					'watermark'      => 'TEST COPY',
				)
			),
		),
	);
	foreach ( $requests as list( $expected, $what, $url, $body ) ) {
		$lines .= implode( "\t", array( $owner === $person ? $expected : '403', $who, $what, $person['cookie'], $url, $body ) ) . "\n";
	}
}
file_put_contents( $list, $lines );
file_put_contents( "$list.secrets", "Private preview fixture\n$digest\nclass=\"publileaf-assistant\"\n" );
