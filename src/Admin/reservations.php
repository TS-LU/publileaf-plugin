<?php
/**
 * The choice to let readers ask for a message about a book.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Reservations;

defined( 'ABSPATH' ) || exit;

/**
 * Print the section of the book editor and of the screen with the notifications.
 *
 * @param int  $book_id Book.
 * @param bool $listed  Whether it is shown on that screen.
 */
function render_reservation_settings( int $book_id, bool $listed = false ): void {
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		return;
	}
	$settings = Reservations\settings( $book_id );
	$status   = (string) \PubliLeaf\request_string( INPUT_GET, 'reservation_status', 'sanitize_text_field' );
	$messages = array(
		'saved'        => __( 'Saved.', 'publileaf' ),
		'preorder_day' => __( 'Nothing was saved. This book is offered for preorder, so it needs a day. Enter one, or take no more preorders first.', 'publileaf' ),
		'invalid_day'  => __( 'Nothing was saved. Enter the day the book comes out, or leave the field empty.', 'publileaf' ),
		'failed'       => __( 'Saving did not work. Try again. If it happens again, tell the person who manages this website that PubliLeaf could not create its table.', 'publileaf' ),
	);
	?>
	<h2 id="publileaf-reservations"><?php esc_html_e( 'Message when the book is out', 'publileaf' ); ?></h2>
	<?php if ( isset( $messages[ $status ] ) ) : ?>
		<div class="notice notice-<?php echo 'saved' === $status ? 'success' : 'error'; ?>"><p><?php echo esc_html( $messages[ $status ] ); ?></p></div>
	<?php endif; ?>
	<p><?php esc_html_e( 'Readers can leave their email address on the book page. You decide later when the message is sent. The book needs no file for this, only an approved catalogue entry.', 'publileaf' ); ?></p>
	<?php if ( $settings['offered'] && ! Catalogue\public_listing( $book_id ) ) : ?>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'Readers do not see the form yet, because the catalogue entry is not approved.', 'publileaf' ); ?></p></div>
	<?php elseif ( $settings['offered'] && ! Reservations\open( $book_id ) ) : ?>
		<div class="notice notice-info inline"><p><?php esc_html_e( 'The form is hidden, because the book can be bought.', 'publileaf' ); ?></p></div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_save_reservations">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<input type="hidden" name="listed" value="<?php echo $listed ? '1' : ''; ?>">
		<?php wp_nonce_field( 'publileaf_save_reservations_' . $book_id ); ?>
		<p><label><input type="checkbox" name="reservations_offered" value="1"<?php checked( $settings['offered'] ); ?>> <?php esc_html_e( 'Offer “Notify me” on the book page', 'publileaf' ); ?></label></p>
		<p><label for="publileaf-release-day"><?php esc_html_e( 'Day the book comes out (optional)', 'publileaf' ); ?></label></p>
		<p><input id="publileaf-release-day" type="date" name="reservations_release" value="<?php echo esc_attr( $settings['release'] ); ?>"></p>
		<?php submit_button( __( 'Save', 'publileaf' ), 'secondary' ); ?>
	</form>
	<?php if ( ! $listed && Reservations\in_use() ) : ?>
		<p><a href="<?php echo esc_url( reservation_url( array( 'book' => $book_id ) ) ); ?>"><?php esc_html_e( 'See who is waiting and send the message', 'publileaf' ); ?></a></p>
	<?php endif; ?>
	<?php
}

/**
 * Save that section.
 */
function save_reservation_settings(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_save_reservations_' . $book_id );
	$offered = \PubliLeaf\request_string( INPUT_POST, 'reservations_offered', 'sanitize_text_field' );
	$status  = Reservations\save_settings( $book_id, '1' === $offered, (string) \PubliLeaf\request_string( INPUT_POST, 'reservations_release', 'sanitize_text_field' ) );
	$back    = array(
		'book'               => $book_id,
		'reservation_status' => '' === $status ? 'saved' : $status,
	);
	wp_safe_redirect( ( '1' === \PubliLeaf\request_string( INPUT_POST, 'listed', 'sanitize_text_field' ) ? reservation_url( $back ) : library_url( $back ) ) . '#publileaf-reservations', 303 );
	exit;
}

/**
 * Let the owner use the wording of their own legal advice, under Settings, General.
 */
function register_reservation_consent(): void {
	register_setting(
		'general',
		Reservations\CONSENT_OPTION,
		array(
			'type'              => 'string',
			'sanitize_callback' => static fn( $value ): string => mb_substr( sanitize_textarea_field( is_string( $value ) ? $value : '' ), 0, 2000 ),
			'default'           => '',
		)
	);
	if ( ! Reservations\in_use() ) {
		return;
	}
	add_settings_field(
		Reservations\CONSENT_OPTION,
		__( 'PubliLeaf: text below “Notify me”', 'publileaf' ),
		static function (): void {
			printf( '<textarea id="%1$s" name="%1$s" rows="4" class="large-text" maxlength="2000">%2$s</textarea>', esc_attr( Reservations\CONSENT_OPTION ), esc_textarea( (string) get_option( Reservations\CONSENT_OPTION, '' ) ) );
			echo '<p class="description">' . esc_html__( 'What readers agree to when they leave their address. Empty means the text that comes with PubliLeaf. Have your wording checked. PubliLeaf does not decide whether it meets your legal duties.', 'publileaf' ) . '</p>';
		},
		'general',
		'default',
		array( 'label_for' => Reservations\CONSENT_OPTION )
	);
}
