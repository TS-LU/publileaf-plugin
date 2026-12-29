<?php
/**
 * Links to review copies and gifts: who makes them, limits, ends and marks. Prints what the HTTP check needs.
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Copies;
use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! current_user_can( 'manage_options' ) ) {
	WP_CLI::error( 'Use a disposable local WordPress site.' );
}

function assert_copy( bool $assertion, string $message ): void {
	if ( ! $assertion ) {
		throw new RuntimeException( $message );
	}
}

$fixtures = (string) getenv( 'PUBLILEAF_COMMERCE_FIXTURES' );
$seed     = static function ( int $book, string $source ): string {
	$format = pathinfo( $source, PATHINFO_EXTENSION );
	$digest = hash_file( 'sha256', $source );
	$path   = Import\edition_directory( $book, true ) . '/' . $digest . '.' . $format;
	assert_copy( copy( $source, $path ) && chmod( $path, 0600 ), 'Could not seed the edition.' );
	$record = array(
		'digest'   => $digest,
		'format'   => $format,
		'metadata' => 'pdf' === $format ? array() : Import\edition_inspector( $format )::inspect( $path ),
	);
	'pdf' === $format || Import\save_edition( $book, $record );
	return $digest;
};
$book     = Catalogue\save_draft( 0, 'Synthetic „review” copy/1' );
$comic    = $seed( $book, "$fixtures/comic.cbz" );
$pdf      = $seed( $book, "$fixtures/book.pdf" );
$epub     = $seed( $book, "$fixtures/reflowable.epub" );
$make     = static fn( string $kind = 'review', int $days = 30, ?string $request = null, ?string $edition = null, array $more = array() ): array => Copies\create( $book, $request ?? wp_generate_uuid4(), $kind, 'Fictional blog', $days, $edition ?? $epub, $more );
$open     = static function ( array $made ): ?object {
	parse_str( (string) wp_parse_url( $made['url'] ?? '', PHP_URL_QUERY ), $query );
	return Copies\find( (int) ( $query[ Copies\PAGE_VAR ] ?? 0 ), (string) ( $query['t'] ?? '' ) );
};

// Only accounts that may publish this book, and only with what the form offers.
assert_copy( ! Copies\in_use() && null === Copies\find( 1, str_repeat( 'a', 64 ) ), 'The table exists before the first link.' );
$admin = get_current_user_id();
wp_set_current_user( 0 );
assert_copy( array( 'error' => 'forbidden' ) === $make(), 'A visitor made a link.' );
$author = wp_insert_user(
	array(
		'user_login' => 'copy_author',
		'user_pass'  => wp_generate_password(),
		'role'       => 'publileaf_creator',
	)
);
wp_update_post(
	array(
		'ID'          => $book,
		'post_author' => $author,
	)
);
wp_set_current_user( $author );
assert_copy( array( 'error' => 'forbidden' ) === $make(), 'An author who may not publish made a link.' );
wp_set_current_user( $admin );
assert_copy( array( 'error' => 'failed' ) === $make( 'other' ) && array( 'error' => 'failed' ) === $make( 'gift', 365 ) && array( 'error' => 'failed' ) === $make( 'gift', 30, 'x' ), 'A forged choice was taken.' );
assert_copy( array( 'error' => 'edition_changed' ) === $make( 'gift', 30, null, $comic ), 'A form from before the new file made a link.' );
assert_copy( array( 'error' => 'file_missing' ) === $make( 'gift', 30, null, null, array( 'pdf' => $comic ) ) && array( 'error' => 'file_missing' ) === $make( 'gift', 30, null, null, array( 'cbz' => str_repeat( 'a', 64 ) ) ), 'A file of another kind or book was taken.' );

// What the database refuses does not reach the PHP log with the note.
$log    = wp_tempnam();
$target = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet
$break  = static fn( string $query ): string => str_contains( $query, 'Fictional blog' ) ? 'BROKEN ' . $query : $query;
add_filter( 'query', $break );
ob_start();
$answer = $make();
$GLOBALS['wpdb']->query( 'BROKEN control query' );
$shown = ob_get_clean() . file_get_contents( $log );
remove_filter( 'query', $break );
ini_set( 'error_log', (string) $target ); // phpcs:ignore WordPress.PHP.IniSet
unlink( $log );
assert_copy( array( 'error' => 'failed' ) === $answer && str_contains( $shown, 'control query' ) && ! str_contains( $shown, 'Fictional blog' ), 'A refused note reaches the log.' );

// The link exists once, and its secret is not stored.
$request = wp_generate_uuid4();
$made    = $make( 'review', 30, $request );
$link    = $open( $made );
assert_copy( $link && array( 'error' => 'shown_before' ) === $make( 'review', 30, $request ), 'There is no link, or sending the form twice makes two.' );
assert_copy( ! str_contains( (string) wp_json_encode( $link ), substr( $made['url'], -64 ) ) && null === Copies\find( (int) $link->id, str_repeat( 'a', 64 ) ), 'The secret is stored, or any secret works.' );
wp_set_current_user( $author );
assert_copy( ! Copies\revoke( (int) $link->id ) && ! Copies\forget( (int) $link->id ), 'An author ended a link.' );
wp_set_current_user( $admin );
echo "PASS only publishers make links, and each is shown once\n";

// The site setting governs existing links too; malformed values use the default.
foreach ( array( array(), '0', '-1', '256', '3x' ) as $invalid ) {
	assert_copy( 5 === Copies\normalize_download_limit( $invalid ), 'An invalid download setting was accepted.' );
}
update_option( Copies\DOWNLOAD_LIMIT_OPTION, 2 );
assert_copy( 2 === Copies\download_limit() && Copies\take_download( $link, 'epub' ) && Copies\take_download( $link, 'epub' ) && ! Copies\take_download( $link, 'epub' ), 'The configured allowance was ignored.' );
Copies\return_download( $link, 'epub' );
Copies\return_download( $link, 'epub' );
delete_option( Copies\DOWNLOAD_LIMIT_OPTION );
assert_copy( 5 === Copies\download_limit(), 'The default allowance changed.' );

// Five downloads for each file, then none. The original stays as it is.
for ( $i = 0; $i < Copies\MOST_DOWNLOADS; $i++ ) {
	assert_copy( Copies\take_download( $link, 'epub' ), 'A download was refused too early.' );
}
assert_copy( ! Copies\take_download( $link, 'epub' ) && ! Copies\take_download( $link, 'pdf' ) && ! Copies\take_download( $link, 'id = id --' ), 'A download too many, or a file the link does not have.' );
Copies\return_download( $link, 'epub' );
assert_copy( Copies\take_download( $link, 'epub' ), 'A download that failed was counted.' );
$file = Copies\prepare_file( $link, 'epub' );
$zip  = new ZipArchive();
$zip->open( $file );
assert_copy( str_contains( (string) $zip->getArchiveComment(), $link->code ) && hash_file( 'sha256', Copies\file_path( $book, 'epub', $epub ) ) === $epub, 'The copy has no code, or the original changed.' );
$text = '';
for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	$text .= str_ends_with( (string) $zip->getNameIndex( $i ), 'html' ) ? $zip->getFromIndex( $i ) : '';
}
$zip->close();
assert_copy( str_contains( $text, '<h1>' . esc_html( __( 'Review copy', 'publileaf' ) ) . '</h1>' ) && str_contains( $text, $link->code . '</p>' ), 'The page in the book does not name the review copy.' );
$gift = $open( $make( 'gift', 7, null, null, array( 'cbz' => $comic, 'pdf' => $pdf ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
assert_copy( array( 'cbz', 'epub', 'pdf' ) === array_keys( Copies\link_files( $gift ) ) && hash_file( 'sha256', Copies\prepare_file( $gift, 'pdf' ) ) === $pdf && hash_file( 'sha256', Copies\prepare_file( $gift, 'cbz' ) ) !== $comic, 'Further files are missing or wrongly marked.' );

// After the website has moved, readers still get their copy, and the folder stays untouched.
$folder = dirname( Copies\file_path( $book, 'epub', $epub ) );
$note   = dirname( $folder ) . '/' . PubliLeaf\Storage\OWNER_FILE;
$mine   = (string) file_get_contents( $note ); // phpcs:ignore WordPress.WP.AlternativeFunctions
$other  = json_decode( $mine, true );
$other['address'] = 'https://example.invalid';
file_put_contents( $note, wp_json_encode( $other ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
$list = scandir( $folder );
$file = Copies\prepare_file( $link, 'epub' );
assert_copy( 'foreign' === PubliLeaf\Storage\owner_state( dirname( $folder ) ) && scandir( $folder ) === $list && ! str_starts_with( $file, dirname( $folder ) ) && $zip->open( $file ) && str_contains( (string) $zip->getArchiveComment(), $link->code ), 'After a move the link gives no copy, or the folder was changed.' );
file_put_contents( $note, $mine ); // phpcs:ignore WordPress.WP.AlternativeFunctions
Import\tidy_up( static fn() => throw new Error( 'Call to undefined function lstat()' ) );

// A damaged file is not sent.
$path = Copies\file_path( $book, 'cbz', $comic );
file_put_contents( $path, 'x', FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions
try {
	Copies\prepare_file( $gift, 'cbz' );
	$sent = true;
} catch ( Import\Epub_Error ) {
	$sent = false;
}
assert_copy( ! $sent, 'A changed file was sent.' );
copy( "$fixtures/comic.cbz", $path );
echo "PASS downloads are limited and marked\n";

// Ends: by hand, by time and with the book.
assert_copy( ! Copies\forget( (int) $link->id ) && Copies\revoke( (int) $link->id ) && Copies\revoke( (int) $link->id ), 'A link that works was deleted, or could not be ended.' );
$link = $open( $made );
assert_copy( 'revoked' === Copies\state( $link ) && ! Copies\take_download( $gift = $link, 'epub' ) && Copies\forget( (int) $link->id ) && null === $open( $made ), 'An ended link still works.' );
$late = $open( $made = $make() );
$GLOBALS['wpdb']->update( Copies\table(), array( 'expires' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'id' => $late->id ) );
assert_copy( ! Copies\take_download( $late, 'epub' ) && 'expired' === Copies\state( $open( $made ) ), 'An expired link still works.' );
// A website that only makes links cleans up its visitor counters too.
$used = get_option( PubliLeaf\Reservations\TABLE_OPTION );
update_option( PubliLeaf\Reservations\TABLE_OPTION, '0' );
wp_unschedule_hook( PubliLeaf\Reservations\PURGE_HOOK );
PubliLeaf\Reservations\schedule_purge();
$GLOBALS['wpdb']->replace(
	PubliLeaf\Reservations\limits_table(),
	array(
		'name' => str_repeat( 'a', 64 ),
		'hits' => 1,
		'ends' => 1,
	)
);
PubliLeaf\Reservations\purge();
assert_copy( wp_next_scheduled( PubliLeaf\Reservations\PURGE_HOOK ) && '0' === $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . PubliLeaf\Reservations\limits_table() . " WHERE name = '" . str_repeat( 'a', 64 ) . "'" ) && '' === $GLOBALS['wpdb']->last_error, 'Visitor counters stay forever.' );
update_option( PubliLeaf\Reservations\TABLE_OPTION, $used );
$other = Catalogue\save_draft( 0, 'Synthetic other book' );
$seed( $other, "$fixtures/reflowable.epub" );
$gone = $open( Copies\create( $other, wp_generate_uuid4(), 'gift', '', 7, $epub ) );
ob_start();
PubliLeaf\Admin\render_delete_confirmation( get_post( $other ), '' );
$shown = ob_get_clean();
assert_copy( str_contains( $shown, esc_html__( 'all links to review copies and gifts of this book; they stop working', 'publileaf' ) ) && ! str_contains( $shown, esc_html__( 'the email addresses of readers who want a message about this book', 'publileaf' ) ), 'Deleting a book does not name its links.' );
ob_start();
PubliLeaf\Admin\render_delete_confirmation( get_post( $other ), 'still_public' );
assert_copy( str_contains( ob_get_clean(), esc_html( sprintf( _n( '%d link to a review copy or gift of this book still works. If it should not, end it under “Review copies and gifts”.', '%d links to review copies or gifts of this book still work. If they should not, end them under “Review copies and gifts”.', 1, 'publileaf' ), 1 ) ) ), 'Taking a book offline does not say that links go on.' );
assert_copy( 1 === Copies\count_links( $other, true ) && 0 === Copies\count_links( 0, false ), 'The links of a book are not counted.' );
Catalogue\delete_book( $other );
assert_copy( $gone && null === Copies\managed( (int) $gone->id ) && '0' === $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d', Copies\table(), $gone->id ) ), 'A link outlives its book.' );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_update_post(
	array(
		'ID'          => $book,
		'post_author' => $admin,
	)
);
wp_delete_user( $author );
echo "PASS links end by hand, by time and with the book\n";

$end   = time() + HOUR_IN_SECONDS;
$token = WP_Session_Tokens::get_instance( $admin )->create( $end );
echo 'JSON ' . wp_json_encode(
	array(
		'book'   => $book,
		'url'    => $make( 'review', 30, null, null, array( 'pdf' => $pdf ) )['url'],
		'pdf'    => $pdf,
		'cookie' => AUTH_COOKIE . '=' . wp_generate_auth_cookie( $admin, $end, 'auth', $token ) . '; ' . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $admin, $end, 'logged_in', $token ),
	)
) . "\n";
