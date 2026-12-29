<?php
/**
 * Who asked for a message about which book, and the button that sends it.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Localization;
use PubliLeaf\Reservations;

defined( 'ABSPATH' ) || exit;

const RESERVATION_PAGE      = 'publileaf-reservations';
const RESERVATIONS_PER_PAGE = 50;

/**
 * Add the screen. Authors get it once readers were offered the form.
 */
function register_reservation_page(): void {
	if ( Reservations\in_use() || current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		add_submenu_page( 'publileaf', __( 'Notifications', 'publileaf' ), __( 'Notifications', 'publileaf' ), Catalogue\EDIT_BOOKS, RESERVATION_PAGE, __NAMESPACE__ . '\\render_reservation_page', 3 );
	}
}

/**
 * Address of the screen.
 *
 * @param array $args Further query arguments.
 */
function reservation_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => RESERVATION_PAGE ) + $args, admin_url( 'admin.php' ) );
}

/**
 * Print the list of books, or one book.
 */
function render_reservation_page(): void {
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		deny_access();
	}
	// Whoever looks at the numbers sees them move, even when a planned task was lost.
	Reservations\resume_sending();
	$book_id = filter_input( INPUT_GET, 'book', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	echo '<div class="wrap">';
	if ( is_int( $book_id ) ) {
		if ( ! Catalogue\editable_draft( $book_id ) ) {
			deny_access();
		}
		render_reservations_of_book( $book_id );
	} else {
		render_reservation_books();
	}
	echo '</div>';
}

/**
 * Print every book of this account that offers the form or has entries.
 */
function render_reservation_books(): void {
	global $wpdb;
	if ( ! Reservations\in_use() ) {
		render_reservation_intro();
		return;
	}
	$table = Reservations\table();
	$mine  = current_user_can( Catalogue\EDIT_OTHERS_BOOKS ) ? '' : $wpdb->prepare( ' AND p.post_author = %d', get_current_user_id() );
	$page  = max( 1, (int) filter_input( INPUT_GET, 'paged', FILTER_VALIDATE_INT ) );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT p.ID FROM $wpdb->posts p WHERE p.post_type = %s$mine AND (EXISTS (SELECT 1 FROM %i r WHERE r.book_id = p.ID)
			OR EXISTS (SELECT 1 FROM $wpdb->postmeta m WHERE m.post_id = p.ID AND m.meta_key = %s)) ORDER BY p.post_title, p.ID LIMIT %d OFFSET %d",
			Catalogue\BOOK_TYPE,
			$table,
			Reservations\OFFER_META,
			RESERVATIONS_PER_PAGE + 1,
			( $page - 1 ) * RESERVATIONS_PER_PAGE
		)
	);
	// phpcs:enable
	$more   = count( $ids ) > RESERVATIONS_PER_PAGE;
	$ids    = array_map( 'intval', array_slice( $ids, 0, RESERVATIONS_PER_PAGE ) );
	$counts = Reservations\counts( $ids );
	?>
	<?php render_reservation_intro(); ?>
	<?php
	if ( ! $ids ) {
		return;
	}
	?>
	<div style="overflow-x:auto;position:relative"><table class="widefat striped">
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Book', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Form', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Waiting for the message', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Not confirmed yet', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Notified', 'publileaf' ); ?></th>
		</tr></thead>
		<tbody>
		<?php foreach ( $ids as $id ) : ?>
			<tr>
				<td><a href="<?php echo esc_url( reservation_url( array( 'book' => $id ) ) ); ?>"><strong><?php echo esc_html( get_post( $id )->post_title ); ?></strong></a></td>
				<td><?php echo Reservations\open( $id ) ? esc_html__( 'Visible', 'publileaf' ) : esc_html__( 'Not visible', 'publileaf' ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $counts[ $id ]['confirmed'] + $counts[ $id ]['queued'] + $counts[ $id ]['failed'] ) ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $counts[ $id ]['pending'] ) ); ?></td>
				<td><?php echo esc_html( number_format_i18n( $counts[ $id ]['notified'] ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php
	render_page_links( reservation_url(), $page, $more );
}

/**
 * Print what the screen is for and the choice of a book.
 */
function render_reservation_intro(): void {
	echo '<h1>' . esc_html__( 'Notifications', 'publileaf' ) . '</h1><p>' . esc_html__( 'Readers can ask for one message when a book is out. No message is sent by itself. Open a book to offer the form, to see the message and to send it.', 'publileaf' ) . '</p>';
	if ( current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		render_book_choice( RESERVATION_PAGE, __( 'Open', 'publileaf' ) );
	}
}

/**
 * Print a list of the books of this account that leads to a screen for one book.
 *
 * @param string $page   Screen.
 * @param string $button Label of the button.
 */
function render_book_choice( string $page, string $button ): void {
	$books = get_posts(
		array(
			'post_type'   => Catalogue\BOOK_TYPE,
			'post_status' => 'draft',
			'numberposts' => Catalogue\LIBRARY_SEARCH_LIMIT,
			'orderby'     => 'title',
			'order'       => 'ASC',
		) + ( current_user_can( Catalogue\EDIT_OTHERS_BOOKS ) ? array() : array( 'author' => get_current_user_id() ) )
	);
	if ( ! $books ) {
		echo '<p>' . esc_html__( 'There is no book yet. Add one first.', 'publileaf' ) . '</p>';
		return;
	}
	?>
	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
		<input type="hidden" name="page" value="<?php echo esc_attr( $page ); ?>">
		<p><label for="publileaf-choose-book"><?php esc_html_e( 'Book', 'publileaf' ); ?></label>
			<select id="publileaf-choose-book" name="book">
				<?php foreach ( $books as $book ) : ?>
					<option value="<?php echo esc_attr( (string) $book->ID ); ?>"><?php echo esc_html( $book->post_title ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php echo esc_html( $button ); ?></button></p>
	</form>
	<?php
}

/**
 * Print one book: numbers, the message and, for whoever may read them, the addresses.
 *
 * @param int $book_id Book.
 */
function render_reservations_of_book( int $book_id ): void {
	$count    = Reservations\counts( array( $book_id ) )[ $book_id ];
	$status   = (string) \PubliLeaf\request_string( INPUT_GET, 'notify_status', 'sanitize_text_field' );
	$messages = array(
		'started'    => __( 'The messages are on their way. You can close this page.', 'publileaf' ),
		'nobody'     => __( 'Nothing was sent, because nobody is waiting for a message.', 'publileaf' ),
		'not_public' => __( 'Nothing was sent. Approve the catalogue entry first, so that the link in the message leads somewhere.', 'publileaf' ),
		'failed'     => __( 'Nothing was sent. Try again. If it happens again, tell the person who manages this website.', 'publileaf' ),
	);
	?>
	<p><a href="<?php echo esc_url( reservation_url() ); ?>"><?php esc_html_e( 'All books', 'publileaf' ); ?></a></p>
	<h1><?php echo esc_html( get_post( $book_id )->post_title ); ?></h1>
	<?php if ( isset( $messages[ $status ] ) ) : ?>
		<div class="notice notice-<?php echo 'started' === $status ? 'success' : 'error'; ?>"><p><?php echo esc_html( $messages[ $status ] ); ?></p></div>
	<?php endif; ?>
	<ul>
		<li><?php echo esc_html( __( 'Waiting for the message', 'publileaf' ) . ': ' . number_format_i18n( $count['confirmed'] ) ); ?></li>
		<li><?php echo esc_html( __( 'Not confirmed yet', 'publileaf' ) . ': ' . number_format_i18n( $count['pending'] ) ); ?></li>
		<li><?php echo esc_html( __( 'Notified', 'publileaf' ) . ': ' . number_format_i18n( $count['notified'] ) ); ?></li>
	</ul>
	<?php
	if ( $count['queued'] ) {
		/* translators: %s: Number of messages. */
		$left = _n( '%s message is still to be sent. Reload this page to see how far it is. If the number stays the same for an hour, tell the person who manages this website that planned tasks (WP-Cron) do not run.', '%s messages are still to be sent. Reload this page to see how far it is. If the number stays the same for an hour, tell the person who manages this website that planned tasks (WP-Cron) do not run.', $count['queued'], 'publileaf' );
		echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( $left, number_format_i18n( $count['queued'] ) ) ) . '</p></div>';
	}
	if ( $count['failed'] ) {
		/* translators: %s: Number of messages. */
		$lost = _n( '%s message could not be sent. Check that this website can send emails, then send again. Whoever got the message already gets no second one.', '%s messages could not be sent. Check that this website can send emails, then send again. Whoever got the message already gets no second one.', $count['failed'], 'publileaf' );
		echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( $lost, number_format_i18n( $count['failed'] ) ) ) . '</p></div>';
	}
	if ( $count['unclear'] ) {
		/* translators: %s: Number of messages. */
		$cut = _n( '%s message was cut off while it was sent. It may or may not have arrived. You can send it again below.', '%s messages were cut off while they were sent. They may or may not have arrived. You can send them again below.', $count['unclear'], 'publileaf' );
		echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( $cut, number_format_i18n( $count['unclear'] ) ) ) . '</p></div>';
	}
	render_reservation_settings( $book_id, true );
	render_release_message( $book_id, $count['confirmed'] + $count['failed'], $count['unclear'] );
	render_reservation_addresses( $book_id, array_sum( $count ) );
}

/**
 * Print what readers get and the button that sends it.
 *
 * @param int $book_id Book.
 * @param int $people  How many get it.
 * @param int $unclear How many may have got it.
 */
function render_release_message( int $book_id, int $people, int $unclear ): void {
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		echo '<p>' . esc_html__( 'Whoever may publish books sends the message.', 'publileaf' ) . '</p>';
		return;
	}
	$language = Localization\interface_language();
	echo '<h2>' . esc_html__( 'The message', 'publileaf' ) . '</h2>';
	if ( ! Catalogue\public_listing( $book_id ) ) {
		echo '<p>' . esc_html__( 'You can send it once the catalogue entry is approved, because the message leads to the book page.', 'publileaf' ) . '</p>';
		return;
	}
	list( $subject, $text ) = Reservations\release_message( $book_id, '' === $language ? determine_locale() : $language );
	?>
	<p><?php esc_html_e( 'Every reader gets it in the language they used on this website, with a link to unsubscribe.', 'publileaf' ); ?></p>
	<div class="card">
		<p><strong><?php echo esc_html( $subject ); ?></strong></p>
		<p><?php echo nl2br( esc_html( $text ) ); ?></p>
	</div>
	<?php
	if ( ! $people && ! $unclear ) {
		echo '<p>' . esc_html__( 'Nobody is waiting for a message at the moment.', 'publileaf' ) . '</p>';
		return;
	}
	if ( Commerce\preorder_book( $book_id ) && ! Commerce\is_released( $book_id ) ) {
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This book is not out yet, it can only be preordered. The message says that it is out, so wait until its day.', 'publileaf' ) . '</p></div>';
	} elseif ( class_exists( 'WooCommerce' ) && ! Commerce\sale_product( $book_id )?->is_purchasable() ) {
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This book cannot be bought in the shop of this website yet. Put it on sale first, unless readers get it somewhere else.', 'publileaf' ) . '</p></div>';
	}
	/* translators: %s: Number of people. */
	$label = $people ? sprintf( _n( 'Send the message to %s person', 'Send the message to %s people', $people, 'publileaf' ), number_format_i18n( $people ) ) : __( 'Send again', 'publileaf' );
	?>
	<p><?php esc_html_e( 'A message that was sent cannot be taken back. The form on the book page is switched off with it.', 'publileaf' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_notify_readers">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<?php
		wp_nonce_field( 'publileaf_notify_readers_' . $book_id );
		if ( $unclear ) {
			echo '<p><label><input type="checkbox" name="unclear" value="1"' . ( $people ? '' : ' required' ) . '> ' . esc_html__( 'Also send again where it is unclear. Some people may get the message twice.', 'publileaf' ) . '</label></p>';
		}
		submit_button( $label );
		?>
	</form>
	<?php
}

/**
 * Print the addresses.
 *
 * @param int $book_id Book.
 * @param int $total   Number of entries.
 */
function render_reservation_addresses( int $book_id, int $total ): void {
	if ( ! $total ) {
		return;
	}
	echo '<h2>' . esc_html__( 'Addresses', 'publileaf' ) . '</h2>';
	if ( ! current_user_can( Reservations\READ_ADDRESSES ) ) {
		echo '<p>' . esc_html__( 'You see only the numbers. An administrator can let your account read the addresses.', 'publileaf' ) . '</p>';
		return;
	}
	$page   = max( 1, (int) filter_input( INPUT_GET, 'paged', FILTER_VALIDATE_INT ) );
	$states = array(
		'pending'   => __( 'Not confirmed yet', 'publileaf' ),
		'confirmed' => __( 'Waiting for the message', 'publileaf' ),
		'queued'    => __( 'Being sent', 'publileaf' ),
		'failed'    => __( 'Could not be sent', 'publileaf' ),
		'unclear'   => __( 'May not have arrived', 'publileaf' ),
		'notified'  => __( 'Notified', 'publileaf' ),
	);
	?>
	<p><?php esc_html_e( 'Use them only for this message. If somebody asks you to delete an address, use Tools, Erase Personal Data.', 'publileaf' ); ?></p>
	<div style="overflow-x:auto;position:relative"><table class="widefat striped">
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Email address', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Status', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Date', 'publileaf' ); ?></th>
		</tr></thead>
		<tbody>
		<?php foreach ( Reservations\entries( $book_id, $page, RESERVATIONS_PER_PAGE ) as $entry ) : ?>
			<tr>
				<td><?php echo esc_html( $entry->email ); ?></td>
				<td><?php echo esc_html( $states[ $entry->status ] ?? $entry->status ); ?></td>
				<td><?php echo esc_html( get_date_from_gmt( $entry->notified ?? $entry->created, get_option( 'date_format' ) ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<?php
	render_page_links( reservation_url( array( 'book' => $book_id ) ), $page, $total > $page * RESERVATIONS_PER_PAGE );
}

/**
 * Print links to the page before and after.
 *
 * @param string $url  Address of the list.
 * @param int    $page Page.
 * @param bool   $more Whether another page follows.
 */
function render_page_links( string $url, int $page, bool $more ): void {
	if ( 1 === $page && ! $more ) {
		return;
	}
	echo '<p>';
	if ( $page > 1 ) {
		echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page - 1, $url ) ) . '">' . esc_html__( 'Previous page', 'publileaf' ) . '</a> ';
	}
	if ( $more ) {
		echo '<a class="button" href="' . esc_url( add_query_arg( 'paged', $page + 1, $url ) ) . '">' . esc_html__( 'Next page', 'publileaf' ) . '</a>';
	}
	echo '</p>';
}

/**
 * Send the message after the click.
 */
function notify_readers(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_notify_readers_' . $book_id );
	$again  = (string) \PubliLeaf\request_string( INPUT_POST, 'unclear', 'sanitize_text_field' );
	$result = Reservations\start_notification( $book_id, '1' === $again );
	wp_safe_redirect(
		reservation_url(
			array(
				'book'          => $book_id,
				'notify_status' => is_int( $result ) ? 'started' : $result,
			)
		),
		303
	);
	exit;
}
