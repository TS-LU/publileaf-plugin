<?php
/**
 * Immutable private publication assets attached to titled book drafts.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

use PubliLeaf\Catalogue;
use PubliLeaf\Localization;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const EDITION_META       = '_publileaf_edition';
const UPLOAD_KEY_META    = '_publileaf_upload_key';
const UPLOAD_DIGEST_META = '_publileaf_upload_digest';
// Bytes of text below which a section, such as a title page, is not a chapter. So many of those
// may come along with the suggested chapters.
const SAMPLE_SHORT_SECTION = 200;
const SAMPLE_SHORT_EXTRAS  = 3;
// A suggestion comes from the front of a text book: not from its second half, or in a short book
// not its last section, and only from the cards the assistant shows at first.
const SAMPLE_SUGGEST_REACH = 48;
// Resource budget for a serialized derivative, independent of its share of the book.
const SAMPLE_MAX_BYTES = 64 * 1024 * 1024;

// Files in the folder of a book that exist only while something is being made.
const WORKING_FILES = '/\A(publication|sample|cover|approved-sample|watermarked|marked-image|pages|\.pending)-/';

// The mark that a book shares with its private folder.
const FOLDER_META = '_publileaf_folder';

function edition( int $book_id ): array {
	$record = get_post_meta( $book_id, EDITION_META, true );

	return is_array( $record ) ? $record : array();
}

function edition_directory( int $book_id, bool $create = false ): string {
	$root = Storage\verified_directory();
	if ( null === $root ) {
		throw new Epub_Error( 'storage_unavailable' );
	}

	// Every change of a book's files starts here, and none happens in another installation's folder.
	if ( $create && ! Storage\accepts_files( $root ) ) {
		throw new Epub_Error( 'foreign' === Storage\owner_state( $root ) ? 'storage_elsewhere' : 'storage_unavailable' );
	}

	$path = $root . '/site-' . get_current_blog_id() . '-book-' . $book_id;
	if ( $create && ! is_dir( $path ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- The private folder needs mode 0700; wp_mkdir_p() takes the mode of the parent.
		@mkdir( $path, 0700 );
	}

	$permissions = is_dir( $path ) ? fileperms( $path ) : false;
	if ( is_link( $path ) || false === $permissions || ( $permissions & 0777 ) !== 0700 || ! wp_is_writable( $path ) ) {
		throw new Epub_Error( 'storage_unavailable' );
	}
	claim_directory( $book_id, $path, $create );
	return $path;
}

/**
 * Make sure that the folder of this post number really belongs to this book.
 *
 * The number alone proves nothing: after a database is restored or reset, a new book can get
 * the number of a deleted one while its files are still there. The book and its folder therefore
 * share a random mark. A folder from before there was a mark belongs to the book whose selected
 * file lies in it,
 * and gets its mark when the book is next changed.
 *
 * @param int    $book_id Book.
 * @param string $path    Folder of its number.
 * @param bool   $create  Whether files are about to be written.
 * @throws Epub_Error When the folder holds the files of another book.
 */
function claim_directory( int $book_id, string $path, bool $create ): void {
	$owner_path = $path . '/.owner';
	// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
	$owner = is_file( $owner_path ) && ! is_link( $owner_path ) ? (string) @file_get_contents( $owner_path, false, null, 0, 64 ) : '';
	$mark  = (string) get_post_meta( $book_id, FOLDER_META, true );
	if ( '' !== $mark && hash_equals( $mark, $owner ) ) {
		return;
	}

	$record = edition( $book_id );
	$digest = (string) ( $record['digest'] ?? '' );
	$own    = preg_match( '/\A[a-f0-9]{64}\z/', $digest ) && is_file( $path . '/' . $digest . '.' . ( $record['format'] ?? 'epub' ) );
	if ( ! $own ) {
		// Editions, samples and covers are all named after a digest.
		$names = @scandir( $path );
		if ( false === $names ) {
			throw new Epub_Error( 'storage_unavailable' );
		}
		if ( preg_grep( '/\A[a-f0-9]{64}\./', $names ) ) {
			throw new Epub_Error( 'storage_foreign' );
		}
	}
	// Reading changes nothing. The mark is made before the first file is written.
	if ( ! $create ) {
		return;
	}

	// The mark file is also the lock under which the mark is made, so that two first visits at the
	// same moment make only one.
	if ( is_link( $owner_path ) ) {
		@unlink( $owner_path );
	}
	$handle  = @fopen( $owner_path, 'c+' );
	$written = false;
	if ( false !== $handle && flock( $handle, LOCK_EX ) && Storage\owner_only( $owner_path ) ) {
		// Another request may have added its mark; this request still has the old answer.
		wp_cache_delete( $book_id, 'post_meta' );
		$mark = (string) get_post_meta( $book_id, FOLDER_META, true );
		if ( '' === $mark ) {
			add_post_meta( $book_id, FOLDER_META, bin2hex( random_bytes( 16 ) ), true );
			wp_cache_delete( $book_id, 'post_meta' );
			$mark = (string) get_post_meta( $book_id, FOLDER_META, true );
		}
		$written = '' !== $mark && ( stream_get_contents( $handle, -1, 0 ) === $mark
			|| ( ftruncate( $handle, 0 ) && rewind( $handle ) && strlen( $mark ) === fwrite( $handle, $mark ) && fflush( $handle ) ) );
	}
	if ( false !== $handle ) {
		fclose( $handle );
	}
	// A book whose selected file lies here has proved itself. It stays readable and can be deleted
	// where nothing can be written, for example on a full disk.
	if ( ! $written && ! $own ) {
		throw new Epub_Error( 'storage_unavailable' );
	}
	// phpcs:enable
}

/**
 * Remove what a stopped first upload left in the private root.
 *
 * Other things may lie there, so only the name that a received upload gets is removed.
 *
 * @param string $root Private storage.
 */
function remove_root_leftovers( string $root ): void {
	remove_abandoned_files( $root, '/\Apublication-[A-Za-z0-9]{6}\z/' );
}

/**
 * Remove working files that a stopped request left behind.
 *
 * Only files older than $age seconds, a day unless said otherwise, go, so a request that is still running keeps its own.
 * Editions, samples and covers are named after their digest and never match.
 *
 * @param string $directory Private directory.
 * @param string $names     Pattern of the names that PubliLeaf gives its working files there.
 * @param int    $age       Seconds a file must have rested.
 */
function remove_abandoned_files( string $directory, string $names = WORKING_FILES, int $age = DAY_IN_SECONDS ): void {
	try {
		foreach ( new \FilesystemIterator( $directory ) as $file ) {
			try {
				if ( ! $file->isLink() && $file->isFile() && $file->getMTime() < time() - $age
					&& preg_match( $names, $file->getFilename() ) ) {
					wp_delete_file( $file->getPathname() );
				}
			} catch ( \RuntimeException ) {
				// An error with one file, such as one that has just vanished, does not keep the others.
				continue;
			}
		}
	} catch ( \RuntimeException ) {
		// Cleaning up is a courtesy; the request that asked for the lock goes on.
		return;
	}
}

function with_edition_lock( int $book_id, callable $work, bool $create = true ): mixed {
	if ( ! Catalogue\editable_draft( $book_id ) ) {
		throw new Epub_Error( 'forbidden' );
	}

	$directory = edition_directory( $book_id, $create );
	// A request that holds the lock of this book goes on under it: publishing keeps the book
	// while each approval asks for it too.
	static $held = array();
	if ( isset( $held[ $directory ] ) ) {
		return $work( $directory );
	}
	$lock_path = $directory . '/.lock';

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- File locks need a stream handle.
	$lock = is_link( $lock_path ) ? false : @fopen( $lock_path, 'c' );
	if ( false === $lock ) {
		throw new Epub_Error( 'storage_unavailable' );
	}

	try {
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			throw new Epub_Error( 'upload_busy' );
		}
		// The book may have been deleted between the first check and the lock.
		clean_post_cache( $book_id );
		if ( ! Catalogue\editable_draft( $book_id ) ) {
			// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
			if ( ! get_post( $book_id ) ) {
				@unlink( $directory . '/.owner' );
				@unlink( $directory . '/' . EXPORT_LOCK_FILE );
				@unlink( $lock_path );
				@rmdir( $directory );
			}
			// phpcs:enable
			throw new Epub_Error( 'forbidden' );
		}
		remove_abandoned_files( $directory );
		$held[ $directory ] = true;
		// The PDF tools get one time budget for everything done under this lock.
		return Pdf_Process::within_budget( static fn() => $work( $directory ) );
	} finally {
		unset( $held[ $directory ] );
		// A process started meanwhile may still hold the file for a moment; closing alone keeps the lock then.
		flock( $lock, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- File locks need a stream handle.
		fclose( $lock );
	}
}

/**
 * Acquire the edition lock without an ownership check.
 *
 * Used for read-path cache writes (sample index migration) that run for any
 * visitor including guests: no .owner file is created. The caller must
 * re-verify the sample approval inside $work.
 *
 * @param int      $book_id Book.
 * @param callable $work    Work to run with the lock held.
 * @return mixed Return value of $work.
 * @throws Epub_Error On lock contention ('upload_busy') or missing storage.
 */
function with_migration_lock( int $book_id, callable $work ): mixed {
	$directory = edition_directory( $book_id );
	$lock_path = $directory . '/.lock';
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, Squiz.PHP.DiscouragedFunctions.Discouraged -- File locks need a stream handle.
	$lock = is_link( $lock_path ) ? false : @fopen( $lock_path, 'c' );
	if ( false === $lock ) {
		throw new Epub_Error( 'storage_unavailable' );
	}
	try {
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			throw new Epub_Error( 'upload_busy' );
		}
		return $work();
	} finally {
		flock( $lock, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose, Squiz.PHP.DiscouragedFunctions.Discouraged -- File locks need a stream handle.
		fclose( $lock );
	}
}

function save_edition( int $book_id, array $record ): void {
	if ( ! update_post_meta( $book_id, EDITION_META, wp_slash( $record ) ) && $record !== edition( $book_id ) ) {
		throw new Epub_Error( 'edition_save_failed' );
	}
}

function edition_format( array $record ): string {
	$format = $record['format'] ?? 'epub';
	return in_array( $format, array( 'epub', 'cbz', 'pdf' ), true ) ? $format : 'epub';
}

function edition_inspector( string $format ): string {
	return match ( $format ) {
		'epub' => Epub_Inspector::class,
		'cbz'  => Cbz_Inspector::class,
		'pdf'  => Pdf_Inspector::class,
		default => throw new Epub_Error( 'unsupported_format' ),
	};
}

/**
 * Largest book file this host accepts, in bytes.
 */
function max_upload_bytes(): int {
	return (int) min( Book_Archive::MAX_ARCHIVE_BYTES, wp_max_upload_size() );
}

/**
 * Whether PHP threw a posted form away because it is larger than the server accepts.
 */
function request_too_large(): bool {
	// Nothing is left of such a request, not even the nonce, so the caller may only explain it.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	return empty( $_POST ) && ! empty( $_SERVER['CONTENT_LENGTH'] );
}

/**
 * Check the HTTP upload envelope before any file is touched.
 *
 * @param array $upload One entry of the uploaded files.
 * @return array{string, int, string} Temporary path, size and lower-case extension.
 * @throws Epub_Error When the upload cannot be accepted.
 */
function checked_upload( array $upload ): array {
	$file = $upload['tmp_name'] ?? null;
	$size = $upload['size'] ?? null;
	// PHP refuses a file over its own limit and passes on neither the file nor its size.
	if ( in_array( $upload['error'] ?? null, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true )
		|| ( is_int( $size ) && $size > max_upload_bytes() ) ) {
		throw new Epub_Error( 'too_large' );
	}
	if ( ! is_string( $file ) || ! is_int( $size ) || UPLOAD_ERR_OK !== ( $upload['error'] ?? null )
		|| ! is_uploaded_file( $file ) || $size < 1 ) {
		throw new Epub_Error( 'upload_invalid' );
	}
	$name = $upload['name'] ?? '';
	return array( $file, $size, is_string( $name ) ? strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) : '' );
}

/**
 * Move an upload into a private directory and fingerprint it.
 *
 * The caller removes the returned temporary file.
 *
 * @param string $directory Private directory that receives the file.
 * @param string $file      PHP upload path.
 * @param int    $size      Expected size in bytes.
 * @return array{string, string} Private path and SHA-256 digest.
 * @throws Epub_Error When the file cannot be stored.
 */
function receive_upload( string $directory, string $file, int $size ): array {
	Storage\require_disk_space( Storage\bytes_to_add( $file, $directory, $size ) );
	$temporary = Storage\temporary_file( $directory, 'publication-' );
	if ( false === $temporary ) {
		throw new Epub_Error( 'storage_unavailable' );
	}

	$digest = false;
	// Failures surface as one storage error without leaking private paths.
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.ForbiddenFunctions.Found -- The book must stay outside the web root, which wp_handle_upload() cannot do.
	if ( dirname( $temporary ) === $directory && @move_uploaded_file( $file, $temporary ) && Storage\owner_only( $temporary ) && filesize( $temporary ) === $size ) {
		$digest = hash_file( 'sha256', $temporary );
	}
	if ( false === $digest ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		unlink( $temporary );
		throw new Epub_Error( 'storage_unavailable' );
	}
	return array( $temporary, $digest );
}

/**
 * A comic or an EPUB is a ZIP file from its first byte on. Without this, one file could also
 * be a PDF, which starts with its own mark, and be taken as either.
 *
 * @param string $file   Received file.
 * @param string $format Publication format.
 * @throws Epub_Error 'invalid_archive'.
 */
function check_signature( string $file, string $format ): void {
	// The inspector of a PDF checks its own mark.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	if ( 'pdf' !== $format && "PK\x03\x04" !== file_get_contents( $file, false, null, 0, 4 ) ) {
		throw new Epub_Error( 'invalid_archive' );
	}
}

/**
 * The types under which the folder holds a file of these bytes.
 *
 * @param string $directory Private directory of the draft.
 * @param string $digest    SHA-256 of the file.
 * @return string[]
 */
function stored_formats( string $directory, string $digest ): array {
	return array_values(
		array_filter(
			array( 'epub', 'cbz', 'pdf' ),
			static function ( string $format ) use ( $directory, $digest ): bool {
				$master = $directory . '/' . $digest . '.' . $format;
				return file_exists( $master ) || is_link( $master );
			}
		)
	);
}

/**
 * Keep a received file as an immutable master and select it for the draft.
 *
 * @param int    $book_id   Draft that owns the edition.
 * @param string $directory Private directory of the draft.
 * @param string $temporary Received file.
 * @param string $digest    SHA-256 of the received file.
 * @param string $format    Publication format.
 * @param ?array $checked   Result of the check of this temporary file, if it was just made.
 * @throws Epub_Error When the file is unsupported or cannot be stored.
 */
function store_edition( int $book_id, string $directory, string $temporary, string $digest, string $format, ?array $checked = null ): void {
	$master = $directory . '/' . $digest . '.' . $format;
	if ( is_link( $master ) || ( file_exists( $master ) && ! is_file( $master ) ) ) {
		throw new Epub_Error( 'storage_unavailable' );
	}
	// The name is the digest, so a stored file with other content is damaged. This upload has the
	// right content and takes its place.
	$intact = is_file( $master ) && hash_file( 'sha256', $master ) === $digest;

	$selected = edition( $book_id );
	$current  = ( $selected['digest'] ?? null ) === $digest;
	// The file of the selected edition, in its type. It repairs a damaged copy, also one that an
	// earlier version took with less care. Nothing that was reviewed changes by it.
	$repair = $current && edition_format( $selected ) === $format;

	if ( $intact && $repair ) {
		// Lets a renewed upload supply the pages of a PDF stored while the host still had tools.
		if ( 'pdf' === $format && ! Pdf_Process::available() ) {
			Browser_Pdf::remember( $master );
		}
		return;
	}

	if ( ! $repair ) {
		// What was reviewed is known by its digest, so the same bytes keep the type they came with:
		// the one of the selected edition, also while its file is missing, and that of a stored file.
		$stored = stored_formats( $directory, $digest );
		if ( $current || array_diff( $stored, array( $format ) ) ) {
			// An earlier version could store two types. No upload chooses between them.
			throw new Epub_Error( ! $current && count( $stored ) > 1 ? 'format_ambiguous' : 'format_mismatch' );
		}
		if ( ! $intact ) {
			Storage\require_account_space( (int) filesize( $temporary ) + ( 'pdf' === $format ? Browser_Pdf::bytes_to_keep() : 0 ) );
			check_signature( $temporary, $format );
		}
	}

	noted(
		$book_id,
		array(
			'step'    => 'import',
			'edition' => $digest,
		),
		static function () use ( $book_id, $temporary, $master, $intact, $digest, $format, $checked ): void {
			keep_edition( $book_id, $temporary, $master, $intact, $digest, $format, $checked );
		}
	);
	remove_pending_samples( $directory );
}

/**
 * Inspect a received file, put it in its place and select it. The caller holds the lock.
 *
 * @param int    $book_id   Draft that owns the edition.
 * @param string $temporary Received file.
 * @param string $master    Where the file is kept.
 * @param bool   $intact    Whether a sound copy is there already.
 * @param string $digest    SHA-256 of the file.
 * @param string $format    Publication format.
 * @param ?array $checked   Result of the check of this temporary file, if it was just made.
 * @throws Epub_Error When the file is unsupported or cannot be stored.
 */
function keep_edition( int $book_id, string $temporary, string $master, bool $intact, string $digest, string $format, ?array $checked = null ): void {
	$metadata = $checked ?? edition_inspector( $format )::inspect( $temporary );
	// First, so that a refusal leaves no file behind that nothing names.
	if ( 'pdf' === $format && ! Pdf_Process::available() ) {
		Browser_Pdf::remember( $master, ! $intact );
	}
	// The temporary file may live in the storage root, on the same filesystem.
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
	if ( ! $intact && ! @rename( $temporary, $master ) ) {
		throw new Epub_Error( 'storage_unavailable' );
	}

	save_edition(
		$book_id,
		array(
			'digest'   => $digest,
			'format'   => $format,
			'metadata' => $metadata,
		)
	);
}

/**
 * Replace or set the edition of an existing draft from an upload.
 *
 * @param int   $book_id Draft to update.
 * @param array $upload  One entry of the uploaded files.
 * @throws Epub_Error When the upload cannot be accepted.
 */
function import_uploaded_book( int $book_id, array $upload ): void {
	if ( ! Catalogue\editable_draft( $book_id ) ) {
		throw new Epub_Error( 'forbidden' );
	}

	list( $file, $size, $format ) = checked_upload( $upload );
	edition_inspector( $format );
	// A form that was open before a finding must not get a new file in either.
	$root = Storage\upload_directory();
	if ( null === $root ) {
		throw new Epub_Error( 'storage_unavailable' );
	}

	// Only an account with a limit has to wait for its other uploads.
	$turn = Storage\account_limit( get_current_user_id() ) ? Storage\account_lock( $root ) : null;
	try {
		with_edition_lock(
			$book_id,
			static function ( string $directory ) use ( $book_id, $file, $size, $format ): void {
				list( $temporary, $digest ) = receive_upload( $directory, $file, $size );
				try {
					store_edition( $book_id, $directory, $temporary, $digest, $format );
				} finally {
					if ( is_file( $temporary ) ) {
						wp_delete_file( $temporary );
					}
				}
			}
		);
	} finally {
		if ( null !== $turn ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $turn );
		}
	}
}

/**
 * The current user's oldest draft that matches a meta condition, or zero.
 *
 * @param array $condition One meta query clause.
 */
function find_own_draft( array $condition ): int {
	$ids = get_posts(
		array(
			'post_type'      => Catalogue\BOOK_TYPE,
			'post_status'    => 'draft',
			'author'         => get_current_user_id(),
			'fields'         => 'ids',
			'posts_per_page' => 1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			// Runs once per upload over the author's own drafts.
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array( $condition ),
		)
	);
	return (int) ( $ids[0] ?? 0 );
}

/**
 * A draft whose folder is its own. A number whose folder holds another book's files is passed over.
 *
 * @param string $title Name of the new draft.
 * @throws Epub_Error When no draft could be created.
 */
function new_upload_draft( string $title ): int {
	for ( $attempt = 0; $attempt < 50; $attempt++ ) {
		$book_id = Catalogue\save_draft( 0, $title );
		if ( is_wp_error( $book_id ) ) {
			throw new Epub_Error( 'edition_save_failed' );
		}
		try {
			edition_directory( $book_id, true );
		} catch ( Epub_Error $error ) {
			// Nothing could ever be stored in this draft, so it does not stay behind empty.
			Catalogue\drop_unused_draft( $book_id );
			if ( 'storage_foreign' === $error->getMessage() ) {
				continue;
			}
			throw $error;
		}
		return $book_id;
	}
	throw new Epub_Error( 'storage_foreign' );
}

/**
 * Create the draft from its file, or return the draft an earlier attempt created.
 *
 * A form submission is identified by its token and the file fingerprint, so a
 * resent request never creates a second draft. Without a separate-copy request,
 * a file the author already uploaded also returns the existing draft.
 *
 * @param array  $upload        One entry of the uploaded files.
 * @param string $token         Token of the rendered upload form.
 * @param bool   $separate_copy Whether to ignore earlier uploads of the same file.
 * @return array{int, string} Book ID and 'saved' or 'duplicate'.
 * @throws Epub_Error When the upload cannot be accepted or stored.
 */
function start_book( array $upload, string $token, bool $separate_copy ): array {
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $token ) ) {
		throw new Epub_Error( 'forbidden' );
	}

	list( $file, $size, $format ) = checked_upload( $upload );
	$inspector                    = edition_inspector( $format );
	$root                         = Storage\upload_directory();
	if ( null === $root ) {
		throw new Epub_Error( 'storage_unavailable' );
	}

	// A first upload that was stopped leaves its file here.
	remove_root_leftovers( $root );
	list( $temporary, $digest ) = receive_upload( $root, $file, $size );
	$lock                       = false;
	try {
		// Reject unsupported files before a draft exists.
		$metadata = $inspector::inspect( $temporary );
		$lock     = Storage\account_lock( $root );

		$key     = hash( 'sha256', $token . $digest );
		$status  = 'saved';
		$book_id = find_own_draft(
			array(
				'key'   => UPLOAD_KEY_META,
				'value' => $key,
			)
		);
		if ( ! $book_id && ! $separate_copy ) {
			$book_id = find_own_draft(
				array(
					'key'     => EDITION_META,
					'value'   => $digest,
					'compare' => 'LIKE',
				)
			);
			if ( ! $book_id ) {
				$book_id = find_own_draft(
					array(
						'key'   => UPLOAD_DIGEST_META,
						'value' => $digest,
					)
				);
			}
			$status = $book_id ? 'duplicate' : 'saved';
			// Uploading a file again is taking up the book again.
			if ( $book_id ) {
				Catalogue\restore_book( $book_id );
			}
		}
		if ( ! $book_id ) {
			check_signature( $temporary, $format );
			// Asked before there is a draft, so that a refusal leaves none behind.
			Storage\require_account_space( $size + ( 'pdf' === $format ? Browser_Pdf::bytes_to_keep() : 0 ) );
			$title   = $metadata['title'] ? $metadata['title'] : pathinfo( (string) $upload['name'], PATHINFO_FILENAME );
			$name    = mb_substr( sanitize_text_field( $title ), 0, 200 );
			$book_id = new_upload_draft( '' !== $name ? $name : __( 'Untitled book', 'publileaf' ) );
			add_post_meta( $book_id, UPLOAD_KEY_META, $key, true );
			add_post_meta( $book_id, UPLOAD_DIGEST_META, $digest, true );
		}

		// An existing edition stays selected. An interrupted attempt is completed, and the file of the
		// selected edition repairs a damaged stored copy.
		$selected = edition( $book_id )['digest'] ?? null;
		if ( null === $selected || $digest === $selected ) {
			with_edition_lock(
				$book_id,
				static function ( string $directory ) use ( $book_id, $temporary, $digest, $format, $metadata ): void {
					// Asked again under the lock, so that a draft that has moved on is not switched back.
					$current = edition( $book_id )['digest'] ?? null;
					if ( null === $current || $digest === $current ) {
						store_edition( $book_id, $directory, $temporary, $digest, $format, $metadata );
					}
				}
			);
		}
		if ( null === $selected ) {
			$status = 'saved';
		}
		return array( $book_id, $status );
	} finally {
		if ( false !== $lock ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $lock );
		}
		if ( is_file( $temporary ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			unlink( $temporary );
		}
	}
}

function read_sample( int $book_id, array $record ): array {
	try {
		$path = sample_path( edition_directory( $book_id ), $record );
		if ( ! is_link( $path ) && is_file( $path ) && filesize( $path ) <= SAMPLE_MAX_BYTES ) {
			// A bounded local read of a private file.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data = file_get_contents( $path, false, null, 0, SAMPLE_MAX_BYTES );
			return $data ? clean_sample( json_decode( $data, true ) ) : array();
		}
	} catch ( Epub_Error ) {
		// An unavailable private store exposes no preview.
	}
	return array();
}

/**
 * Bytes of text, name and first words of every section of a text book and the picture of every
 * page of a fixed layout, by position. All are empty if they cannot be read now. Only the screen
 * that offers the sections and its previews use them; the sample checks itself.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $record  Edition record.
 * @return array{sizes: array<int, int>, names: array<int, string>, pictured: int[], excerpts: array<int, string>, pages: array<int, string[]>}
 *         Pass a name to section_name() as 'title'. 'pictured' lists the sections with a picture and
 *         no text, 'pages' gives book path and media type.
 */
function section_outline( int $book_id, array $record ): array {
	$none   = array(
		'sizes'    => array(),
		'names'    => array(),
		'pictured' => array(),
		'excerpts' => array(),
		'pages'    => array(),
	);
	$digest = $record['digest'] ?? '';
	if ( ! in_array( $record['metadata']['profile'] ?? '', array( 'reflowable', 'fixed-layout' ), true ) || 'epub' !== edition_format( $record )
		|| ! preg_match( '/\A[a-f0-9]{64}\z/', (string) $digest ) ) {
		return $none;
	}
	// The key names the file's content, so a stored result cannot go stale.
	$outline = get_transient( 'publileaf_outline_' . $digest );
	// An empty entry stands for a failed read. One without first words is from an earlier version.
	if ( is_array( $outline ) && ( ! $outline || isset( $outline['excerpts'] ) ) ) {
		return $outline + $none;
	}
	try {
		$source = edition_directory( $book_id ) . '/' . $digest . '.epub';
		if ( is_link( $source ) || ! is_file( $source ) ) {
			return $none;
		}
		$outline = Epub_Inspector::outline( $source );
	} catch ( Epub_Error $error ) {
		// The same content would fail again soon. Storage may come back at any moment.
		if ( 'storage_unavailable' !== $error->getMessage() ) {
			set_transient( 'publileaf_outline_' . $digest, array(), 5 * MINUTE_IN_SECONDS );
		}
		return $none;
	}
	set_transient( 'publileaf_outline_' . $digest, $outline, DAY_IN_SECONDS );
	return $outline;
}

/**
 * How many sections or pages a reading sample suggests.
 *
 * @param string $profile Kind of edition.
 * @param int    $count   Sections or pages of the book.
 */
function sample_suggestion( string $profile, int $count ): int {
	if ( $count <= 1 ) {
		return 0;
	}
	$tenth = (int) ceil( $count / 10 );
	if ( 'reflowable' === $profile ) {
		return min( 2, $tenth, $count );
	}
	// A tenth of a short picture book is only its title page: up to three pages, never more than half.
	return min( 12, max( $tenth, min( 3, intdiv( $count, 2 ) ) ), $count );
}

/**
 * The sections or pages a reading sample suggests. A text book starts with its first sections
 * that hold text, as many as a sample may show.
 *
 * @param string $profile  Kind of edition.
 * @param int    $count    Sections or pages of the book.
 * @param int[]  $sizes    Bytes of text of a text book by position, or empty when they are unknown.
 * @param int[]  $pictured Positions of the sections of a text book with a picture and no text.
 * @return int[] Positions in reading order. Empty when no choice of whole sections can be saved.
 */
function suggested_positions( string $profile, int $count, array $sizes, array $pictured = array() ): array {
	if ( $count <= 1 ) {
		return array();
	}
	if ( 'reflowable' !== $profile || ( ! array_sum( $sizes ) && ! $pictured ) ) {
		// A text book without any text or usable picture is offered like pictures.
		$kind = 'reflowable' === $profile && $sizes ? 'fixed-layout' : $profile;
		return range( 1, max( 1, sample_suggestion( $kind, $count ) ) );
	}
	$percent  = max( 0, min( 100, (float) apply_filters( 'publileaf_sample_suggestion_percent', 40 ) ) );
	$budget   = min( max( 0, (int) apply_filters( 'publileaf_sample_suggestion_bytes', 20000 ) ), (int) floor( array_sum( $sizes ) * $percent / 100 ) );
	$chapters = array_filter( $sizes, static fn( int $size ): bool => $size >= SAMPLE_SHORT_SECTION );
	// What the suggestion is counted in. A picture book has far more pages of pictures than
	// chapters: its text is the title, an imprint or an afterword. Where no chapter counts,
	// pages of pictures do, and without any of those every section does.
	$unit = count( $pictured ) <= 2 * count( $chapters ) && array_filter( $chapters, static fn( int $size ): bool => $size <= $budget )
		? 'chapter'
		: ( $pictured ? 'picture' : 'section' );

	$wanted    = sample_suggestion( 'chapter' === $unit ? $profile : 'fixed-layout', $count );
	$reach     = min( SAMPLE_SUGGEST_REACH, max( min( 6, $count - 1 ), intdiv( $count, 2 ) ) );
	$positions = array();
	$bytes     = 0;
	$counted   = 0;
	$extras    = 0;
	foreach ( $sizes as $position => $size ) {
		if ( $position > $reach || $counted >= $wanted || count( $positions ) >= $count ) {
			break;
		}
		$picture = 'chapter' !== $unit && in_array( $position, $pictured, true );
		if ( ( ! $size && ! $picture ) || $bytes + $size > $budget ) {
			continue;
		}
		$counts = match ( $unit ) {
			'chapter' => $size >= SAMPLE_SHORT_SECTION,
			'picture' => $picture,
			default   => true,
		};
		// A title page or a dedication comes along, but does not stand for what is counted.
		if ( ! $counts && $extras >= SAMPLE_SHORT_EXTRAS ) {
			continue;
		}
		$positions[] = $position;
		$bytes      += $size;
		if ( $counts ) {
			++$counted;
		} else {
			++$extras;
		}
	}
	return $positions;
}

/**
 * Read a selection such as "1-4, 7". An empty list means it cannot be used.
 *
 * @param string $selection Numbers and ranges separated by commas.
 * @param int    $count     Sections or pages in the reading order.
 * @return int[]
 */
function parse_positions( string $selection, int $count ): array {
	$positions = array();
	foreach ( explode( ',', str_replace( '–', '-', $selection ) ) as $part ) {
		if ( ! preg_match( '/\A\s*(\d{1,4})(?:\s*-\s*(\d{1,4}))?\s*\z/', $part, $matches ) ) {
			return array();
		}
		$from = (int) $matches[1];
		$to   = (int) ( $matches[2] ?? $from );
		if ( $from < 1 || $to < $from || $to > $count || count( $positions ) + $to - $from + 1 > $count ) {
			return array();
		}
		for ( $position = $from; $position <= $to; $position++ ) {
			if ( in_array( $position, $positions, true ) ) {
				return array();
			}
			$positions[] = $position;
		}
	}
	return $positions;
}

/**
 * Write sample positions in the form parse_positions() reads.
 *
 * @param int[] $positions Selected positions.
 */
function format_positions( array $positions ): string {
	sort( $positions, SORT_NUMERIC );
	$ranges = array();
	foreach ( $positions as $position ) {
		$last = array_key_last( $ranges );
		if ( null !== $last && $ranges[ $last ][1] + 1 === $position ) {
			$ranges[ $last ][1] = $position;
		} else {
			$ranges[] = array( $position, $position );
		}
	}
	return implode( ', ', array_map( static fn( array $range ): string => $range[0] === $range[1] ? (string) $range[0] : $range[0] . '-' . $range[1], $ranges ) );
}

function sample_path( string $directory, array $record ): string {
	$digest = $record['digest'] ?? '';
	if ( ! is_string( $digest ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $digest ) ) {
		throw new Epub_Error( 'edition_missing' );
	}
	return $directory . '/' . $digest . '.sample.json';
}

function generate_sample( int $book_id, string $expected_digest, array $positions ): void {
	if ( ! $positions ) {
		throw new Epub_Error( 'invalid_selection' );
	}

	with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $book_id, $expected_digest, $positions ): void {
			$record = edition( $book_id );
			if ( $expected_digest !== ( $record['digest'] ?? null ) ) {
				throw new Epub_Error( 'edition_changed' );
			}
			$ordered = array_values( $positions );
			sort( $ordered, SORT_NUMERIC );
			if ( 'cbz' === edition_format( $record ) && sample_stage_complete( $directory, $record, sample_generation_digest( $book_id, $ordered, 'cbz' ) ) ) {
				return;
			}

			noted(
				$book_id,
				array(
					'step'      => 'sample',
					'edition'   => $expected_digest,
					'positions' => array_values( $positions ),
				),
				static function () use ( $book_id, $directory, $record, $positions ): void {
					write_sample( $book_id, $directory, $record, $positions );
				}
			);
		}
	);
}

/**
 * Build the sample of the selected file and put it in its place. The caller holds the lock.
 *
 * @param int    $book_id   Draft.
 * @param string $directory Private directory of the draft.
 * @param array  $record    Selected edition.
 * @param int[]  $positions Chosen sections.
 * @throws Epub_Error When the sample cannot be made or stored.
 */
function write_sample( int $book_id, string $directory, array $record, array $positions ): void {
	$expected_digest = $record['digest'];
	$path            = sample_path( $directory, $record );
	$format          = edition_format( $record );
	$source          = $directory . '/' . $expected_digest . '.' . $format;
	if ( is_link( $source ) || ! is_file( $source ) || $expected_digest !== hash_file( 'sha256', $source ) ) {
		throw new Epub_Error( 'edition_integrity_failed' );
	}
	if ( is_link( $path ) ) {
		throw new Epub_Error( 'storage_unavailable' );
	}

	$mark   = sample_mark( $record );
	$sample = edition_inspector( $format )::sample( $source, $positions, $mark );
	$json   = wp_json_encode( $sample, JSON_INVALID_UTF8_SUBSTITUTE );
	if ( ! $json || strlen( $json ) > SAMPLE_MAX_BYTES ) {
		throw new Epub_Error( 'sample_limit' );
	}
	Storage\with_room(
		$path,
		strlen( $json ),
		static function () use ( $directory, $path, $json ): void {
			$temp = Storage\temporary_file( $directory, 'sample-' );
			if ( false === $temp ) {
				throw new Epub_Error( 'sample_save_failed' );
			}

			try {
				if ( dirname( $temp ) !== $directory || strlen( $json ) !== file_put_contents( $temp, $json )
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic replace inside the private folder.
					|| ! Storage\owner_only( $temp ) || ! @rename( $temp, $path ) ) {
					throw new Epub_Error( 'sample_save_failed' );
				}
			} finally {
				if ( is_file( $temp ) ) {
					wp_delete_file( $temp );
				}
			}
		}
	);
	// The sample lives in a file, so no saved value moves the book's time.
	Catalogue\mark_edited( $book_id );
}

/**
 * Enumerate only immutable publication masters owned by this draft.
 */
function edition_history( int $book_id ): array {
	return array_map( static fn( array $entry ): int => $entry['modified'], edition_inventory( $book_id ) );
}

/**
 * List private file fingerprints, formats and import times without paths.
 */
function edition_inventory( int $book_id ): array {
	if ( ! Catalogue\editable_draft( $book_id ) ) {
		return array();
	}

	$entries = array();
	try {
		$directory = new \FilesystemIterator( edition_directory( $book_id ) );
		foreach ( $directory as $file ) {
			if ( ! $file->isLink() && $file->isFile() && preg_match( '/\A([a-f0-9]{64})\.(epub|cbz|pdf)\z/', $file->getFilename(), $matches ) ) {
				$entries[ $matches[1] ] = array(
					'format'   => $matches[2],
					'modified' => $file->getMTime(),
				);
			}
		}
	} catch ( \RuntimeException ) {
		// If storage is unavailable, the history cannot be selected.
		return array();
	}

	uasort( $entries, static fn( array $first, array $second ): int => $second['modified'] <=> $first['modified'] );
	return $entries;
}

function restore_previous_edition( int $book_id, string $expected_current, string $digest ): void {
	if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $digest ) || $digest === $expected_current ) {
		throw new Epub_Error( 'edition_missing' );
	}

	with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $book_id, $expected_current, $digest ): void {
			if ( $expected_current !== ( edition( $book_id )['digest'] ?? null ) ) {
				throw new Epub_Error( 'edition_changed' );
			}

			$formats = stored_formats( $directory, $digest );
			// Stored under two types, nobody can tell which of them was reviewed.
			if ( count( $formats ) > 1 ) {
				throw new Epub_Error( 'format_ambiguous' );
			}
			$format = $formats[0] ?? 'epub';
			$master = $directory . '/' . $digest . '.' . $format;
			if ( is_link( $master ) || ! is_file( $master ) || ! is_readable( $master ) ) {
				throw new Epub_Error( 'edition_missing' );
			}
			if ( $digest !== @hash_file( 'sha256', $master ) ) {
				throw new Epub_Error( 'edition_integrity_failed' );
			}

			// Kept earlier, so read with the rules it was taken in with.
			$metadata = edition_inspector( $format )::inspect( $master, Book_Archive::MAX_ARCHIVE_BYTES, true );
			save_edition(
				$book_id,
				array(
					'digest'   => $digest,
					'format'   => $format,
					'metadata' => $metadata,
				)
			);
			// An older note would now speak of a file that is not the selected one.
			delete_post_meta( $book_id, JOB_META );
		}
	);
}
