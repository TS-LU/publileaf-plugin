<?php
/**
 * A note per book of long processing, so that a stopped request can be taken up again or dismissed.
 *
 * There is no queue: the request does the work itself. The note is written under the lock of the
 * book and removed when the step ends, with a result or with a reason. It stays only when the
 * request dies, for example at the time limit of the server. A note whose lock is free is that.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

const JOB_META = '_publileaf_job';

/**
 * Do a long step under a note of it. The caller holds the lock of the book.
 *
 * @param int      $book_id Draft.
 * @param array    $job     'step' is 'import' or 'sample', 'edition' the fingerprint of the file,
 *                          for 'sample' also 'positions'.
 * @param callable $work    The step.
 */
function noted( int $book_id, array $job, callable $work ): void {
	update_post_meta( $book_id, JOB_META, $job + array( 'started' => time() ) );
	try {
		$work();
	} finally {
		delete_post_meta( $book_id, JOB_META );
	}
}

/**
 * The step of a book that stopped before it finished, or an empty array.
 *
 * @param int $book_id Draft the caller checked.
 */
function interrupted_job( int $book_id ): array {
	if ( ! get_post_meta( $book_id, JOB_META, true ) ) {
		return array();
	}
	try {
		$lock_path = edition_directory( $book_id ) . '/.lock';
	} catch ( Epub_Error ) {
		return array();
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$lock = is_link( $lock_path ) ? false : @fopen( $lock_path, 'r' );
	if ( false === $lock ) {
		return array();
	}
	$job = array();
	// A held lock means that the step, or another one, is still running.
	if ( flock( $lock, LOCK_SH | LOCK_NB ) ) {
		// Read again: the step may have ended since the first look.
		wp_cache_delete( $book_id, 'post_meta' );
		$job = get_post_meta( $book_id, JOB_META, true );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $lock );

	if ( ! readable_job( $job ) ) {
		return array();
	}
	$selected = edition( $book_id )['digest'] ?? '';
	// A sample belongs to the selected file. An import is unfinished while its file is not selected.
	$open = 'sample' === $job['step'] ? $job['edition'] === $selected : $job['edition'] !== $selected;
	return $open ? $job : array();
}

/**
 * Whether a stored note has the form that noted() gives it. Anything else counts as no note.
 *
 * @param mixed $job Stored value.
 */
function readable_job( mixed $job ): bool {
	if ( ! is_array( $job ) || ! is_string( $job['edition'] ?? null ) ) {
		return false;
	}
	$positions = $job['positions'] ?? null;
	return match ( $job['step'] ?? null ) {
		'import' => true,
		'sample' => is_array( $positions ) && $positions && count( $positions ) === count( array_filter( $positions, 'is_int' ) ),
		default  => false,
	};
}

/**
 * Make the reading sample that stopped, with the choice of that attempt.
 *
 * @param int $book_id Draft.
 * @throws Epub_Error 'stale' when nothing is waiting, or a reason of the sample.
 */
function retry_sample( int $book_id ): void {
	$job = interrupted_job( $book_id );
	if ( 'sample' !== ( $job['step'] ?? '' ) ) {
		throw new Epub_Error( 'stale' );
	}
	generate_sample( $book_id, $job['edition'], $job['positions'] );
}

/**
 * Forget a stopped step. What was there before it stays.
 *
 * @param int $book_id Draft.
 * @throws Epub_Error 'forbidden', 'upload_busy' or a storage reason.
 */
function discard_job( int $book_id ): void {
	with_edition_lock(
		$book_id,
		static function () use ( $book_id ): void {
			delete_post_meta( $book_id, JOB_META );
		}
	);
}

/**
 * What to tell about a stopped step.
 *
 * @param array $job Note from interrupted_job().
 */
function interrupted_message( array $job ): string {
	$message = 'sample' === $job['step']
		? __( 'Building the reading sample stopped before it finished.', 'publileaf' )
		: __( 'Processing your file stopped before it finished. Upload the file again.', 'publileaf' );
	$seconds = (int) ini_get( 'max_execution_time' );
	if ( $seconds > 0 ) {
		/* translators: %d: Seconds a request may take on this server. */
		$message .= ' ' . sprintf( __( 'This server gives such a step %d seconds. If it stops again, the book may need more time or memory than the server allows; ask your host to raise the limits.', 'publileaf' ), $seconds );
	}
	return $message;
}
