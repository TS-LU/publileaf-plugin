<?php
/**
 * Read-only checks for a candidate private storage directory.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Check local filesystem properties. HTTP isolation requires separate verification.
 *
 * @return string Stable diagnostic status without any host paths.
 */
function check_directory( string $configured, string $document_root ): string {
	if ( '' === $configured ) {
		return 'missing';
	}

	$configured = untrailingslashit( $configured );
	if ( ! path_is_absolute( $configured ) || is_link( $configured ) ) {
		return 'invalid';
	}

	$directory = realpath( $configured );
	if ( false === $directory || ! is_dir( $directory ) ) {
		return 'invalid';
	}

	$uploads = wp_get_upload_dir();
	$roots   = array( ABSPATH, WP_CONTENT_DIR, WP_PLUGIN_DIR, dirname( plugin_dir_path( __FILE__ ), 2 ), $uploads['basedir'], $document_root );
	// A dedicated uploads child is an explicit option, guarded locally and verified over HTTP.
	$guarded = is_uploads_folder( $directory ) && uploads_protected( $directory );
	$path    = normalized_directory( $directory );

	foreach ( $roots as $root ) {
		$resolved = $root ? realpath( $root ) : false;
		if ( false === $resolved ) {
			continue;
		}

		$root_path = normalized_directory( $resolved );
		if ( ! $guarded && ( str_starts_with( $path, $root_path ) || str_starts_with( $root_path, $path ) ) ) {
			return 'overlap';
		}
	}

	$permissions = fileperms( $directory );
	if ( false === $permissions || ( $permissions & 0777 ) !== 0700 || ! wp_is_writable( $directory ) ) {
		return 'permissions';
	}

	return 'http_unverified';
}

function normalized_directory( string $path ): string {
	return strtolower( trailingslashit( wp_normalize_path( $path ) ) );
}

/**
 * What the folder looks like from the server, without the check through the website.
 */
function local_directory_status(): string {
	// DOCUMENT_ROOT is a hosting signal, not proof of what any site alias serves.
	$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) : '';
	$configured    = configured_folder();
	$status        = check_directory( $configured, $document_root );
	$verified      = confirmed_folder();

	if ( 'http_unverified' === $status && is_uploads_folder( (string) realpath( $configured ) ) && 'not_found' !== place_result( (string) realpath( $configured ) ) ) {
		return 'http_unverified';
	}
	if ( 'http_unverified' === $status && null !== $verified && realpath( $configured ) === $verified ) {
		return 'ready';
	}

	return $status;
}

/**
 * The status, including what the website itself was able to open.
 */
function configured_directory_status(): string {
	$status = local_directory_status();
	if ( in_array( $status, array( 'http_unverified', 'ready' ), true ) && null !== exposed_url( (string) realpath( configured_folder() ) ) ) {
		return 'exposed';
	}
	if ( 'ready' === $status && 'foreign' === owner_state( (string) confirmed_folder() ) ) {
		return 'foreign';
	}
	return $status;
}

/**
 * The folder for reading and serving what is already stored.
 */
function verified_directory(): ?string {
	return 'ready' === local_directory_status() ? confirmed_folder() : null;
}

/**
 * The folder for new book files: none while the website shows it or it belongs to another installation.
 */
function upload_directory(): ?string {
	$directory = confirmed_folder();
	if ( null === $directory || 'ready' !== configured_directory_status() || ! accepts_files( $directory ) ) {
		return null;
	}
	check_new_place( $directory );
	return 'ready' === configured_directory_status() ? $directory : null;
}

/**
 * Before the first new book file at a place where the folder was never tried from the web, try it.
 * A folder that the website shows then closes uploads. A check without a result does not, so that a
 * slow host is not locked out.
 *
 * @param string $directory The folder for new book files.
 */
function check_new_place( string $directory ): void {
	if ( ! check_due( $directory ) ) {
		return;
	}
	// One check at a time: whoever comes meanwhile waits for what it finds.
	$path = $directory . '/publileaf-check.lock';
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$lock = is_link( $path ) ? false : @fopen( $path, 'c' );

	$locked = $lock && flock( $lock, LOCK_EX );
	try {
		forget_notes();
		$note  = place_note( $directory );
		$begun = $note && 'checking' === $note['state'];
		// With the lock nobody else is checking any more. Without it another request may still be at
		// it, and then this one checks for itself.
		if ( $begun && ( $locked || (int) $note['time'] < time() - MINUTE_IN_SECONDS ) ) {
			// An earlier request was cut off while it checked: that is a check without a result.
			note_place( $directory, 'unknown' );
		} elseif ( check_due( $directory ) ) {
			if ( ! $begun && ! in_array( $note['state'] ?? null, array( 'not_found', 'confirmed' ), true ) ) {
				note_place( $directory, 'checking' );
			}
			$known = exposed_url( $directory );
			$found = probe( $directory );
			// The setup screen takes no lock and may have found something meanwhile. This check did
			// not try that address, so it cannot take such a finding back.
			forget_notes();
			if ( 'not_found' !== $found['state'] || exposed_url( $directory ) === $known ) {
				record_probe( $directory, $found );
			}
		}
	} finally {
		if ( $lock ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $lock );
		}
	}
}
