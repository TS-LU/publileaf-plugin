<?php
/**
 * Which installation the private folder belongs to.
 *
 * A copy of a website takes its wp-config.php and its database with it, and both can name
 * the same folder. Deleting a book in the copy would then remove the files of the original.
 * So the folder carries a note of its installation. Only that one removes book files, and
 * another one changes nothing.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const OWNER_FILE = 'publileaf-owner.json';

/**
 * What tells this installation apart from a copy of it: its address and its database.
 *
 * Both are needed. A copy that was not yet given its own address has a database of its own, and
 * two servers in containers can name their databases alike.
 *
 * @return array{address:string,database:string}
 */
function installation_identity(): array {
	global $wpdb;

	// All sites of a network share the folder, so the address of the network counts.
	if ( is_multisite() ) {
		$network = get_network( get_main_network_id() );
		$address = $network->domain . $network->path;
	} else {
		$address = preg_replace( '#^https?://#i', '', (string) get_option( 'home' ) );
	}
	$parts    = explode( '/', untrailingslashit( $address ), 2 );
	$parts[0] = preg_replace( '/^www\./', '', strtolower( $parts[0] ) );

	return array(
		'address'  => implode( '/', $parts ),
		'database' => hash( 'sha256', database_host( DB_HOST ) . "\n" . DB_NAME . "\n" . $wpdb->base_prefix ),
	);
}

/**
 * The database server, so that the usual spellings of the one on this machine count as one.
 *
 * @param string $host Value of DB_HOST.
 */
function database_host( string $host ): string {
	// The path of a socket stays as it is: two database servers can differ in nothing else.
	$parts  = explode( ':/', preg_replace( '#\Ap:#i', '', trim( $host ) ), 2 );
	$server = preg_replace( '#\A(127\.0\.0\.1|\[::1\]|::1)(?=:|\z)#', 'localhost', strtolower( $parts[0] ) );
	$server = preg_replace( '#:3306\z#', '', $server );
	$server = '' === $server ? 'localhost' : $server;
	return isset( $parts[1] ) ? $server . ':/' . $parts[1] : $server;
}

/**
 * The note in the folder, or null if there is none that can be read.
 *
 * @param string $directory Full path of the folder.
 */
function owner_note( string $directory ): ?array {
	$path = $directory . '/' . OWNER_FILE;
	if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
		return null;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$note = json_decode( (string) file_get_contents( $path, false, null, 0, 4096 ), true );
	return is_array( $note ) && is_string( $note['address'] ?? null ) && is_string( $note['database'] ?? null ) ? $note : null;
}

/**
 * Names in a folder, also on hosts that switch off scandir(). None if it cannot be listed.
 *
 * @param string $directory Full path of the folder.
 * @return string[]
 */
function entry_names( string $directory ): array {
	$names = array();
	try {
		foreach ( new \FilesystemIterator( $directory ) as $entry ) {
			$names[] = $entry->getFilename();
		}
	} catch ( \Throwable ) {
		return $names;
	}
	return $names;
}

/**
 * Whether the folder already holds books.
 *
 * @param string $directory Full path of the folder.
 */
function has_book_folders( string $directory ): bool {
	foreach ( entry_names( $directory ) as $entry ) {
		if ( preg_match( '/\Asite-\d+-book-\d+\z/', $entry ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether a book folder holds more than its locks and mark.
 *
 * @param string $directory Full path of the book folder.
 */
function holds_files( string $directory ): bool {
	// A folder that cannot be listed counts as holding something.
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	return is_dir( $directory ) && array_diff( (array) @scandir( $directory ), array( '.', '..', '.lock', '.owner', '.export' ) );
}

/**
 * Who the folder belongs to: 'mine', 'foreign', 'unclaimed' while it has neither note nor books,
 * or 'unconfirmed' while it holds books that nobody has noted it for.
 *
 * @param string $directory Full path of the folder.
 */
function owner_state( string $directory ): string {
	$path = $directory . '/' . OWNER_FILE;
	clearstatcache( true, $path );
	if ( ! file_exists( $path ) && ! is_link( $path ) ) {
		// Books from before there was a note may be shared with a copy made then, and nothing
		// tells the two apart. So someone has to say that the folder is used only here.
		return has_book_folders( $directory ) ? 'unconfirmed' : 'unclaimed';
	}

	$note = owner_note( $directory );
	$own  = installation_identity();
	return $note && $note['address'] === $own['address'] && $note['database'] === $own['database'] ? 'mine' : 'foreign';
}

/**
 * Note in the folder that it belongs to this installation.
 *
 * @param string $directory Full path of the folder.
 * @param bool   $replace   Whether to take it over from whoever is noted.
 */
function write_owner( string $directory, bool $replace ): bool {
	$path = $directory . '/' . OWNER_FILE;
	$temp = temporary_file( $directory, 'owner-' );
	if ( false === $temp ) {
		return false;
	}
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	try {
		$note = wp_json_encode( installation_identity(), JSON_UNESCAPED_SLASHES );
		// Hosts switch off chmod(), chown() and link(), and calling a missing one ends the request.
		// tempnam() makes a file that only its owner reads even without chmod().
		if ( dirname( $temp ) !== $directory || strlen( $note ) !== file_put_contents( $temp, $note )
			|| ! owner_only( $temp ) ) {
			return false;
		}
		// The website could not read a note that another user wrote, such as a command run as root.
		if ( function_exists( 'chown' ) && fileowner( $temp ) !== fileowner( $directory ) ) {
			@chown( $temp, fileowner( $directory ) );
		}
		// The first of two claims wins: link() never replaces a file. Where there are no links,
		// renaming has to do.
		if ( ! $replace && ( ( function_exists( 'link' ) && @link( $temp, $path ) ) || file_exists( $path ) ) ) {
			return true;
		}
		return @rename( $temp, $path );
	} finally {
		if ( is_file( $temp ) ) {
			unlink( $temp );
		}
	}
	// phpcs:enable
}

/**
 * Whether this installation may add to the folder. A folder without books becomes its own.
 * Removing book files takes more: see 'mine' in owner_state().
 *
 * @param string $directory Full path of the folder.
 */
function accepts_files( string $directory ): bool {
	$state = owner_state( $directory );
	if ( 'unclaimed' === $state ) {
		write_owner( $directory, false );
		$state = owner_state( $directory );
	}
	return 'mine' === $state || 'unconfirmed' === $state;
}

/**
 * The folder for changing files: none while it belongs to another installation.
 */
function writable_directory(): ?string {
	$directory = verified_directory();
	return null !== $directory && accepts_files( $directory ) ? $directory : null;
}

/**
 * Note an empty folder when someone who works with books first visits the admin area, so
 * that the original has it before a copy made later can.
 */
function claim_storage(): void {
	if ( current_user_can( \PubliLeaf\Catalogue\EDIT_BOOKS ) ) {
		writable_directory();
	}
}
