<?php
/**
 * The screen for preorders: the switch, the texts, and the day and offer of many books at once.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Reservations;

defined( 'ABSPATH' ) || exit;

const PREORDER_PAGE      = 'publileaf-preorders';
const PREORDERS_PER_PAGE = 100;

/**
 * Add the screen for people who manage the shop.
 */
function register_preorder_page(): void {
	if ( Commerce\can_manage() ) {
		add_submenu_page( 'publileaf', __( 'Preorders', 'publileaf' ), __( 'Preorders', 'publileaf' ), 'manage_woocommerce', PREORDER_PAGE, __NAMESPACE__ . '\\render_preorder_page', 4 ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
	}
}

/**
 * Address of the screen.
 *
 * @param array $args Further query arguments.
 */
function preorder_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => PREORDER_PAGE ) + $args, admin_url( 'admin.php' ) );
}

/**
 * What the last click did, or why it did not.
 *
 * @param string $status Status.
 */
function preorder_message( string $status ): string {
	$messages = array(
		'saved'       => __( 'Saved.', 'publileaf' ),
		'no_books'    => __( 'Nothing was changed. Tick at least one book first.', 'publileaf' ),
		'invalid_day' => __( 'Nothing was changed. Enter the day the books come out.', 'publileaf' ),
		'day_needed'  => __( 'Some books were left as they were: they need a day in the future first.', 'publileaf' ),
		'on_sale'     => __( 'Some books were left as they were: they are on sale already.', 'publileaf' ),
		'no_product'  => __( 'Some books were left as they were: they have no shop product of PubliLeaf. Create or take over one on the page of the book.', 'publileaf' ),
		'forbidden'   => __( 'Some books were left as they were, because your account may not publish them.', 'publileaf' ),
		'failed'      => __( 'Saving did not work. Try again. If it happens again, tell the person who manages this website.', 'publileaf' ),
	);
	return $messages[ $status ] ?? '';
}

/**
 * Print the screen.
 */
function render_preorder_page(): void {
	if ( ! Commerce\can_manage() ) {
		deny_access();
	}
	$settings = Commerce\preorder_settings();
	$status   = (string) \PubliLeaf\request_string( INPUT_GET, 'preorder_status', 'sanitize_text_field' );
	$problems = array(
		'terms'    => __( 'Nobody can preorder yet. Enter the text of the box first.', 'publileaf' ),
		'page'     => __( 'Nobody can preorder yet. Publish your terms and conditions and choose the page under WooCommerce, Settings, Advanced.', 'publileaf' ),
		'checkout' => __( 'Nobody can preorder yet. This version of WooCommerce cannot show the box. Update WooCommerce.', 'publileaf' ),
		'store'    => __( 'Nobody can preorder yet, because the download settings of WooCommerce do not protect book files. The shop section of a book says what to change.', 'publileaf' ),
	);
	$problem  = $problems[ Commerce\preorder_problem() ] ?? '';
	?>
	<div class="wrap">
	<h1><?php esc_html_e( 'Preorders', 'publileaf' ); ?></h1>
	<?php if ( '' !== preorder_message( $status ) ) : ?>
		<div class="notice notice-<?php echo 'saved' === $status ? 'success' : 'warning'; ?>"><p><?php echo esc_html( preorder_message( $status ) ); ?></p></div>
	<?php endif; ?>
	<p><?php esc_html_e( 'Buyers pay at once and get the book on the day it comes out. The book file can follow until then.', 'publileaf' ); ?></p>
	<?php if ( '' !== $problem ) : ?>
		<div class="notice notice-warning inline"><p><?php echo esc_html( $problem ); ?></p></div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_preorder_settings">
		<?php wp_nonce_field( 'publileaf_preorder_settings' ); ?>
		<fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Who can preorder', 'publileaf' ); ?></legend>
		<?php
		foreach ( array(
			'no'   => __( 'Nobody', 'publileaf' ),
			'test' => __( 'Only people who manage this shop, for a test. Set your payment provider to test mode first, otherwise you really pay.', 'publileaf' ),
			'yes'  => __( 'Everybody', 'publileaf' ),
		) as $value => $label ) {
			printf( '<p><label><input type="radio" name="preorder_sales" value="%1$s"%2$s> %3$s</label></p>', esc_attr( $value ), checked( $settings['sales'], $value, false ), esc_html( $label ) );
		}
		?>
		</fieldset>
		<p><label for="publileaf-preorder-terms"><strong><?php esc_html_e( 'Text of the box buyers have to tick', 'publileaf' ); ?></strong></label></p>
		<textarea id="publileaf-preorder-terms" name="preorder_terms" rows="3" class="large-text" maxlength="1000"><?php echo esc_textarea( $settings['terms'] ); ?></textarea>
		<p><label for="publileaf-preorder-note"><strong><?php esc_html_e( 'Sentence below the price and the day (optional)', 'publileaf' ); ?></strong></label></p>
		<textarea id="publileaf-preorder-note" name="preorder_note" rows="2" class="large-text" maxlength="1000" aria-describedby="publileaf-preorder-help"><?php echo esc_textarea( $settings['note'] ); ?></textarea>
		<p class="description" id="publileaf-preorder-help"><?php esc_html_e( 'For example how a preorder can be cancelled. Have both texts checked for your shop. PubliLeaf does not decide whether they meet your legal duties.', 'publileaf' ); ?></p>
		<?php submit_button( __( 'Save', 'publileaf' ) ); ?>
	</form>
	<?php render_preorder_books(); ?>
	</div>
	<?php
}

/**
 * Why a product with preorders cannot be deleted.
 */
function awaited_text(): string {
	return __( 'This product cannot be deleted, because somebody preordered it and waits for the book. Cancel or refund these orders in WooCommerce first.', 'publileaf' );
}

/**
 * Say that on the page of the product, where WooCommerce then shows no link to the trash.
 */
function render_awaited_product(): void {
	$screen = get_current_screen();
	$id     = $screen && 'product' === $screen->id ? (int) get_the_ID() : 0;
	if ( $id && current_user_can( 'edit_post', $id ) && Commerce\awaited_product( $id ) ) {
		echo '<div class="notice notice-info"><p>' . esc_html( awaited_text() ) . '</p></div>';
	}
}

/**
 * List the orders whose product is gone. The table of books cannot show them.
 */
function render_stranded_preorders(): void {
	$lines = Commerce\stranded_preorders();
	if ( ! $lines ) {
		return;
	}
	echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'The product of these preorders was deleted, so PubliLeaf cannot deliver them.', 'publileaf' ) . '</strong> '
		. esc_html__( 'If it is still in the trash of WooCommerce, restore it. Otherwise cancel or refund the orders.', 'publileaf' ) . '</p><ul class="ul-disc">';
	foreach ( $lines as $line ) {
		$order = wc_get_order( (int) $line->order_id );
		if ( $order ) {
			/* translators: 1: Order number, 2: Book title. */
			echo '<li><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( sprintf( __( 'Order %1$s: %2$s', 'publileaf' ), $order->get_order_number(), $line->title ) ) . '</a></li>';
		}
	}
	echo '</ul></div>';
}

/**
 * Print the books with a product of PubliLeaf.
 */
function render_preorder_books(): void {
	$page  = max( 1, (int) filter_input( INPUT_GET, 'paged', FILTER_VALIDATE_INT ) );
	$found = get_posts(
		array(
			'post_type'      => Commerce\PRODUCT_TYPES,
			'post_status'    => array( 'draft', 'pending', 'publish', 'private', 'future' ),
			'posts_per_page' => PREORDERS_PER_PAGE + 1,
			'offset'         => ( $page - 1 ) * PREORDERS_PER_PAGE,
			'fields'         => 'ids',
			'orderby'        => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One page of an administrator's list.
			'meta_key'       => Commerce\RELEASE_BOOK_META,
		)
	);
	render_stranded_preorders();
	echo '<h2>' . esc_html__( 'Books', 'publileaf' ) . '</h2>';
	$rows = array();
	foreach ( array_slice( $found, 0, PREORDERS_PER_PAGE ) as $id ) {
		$book_id = (int) get_post_meta( $id, Commerce\RELEASE_BOOK_META, true );
		$product = Commerce\may_preorder( $book_id ) ? Commerce\preorder_product( $book_id ) : null;
		if ( $product && $product->get_id() === $id ) {
			$rows[ $book_id ] = $product;
		}
	}
	if ( ! $rows ) {
		echo '<p>' . esc_html__( 'No book has a shop product of PubliLeaf yet. You can make one on the page of a book, also before its file is finished.', 'publileaf' ) . '</p>';
	} else {
		$ids     = array_values( array_map( static fn( $product ): int => $product->get_id(), $rows ) );
		$waiting = Commerce\open_preorders( $ids );
		$all     = Commerce\open_preorders( $ids, false );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="publileaf_preorder_books">
			<?php wp_nonce_field( 'publileaf_preorder_books' ); ?>
			<div style="overflow-x:auto;position:relative"><table class="widefat striped">
				<thead><tr>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Choose', 'publileaf' ); ?></span></th>
					<th scope="col"><?php esc_html_e( 'Book', 'publileaf' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Comes out on', 'publileaf' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Preorder', 'publileaf' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Paid and waiting', 'publileaf' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $book_id => $product ) : ?>
					<?php
					$time   = Commerce\release_time( $book_id );
					$paid   = $waiting[ $product->get_id() ] ?? 0;
					$unpaid = ( $all[ $product->get_id() ] ?? 0 ) - $paid;
					?>
					<tr>
						<td><input type="checkbox" name="books[]" id="publileaf-book-<?php echo esc_attr( (string) $book_id ); ?>" value="<?php echo esc_attr( (string) $book_id ); ?>"></td>
						<td><label for="publileaf-book-<?php echo esc_attr( (string) $book_id ); ?>"><strong><?php echo esc_html( get_post( $book_id )->post_title ); ?></strong></label><br>
							<a href="<?php echo esc_url( library_url( array( 'book' => $book_id ) ) . '#publileaf-shop' ); ?>"><?php esc_html_e( 'Edit book', 'publileaf' ); ?></a></td>
						<td><?php echo esc_html( $time ? Commerce\day_text( $time ) : __( 'No day', 'publileaf' ) ); ?></td>
						<td><?php echo esc_html( preorder_state( $book_id, $product ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $paid ) ); ?>
							<?php if ( $unpaid > 0 ) : ?>
								<br><?php /* translators: %s: Number of orders. */ echo esc_html( sprintf( __( '%s not paid yet', 'publileaf' ), number_format_i18n( $unpaid ) ) ); ?>
							<?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<p><label for="publileaf-preorder-day"><?php esc_html_e( 'Day the ticked books come out', 'publileaf' ); ?></label>
				<input type="date" id="publileaf-preorder-day" name="preorder_day">
				<button class="button" name="preorder_step" value="day"><?php esc_html_e( 'Set day', 'publileaf' ); ?></button></p>
			<p class="description"><?php esc_html_e( 'A new day is shown for orders that are already paid too, but it does not change what you promised these buyers. PubliLeaf does not write to them. If the book comes out later, tell them the new day and that they can cancel and get their money back. With a day that has come, the books are out, and everybody who paid gets the email with the link, usually within an hour.', 'publileaf' ); ?></p>
			<p><button class="button button-primary" name="preorder_step" value="offer"><?php esc_html_e( 'Offer ticked books for preorder', 'publileaf' ); ?></button>
				<button class="button" name="preorder_step" value="stop"><?php esc_html_e( 'Take no more preorders', 'publileaf' ); ?></button></p>
			<p class="description"><?php esc_html_e( 'Before its day, a book that is offered for preorder can only be preordered. If you take no more preorders, a published book that has its file is on normal sale at once and goes to everybody who preordered it. To keep it back until its day, first set its product to draft in WooCommerce.', 'publileaf' ); ?></p>
		</form>
		<?php
	}
	render_page_links( preorder_url(), $page, count( $found ) > PREORDERS_PER_PAGE );
}

/**
 * What a buyer can do with this book now, and what is missing.
 *
 * @param int         $book_id Book.
 * @param \WC_Product $product Product.
 */
function preorder_state( int $book_id, \WC_Product $product ): string {
	if ( ! Commerce\preorder_book( $book_id ) ) {
		return $product->is_purchasable() ? __( 'On sale', 'publileaf' ) : __( 'Not offered', 'publileaf' );
	}
	if ( Commerce\is_released( $book_id ) ) {
		return Commerce\awaits_file( $product->get_id(), $product->get_meta( Commerce\RELEASE_META ) ) ? __( 'Out, but its file is missing', 'publileaf' ) : __( 'Out', 'publileaf' );
	}
	if ( ! Catalogue\public_listing( $book_id ) ) {
		return __( 'Offered once the catalogue entry is approved', 'publileaf' );
	}
	if ( 'publish' !== Commerce\shop_status( $product ) ) {
		return __( 'Offered once you publish the product', 'publileaf' );
	}
	if ( (float) $product->get_price() <= 0 ) {
		return __( 'Offered once the product has a price', 'publileaf' );
	}
	if ( Commerce\preorder_release( $product ) ) {
		return __( 'Can be preordered', 'publileaf' );
	}
	return '' !== Commerce\preorder_problem() ? __( 'Offered once preorders are open, see above', 'publileaf' ) : __( 'Offered once the product is a simple, virtual product in WooCommerce', 'publileaf' );
}

/**
 * Save the switch and the texts.
 */
function save_preorder_settings(): never {
	if ( ! Commerce\can_manage() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_preorder_settings' );
	$text  = static fn( string $name ): string => mb_substr( (string) \PubliLeaf\request_string( INPUT_POST, $name, 'sanitize_text_field' ), 0, 1000 );
	$sales = (string) \PubliLeaf\request_string( INPUT_POST, 'preorder_sales', 'sanitize_text_field' );
	$value = array(
		'sales' => in_array( $sales, array( 'test', 'yes' ), true ) ? $sales : 'no',
		'terms' => $text( 'preorder_terms' ),
		'note'  => $text( 'preorder_note' ),
	);
	update_option( Commerce\PREORDER_OPTION, $value );
	wp_safe_redirect( preorder_url( array( 'preorder_status' => get_option( Commerce\PREORDER_OPTION ) === $value ? 'saved' : 'failed' ) ), 303 );
	exit;
}

/**
 * Change the ticked books.
 */
function save_preorder_books(): never {
	if ( ! Commerce\can_manage() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_preorder_books' );
	$books  = filter_input( INPUT_POST, 'books', FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY );
	$books  = array_slice( array_unique( array_filter( is_array( $books ) ? $books : array(), static fn( $id ): bool => is_int( $id ) && $id > 0 ) ), 0, PREORDERS_PER_PAGE );
	$step   = (string) \PubliLeaf\request_string( INPUT_POST, 'preorder_step', 'sanitize_text_field' );
	$day    = Reservations\read_day( (string) \PubliLeaf\request_string( INPUT_POST, 'preorder_day', 'sanitize_text_field' ) );
	$status = $books ? 'saved' : 'no_books';
	if ( 'day' === $step && ! $day ) {
		$status = 'invalid_day';
		$books  = array();
	}
	foreach ( $books as $book_id ) {
		$result = match ( $step ) {
			'day'   => Commerce\may_preorder( $book_id ) ? Reservations\save_settings( $book_id, Reservations\settings( $book_id )['offered'], $day ) : 'forbidden',
			'offer' => Commerce\offer_preorder( $book_id ),
			'stop'  => Commerce\stop_preorder( $book_id ),
			default => 'failed',
		};
		if ( '' !== $result ) {
			$status = $result;
		}
	}
	wp_safe_redirect( preorder_url( array( 'preorder_status' => $status ) ), 303 );
	exit;
}
