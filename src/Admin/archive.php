<?php
/**
 * Put a book that is not public away, and bring it back.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Archive or restore one book for the library list.
 */
function handle_archive_book(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	$book_id = is_int( $book_id ) ? $book_id : 0;
	check_admin_referer( 'publileaf_archive_' . $book_id, 'archive_nonce' );
	if ( ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above.
	if ( isset( $_POST['restore'] ) ) {
		Catalogue\restore_book( $book_id );
		$result = array( 'restored' => $book_id );
	} else {
		$refused = Catalogue\archive_book( $book_id );
		$result  = '' === $refused ? array( 'archived' => $book_id ) : array( 'archive_failed' => $refused );
	}
	// Back to the view and search the button was on.
	$show = isset( $_POST['show'] ) ? sanitize_key( wp_unslash( $_POST['show'] ) ) : '';
	$find = isset( $_POST['find'] ) ? sanitize_text_field( wp_unslash( $_POST['find'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	if ( '' !== $show ) {
		$result['show'] = $show;
	}
	if ( '' !== $find ) {
		$result['find'] = rawurlencode( $find );
	}
	wp_safe_redirect( library_url( $result ) );
	exit;
}

/**
 * The button that archives or restores a book.
 *
 * @param int    $book_id Book.
 * @param string $title   Title of the book, for screen readers.
 * @param bool   $restore Whether the button brings the book back.
 * @param string $label   Visible words.
 */
function render_archive_button( int $book_id, string $title, bool $restore, string $label ): void {
	?>
	<form class="publileaf-archive" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_archive_book">
		<input type="hidden" name="book_id" value="<?php echo (int) $book_id; ?>">
		<?php if ( $restore ) : ?>
			<input type="hidden" name="restore" value="1">
		<?php endif; ?>
		<input type="hidden" name="show" value="<?php echo esc_attr( requested_book_filter() ); ?>">
		<input type="hidden" name="find" value="<?php echo esc_attr( requested_book_search() ); ?>">
		<input type="hidden" name="archive_nonce" value="<?php echo esc_attr( wp_create_nonce( 'publileaf_archive_' . $book_id ) ); ?>">
		<button type="submit" class="button-link"><?php echo esc_html( $label ); ?><span class="screen-reader-text">: <?php echo esc_html( $title ); ?></span></button>
	</form>
	<?php
}

/**
 * Say what archiving did, with the way back.
 */
function render_archive_notice(): void {
	// These arguments only choose a message; the book is checked before it is named.
	$archived = filter_input( INPUT_GET, 'archived', FILTER_VALIDATE_INT );
	$restored = filter_input( INPUT_GET, 'restored', FILTER_VALIDATE_INT );
	$refused  = (string) \PubliLeaf\request_string( INPUT_GET, 'archive_failed', 'sanitize_text_field' );
	$reasons  = array(
		'public'  => __( 'A book that readers can see cannot be archived. Take it offline first.', 'publileaf' ),
		'on_sale' => __( 'This book is still on sale in the shop and cannot be archived. Take it off sale first.', 'publileaf' ),
	);
	if ( isset( $reasons[ $refused ] ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $reasons[ $refused ] ) . '</p></div>';
	}
	$book = $archived ? Catalogue\editable_draft( $archived ) : ( $restored ? Catalogue\editable_draft( $restored ) : null );
	// An old address must not report what is no longer so.
	if ( ! $book || metadata_exists( 'post', $book->ID, Catalogue\ARCHIVED_META ) !== (bool) $archived ) {
		return;
	}
	// The same name as in the list, which may differ from the name of the draft.
	$title = Assistant\book_summary( $book )['title'];
	?>
	<div class="notice notice-success">
		<p>
			<?php
			echo esc_html(
				$archived
					/* translators: %s: Book title. */
					? sprintf( __( '“%s” is archived. Nothing was deleted.', 'publileaf' ), $title )
					/* translators: %s: Book title. */
					: sprintf( __( '“%s” is back in your books.', 'publileaf' ), $title )
			);
			?>
		</p>
		<?php
		if ( $archived ) {
			render_archive_button( $book->ID, $title, true, __( 'Undo', 'publileaf' ) );
		}
		?>
	</div>
	<?php
}
