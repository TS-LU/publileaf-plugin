<?php
/**
 * Bounded local Poppler execution with an isolated filesystem and network.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

final class Pdf_Process {
	private const TIME_LIMIT      = 7.0;
	private const OPERATION_LIMIT = 25.0;
	private const EXECUTABLES     = array( 'pdfinfo', 'pdftoppm' );

	/**
	 * End of the running operation: null outside one, 0 until its first run on a file.
	 *
	 * @var ?int
	 */
	private static ?int $operation_end = null;

	/**
	 * Run work whose renderer runs share one time budget, so that a book is not kept locked
	 * for the sum of their single limits.
	 *
	 * @param callable $work Work of one operation; operations inside it use the same budget.
	 */
	public static function within_budget( callable $work ): mixed {
		if ( null !== self::$operation_end ) {
			return $work();
		}
		self::$operation_end = 0;
		try {
			return $work();
		} finally {
			self::$operation_end = null;
		}
	}

	public static function available(): bool {
		static $ready = null;
		if ( null === $ready ) {
			$ready = false;
			try {
				foreach ( self::EXECUTABLES as $tool ) {
					self::run( $tool, array( '-v' ), null, 16384 );
				}
				$ready = true;
			} catch ( Epub_Error ) {
				// The hosting screen reports the capability without exposing paths.
			}
		}
		return $ready;
	}

	public static function run( string $tool, array $arguments, ?string $file, int $max_bytes ): string {
		$source = null === $file ? '/dev/null' : realpath( $file );
		if ( false === $source || ( null !== $file && ( ! is_file( $source ) || ! is_readable( $source ) ) ) ) {
			throw new Epub_Error( 'invalid_pdf' );
		}
		$command = self::command( $tool, $arguments, null !== $file );
		$shared  = null !== $file && null !== self::$operation_end;
		if ( $shared && 0 === self::$operation_end ) {
			/**
			 * Filters how many seconds the PDF tools may run for one operation on a book.
			 *
			 * @param float $seconds Default 25, at most an hour. 0 sets no shared limit.
			 */
			$seconds             = (float) apply_filters( 'publileaf_pdf_time_limit', self::OPERATION_LIMIT );
			$seconds             = $seconds > 0 ? min( $seconds, 3600.0 ) : 3600.0;
			self::$operation_end = hrtime( true ) + (int) ( $seconds * 1000000000 );
		}
		if ( $shared && hrtime( true ) >= self::$operation_end ) {
			throw new Epub_Error( 'pdf_time_limit' );
		}
		$pipes = array();

		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.NoSilencedErrors.Discouraged -- The optional PDF tools run as a separate sandboxed process, without a shell.
		$process = @proc_open(
			$command,
			self::descriptors( $source ),
			$pipes,
			'/',
			array( 'LANG' => 'C', 'LC_ALL' => 'C', 'HOME' => '/tmp' )
		);
		if ( ! is_resource( $process ) ) {
			throw new Epub_Error( 'pdf_unavailable' );
		}
		$output        = '';
		$errors        = '';
		$deadline      = hrtime( true ) + (int) ( self::TIME_LIMIT * 1000000000 );
		$out_of_budget = $shared && self::$operation_end < $deadline;
		if ( $out_of_budget ) {
			$deadline = self::$operation_end;
		}
		$finished = false;
		try {
			if ( ! stream_set_blocking( $pipes[1], false ) || ! stream_set_blocking( $pipes[2], false ) ) {
				throw new Epub_Error( 'pdf_processing_failed' );
			}
			do {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reads a process pipe, not a file.
				$chunk = fread( $pipes[1], 8192 );
				if ( false === $chunk ) {
					throw new Epub_Error( 'pdf_processing_failed' );
				}
				$output .= $chunk;
				// Drained so that the tool never blocks; only the start is kept to name the refusal.
				$noise  = (string) stream_get_contents( $pipes[2], 8192 );
				$errors = substr( $errors . $noise, 0, 4096 );
				if ( strlen( $output ) > $max_bytes ) {
					throw new Epub_Error( 'pdf_processing_limit' );
				}
				if ( hrtime( true ) >= $deadline ) {
					throw new Epub_Error( $out_of_budget ? 'pdf_time_limit' : 'pdf_processing_limit' );
				}
				$status   = proc_get_status( $process );
				$finished = ! $status['running'] && feof( $pipes[1] );
				if ( ! $finished && '' === $chunk && '' === $noise ) {
					usleep( 10000 );
				}
			} while ( ! $finished );
			if ( 0 !== $status['exitcode'] ) {
				$errors .= (string) stream_get_contents( $pipes[2], 4096 );
				throw new Epub_Error( str_contains( $errors, 'Incorrect password' ) ? 'protected_pdf' : 'pdf_processing_failed' );
			}
			return $output;
		} finally {
			if ( ! $finished ) {
				proc_terminate( $process, 9 );
			}
			array_map( 'fclose', $pipes );
			proc_close( $process );
		}
	}

	/**
	 * The three streams of the tool. Whatever else PHP holds open, such as the database
	 * connection or a lock, would be passed on as well, so each of those is given nothing instead.
	 *
	 * @param string $source File the tool reads.
	 */
	private static function descriptors( string $source ): array {
		$streams = array( array( 'file', $source, 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not every host lets PHP see this list.
		$listed = function_exists( 'scandir' ) ? @scandir( '/proc/self/fd' ) : false;
		$open   = array();
		foreach ( (array) $listed as $name ) {
			// The list was read through a descriptor of its own, which is closed again by now.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_string( $name ) && ctype_digit( $name )
				&& ( ! function_exists( 'readlink' ) || false !== @readlink( '/proc/self/fd/' . $name ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$open[] = (int) $name;
			}
		}
		// Without the list, cover the low numbers a PHP process uses. Each one costs an open file
		// while the tool runs, so they stay well below the limit of the process.
		foreach ( false === $listed ? range( 3, self::unlisted_descriptors() ) : $open as $number ) {
			if ( $number > 2 ) {
				$streams[ $number ] = array( 'null' );
			}
		}
		return $streams;
	}

	/**
	 * The highest descriptor to cover when the open ones cannot be listed. Without posix the limit
	 * is unknown, and 100 covers what a PHP process usually has open.
	 */
	private static function unlisted_descriptors(): int {
		$limits = function_exists( 'posix_getrlimit' ) ? posix_getrlimit() : false;
		$soft   = is_array( $limits ) ? ( $limits['soft openfiles'] ?? null ) : null;
		// Half of the limit leaves room for what is open and for the streams themselves.
		return is_int( $soft ) ? max( 3, min( 255, intdiv( $soft, 2 ) ) ) : 100;
	}

	private static function command( string $tool, array $arguments, bool $read_pdf ): array {
		$directory = defined( 'PUBLILEAF_PDF_TOOLS_DIR' ) ? PUBLILEAF_PDF_TOOLS_DIR : '';
		if ( ! is_string( $directory ) || ! str_starts_with( $directory, '/' ) || ! in_array( $tool, self::EXECUTABLES, true )
			|| ! function_exists( 'proc_open' ) || ! function_exists( 'proc_get_status' ) || ! function_exists( 'proc_close' )
			|| ! function_exists( 'proc_terminate' ) || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' )
			|| ! function_exists( 'imagettftext' ) || ! function_exists( 'imagettfbbox' ) ) {
			throw new Epub_Error( 'pdf_unavailable' );
		}
		$binary = realpath( $directory . '/' . $tool );
		if ( false === $binary || ! is_file( $binary ) || ! is_executable( $binary ) ) {
			throw new Epub_Error( 'pdf_unavailable' );
		}
		if ( $read_pdf ) {
			// Poppler receives the already opened source on stdin. The original
			// path and private storage directory stay outside the sandbox.
			$arguments[] = '-';
		}
		$limits = array( '/usr/bin/prlimit', '--as=536870912:536870912', '--cpu=6:7', '--core=0:0', '--' );
		if ( defined( 'PUBLILEAF_INTEGRATION_TEST' ) && true === PUBLILEAF_INTEGRATION_TEST && 'local' === wp_get_environment_type()
			&& '127.0.0.1' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return array_merge( is_executable( '/usr/bin/prlimit' ) ? $limits : array(), array( $binary ), $arguments );
		}
		if ( 'Linux' !== PHP_OS_FAMILY || ! is_executable( '/usr/bin/bwrap' ) || ! is_executable( '/usr/bin/prlimit' ) ) {
			throw new Epub_Error( 'pdf_unavailable' );
		}
		$command = array_merge(
			$limits,
			array( '/usr/bin/bwrap', '--unshare-all', '--new-session', '--die-with-parent', '--tmpfs', '/tmp', '--dev', '/dev' )
		);
		foreach ( array( '/usr/lib', '/usr/lib64', '/lib', '/lib64', '/etc/fonts', '/usr/share/fonts', '/usr/share/fontconfig', '/usr/share/poppler', '/var/cache/fontconfig' ) as $resource ) {
			if ( is_dir( $resource ) ) {
				array_push( $command, '--ro-bind', $resource, $resource );
			}
		}
		array_push( $command, '--ro-bind', $binary, '/renderer' );
		return array_merge( $command, array( '--', '/renderer' ), $arguments );
	}
}
