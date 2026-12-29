<?php
/**
 * Explicit administrator approval of a private excerpt snapshot.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

function render_sample_publication( int $book_id, array $edition, array $sample ): void {
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		return;
	}

	$approval = get_post_meta( $book_id, Catalogue\PUBLIC_SAMPLE_META, true );
	if ( ! $sample && ! $approval ) {
		return;
	}

	$revision = $sample ? hash( 'sha256', Catalogue\sample_snapshot( $sample ) ) : '';
	$status   = \PubliLeaf\request_string( INPUT_GET, 'sample_publication', 'sanitize_text_field' );
	?>
	<h2><?php esc_html_e( 'Public reading sample', 'publileaf' ); ?></h2>
	<?php if ( 'approved' === $status || 'withdrawn' === $status ) : ?>
		<div class="notice notice-success"><p><?php echo 'approved' === $status ? esc_html__( 'Reading sample approved.', 'publileaf' ) : esc_html__( 'Reading sample withdrawn.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'busy' === $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'This book is being processed right now. Wait a moment and try again.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'failed' === $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'The sample could not be updated. Review the current private sample and try again.', 'publileaf' ); ?></p></div>
	<?php endif; ?>

	<?php if ( $approval ) : ?>
		<p><code><?php echo esc_html( '[publileaf_sample id="' . $book_id . '"]' ); ?></code></p>
		<?php if ( Catalogue\approved_sample( $book_id ) ) : ?>
			<p><a href="<?php echo esc_url( Catalogue\reader_url( $book_id ) ); ?>"><?php esc_html_e( 'Open the public sample', 'publileaf' ); ?></a></p>
		<?php endif; ?>
		<?php if ( $revision !== $approval['revision'] || ( $edition['digest'] ?? '' ) !== $approval['edition'] ) : ?>
			<p><?php esc_html_e( 'The public sample differs from the current private preview.', 'publileaf' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_publish_sample">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<input type="hidden" name="sample_edition" value="<?php echo esc_attr( $edition['digest'] ?? '' ); ?>">
		<input type="hidden" name="sample_revision" value="<?php echo esc_attr( $revision ); ?>">
		<?php wp_nonce_field( 'publileaf_publish_sample_' . $book_id ); ?>
		<?php if ( $sample ) : ?>
			<p><?php esc_html_e( 'Approval publishes the exact excerpt shown in the private preview above.', 'publileaf' ); ?></p>
			<button class="button button-primary" name="sample_operation" value="approve"><?php esc_html_e( 'Approve public sample', 'publileaf' ); ?></button>
		<?php endif; ?>
		<?php if ( $approval ) : ?>
			<button class="button" name="sample_operation" value="withdraw"><?php esc_html_e( 'Withdraw public sample', 'publileaf' ); ?></button>
		<?php endif; ?>
	</form>
	<?php
}

function save_public_sample(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_publish_sample_' . $book_id );

	$status = 'failed';
	try {
		$operation = \PubliLeaf\request_string( INPUT_POST, 'sample_operation', 'sanitize_text_field' );
		if ( 'approve' === $operation ) {
			$edition  = \PubliLeaf\request_string( INPUT_POST, 'sample_edition', 'sanitize_text_field' );
			$revision = \PubliLeaf\request_string( INPUT_POST, 'sample_revision', 'sanitize_text_field' );
			Catalogue\approve_sample( $book_id, is_string( $edition ) ? $edition : '', is_string( $revision ) ? $revision : '' );
			$status = 'approved';
		} elseif ( 'withdraw' === $operation ) {
			withdraw_public_part( $book_id, 'sample' );
			$status = 'withdrawn';
		}
	} catch ( Import\Epub_Error $error ) {
		// Keep storage details out of the admin redirect.
		$status = 'upload_busy' === $error->getMessage() ? 'busy' : 'failed';
	}

	$args = array(
		'book'               => $book_id,
		'sample_publication' => $status,
	);
	wp_safe_redirect( library_url( $args ), 303 );
	exit;
}
