<?php
/**
 * Checksums of stored book files, remembered while the file stays untouched.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a stored file still has the content its checksum names.
 *
 * Reading a large book takes a while, and a page of previews or a download in parts asks again and
 * again. The answer is kept for a day, together with what the file system says about the file. Every
 * write, replacement or move changes that, and the file is read again. Only for showing and
 * delivering: whoever approves, publishes or records a file has it read in any case.
 *
 * @param string $path       File, already known to be no link.
 * @param string $digest     Expected SHA-256.
 * @param bool   $remembered Whether an earlier answer is enough.
 */
function has_checksum( string $path, string $digest, bool $remembered = false ): bool {
	$state = file_state( $path );
	$key   = 'publileaf_sum_' . md5( $path );
	$known = $remembered && '' !== $state ? get_transient( $key ) : false;
	if ( is_array( $known ) && ( $known['state'] ?? '' ) === $state && ( $known['digest'] ?? '' ) === $digest ) {
		return true;
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file that vanished meanwhile has no checksum.
	if ( @hash_file( 'sha256', $path ) !== $digest ) {
		delete_transient( $key );
		return false;
	}
	// The clock of the file system counts in seconds: a file changed just now could change again
	// without looking different.
	if ( '' !== $state && file_state( $path ) === $state && filectime( $path ) < time() - 2 ) {
		set_transient(
			$key,
			array(
				'state'  => $state,
				'digest' => $digest,
			),
			DAY_IN_SECONDS
		);
	}
	return true;
}

/**
 * What changes with every write to a file, or an empty string where that is not known.
 *
 * The time of the last change cannot be set back by whoever may write the file, unlike the
 * modification time. Windows reports the time of creation there.
 *
 * @param string $path File.
 */
function file_state( string $path ): string {
	clearstatcache( true, $path );
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing file has no state.
	$stat = 'Windows' === PHP_OS_FAMILY ? false : @stat( $path );
	return $stat ? implode( ':', array( $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'] ) ) : '';
}
