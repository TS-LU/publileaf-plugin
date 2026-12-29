<?php
/**
 * Draft-only selection of a previously imported publication.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

function render_edition_history( int $book_id, string $current_digest ): void {
	$history = Import\edition_history( $book_id );
	unset( $history[ $current_digest ] );

	if ( ! $history ) {
		return;
	}
	?>
	<h3><?php esc_html_e( 'Previous book editions', 'publileaf' ); ?></h3>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_restore_edition">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<input type="hidden" name="current_digest" value="<?php echo esc_attr( $current_digest ); ?>">
		<?php wp_nonce_field( 'publileaf_restore_edition_' . $book_id ); ?>
		<p><label for="publileaf-previous-edition"><?php esc_html_e( 'Choose a previous private edition', 'publileaf' ); ?></label>
			<select id="publileaf-previous-edition" name="restore_digest" required>
				<option value=""><?php esc_html_e( 'Select edition', 'publileaf' ); ?></option>
				<?php foreach ( $history as $digest => $imported ) : ?>
					<option value="<?php echo esc_attr( $digest ); ?>">
						<?php
						/* translators: %1$s: Import date and time. %2$s: Short file fingerprint. */
						printf( esc_html__( '%1$s · %2$s', 'publileaf' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $imported ) ), esc_html( substr( $digest, 0, 12 ) ) );
						?>
					</option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php submit_button( __( 'Select edition for this draft', 'publileaf' ), 'secondary' ); ?>
	</form>
	<?php
}

function restore_edition(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_restore_edition_' . $book_id );

	$status = 'edition_restored';
	try {
		$current = \PubliLeaf\request_string( INPUT_POST, 'current_digest', 'sanitize_text_field' );
		$digest  = \PubliLeaf\request_string( INPUT_POST, 'restore_digest', 'sanitize_text_field' );
		Import\restore_previous_edition( $book_id, is_string( $current ) ? $current : '', is_string( $digest ) ? $digest : '' );
	} catch ( Import\Epub_Error $error ) {
		$status = $error->getMessage();
		// Also takes away what an earlier refusal said about another file.
		remember_rejection( $error );
	}
	wp_safe_redirect(
		library_url(
			array(
				'book'        => $book_id,
				'epub_status' => $status,
			)
		),
		303
	);
	exit;
}
