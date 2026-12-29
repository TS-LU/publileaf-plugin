<?php
/**
 * Try to open the private folder through the website itself.
 *
 * This finds a folder that the website's own addresses serve. It cannot find other
 * domains, aliases or redirects on the server, so it can only ever block, never release.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

// Network-wide, because all sites of a network share the folder.
const EXPOSED_OPTION   = 'publileaf_storage_exposed';
const CONFIRMED_OPTION = 'publileaf_storage_confirmed';
// Where the folder was last tried from the web, and what came of it. Each site of a network tries its
// own addresses.
const CHECKED_OPTION = 'publileaf_storage_checked';

// The endings of the files a book leaves in the folder; a file that is being written has none.
// A server may treat each of them differently.
const PROBE_ENDINGS = array( '.jpg', '.pdf', '.epub', '.cbz', '.json', '' );

// All requests of one check together, so that the setup screen stays usable.
const PROBE_SECONDS = 20;

/**
 * The configured folder, once its local checks pass.
 */
function checkable_directory(): ?string {
	if ( ! in_array( local_directory_status(), array( 'http_unverified', 'ready' ), true ) ) {
		return null;
	}
	$directory = realpath( configured_folder() );
	return false === $directory ? null : $directory;
}

/**
 * What a check of the folder holds for: this folder under this website address.
 *
 * @param string $directory Full path of the folder.
 */
function check_key( string $directory ): string {
	// The stored address, without the scheme: the same for every request.
	$home = preg_replace( '#^https?://#', '', untrailingslashit( (string) get_option( 'home' ) ) );
	return hash( 'sha256', $directory . "\n" . $home );
}

/**
 * What tells one place of the folder from another. A folder that was moved to another server is a
 * new one on the disk, also where its path, the website address and the database stay the same.
 *
 * @param string $directory Full path of the folder.
 */
function place_key( string $directory ): string {
	$parts = array( $directory, ABSPATH );
	// The numbers of the folder and of the note in it on the disk. A folder that is a disk of its own
	// keeps its number, the note does not. Hosts switch off single functions.
	foreach ( array( $directory, $directory . '/' . OWNER_FILE ) as $path ) {
		clearstatcache( true, $path );
		$parts[] = function_exists( 'fileinode' ) && file_exists( $path ) ? (string) fileinode( $path ) : '';
	}
	return hash( 'sha256', implode( "\n", array_merge( $parts, array_values( installation_identity() ) ) ) );
}

/**
 * What was last noted about the folder at its present place, or null if it was never tried there.
 *
 * @param string $directory Full path of the folder.
 * @return array{place:string,state:string,time:int}|null
 */
function place_note( string $directory ): ?array {
	$note = get_option( CHECKED_OPTION );
	return is_array( $note ) && ( $note['place'] ?? '' ) === place_key( $directory ) ? $note : null;
}

/**
 * What is known about the folder at its present place: 'exposed', 'not_found', 'unknown', 'confirmed'
 * or 'checking', or null if it was never tried there.
 *
 * @param string $directory Full path of the folder.
 */
function place_result( string $directory ): ?string {
	$note = place_note( $directory );
	return $note ? (string) $note['state'] : null;
}

/**
 * Note what is known about the folder at its present place.
 *
 * @param string $directory Full path of the folder.
 * @param string $state     One of the states of place_result().
 */
function note_place( string $directory, string $state ): void {
	update_option(
		CHECKED_OPTION,
		array(
			'place' => place_key( $directory ),
			'state' => $state,
			'time'  => time(),
		),
		false
	);
}

/**
 * Whether the folder has to be tried from the web before it takes a new file. A check without a
 * result is repeated after an hour: the reason may be gone, such as an address that still led to the
 * earlier server.
 *
 * @param string $directory Full path of the folder.
 */
function check_due( string $directory ): bool {
	$note = place_note( $directory );
	return null === $note || 'checking' === $note['state']
		|| ( ( 'unknown' === $note['state'] || ! empty( $note['retry'] ) ) && (int) $note['time'] < time() - HOUR_IN_SECONDS )
		|| (int) $note['time'] < time() - DAY_IN_SECONDS
		// Another site of the network took the finding back without trying the addresses of this one.
		|| ( 'exposed' === $note['state'] && null === exposed_url( $directory ) );
}

/**
 * Read the notes again: another request may have written them since this one read them.
 */
function forget_notes(): void {
	$network = get_current_network_id();
	foreach ( array( CHECKED_OPTION, EXPOSED_OPTION, 'notoptions' ) as $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( $network . ':' . $name, 'site-options' );
	}
}

/**
 * The address under which the website showed this folder, until a complete check no longer can.
 *
 * @param string $directory Full path of the folder.
 */
function exposed_url( string $directory ): ?string {
	$found = get_site_option( EXPOSED_OPTION );
	return is_array( $found ) && ( $found['folder'] ?? '' ) === hash( 'sha256', $directory ) ? (string) $found['url'] : null;
}

/**
 * Keep a finding. Only a complete check takes it back.
 *
 * @param string                         $directory Full path of the folder.
 * @param array{state:string,url:string} $result    Result of probe().
 */
function record_probe( string $directory, array $result ): void {
	if ( 'exposed' === $result['state'] ) {
		update_site_option(
			EXPOSED_OPTION,
			array(
				'folder' => hash( 'sha256', $directory ),
				'url'    => $result['url'],
			)
		);
	} elseif ( 'not_found' === $result['state'] && null !== exposed_url( $directory ) ) {
		delete_site_option( EXPOSED_OPTION );
	}
	$previous = place_note( $directory );
	if ( 'unknown' === $result['state'] && in_array( $previous['state'] ?? null, array( 'not_found', 'confirmed' ), true ) ) {
		// Retain the completed result while scheduling another attempt and warning the administrator.
		$previous['retry'] = true;
		$previous['time']  = time();
		update_option( CHECKED_OPTION, $previous, false );
	} else {
		note_place( $directory, $result['state'] );
	}
}

/**
 * Web addresses under which a file of the folder might appear.
 *
 * @param string $directory Full path of the folder.
 * @param string $file      File name inside it.
 * @return string[]
 */
function probe_urls( string $directory, string $file ): array {
	$parts = array_values( array_filter( explode( '/', wp_normalize_path( $directory ) ), 'strlen' ) );
	// A server that also serves a folder further up shows the file under the end of its path.
	$paths = array();
	for ( $keep = min( 4, count( $parts ) ); $keep > 0; $keep-- ) {
		$paths[] = implode( '/', array_map( 'rawurlencode', array_slice( $parts, -$keep ) ) ) . '/' . $file;
	}
	$paths[] = $file;
	// The usual address of a folder inside a user's home.
	if ( count( $parts ) > 2 && 'home' === $parts[0] ) {
		$paths[] = '~' . implode( '/', array_map( 'rawurlencode', array_slice( $parts, 1 ) ) ) . '/' . $file;
	}

	$home  = wp_parse_url( home_url( '/' ) );
	$port  = isset( $home['port'] ) ? ':' . $home['port'] : '';
	$bases = array_unique( array( $home['scheme'] . '://' . $home['host'] . $port . '/', home_url( '/' ), site_url( '/' ) ) );
	$urls  = array();
	foreach ( $bases as $base ) {
		foreach ( $paths as $path ) {
			$urls[] = trailingslashit( $base ) . $path;
		}
	}
	if ( is_uploads_folder( $directory ) ) {
		$uploads = storage_uploads();
		$urls[]  = trailingslashit( $uploads['baseurl'] ) . basename( $directory ) . '/' . $file;
	}
	return array_values( array_unique( $urls ) );
}

/**
 * The host of an address, with and without www.
 *
 * @param string $url Web address.
 * @return string[]
 */
function host_names( string $url ): array {
	$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	return array( $host, 'www.' . $host );
}

/**
 * Whether the domain of an address no longer exists, so that nobody can open it.
 *
 * A resolver that cannot answer proves nothing, an IP address always exists, and a name with umlauts
 * or accents is not looked up in the form it is written.
 *
 * @param string $url Web address.
 */
function host_is_gone( string $url ): bool {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( ! preg_match( '/\A[a-z0-9._-]+\z/i', $host ) || ! str_contains( $host, '.' )
		|| filter_var( $host, FILTER_VALIDATE_IP ) || ! function_exists( 'dns_get_record' ) || ! function_exists( 'gethostbynamel' ) ) {
		return false;
	}
	// The system also knows names that no name server lists, such as those of its hosts file.
	if ( false !== gethostbynamel( $host ) ) {
		return false;
	}
	// An empty list for the addresses also comes for a name that exists without one, so the other kinds
	// of records are asked for too. A failed lookup returns false; its warning adds nothing.
	foreach ( array( DNS_A | DNS_AAAA, DNS_CNAME | DNS_MX | DNS_NS | DNS_SOA | DNS_TXT ) as $types ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( array() !== @dns_get_record( $host, $types ) ) {
			return false;
		}
	}
	return true;
}

/**
 * One request, following redirects only within this website.
 *
 * @param string $url      Address to ask.
 * @param float  $deadline Time after which nothing more is asked, 0 for none.
 * @return array|null The response, or null if there was no answer.
 */
function probe_request( string $url, float $deadline = 0 ): ?array {
	$hosts = array();
	// Another port may be another service on the same machine.
	$ports = array( null, 80, 443 );
	foreach ( array( home_url( '/' ), site_url( '/' ), $url ) as $own ) {
		$hosts   = array_merge( $hosts, host_names( $own ) );
		$ports[] = wp_parse_url( $own, PHP_URL_PORT );
	}
	$response = null;
	// Room for https, www and the slash WordPress adds to an address without an ending.
	for ( $hop = 0; $hop < 5; $hop++ ) {
		$left = $deadline > 0 ? $deadline - microtime( true ) : 3.0;
		if ( $left <= 0 ) {
			return null;
		}
		$response = wp_remote_get(
			$url,
			array(
				// Ask the way a visitor who follows a link on the website would: a server may have rules
				// for the program that asks, or for the page it comes from.
				'user-agent'          => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
				'headers'             => array(
					'accept'  => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'referer' => home_url( '/' ),
				),
				'timeout'             => min( 3.0, $left ),
				'redirection'         => 0,
				'limit_response_size' => 1024,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( $code < 300 || $code > 399 || ! is_string( $location ) || '' === $location ) {
			break;
		}
		$url    = \WP_Http::make_absolute_url( $location, $url );
		$target = (array) wp_parse_url( $url );
		if ( ! in_array( $target['scheme'] ?? '', array( 'http', 'https' ), true )
			|| ! in_array( strtolower( $target['host'] ?? '' ), $hosts, true )
			|| ! in_array( $target['port'] ?? null, $ports, true ) ) {
			break;
		}
	}
	return $response;
}

/**
 * Whether the server that answers at this website's address is this installation and hands this check
 * an ordinary public file: one that was just written among the uploads. The earlier server of a
 * website that moved does not have it.
 *
 * @param string $at       Address whose server is asked, or this website's own.
 * @param float  $deadline See probe_request().
 */
function public_file_served( string $at = '', float $deadline = 0 ): bool {
	$uploads = wp_upload_dir();
	$name    = 'publileaf-probe-' . bin2hex( random_bytes( 8 ) ) . '.gif';
	$file    = $uploads['basedir'] . '/' . $name;
	$content = 'GIF89a' . bin2hex( random_bytes( 16 ) );
	// The path of the uploads under the website's own host: a separate host for media proves nothing.
	$own  = (array) wp_parse_url( '' !== $at ? $at : site_url( '/' ) );
	$port = isset( $own['port'] ) ? ':' . $own['port'] : '';
	$url  = ( $own['scheme'] ?? 'https' ) . '://' . ( $own['host'] ?? '' ) . $port . wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) . '/' . $name;

	register_shutdown_function(
		static function () use ( $file ): void {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	);
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	if ( strlen( $content ) !== @file_put_contents( $file, $content ) ) {
		return false;
	}
	try {
		$response = probe_request( $url, $deadline );
		return null !== $response && 200 === (int) wp_remote_retrieve_response_code( $response )
			&& str_contains( wp_remote_retrieve_body( $response ), $content );
	} finally {
		wp_delete_file( $file );
	}
}

/**
 * Delete the test files of one check and their folder.
 *
 * @param string $folder Folder made by probe().
 */
function remove_probe( string $folder ): void {
	if ( is_link( $folder ) || ! is_dir( $folder ) ) {
		return;
	}
	foreach ( PROBE_ENDINGS as $ending ) {
		$file = $folder . '/' . basename( $folder ) . $ending;
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	rmdir( $folder );
}

/**
 * Put test files into the folder, as a book lies there, and ask the website for them.
 *
 * 'not_found' means that every address answered that there is nothing to get, or showed a page
 * without the file, and that this installation answers there and hands out an ordinary public file.
 *
 * @param string $directory Full path of the folder.
 * @return array{state:string,url:string,unproven?:bool} State is 'exposed', 'not_found' or 'unknown'.
 */
function probe( string $directory ): array {
	$token   = 'publileaf-probe-' . bin2hex( random_bytes( 8 ) );
	$folder  = $directory . '/' . $token;
	$content = bin2hex( random_bytes( 16 ) );
	$result  = array(
		'state' => 'unknown',
		'url'   => '',
	);

	// Leftovers of checks that were cut off.
	foreach ( (array) glob( $directory . '/publileaf-probe-*' ) as $old ) {
		if ( is_string( $old ) && filemtime( $old ) < time() - HOUR_IN_SECONDS ) {
			if ( is_dir( $old ) ) {
				remove_probe( $old );
			} else {
				wp_delete_file( $old );
			}
		}
	}
	foreach ( (array) glob( wp_upload_dir()['basedir'] . '/publileaf-probe-*.gif' ) as $old ) {
		if ( is_string( $old ) && filemtime( $old ) < time() - HOUR_IN_SECONDS ) {
			wp_delete_file( $old );
		}
	}
	// A fatal error skips finally blocks but not shutdown functions.
	register_shutdown_function(
		static function () use ( $folder ): void {
			remove_probe( $folder );
		}
	);

	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! mkdir( $folder, 0700 ) ) {
			return $result;
		}
		$names = array();
		foreach ( PROBE_ENDINGS as $ending ) {
			$name = $token . '/' . $token . $ending;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === file_put_contents( $directory . '/' . $name, $content ) ) {
				return $result;
			}
			$names[] = $name;
		}
		// Ask first where a file was found, also if that was another site of the network. Then
		// ask every address for one kind of file before the next kind.
		$known = exposed_url( $directory );
		$first = array();
		if ( null !== $known ) {
			foreach ( $names as $name ) {
				$first[ $known . $name ] = $name;
			}
		}
		$requests = $first;
		foreach ( $names as $name ) {
			$requests += array_fill_keys( probe_urls( $directory, $name ), $name );
		}
		// A finding under an address that is not the website's own: of another site of the network,
		// or under a domain that may be gone.
		$address   = (string) array_key_first( $first );
		$foreign   = '' !== $address
			&& ! array_intersect( host_names( $address ), array_merge( host_names( home_url( '/' ) ), host_names( site_url( '/' ) ) ) );
		$neighbour = $foreign && is_multisite() && get_sites(
			array(
				'domain__in' => host_names( $address ),
				'count'      => true,
			)
		);
		$gone      = $foreign && ! $neighbour && host_is_gone( $address );
		$deadline  = microtime( true ) + PROBE_SECONDS;
		$answered  = false;
		$complete  = true;
		$silent    = false;
		foreach ( $requests as $url => $name ) {
			$remembered = isset( $first[ $url ] );
			// The remembered files share one address: after silence the others are not asked.
			if ( $remembered && $silent ) {
				continue;
			}
			$response = microtime( true ) < $deadline ? probe_request( $url, $deadline ) : null;
			if ( null !== $response && str_contains( wp_remote_retrieve_body( $response ), $content ) ) {
				return array(
					'state' => 'exposed',
					'url'   => substr( $url, 0, -strlen( $name ) ),
				);
			}
			if ( null === $response ) {
				$silent = $silent || $remembered;
				// Silence from a domain that is gone does not keep the finding standing. An answer counts
				// as for any address.
				if ( $remembered && $gone ) {
					continue;
				}
				$complete = false;
				// Without an answer from its own addresses, the server cannot reach its own website.
				// The address of an earlier finding may be gone, so the others are still asked.
				if ( ( ! $answered && ! $remembered ) || microtime( true ) >= $deadline ) {
					break;
				}
				continue;
			}
			$answered = true;
			// Only a page without the file, a plain refusal or "nothing there" says what a visitor gets.
			// Anything else, such as another refusal or a redirect that was not followed, does not.
			if ( ! in_array( (int) wp_remote_retrieve_response_code( $response ), array( 200, 403, 404, 410 ), true ) ) {
				$complete = false;
			}
		}
		if ( $answered && $complete ) {
			if ( public_file_served( '', $deadline )
				&& ( ! $neighbour || public_file_served( $address, $deadline ) ) ) {
				$result['state'] = 'not_found';
			} elseif ( microtime( true ) < $deadline - 0.5 ) {
				// Every address answered and none opened the folder. Only the proof that it is this
				// website that answers is missing, and not for lack of time.
				$result['unproven'] = true;
			}
		}
		return $result;
	} finally {
		remove_probe( $folder );
	}
}


/**
 * Schedule lightweight hourly maintenance; completed checks are due once a day.
 */
function schedule_probe(): void {
	if ( ! wp_next_scheduled( 'publileaf_storage_probe' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'publileaf_storage_probe' );
	}
}

/**
 * Repeat due checks independently of uploads and downloads.
 */
function run_scheduled_probe(): void {
	$directory = checkable_directory();
	if ( null !== $directory ) {
		check_new_place( $directory );
	}
}


/**
 * Stop maintenance when the plugin is deactivated.
 */
function clear_probe_schedule(): void {
	wp_clear_scheduled_hook( 'publileaf_storage_probe' );
}
