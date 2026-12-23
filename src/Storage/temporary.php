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
