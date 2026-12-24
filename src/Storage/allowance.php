<?php
/**
 * How much of the disk the books of an account may take, and what always stays free.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Storage;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Import\Epub_Error;

defined( 'ABSPATH' ) || exit;

// Whole gigabytes for one account on this website; zero means no limit.
const ACCOUNT_LIMIT_OPTION  = 'publileaf_account_storage';
const DEFAULT_ACCOUNT_LIMIT = 5;

// WordPress and its database need room to go on working.
const DISK_RESERVE = 256 * MB_IN_BYTES;

/**
 * Whole gigabytes from the settings form.
 *
 * @param mixed $value Sent value.
 */
function normalize_account_limit( mixed $value ): int {
	return is_scalar( $value ) && preg_match( '/\A\d{1,9}\z/', (string) $value ) ? min( 10000, (int) $value ) : DEFAULT_ACCOUNT_LIMIT;
}

/**
 * Bytes that the books of an account may take, or zero without a limit.
 *
 * Accounts that may edit every book look after the website and have none.
 *
 * @param int $user_id Account.
 */
function account_limit( int $user_id ): int {
	if ( ! $user_id || user_can( $user_id, Catalogue\EDIT_OTHERS_BOOKS ) ) {
		return 0;
	}
	$limit = normalize_account_limit( get_option( ACCOUNT_LIMIT_OPTION, DEFAULT_ACCOUNT_LIMIT ) ) * GB_IN_BYTES;
	/**
	 * Filters how many bytes the books of one account may take. Zero means no limit.
	 *
	 * @param int $limit   Bytes.
	 * @param int $user_id Account.
	 */
	return max( 0, (int) apply_filters( 'publileaf_account_storage_bytes', $limit, $user_id ) );
}

/**
 * Bytes that the files of an account's books take on this website, their earlier files included.
 *
 * @param int $user_id Account.
 */
function account_usage( int $user_id ): int {
	$root = verified_directory();
	if ( null === $root || ! $user_id ) {
		return 0;
	}
	$books = get_posts(
		array(
			'post_type'      => Catalogue\BOOK_TYPE,
			'post_status'    => array_values( get_post_stati() ),
			'author'         => $user_id,
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
		)
	);
	$bytes = 0;
	foreach ( $books as $book_id ) {
		$folder = $root . '/site-' . get_current_blog_id() . '-book-' . $book_id;
		if ( is_link( $folder ) || ! is_dir( $folder ) ) {
			continue;
		}
		try {
			foreach ( new \FilesystemIterator( $folder ) as $file ) {
				try {
					// Locks and marks do not count, nor what is only there while a copy or a sample is made.
					if ( ! $file->isLink() && $file->isFile() && ! preg_match( Import\WORKING_FILES, $file->getFilename() )
						&& ! str_starts_with( $file->getFilename(), '.' ) ) {
						$bytes += $file->getSize();
					}
				} catch ( \RuntimeException ) {
					// A file that has just vanished takes no space, the others do.
					continue;
				}
			}
		} catch ( \RuntimeException ) {
			continue;
		}
	}
	return $bytes;
}

/**
 * Refuse a new file that would take the current account over its limit.
 *
 * @param int $size Bytes of the file.
 * @throws Epub_Error 'account_full'.
 */
function require_account_space( int $size ): void {
	$user_id = get_current_user_id();
	$limit   = account_limit( $user_id );
	if ( $limit && account_usage( $user_id ) + $size > $limit ) {
		throw new Epub_Error( 'account_full' );
	}
}

/**
 * Bytes free where the private folder is, or null if the host does not tell.
 */
function free_disk_space(): ?float {
	$root = verified_directory();
	if ( null === $root || ! function_exists( 'disk_free_space' ) ) {
		return null;
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts forbid the question.
	$free = @disk_free_space( $root );
	return false === $free ? null : (float) $free;
}

/**
 * Bytes that must always stay free.
 */
function disk_reserve(): int {
	/**
	 * Filters how many bytes PubliLeaf leaves free on the disk, for hosts with very little space.
	 *
	 * @param int $reserve Bytes.
	 */
	return max( 0, (int) apply_filters( 'publileaf_disk_reserve', DISK_RESERVE ) );
}

/**
 * What an upload adds to the disk of a folder. On the same disk it is there already and is only moved.
 *
 * @param string $file      Uploaded file.
 * @param string $directory Folder it goes to.
 * @param int    $size      Bytes of the file.
 */
function bytes_to_add( string $file, string $directory, int $size ): int {
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Without an answer the size counts.
	$disks = array( @stat( $file )['dev'] ?? null, @stat( $directory )['dev'] ?? null );
	return null !== $disks[0] && $disks[0] === $disks[1] ? 0 : $size;
}

/**
 * Refuse a file that would fill the disk.
 *
 * @param int $size Bytes of the file.
 * @throws Epub_Error 'disk_full'.
 */
function require_disk_space( int $size ): void {
	$free = free_disk_space();
	if ( null !== $free && $free - $size < disk_reserve() ) {
		throw new Epub_Error( 'disk_full' );
	}
}

/**
 * Take the turn of the current account, so that two uploads at once cannot both use the last space.
 *
 * @param string $root Private folder.
 * @param bool   $join Whether a turn that this request already has is enough. It would wait for itself otherwise.
 * @return resource|null Open lock; closing it ends the turn. Null for a turn that goes on.
 * @throws Epub_Error 'storage_unavailable'.
 */
function account_lock( string $root, bool $join = false ) {
	static $turn = null;
	if ( $join && is_resource( $turn ) ) {
		return null;
	}
	$path = $root . '/site-' . get_current_blog_id() . '-user-' . get_current_user_id() . '.lock';
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- File locks need a stream handle.
	$lock = is_link( $path ) ? false : @fopen( $path, 'c' );
	// Waiting lets a resent request find the draft of the one still running.
	if ( false === $lock || ! flock( $lock, LOCK_EX ) ) {
		throw new Epub_Error( 'storage_unavailable' );
	}
	$turn = $lock;
	return $lock;
}

/**
 * Write a file into the folder of a book if the disk and the current account have room for it.
 *
 * The caller may hold the lock of the book: an upload that has the turn of the account never waits for that one.
 *
 * @param string   $path  Where the file will be. What it replaces there gives its room back.
 * @param int      $size  Bytes of the file.
 * @param callable $write Writes it.
 * @throws Epub_Error 'disk_full', 'account_full', or what $write throws.
 */
function with_room( string $path, int $size, callable $write ): void {
	require_disk_space( $size );
	$root = verified_directory();
	$turn = null !== $root && account_limit( get_current_user_id() ) ? account_lock( $root, true ) : null;
	try {
		clearstatcache( true, $path );
		$more = $size - ( is_file( $path ) ? (int) filesize( $path ) : 0 );
		if ( $more > 0 ) {
			require_account_space( $more );
		}
		$write();
	} finally {
		if ( null !== $turn ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $turn );
		}
	}
}
