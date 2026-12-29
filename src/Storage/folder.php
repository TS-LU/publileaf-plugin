<?php
/**
 * The private folder that PubliLeaf makes itself, for websites whose owner has no command line.
 *
 * Its path is kept in the database. The lines in wp-config.php always come first: once
 * PUBLILEAF_PRIVATE_DIR is there, nothing in the database has a say. The path never comes from a
 * request, and the folder has to pass the same checks on every use as one from wp-config.php.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

// Network-wide, because all sites of a network share the folder.
const FOLDER_OPTION       = 'publileaf_storage_folder';
const UPLOADS_NAME_OPTION = 'publileaf_storage_uploads_name';

/**
 * Uploads of the main site, since the configured private folder is shared network-wide.
 *
 * @param bool $create Create the WordPress upload parent only for an explicit setup request.
 * @return array WordPress upload directory and URL information.
 */
function storage_uploads( bool $create = false ): array {
	$switched = is_multisite() && get_main_site_id() !== get_current_blog_id();
	if ( $switched ) {
		switch_to_blog( get_main_site_id() );
	}
	try {
		return wp_upload_dir( null, $create );
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * An optional dedicated folder in WordPress uploads. Existing configured paths always win.
 *
 * @param bool $create Create the WordPress upload parent for an explicit setup request.
 */
function uploads_folder( bool $create = false ): string {
	$uploads = storage_uploads( $create );
	if ( ! empty( $uploads['error'] ) ) {
		return '';
	}
	$base       = untrailingslashit( $uploads['basedir'] );
	$configured = configured_folder();
	// Keep an existing installation at its selected location.
	if ( dirname( $configured ) === $base && preg_match( '/\Apublileaf-storage(-[a-f0-9]{24})?\z/', basename( $configured ) ) ) {
		return $configured;
	}
	$name = get_site_option( UPLOADS_NAME_OPTION );
	if ( ! is_string( $name ) || ! preg_match( '/\Apublileaf-storage-[a-f0-9]{24}\z/', $name ) ) {
		add_site_option( UPLOADS_NAME_OPTION, 'publileaf-storage-' . bin2hex( random_bytes( 12 ) ) );
		$name = get_site_option( UPLOADS_NAME_OPTION );
	}
	return is_string( $name ) && preg_match( '/\Apublileaf-storage-[a-f0-9]{24}\z/', $name ) ? $base . '/' . $name : '';
}

/**
 * Only this direct child of the resolved uploads directory can use the webroot exception.
 *
 * @param string $directory Candidate path.
 */
function is_uploads_folder( string $directory ): bool {
	$uploads = uploads_folder();
	$parent  = '' !== $uploads ? realpath( dirname( $uploads ) ) : false;
	return false !== $parent && ! is_link( $directory )
		&& wp_normalize_path( untrailingslashit( $directory ) ) === wp_normalize_path( $parent . '/' . basename( $uploads ) );
}

/**
 * Defense in depth for Apache and IIS; readiness additionally requires a successful HTTP probe.
 *
 * @return array<string,string>
 */
function uploads_guard_files(): array {
	return array(
		'index.php'  => "<?php\n// Silence is golden.\n",
		'.htaccess'  => "# PubliLeaf private storage\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		'web.config' => '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><security><authorization><clear/><add accessType="Deny" users="*"/></authorization></security></system.webServer></configuration>',
	);
}

/**
 * Verify the exact guard files without following links or overwriting another configuration.
 *
 * @param string $directory Dedicated uploads folder.
 * @param bool   $create    May create absent guard files in a checked, empty or owned folder.
 */
function uploads_protected( string $directory, bool $create = false ): bool {
	foreach ( uploads_guard_files() as $name => $content ) {
		$path = $directory . '/' . $name;
		if ( is_link( $path ) ) {
			return false;
		}
		if ( $create && ! file_exists( $path ) ) {
			// Exclusive creation: never replace a file another request or administrator wrote.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
			$file = @fopen( $path, 'x' );
			if ( $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$written = fwrite( $file, $content );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $file );
				if ( strlen( $content ) !== $written || ! owner_only( $path ) ) {
					return false;
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_file( $path ) || @file_get_contents( $path, false, null, 0, strlen( $content ) + 1 ) !== $content ) {
			return false;
		}
	}
	return true;
}

/**
 * The folder PubliLeaf made, or null if there is none or wp-config.php names one.
 *
 * @return array{path:string,confirmed:bool}|null
 */
function stored_folder(): ?array {
	if ( defined( 'PUBLILEAF_PRIVATE_DIR' ) ) {
		return null;
	}
	$stored = get_site_option( FOLDER_OPTION );
	if ( ! is_array( $stored ) || ! is_string( $stored['path'] ?? null ) || '' === $stored['path'] ) {
		return null;
	}
	return array(
		'path'      => $stored['path'],
		'confirmed' => true === ( $stored['confirmed'] ?? null ),
	);
}

/**
 * Whether the folder in use is the one PubliLeaf made.
 */
function uses_stored_folder(): bool {
	return null !== stored_folder();
}

/**
 * The folder for book files as it was set, or an empty string.
 */
function configured_folder(): string {
	if ( defined( 'PUBLILEAF_PRIVATE_DIR' ) ) {
		return is_string( PUBLILEAF_PRIVATE_DIR ) ? PUBLILEAF_PRIVATE_DIR : '';
	}
	return stored_folder()['path'] ?? '';
}

/**
 * The folder of which somebody said that no web address opens it, or null.
 */
function confirmed_folder(): ?string {
	$stored = stored_folder();
	if ( $stored ) {
		return $stored['confirmed'] ? $stored['path'] : null;
	}
	return defined( 'PUBLILEAF_VERIFIED_DIR' ) && is_string( PUBLILEAF_VERIFIED_DIR ) ? PUBLILEAF_VERIFIED_DIR : null;
}

/**
 * Remember a folder that nobody has confirmed yet.
 *
 * @param string     $path     Full path.
 * @param array|null $replaces The stored folder that this one takes the place of, if any.
 * @return bool Whether this folder is the one that is remembered now.
 */
function remember_folder( string $path, ?array $replaces = null ): bool {
	$value = array(
		'path'      => $path,
		'confirmed' => false,
	);
	refresh_stored_folder();
	if ( $replaces && stored_folder() === $replaces ) {
		update_site_option( FOLDER_OPTION, $value );
	} elseif ( ! uses_stored_folder() ) {
		add_site_option( FOLDER_OPTION, $value );
	}
	// Another request may have been first, which is just as good if it made the same folder.
	refresh_stored_folder();
	return ( stored_folder()['path'] ?? '' ) === $path;
}

/**
 * Read the stored folder again: another request may have written it since this one began.
 */
function refresh_stored_folder(): void {
	foreach ( array( FOLDER_OPTION, 'alloptions', 'notoptions' ) as $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( get_current_network_id() . ':' . $name, 'site-options' );
	}
}

/**
 * Make the private folder and remember it. Nothing is accepted into it before confirm_folder().
 *
 * @param string $path         Full path, from PubliLeaf's own suggestion and never from a request.
 * @param bool   $replace_lost Whether it may take the place of a stored folder that is gone. That one stays stored until then.
 * @return string 'created', 'taken' if something else is there, 'exposed' if the website shows it, or 'failed'.
 */
function create_folder( string $path, bool $replace_lost = false ): string {
	$path = untrailingslashit( $path );
	// PHP remembers for two minutes what was at a place, even a file or folder that is gone.
	clearstatcache( true );
	$before = stored_folder();
	if ( defined( 'PUBLILEAF_PRIVATE_DIR' ) || ( $before && ( ! $replace_lost || 'invalid' !== configured_directory_status() ) ) || ! path_is_absolute( $path ) ) {
		return 'failed';
	}
	// Outside the paths that the host allows, each of these calls would print a warning.
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	// mkdir() neither follows a link nor takes what is there already, so nobody can slip in a folder.
	$made = @mkdir( $path, 0700 );
	if ( ! $made ) {
		if ( @is_link( $path ) || ( @file_exists( $path ) && ! @is_dir( $path ) ) ) {
			return 'taken';
		}
		$entries = @is_dir( $path ) ? @scandir( $path ) : false;
		if ( false === $entries ) {
			return 'failed';
		}
		// An empty folder is used, and so is this website's own, such as after its database was restored.
		if ( array_diff( $entries, array( '.', '..' ) ) && 'mine' !== owner_state( $path ) ) {
			return 'taken';
		}
	}

	$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared.
	$directory     = realpath( $path );
	$result        = 'failed';
	$in_uploads    = false !== $directory && is_uploads_folder( $directory );
	if ( $in_uploads && ! uploads_protected( $directory, true ) ) {
		return 'failed';
	}
	$new = false;
	if ( false !== $directory && 'http_unverified' === check_directory( $path, is_string( $document_root ) ? $document_root : '' ) ) {
		$new = 'unclaimed' === owner_state( $directory );
		// First, so that a copy of this website that is made meanwhile does not count as the owner.
		if ( accepts_files( $directory ) ) {
			$found = probe( $directory );
			// Books that are there already need the lasting warning, so such a folder is kept.
			if ( $in_uploads && 'not_found' !== $found['state'] ) {
				$result = 'unprotected';
			} elseif ( 'exposed' === $found['state'] && ! has_book_folders( $directory ) ) {
				$result = 'exposed';
			} elseif ( remember_folder( $directory, $before ) ) {
				record_probe( $directory, $found );
				return 'created';
			}
		}
	}
	// Another request may be using the folder by now.
	refresh_stored_folder();
	if ( stored_folder() === $before ) {
		if ( $new && false !== $directory && 'mine' === owner_state( $directory ) ) {
			@unlink( $directory . '/' . OWNER_FILE );
		}
		if ( $made ) {
			if ( $in_uploads ) {
				foreach ( uploads_guard_files() as $name => $content ) {
					@unlink( $path . '/' . $name );
				}
			}
			// Only an empty folder can be removed this way.
			@rmdir( $path );
		}
	}
	// phpcs:enable
	return $result;
}

/**
 * Keep the word of a person that no web address opens the folder.
 *
 * @return bool Whether the folder is ready now.
 */
function confirm_folder(): bool {
	$stored = stored_folder();
	if ( ! $stored || 'http_unverified' !== configured_directory_status() || realpath( $stored['path'] ) !== $stored['path'] ) {
		return false;
	}
	$stored['confirmed'] = true;
	update_site_option( FOLDER_OPTION, $stored );
	return 'ready' === configured_directory_status();
}
