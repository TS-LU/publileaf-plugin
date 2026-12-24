<?php
/**
 * Temporary files that do not outlive the request.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Create a temporary file that is also removed when PHP stops before a finally block.
 *
 * A fatal error, such as the time or memory limit, skips finally blocks but not shutdown functions.
 *
 * @param string $directory Where to create the file.
 * @param string $prefix    Start of its name.
 */
function temporary_file( string $directory, string $prefix ): string|false {
	$file = tempnam( $directory, $prefix );
	if ( false !== $file ) {
		register_shutdown_function(
			static function () use ( $file ): void {
				if ( is_file( $file ) ) {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		);
	}
	return $file;
}

/**
 * Let only the website's own user read a file. Hosts switch chmod() off, and calling a missing
 * function ends the request; the private folder alone then keeps others out.
 *
 * @param string $file File in the private folder.
 */
function owner_only( string $file ): bool {
	return ! function_exists( 'chmod' ) || chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
}

/**
 * The server's temporary directory. Null where there is none outside the website.
 */
function shared_directory(): ?string {
	$root = realpath( sys_get_temp_dir() );
	return false === $root || str_starts_with( normalized_directory( $root ), normalized_directory( ABSPATH ) ) ? null : $root;
}

/**
 * A folder of its own in the server's temporary directory, for this request only.
 */
function temporary_directory(): ?string {
	$root = shared_directory();
	if ( null === $root ) {
		return null;
	}
	// Others may use the directory too: a new folder that only its owner opens keeps them out.
	$folder = $root . '/publileaf-copy-' . bin2hex( random_bytes( 16 ) );
	if ( ! @mkdir( $folder, 0700 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
		return null;
	}
	register_shutdown_function( __NAMESPACE__ . '\\remove_temporary_directory', $folder );
	return $folder;
}

/**
 * Remove a folder made by temporary_directory() with its files.
 *
 * @param string $folder Folder.
 */
function remove_temporary_directory( string $folder ): void {
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	foreach ( entry_names( $folder ) as $name ) {
		if ( is_file( $folder . '/' . $name ) ) {
			@unlink( $folder . '/' . $name );
		}
	}
	@rmdir( $folder );
	// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
}

/**
 * Remove the folders that stopped requests left more than an hour ago; a copy may name its buyer.
 *
 * @param int $owner Account that the website writes its files as. Only its own folders are touched.
 */
function remove_left_copies( int $owner ): void {
	$root = shared_directory();
	clearstatcache();
	foreach ( null === $root ? array() : entry_names( $root ) as $name ) {
		if ( 1 !== preg_match( '/\Apublileaf-copy-[0-9a-f]{32}\z/', $name ) ) {
			continue;
		}
		// One look decides everything, so that nothing changes between two questions.
		$found = @lstat( $root . '/' . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $found && 0040000 === ( $found['mode'] & 0170000 ) && $found['uid'] === $owner && $found['mtime'] < time() - HOUR_IN_SECONDS ) {
			remove_temporary_directory( $root . '/' . $name );
		}
	}
}
