<?php
/**
 * Integration checks for a clean, disposable WordPress site.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Storage;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

function check_foundation( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

check_foundation( ! class_exists( 'WooCommerce' ), 'plugin runs independently of WooCommerce' );
check_foundation( 'de_DE' === get_locale() && 'Meine Bücher' === __( 'My books', 'publileaf' ), 'German strings load from the installed ZIP' );

foreach ( array(
	'de_DE' => array( 'Meine Bücher', 'Buch wählen' ),
	'fr_FR' => array( 'Mes livres', 'Choisir un livre' ),
	'en_US' => array( 'My books', null ),
) as $locale => list( $library_label, $picker_label ) ) {
	if ( 'de_DE' !== $locale ) {
		check_foundation( switch_to_locale( $locale ), "WordPress can switch to $locale" );
	}
	$script_json = load_script_textdomain( 'publileaf-block-editor', 'publileaf', WP_PLUGIN_DIR . '/publileaf/languages' );
	$script      = $script_json ? json_decode( $script_json, true, flags: JSON_THROW_ON_ERROR ) : array();
	check_foundation( $library_label === __( 'My books', 'publileaf' )
		&& $picker_label === ( $script['locale_data']['messages']['Choose book'][0] ?? null ), "PHP and block editor use $locale with English source fallback" );
	if ( 'de_DE' !== $locale ) {
		restore_previous_locale();
	}
}
check_foundation( 'de_DE' === determine_locale() && 'Meine Bücher' === __( 'My books', 'publileaf' ), 'site locale is restored after the switch' );

// Regional and formal variants use the shipped translation of their language.
foreach ( array( 'de_AT' => 'Buch wählen', 'de_DE_formal' => 'Buch wählen', 'fr_CA' => 'Choisir un livre', 'nl_NL' => null ) as $locale => $picker_label ) {
	$force = static fn(): string => $locale;
	add_filter( 'pre_determine_locale', $force );
	unload_textdomain( 'publileaf', true );
	$script_json = load_script_textdomain( 'publileaf-block-editor', 'publileaf', WP_PLUGIN_DIR . '/publileaf/languages' );
	$script      = $script_json ? json_decode( $script_json, true, flags: JSON_THROW_ON_ERROR ) : array();
	$library     = array( 'de' => 'Meine Bücher', 'fr' => 'Mes livres' )[ substr( $locale, 0, 2 ) ] ?? 'My books';
	check_foundation( $library === __( 'My books', 'publileaf' )
		&& $picker_label === ( $script['locale_data']['messages']['Choose book'][0] ?? null ), "$locale uses the nearest translation" );
	remove_filter( 'pre_determine_locale', $force );
	unload_textdomain( 'publileaf', true );
}
check_foundation( 'Meine Bücher' === __( 'My books', 'publileaf' ), 'the site language is back after the variants' );

update_option( 'publileaf_interface_language', 'lb_LU' );
$luxembourgish_script = json_decode(
	load_script_textdomain( 'publileaf-block-editor', 'publileaf', WP_PLUGIN_DIR . '/publileaf/languages' ) ?: '{}',
	true,
	flags: JSON_THROW_ON_ERROR
);
check_foundation( 'Meng Bicher' === __( 'My books', 'publileaf' )
	&& 'PubliLeaf-Katalog' === _x( 'PubliLeaf Catalogue', 'block title', 'publileaf' )
	&& 'Buch auswielen' === ( $luxembourgish_script['locale_data']['messages']['Choose book'][0] ?? null )
	&& 'de_DE' === determine_locale() && 'Entwurf' === _x( 'Draft', 'post status' ),
	'Luxembourgish PHP and block catalogs are scoped to PubliLeaf' );
delete_option( 'publileaf_interface_language' );

$authors = array();
foreach ( array( 'reader_one', 'reader_two', 'subscriber_test', 'admin_test' ) as $index => $username ) {
	$role = match ( $index ) {
		2       => 'subscriber',
		3       => 'administrator',
		default => 'publileaf_creator',
	};
	$user = wp_insert_user(
		array(
			'user_login' => $username,
			'user_pass'  => 'only-a-disposable-test',
			'user_email' => $username . '@example.invalid',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $user ) ) {
		WP_CLI::error( $user->get_error_message() );
	}
	$authors[] = $user;
}
list( $first, $second, $subscriber, $admin ) = $authors;

wp_set_current_user( $first );
$draft = Catalogue\save_draft( 0, "Fictional first book: Ö & \"quotes\"" );
check_foundation( is_int( $draft ) && $draft > 0 && 'draft' === get_post_status( $draft ), 'creator saves a private draft' );
check_foundation( "Fictional first book: Ö & \"quotes\"" === wp_specialchars_decode( get_post( $draft )->post_title ), 'Unicode and quotation marks survive a save' );
check_foundation( 'invalid_title' === Catalogue\save_draft( 0, '  ' )->get_error_code()
	&& 'invalid_title' === Catalogue\save_draft( 0, str_repeat( 'Ö', 201 ) )->get_error_code(), 'title validation rejects blank and oversized input' );
check_foundation( current_user_can( 'read_post', $draft ) && current_user_can( 'edit_post', $draft )
	&& ! current_user_can( 'manage_options' ) && ! current_user_can( 'upload_files' ), 'creator gets scoped access' );

wp_set_current_user( $second );
$other = Catalogue\save_draft( 0, 'Fictional second book' );
check_foundation( is_int( $other ) && $other > 0, 'second creator saves a separate draft' );
check_foundation( null === Catalogue\editable_draft( $draft ) && ! current_user_can( 'read_post', $draft )
	&& ! current_user_can( 'edit_post', $draft ) && 'forbidden' === Catalogue\save_draft( $draft, 'Rejected title' )->get_error_code(), 'cross-author lookup and writes are denied' );
check_foundation( array( $other ) === wp_list_pluck( Catalogue\query_drafts( 1 )->posts, 'ID' ), 'creator library contains only owned drafts' );
update_option( 'publileaf_test_draft', $draft, false );
update_option( 'publileaf_test_other', $other, false );

wp_set_current_user( $subscriber );
check_foundation( 'forbidden' === Catalogue\save_draft( 0, 'Rejected title' )->get_error_code()
	&& ! Catalogue\query_drafts( 1 )->posts, 'subscriber has no library or write access' );

wp_set_current_user( $admin );
check_foundation( $draft === Catalogue\save_draft( $draft, 'Fictional first book' )
	&& 2 === (int) Catalogue\query_drafts( 1 )->found_posts, 'administrator can update and list both drafts' );
$ids_for = static function ( string $show ): array {
	$ids = wp_list_pluck( Catalogue\query_drafts( 1, $show )->posts, 'ID' );
	sort( $ids );
	return $ids;
};
$both = array( $draft, $other );
sort( $both );
check_foundation( Catalogue\approve_listing( $draft, 'Fictional listed title', '', '' ), 'administrator lists one fixture book' );
check_foundation( array( $draft ) === $ids_for( 'online' ) && array( $other ) === $ids_for( 'offline' )
	&& $both === $ids_for( '' ) && $both === $ids_for( 'anything' ), 'library filter separates online and offline books' );
wp_set_current_user( $second );
check_foundation( array() === $ids_for( 'online' ) && array( $other ) === $ids_for( 'offline' ), 'filtering never reveals another creator\'s books' );
wp_set_current_user( $admin );
update_post_meta( $draft, Catalogue\PUBLIC_SAMPLE_META, array( 'revision' => str_repeat( '0', 64 ) ) );
check_foundation( 'Keine Leseprobe' === PubliLeaf\Assistant\book_summary( get_post( $draft ) )['hint'], 'library does not promise a sample readers cannot open' );
delete_post_meta( $draft, Catalogue\PUBLIC_SAMPLE_META );

$mine  = Catalogue\save_draft( 0, 'Unfinished fixture of the administrator' );
$newer = array();
for ( $index = 0; $index < 20; $index++ ) {
	$newer[] = Catalogue\save_draft( 0, "Newer listed fixture $index" );
	Catalogue\approve_listing( end( $newer ), "Newer listed fixture $index", '', '' );
}
ob_start();
PubliLeaf\Admin\render_book_list( 1, '' );
$list_html = ob_get_clean();
foreach ( $newer as $book_id ) {
	wp_delete_post( $book_id, true );
}
// Newer unfinished books of somebody else do not push the own one off the start page.
$theirs = array();
wp_set_current_user( $second );
for ( $index = 0; $index < 20; $index++ ) {
	$theirs[] = Catalogue\save_draft( 0, "Newer draft of somebody else $index" );
}
wp_set_current_user( $admin );
ob_start();
PubliLeaf\Admin\render_book_list( 1, '' );
$crowded_html = ob_get_clean();
foreach ( $theirs as $book_id ) {
	wp_delete_post( $book_id, true );
}
check_foundation( str_contains( $crowded_html, 'Unfinished fixture of the administrator' ) && 1 === substr_count( $crowded_html, 'publileaf-row is-next' ), 'the own unfinished book stays in front of newer drafts of others' );
wp_delete_post( $mine, true );
check_foundation( str_contains( $list_html, 'Unfinished fixture of the administrator' ), 'unfinished work stays in front of a full page of newer online books' );
check_foundation( 1 === substr_count( $list_html, 'publileaf-row is-next' ), 'exactly one book is marked as the one to go on with' );
check_foundation( strpos( $list_html, 'class="publileaf-list"' ) < strpos( $list_html, 'class="publileaf-online"' ), 'books that are not online come first' );
check_foundation( str_contains( $list_html, '>23 Bücher · 21 online · 2 noch nicht online<' ), 'the list counts all books, not only those on the page' );
check_foundation( Catalogue\withdraw_listing( $draft ), 'fixture listing is withdrawn again' );
global $wpdb;
foreach ( array( $draft => '2020-01-01 00:00:00', $other => '2020-01-02 00:00:00' ) as $book_id => $time ) {
	$wpdb->update( $wpdb->posts, array( 'post_modified' => $time, 'post_modified_gmt' => $time ), array( 'ID' => $book_id ) );
	clean_post_cache( $book_id );
}
$title_before = get_post( $draft )->post_title;
update_post_meta( $draft, PubliLeaf\Assistant\PROGRESS_META, array( 'sample' => 'skipped' ) );
check_foundation( $draft === Catalogue\query_drafts( 1, 'offline' )->posts[0]->ID && get_post( $draft )->post_title === $title_before,
	'work saved in the assistant moves a book to the front without touching its title' );
delete_post_meta( $draft, PubliLeaf\Assistant\PROGRESS_META );
wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
check_foundation( 'draft' === get_post_status( $draft ) && ! current_user_can( 'publish_publileaf_books' ), 'catalogue inserts and updates remain drafts' );

// Publishing has its own permission: administrators hold it, a site owner can grant or withhold it.
$act_as = static function ( int $user_id ): void {
	wp_set_current_user( 0 );
	wp_set_current_user( $user_id );
};
$set_publishing = static function ( int $user_id, ?bool $granted ) use ( $act_as ): void {
	$act_as( 0 );
	$user = new WP_User( $user_id );
	null === $granted ? $user->remove_cap( 'publileaf_publish_books' ) : $user->add_cap( 'publileaf_publish_books', $granted );
};
$act_as( $admin );
check_foundation( current_user_can( 'publileaf_publish_books' ), 'administrators may publish without a new activation' );
$act_as( $first );
check_foundation( ! current_user_can( 'publileaf_publish_books' ) && ! Catalogue\approve_listing( $draft, 'Rejected', '', '' ), 'a creator cannot publish by default' );
$set_publishing( $first, true );
$act_as( $first );
check_foundation( Catalogue\approve_listing( $draft, 'Published by its author', '', '' )
	&& 'Published by its author' === ( Catalogue\public_listing( $draft )['title'] ?? '' )
	&& Catalogue\withdraw_listing( $draft ), 'a permitted creator publishes and withdraws an own book' );
check_foundation( ! Catalogue\approve_listing( $other, 'Rejected', '', '' ) && null === Catalogue\public_listing( $other ),
	'the publish permission never reaches another creator\'s book' );
$set_publishing( $first, null );
$set_publishing( $subscriber, true );
$act_as( $subscriber );
check_foundation( ! Catalogue\approve_listing( $draft, 'Rejected', '', '' ), 'the publish permission alone gives no access to books' );
$set_publishing( $subscriber, null );
$set_publishing( $admin, false );
$act_as( $admin );
check_foundation( ! current_user_can( 'publileaf_publish_books' ) && ! Catalogue\approve_listing( $draft, 'Rejected', '', '' ),
	'a site owner can withhold publishing from an administrator' );
$set_publishing( $admin, null );

wp_set_current_user( 0 );
check_foundation( ! current_user_can( 'read_post', $draft )
	&& 404 === rest_do_request( '/wp/v2/publileaf_book/' . $draft )->get_status(), 'anonymous user has no object access or REST endpoint' );

$root = dirname( untrailingslashit( ABSPATH ) );
$dir  = $root . '/private-' . wp_generate_password( 12, false );
if ( ! mkdir( $dir, 0700 ) ) {
	WP_CLI::error( 'Could not create the disposable storage fixture.' );
}
try {
	check_foundation( 'missing' === Storage\check_directory( '', ABSPATH ), 'unset storage is reported' );
	check_foundation( 'invalid' === Storage\check_directory( 'relative/path', ABSPATH ), 'relative storage is rejected' );
	check_foundation( 'invalid' === Storage\check_directory( "$dir/missing", ABSPATH ), 'absent directory is rejected' );
	check_foundation( 'overlap' === Storage\check_directory( ABSPATH, ABSPATH )
		&& 'overlap' === Storage\check_directory( $root, ABSPATH )
		&& 'overlap' === Storage\check_directory( $dir, $root ), 'web-root overlap is rejected on either side' );
	check_foundation( 'http_unverified' === Storage\check_directory( $dir, ABSPATH ), 'candidate storage awaits an HTTP check' );
	chmod( $dir, 0755 );
	clearstatcache();
	check_foundation( 'permissions' === Storage\check_directory( $dir, ABSPATH ), 'shared permissions are rejected' );
	$link = "$dir/link";
	if ( symlink( untrailingslashit( ABSPATH ), $link ) ) {
		try {
			check_foundation( 'invalid' === Storage\check_directory( $link . '/', ABSPATH ), 'symlinked directory is rejected with a trailing slash' );
		} finally {
			unlink( $link );
		}
	}
} finally {
	rmdir( $dir );
}

// The setup guidance, while no private folder is configured yet.
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
$capture = static function ( callable $output ): string {
	ob_start();
	$output();
	return (string) ob_get_clean();
};

wp_set_current_user( $admin );
$setup = $capture( 'PubliLeaf\\Admin\\render_setup' );
check_foundation( str_contains( $setup, 'data-publileaf-check="storage" data-state="attention"' )
	&& str_contains( $setup, 'PUBLILEAF_PRIVATE_DIR' ) && str_contains( $setup, 'PUBLILEAF_VERIFIED_DIR' )
	&& str_contains( $setup, 'data-publileaf-check="store" data-state="optional"' ), 'setup screen lists the steps for private storage' );
check_foundation( str_contains( $capture( 'PubliLeaf\\Admin\\render_storage_blocked' ), 'publileaf-hosting' )
	&& 1 === count( PubliLeaf\Admin\plugin_links( array() ) ), 'administrator is led to the setup' );

wp_set_current_user( $first );
check_foundation( ! str_contains( $capture( 'PubliLeaf\\Admin\\render_storage_blocked' ), 'publileaf-hosting' )
	&& array() === PubliLeaf\Admin\plugin_links( array() ), 'creator is asked to contact the site manager' );
set_current_screen( 'dashboard' );
check_foundation( '' === $capture( 'PubliLeaf\\Admin\\render_setup_hint' ), 'other screens stay free of setup hints' );
set_current_screen( 'toplevel_page_publileaf' );
check_foundation( str_contains( $capture( 'PubliLeaf\\Admin\\render_setup_hint' ), 'data-publileaf-hint="setup"' ), 'book list points to the unfinished setup' );
update_user_option( $first, PubliLeaf\Admin\SETUP_HINT_OPTION, '1' );
check_foundation( '' === $capture( 'PubliLeaf\\Admin\\render_setup_hint' ), 'hidden setup hint stays hidden' );
delete_user_option( $first, PubliLeaf\Admin\SETUP_HINT_OPTION );

// The suggested folder stays out of reach of other sites on the same server.
$host = get_temp_dir() . 'publileaf-host-' . wp_generate_password( 8, false, false );
$name = PubliLeaf\Admin\private_folder_name();
wp_mkdir_p( "$host/home/public_html/addon.example" );
wp_mkdir_p( "$host/sites/main.example/addon.example" );
wp_mkdir_p( "$host/sites/main.example/clients/public_html" );
wp_mkdir_p( "$host/plain/site.example" );
wp_mkdir_p( "$host/own/site-1-book-2" );
wp_mkdir_p( "$host/$name" );
touch( "$host/sites/main.example/index.php" );
check_foundation( 1 === preg_match( '/\Apublileaf-private-[a-f0-9]{8}\z/', $name ), 'each installation gets a folder name of its own' );
check_foundation( "$host/home/$name" === PubliLeaf\Admin\example_folder( "$host/home/public_html/addon.example" ), 'a further domain inside another web folder gets a folder outside of it' );
check_foundation( "$host/sites/$name" === PubliLeaf\Admin\example_folder( "$host/sites/main.example/addon.example" ), 'a folder with a start page counts as a website' );
check_foundation( "$host/sites/$name" === PubliLeaf\Admin\example_folder( "$host/sites/main.example/clients/public_html" ), 'a website further up counts as well' );
check_foundation( "$host/plain/$name" === PubliLeaf\Admin\example_folder( "$host/plain/site.example/" ), 'otherwise the folder next to the web root is suggested' );
check_foundation( "/home/deploy/app/$name" === PubliLeaf\Admin\example_folder( '/home/deploy/app/releases/45/public' )
	&& "/srv/shop/$name" === PubliLeaf\Admin\example_folder( '/srv/shop/releases/20261224' ), 'a folder that goes with an old release is never suggested' );
check_foundation( "/var/lib/$name" === PubliLeaf\Admin\example_folder( '/var/www/html' ), 'a server of its own gets the documented place' );
check_foundation( "/var/www/vhosts/a.example/$name" === PubliLeaf\Admin\example_folder( '/var/www/vhosts/a.example/httpdocs' )
	&& "/var/www/clients/client1/web1/$name" === PubliLeaf\Admin\example_folder( '/var/www/clients/client1/web1/web' ), 'hosting panels keep the folder with the customer' );
check_foundation( "/home/$name" === PubliLeaf\Admin\example_folder( '/home/public/a.example' )
	&& "/data/$name" === PubliLeaf\Admin\example_folder( '/data/www/a.example' )
	&& "/var/lib/$name" === PubliLeaf\Admin\example_folder( '/www/htdocs/w0123/a.example' ), 'a web folder close to the root is never used' );

// An existing folder is only named in the ownership command if PubliLeaf has it to itself.
touch( "$host/own/site-1-user-3.lock" );
touch( "$host/own/publication-a1B2c3" );
// WordPress passes the sticky bit of the temporary folder on to new folders.
chmod( "$host/own", 0777 );
check_foundation( PubliLeaf\Admin\is_dedicated_folder( "$host/own" ), 'a folder with only PubliLeaf files is kept' );
chmod( "$host/plain/site.example", 0755 );
check_foundation( PubliLeaf\Admin\is_dedicated_folder( "$host/plain/site.example" ) === function_exists( 'posix_geteuid' )
	&& ( ! is_dir( '/var/opt' ) || ! PubliLeaf\Admin\is_dedicated_folder( '/var/opt' ) ), 'an empty folder counts only if WordPress owns it' );
touch( "$host/own/site-notes.txt" );
check_foundation( ! PubliLeaf\Admin\is_dedicated_folder( "$host/own" ) && ! PubliLeaf\Admin\is_dedicated_folder( get_temp_dir() )
	&& ( ! is_dir( '/srv' ) || ! PubliLeaf\Admin\is_dedicated_folder( '/srv' ) ), 'folders that other things use are not taken over' );
touch( "$host/$name/backup.tar.gz" );
check_foundation( PubliLeaf\Admin\is_dedicated_folder( "$host/$name" ), 'the folder with the name of this installation stays' );
foreach ( array( 'own/site-notes.txt', 'own/site-1-user-3.lock', 'own/publication-a1B2c3', "$name/backup.tar.gz", 'sites/main.example/index.php' ) as $file ) {
	unlink( "$host/$file" );
}
foreach ( array( 'home/public_html/addon.example', 'home/public_html', 'home', 'sites/main.example/addon.example', 'sites/main.example/clients/public_html', 'sites/main.example/clients', 'sites/main.example', 'sites', 'plain/site.example', 'plain', 'own/site-1-book-2', 'own', $name, '' ) as $folder ) {
	rmdir( rtrim( "$host/$folder", '/' ) );
}

// The menu names each task, and the help page adapts to the role.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$menu_of = static function (): array {
	$GLOBALS['menu']    = array();
	$GLOBALS['submenu'] = array();
	PubliLeaf\Admin\register_menu();
	return array_values( array_column( $GLOBALS['submenu']['publileaf'] ?? array(), 2 ) );
};
wp_set_current_user( $admin );
check_foundation( array( 'publileaf', PubliLeaf\Admin\new_book_page(), 'publileaf-help', 'publileaf-hosting', 'publileaf-snippets' ) === $menu_of(), 'administrator menu lists the tasks in order' );
$help = $capture( 'PubliLeaf\\Admin\\render_help' );
check_foundation( str_contains( $help, '[publileaf_catalogue]' ) && str_contains( $help, 'publileaf-hosting' ), 'administrator help links to the setup' );
check_foundation( str_contains( $help, 'publileaf_create_catalogue_page' ), 'help offers a page for the books' );
$page = PubliLeaf\Admin\create_catalogue_draft();
check_foundation( 'draft' === get_post_status( $page ) && array( $page ) === wp_list_pluck( PubliLeaf\Admin\catalogue_pages(), 'ID' )
	&& ! str_contains( $capture( 'PubliLeaf\\Admin\\render_help' ), 'publileaf_create_catalogue_page' ), 'the new page is a draft and is not offered twice' );
wp_delete_post( $page, true );
wp_set_current_user( $first );
check_foundation( array( 'publileaf', PubliLeaf\Admin\new_book_page(), 'publileaf-help' ) === $menu_of(), 'creator menu shows only usable entries' );
$help = $capture( 'PubliLeaf\\Admin\\render_help' );
check_foundation( str_contains( $help, 'publileaf_step=upload' ) && ! str_contains( $help, 'publileaf-hosting' ), 'creator help leaves out site settings' );
check_foundation( null === PubliLeaf\Admin\current_submenu( null, null ), 'a menu without a parent entry is left alone' );
check_foundation( '' === $capture( 'PubliLeaf\\Admin\\render_catalogue_page_offer' ) && ! str_contains( $help, '[publileaf_catalogue]' ), 'creators are not told to edit pages' );

// Rejected files are explained in words; only unknown reasons show their code.
check_foundation( ! str_contains( PubliLeaf\Admin\import_error_message( 'unsupported_version' ), 'unsupported_version' )
	&& str_contains( PubliLeaf\Admin\import_error_message( 'archive_limit' ), size_format( min( PubliLeaf\Import\Book_Archive::MAX_ARCHIVE_BYTES, wp_max_upload_size() ) ) )
	&& str_contains( PubliLeaf\Admin\import_error_message( 'some_new_reason' ), 'some_new_reason' ), 'reason codes become plain messages' );
