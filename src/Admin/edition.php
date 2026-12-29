<?php
/**
 * Private publication import and metadata review for book editors.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

function render_edition( int $book_id ): void {
	wp_raise_memory_limit( 'admin' );
	$record   = Import\edition( $book_id );
	$metadata = $record['metadata'] ?? array();
	$format   = Import\edition_format( $record );

	// These query arguments only affect presentation.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$status = isset( $_GET['epub_status'] ) && is_string( $_GET['epub_status'] ) ? sanitize_key( wp_unslash( $_GET['epub_status'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$missed = $record ? Import\export_missed( $book_id, $record ) : null;
	$reason = (string) ( $missed['error'] ?? '' );
	// A reason is told once: by the address the export led to, or here if that never arrived.
	if ( '' !== $reason ) {
		// Only this note: a later export may have written its own meanwhile.
		delete_post_meta( $book_id, Import\EXPORT_NOTE_META, $missed );
	}
	// Only say that nothing changed where that is certain.
	$kept = $record && ! in_array( $status, array( 'edition_missing', 'edition_integrity_failed', 'edition_changed', 'sample_changed', 'upload_busy' ), true );
	?>
	<h2><?php esc_html_e( 'Book edition', 'publileaf' ); ?></h2>
	<?php if ( $missed && '' === $reason ) : ?>
		<div class="notice notice-warning publileaf-export-missed"><p><?php esc_html_e( 'The last watermarked copy did not arrive completely. Your draft is unchanged. If the download was not cancelled, the server probably stopped too early: ask your hosting provider to allow at least 5 minutes for a request.', 'publileaf' ); ?></p></div>
	<?php elseif ( '' !== $reason && $reason !== $status ) : ?>
		<div class="notice notice-warning publileaf-export-missed"><p><?php echo esc_html( __( 'The last watermarked copy was not made.', 'publileaf' ) . ' ' . import_error_message( $reason ) ); ?></p></div>
	<?php endif; ?>
	<?php if ( 'saved' === $status ) : ?>
		<div class="notice notice-success"><p><?php esc_html_e( 'Book file saved privately.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'edition_restored' === $status ) : ?>
		<div class="notice notice-success"><p><?php esc_html_e( 'Previous edition selected for this draft.', 'publileaf' ); ?></p></div>
	<?php elseif ( $status && ! in_array( $status, array( 'sample_saved', 'duplicate' ), true ) ) : ?>
		<div class="notice notice-error" role="alert"><p><?php echo esc_html( import_error_message( $status ) . ( $kept ? ' ' . __( 'Your earlier file and previews are unchanged.', 'publileaf' ) : '' ) ); ?></p></div>
	<?php endif; ?>
	<?php $job = Import\interrupted_job( $book_id ); ?>
	<?php if ( $job ) : ?>
		<div class="notice notice-warning" role="status"><p>
			<?php echo esc_html( Import\interrupted_message( $job ) ); ?>
			<a href="<?php echo esc_url( add_query_arg( 'publileaf_view', 'easy', wizard_url( $book_id, 'resume' ) ) ); ?>"><?php esc_html_e( 'Continue with the publishing assistant', 'publileaf' ); ?></a>
		</p></div>
	<?php endif; ?>
	<?php render_edition_metadata( $metadata, $format ); ?>
	<?php if ( null === Storage\verified_directory() ) : ?>
		<?php render_storage_blocked(); ?>
		<?php render_sample_publication( $book_id, $record, array() ); ?>
		<?php return; ?>
	<?php endif; ?>
	<?php
	// The address repeats both fields: a request that is too large arrives without them.
	$upload_address = add_query_arg(
		array(
			'action'  => 'publileaf_import_epub',
			'book_id' => $book_id,
		),
		admin_url( 'admin-post.php' )
	);
	?>
	<?php if ( null === Storage\upload_directory() ) : ?>
		<?php render_storage_blocked(); ?>
	<?php else : ?>
		<?php render_unchecked_note( 'notice notice-warning inline' ); ?>
	<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $upload_address ); ?>"<?php pdf_form_attributes( 'upload' ); ?>>
		<input type="hidden" name="action" value="publileaf_import_epub">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<?php wp_nonce_field( 'publileaf_import_epub_' . $book_id ); ?>
		<?php render_file_field(); ?>
		<?php submit_button( $record ? __( 'Save replacement edition', 'publileaf' ) : __( 'Import book file', 'publileaf' ) ); ?>
	</form>
	<?php endif; ?>
	<?php
	if ( $metadata ) {
		render_edition_history( $book_id, $record['digest'] );
		if ( in_array( $metadata['profile'], array( 'fixed-layout', 'comic-archive' ), true ) ) {
			render_watermarked_export( $book_id, $record['digest'], Import\edition_format( $record ) );
		}
		$sample = Import\read_sample( $book_id, $record );
		render_sample( $book_id, $record, $sample, 'sample_saved' === $status );
		render_sample_publication( $book_id, $record, $sample );
	}
}

/**
 * Print the publication file input of the advanced editor.
 */
function render_file_field(): void {
	$files = Assistant\accepted_files();
	?>
	<p><label for="publileaf-epub"><?php esc_html_e( 'Select an EPUB, CBZ or PDF file', 'publileaf' ); ?></label></p>
	<p><input type="file" id="publileaf-epub" name="epub" accept="<?php echo esc_attr( '.' . implode( ',.', $files['extensions'] ) ); ?>" required></p>
	<?php pdf_form_status(); ?>
	<p>
		<?php
		/* translators: %s: Maximum book file size. */
		printf( esc_html__( 'Maximum file size: %s.', 'publileaf' ), esc_html( size_format( $files['max_bytes'] ) ) );
		?>
	</p>
	<?php
}

function render_edition_metadata( array $metadata, string $format ): void {
	$missing = __( 'Not supplied', 'publileaf' );
	// The file names its language by a code such as de-DE. Show the name where PubliLeaf knows it.
	$code     = (string) ( $metadata['language'] ?? '' );
	$language = Catalogue\book_languages()[ strtolower( (string) preg_split( '/[-_]/', $code )[0] ) ] ?? ( '' === $code ? $missing : $code );
	?>
	<?php if ( $metadata ) : ?>
		<dl>
			<dt><?php esc_html_e( 'Title from file', 'publileaf' ); ?></dt>
			<dd><?php echo esc_html( $metadata['title'] ?? $missing ); ?></dd>
			<dt><?php esc_html_e( 'Authors', 'publileaf' ); ?></dt>
			<dd><?php echo esc_html( $metadata['authors'] ? implode( ', ', $metadata['authors'] ) : $missing ); ?></dd>
			<dt><?php esc_html_e( 'Language', 'publileaf' ); ?></dt>
			<dd><?php echo esc_html( $language ); ?></dd>
			<dt><?php esc_html_e( 'Layout', 'publileaf' ); ?></dt>
			<dd>
				<?php
				echo esc_html( match ( $metadata['profile'] ) {
					'comic-archive' => __( 'Comic archive (CBZ)', 'publileaf' ),
					'page-document' => __( 'Page document (PDF)', 'publileaf' ),
					'fixed-layout' => __( 'Fixed layout', 'publileaf' ),
					default => __( 'Reflowable text', 'publileaf' ),
				} );
				?>
			</dd>
			<dt><?php esc_html_e( 'Cover', 'publileaf' ); ?></dt>
			<dd><?php echo esc_html( match ( $format ) {
				'cbz' => __( 'First comic page', 'publileaf' ),
				'pdf' => __( 'First PDF page suggested', 'publileaf' ),
				default => $metadata['cover'] ? __( 'Declared in the EPUB', 'publileaf' ) : $missing,
			} ); ?></dd>
		</dl>
	<?php endif; ?>
	<?php
}

function import_epub(): never {
	$dropped = Import\request_too_large();
	$book_id = filter_input( $dropped ? INPUT_GET : INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	if ( $dropped ) {
		// Without fields there is no nonce and nothing to save, only something to explain.
		$back = array(
			'book'        => $book_id,
			'epub_status' => 'too_large',
		);
		wp_safe_redirect( library_url( $back ), 303 );
		exit;
	}
	check_admin_referer( 'publileaf_import_epub_' . $book_id );

	$status = 'saved';
	try {
		// The importer validates the HTTP upload and ZIP structure.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$upload = isset( $_FILES['epub'] ) && is_array( $_FILES['epub'] ) ? $_FILES['epub'] : array();
		Import\import_uploaded_book( $book_id, $upload );
	} catch ( Import\Epub_Error $error ) {
		remember_rejection( $error );
		$status = $error->getMessage();
	}
	$args = array(
		'book'        => $book_id,
		'epub_status' => $status,
	);
	wp_safe_redirect( library_url( $args ), 303 );
	exit;
}

function render_sample( int $book_id, array $record, array $sample, bool $saved ): void {
	$count     = count( $record['metadata']['spine'] );
	$suggested = array();
	if ( ! $sample && $count > 1 ) {
		$outline   = Import\section_outline( $book_id, $record );
		$suggested = Import\suggested_positions( (string) ( $record['metadata']['profile'] ?? '' ), $count, $outline['sizes'], $outline['pictured'] );
	}
	$selection = Import\format_positions( $sample ? array_keys( $sample ) : $suggested );
	?>
	<h2><?php esc_html_e( 'Private reading sample', 'publileaf' ); ?></h2>
	<?php if ( $saved && $sample ) : ?>
		<div class="notice notice-success"><p><?php esc_html_e( 'Reading sample saved privately.', 'publileaf' ); ?></p></div>
	<?php endif; ?>
	<?php render_sample_preview( $sample, Catalogue\language_tag( $record['metadata']['language'] ?? '' ) ); ?>
	<?php if ( 'pdf' === Import\edition_format( $record ) ) : ?>
		<p><?php esc_html_e( 'PDF samples show images of the selected pages. The image descriptions identify the page numbers.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<?php if ( $count < 1 ) : ?>
		<p><?php echo esc_html( 'reflowable' === ( $record['metadata']['profile'] ?? '' ) ? __( 'This edition has no sections available for a sample.', 'publileaf' ) : __( 'This edition has no pages available for a sample.', 'publileaf' ) ); ?></p>
		<?php return; ?>
	<?php endif; ?>
	<p>
		<?php
		/* translators: %d: Number of sections or pages in the edition. */
		printf( esc_html__( 'This edition contains %d sections or pages in reading order. You may select the whole book.', 'publileaf' ), (int) $count );
		?>
	</p>
	<?php $pdf = 'pdf' === Import\edition_format( $record ); ?>
	<?php
	// The address repeats both fields: a request that is too large arrives without them.
	$sample_address = add_query_arg(
		array(
			'action'  => 'publileaf_make_sample',
			'book_id' => $book_id,
		),
		admin_url( 'admin-post.php' )
	);
	?>
	<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $sample_address ); ?>"<?php $pdf && pdf_form_attributes( 'sample', $record['digest'], $book_id ); ?><?php 'cbz' === Import\edition_format( $record ) && sample_stage_attributes( $book_id ); ?>>
		<input type="hidden" name="action" value="publileaf_make_sample">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<input type="hidden" name="edition" value="<?php echo esc_attr( $record['digest'] ); ?>">
		<?php wp_nonce_field( 'publileaf_make_sample_' . $book_id ); ?>
		<p><label for="publileaf-units"><?php esc_html_e( 'Sections or pages to include', 'publileaf' ); ?></label>
			<input id="publileaf-units" name="units" maxlength="50000" class="regular-text" aria-describedby="publileaf-units-help" value="<?php echo esc_attr( $selection ); ?>" required></p>
		<p class="description" id="publileaf-units-help"><?php esc_html_e( 'Use numbers and ranges separated by commas, for example 1-4, 7.', 'publileaf' ); ?></p>
		<?php $pdf && pdf_form_status(); ?>
		<?php submit_button( __( 'Save private sample', 'publileaf' ) ); ?>
	</form>
	<?php
}

function render_sample_preview( array $sample, string $language = '' ): void {
	?>
	<?php foreach ( $sample as $position => $unit ) : ?>
		<section>
			<h3>
				<?php
				/* translators: %d: Position in reading order. */
				$heading = isset( $unit['jpeg'] ) ? __( 'Reading sample · page %d', 'publileaf' ) : __( 'Reading sample · section %d', 'publileaf' );
				echo esc_html( sprintf( $heading, (int) $position ) );
				?>
			</h3>
			<?php if ( Import\has_book_name( $unit ) ) : ?>
				<?php // Becomes public with the sample, so the author sees it too. ?>
				<p<?php echo '' !== $language ? ' lang="' . esc_attr( $language ) . '"' : ''; ?> dir="auto"><strong><?php echo esc_html( Import\section_name( $unit, (int) $position ) ); ?></strong></p>
			<?php endif; ?>
			<?php if ( isset( $unit['jpeg'] ) ) : ?>
				<img style="max-width:100%;height:auto" src="data:image/jpeg;base64,<?php echo esc_attr( $unit['jpeg'] ); ?>" alt="<?php echo esc_attr( Import\sample_image_alt( $unit, (int) $position ) ); ?>">
				<?php if ( ! isset( $unit['page_type'] ) && '' !== ( $unit['alt'] ?? '' ) ) : ?>
					<?php /* translators: %s: Text alternative of a picture. */ ?>
					<p class="description"><?php printf( esc_html__( 'Image description: %s', 'publileaf' ), esc_html( $unit['alt'] ) ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<?php echo Import\sample_text_markup( $unit, static fn( int $number, array $picture ): string => sprintf( '<img style="max-width:100%%;height:auto" src="data:image/jpeg;base64,%s" alt="%s">', esc_attr( $picture['jpeg'] ), esc_attr( $picture['alt'] ) ) . Import\picture_description( $picture['alt'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Cleaned there. ?>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
	<?php
}

function make_sample(): never {
	$dropped = Import\request_too_large();
	$book_id = filter_input( $dropped ? INPUT_GET : INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	if ( $dropped ) {
		// Without fields there is no nonce and nothing to save, only something to explain.
		$back = array(
			'book'        => $book_id,
			'epub_status' => 'pages_too_large',
		);
		wp_safe_redirect( library_url( $back ), 303 );
		exit;
	}
	check_admin_referer( 'publileaf_make_sample_' . $book_id );

	$status = 'sample_saved';
	$digest = isset( $_POST['edition'] ) && is_string( $_POST['edition'] ) ? sanitize_text_field( wp_unslash( $_POST['edition'] ) ) : '';
	$units  = \PubliLeaf\request_string( INPUT_POST, 'units', 'sanitize_text_field' );
	try {
		$count = count( Import\edition( $book_id )['metadata']['spine'] ?? array() );
		Import\generate_sample( $book_id, $digest, Import\parse_positions( is_string( $units ) ? $units : '', $count ) );
	} catch ( Import\Epub_Error $error ) {
		$status = $error->getMessage();
		if ( 'time_limit' === $status && 'cbz' === Import\edition_format( Import\edition( $book_id ) ) ) {
			$status = 'sample_time_limit';
		}
	}
	$args = array(
		'book'        => $book_id,
		'epub_status' => $status,
	);
	wp_safe_redirect( library_url( $args ), 303 );
	exit;
}

function render_watermarked_export( int $book_id, string $digest, string $format ): void {
	?>
	<h3><?php echo 'cbz' === $format ? esc_html__( 'Watermarked CBZ copy', 'publileaf' ) : esc_html__( 'Watermarked EPUB copy', 'publileaf' ); ?></h3>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_export_watermarked">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<input type="hidden" name="export_edition" value="<?php echo esc_attr( $digest ); ?>">
		<?php wp_nonce_field( 'publileaf_export_watermarked_' . $book_id ); ?>
		<p><?php esc_html_e( 'Download a private copy with a translucent diagonal mark on every image. The original stays in your draft.', 'publileaf' ); ?></p>
		<p><label for="publileaf-watermark"><?php esc_html_e( 'Watermark text', 'publileaf' ); ?></label>
			<input id="publileaf-watermark" name="watermark" class="regular-text" maxlength="60" required></p>
		<p class="description"><?php esc_html_e( 'Making the copy can take several minutes. Keep this page open until the download starts.', 'publileaf' ); ?></p>
		<?php submit_button( 'cbz' === $format ? __( 'Download watermarked CBZ', 'publileaf' ) : __( 'Download watermarked EPUB', 'publileaf' ), 'secondary' ); ?>
	</form>
	<?php
}

function export_watermarked_edition(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_export_watermarked_' . $book_id );

	// Complete private temporary-file cleanup if the browser cancels the download.
	if ( function_exists( 'ignore_user_abort' ) ) {
		ignore_user_abort( true );
	}
	// Re-encoding every page of a large book takes longer than PHP's usual 30 seconds.
	$limit   = (int) apply_filters( 'publileaf_export_time_limit', 300 );
	$allowed = (int) ini_get( 'max_execution_time' );
	// Zero means no limit; a host that already allows more keeps its own.
	if ( function_exists( 'set_time_limit' ) && $allowed > 0 && ( 0 === $limit || $allowed < $limit ) ) {
		set_time_limit( $limit ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
	}
	$edition = \PubliLeaf\request_string( INPUT_POST, 'export_edition', 'sanitize_text_field' );
	$edition = is_string( $edition ) ? $edition : '';
	$mark    = \PubliLeaf\request_string( INPUT_POST, 'watermark', 'sanitize_text_field' );
	$format  = Import\edition_format( Import\edition( $book_id ) );
	// Stays on the book if the server ends this request before the copy is sent.
	$export  = null;
	$started = static function ( string $directory ) use ( $book_id, $edition, &$export ): void {
		$export = Import\note_export( $book_id, $directory, $edition );
	};
	try {
		$file = Import\watermarked_export( $book_id, $edition, is_string( $mark ) ? $mark : '', $format, $started );
	} catch ( Import\Epub_Error $error ) {
		Import\fail_export( $book_id, $export, $error->getMessage() );
		wp_safe_redirect(
			library_url(
				array(
					'book'        => $book_id,
					'epub_status' => $error->getMessage(),
				)
			),
			303
		);
		exit;
	}

	nocache_headers();
	header( 'Content-Type: ' . ( 'cbz' === $format ? 'application/vnd.comicbook+zip' : 'application/epub+zip' ) );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: attachment; filename="publileaf-watermarked-' . $book_id . '.' . $format . '"' );
	header( 'Content-Length: ' . filesize( $file ) );
	// An output buffer would hold the whole copy in memory.
	for ( $level = ob_get_level(); $level > 0; --$level ) {
		ob_end_clean();
	}
	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a download without loading it into memory.
		readfile( $file );
	} finally {
		wp_delete_file( $file );
	}
	// A web server or browser that has given up shows when the rest is written.
	flush();
	if ( ! connection_aborted() ) {
		Import\settle_export( $book_id, $export );
	}
	exit;
}
