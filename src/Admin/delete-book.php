<?php
/**
 * Confirmation and actions for deleting a book.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Copies;
use PubliLeaf\Import;
use PubliLeaf\Reservations;

defined( 'ABSPATH' ) || exit;

/**
 * Print the way to the confirmation, at the end of a book screen.
 *
 * @param int $book_id Book.
 */
function render_delete_link( int $book_id ): void {
	?>
	<hr>
	<p><a class="submitdelete" style="color:#b32d2e" href="
	<?php
	echo esc_url(
		library_url(
			array(
				'book'   => $book_id,
				'delete' => 1,
			)
		)
	);
	?>
															"><?php esc_html_e( 'Delete this book…', 'publileaf' ); ?></a></p>
	<?php
}

/**
 * Explain a refusal in plain words.
 *
 * @param string $code Reason code.
 */
function deletion_reason( string $code ): string {
	return match ( $code ) {
		'sold'                => __( 'This book has been ordered in the shop. Buyers keep their downloads, so it cannot be deleted. You can take it offline instead.', 'publileaf' ),
		'give_back'           => __( 'This book took over a shop product that has been ordered before. Give the product back in the shop section of the book first. If it is in the trash, restore it there before.', 'publileaf' ),
		'shop_unavailable'    => __( 'A shop product belongs to this book. Activate WooCommerce so that PubliLeaf can check for purchases.', 'publileaf' ),
		'used_elsewhere'      => __( 'A shop product that PubliLeaf did not create delivers a file of this book. Remove the file from that product first.', 'publileaf' ),
		'on_sale'             => __( 'A shop product of this book is on sale. Take the book offline first.', 'publileaf' ),
		'recently_on_sale'    => __( 'This book was on sale less than an hour ago. Try again later, so that nobody who is just paying loses the download.', 'publileaf' ),
		'still_on_sale'       => __( 'The book is no longer on the website, but a shop product still sells one of its files. Take that product off sale in WooCommerce.', 'publileaf' ),
		'offline_unconfirmed' => __( 'The book was taken off the website, but another action is still working on it and may put it back. Use “Take offline” again in a moment.', 'publileaf' ),
		'offline_unconfirmed_on_sale' => __( 'The book was taken off the website, but a shop product still sells one of its files, and another action is still working on the book and may put it back. Use “Take offline” again in a moment.', 'publileaf' ),
		'still_public'        => __( 'Part of this book is still on the website. Try again or ask the person who manages the site.', 'publileaf' ),
		'shop_right'          => __( 'A shop product belongs to this book. Ask the person who manages the shop.', 'publileaf' ),
		'publish_right'       => __( 'This book is online. Ask someone who may publish books.', 'publileaf' ),
		'upload_busy'         => __( 'Another action is working on this book. Try again in a moment.', 'publileaf' ),
		'storage_foreign'     => __( 'The private folder of this book holds files that PubliLeaf cannot match to it. Ask the person who manages this website to look at the folder before you delete or upload anything.', 'publileaf' ),
		'storage_unavailable' => __( 'Private storage is not ready, so the files cannot be removed.', 'publileaf' ),
		'storage_elsewhere'   => __( 'The private folder belongs to another website or an earlier address of this one, so its files cannot be removed. The setup screen says what to do.', 'publileaf' ),
		'storage_unconfirmed' => __( 'Book files are removed only after someone who manages this website has confirmed under PubliLeaf → Setup that no other website uses the private folder.', 'publileaf' ),
		'files_not_removed'   => __( 'Some private files could not be removed. The book is offline and still listed; try again or ask the person who manages the site.', 'publileaf' ),
		default               => __( 'The book could not be deleted. Nothing public was added; try again.', 'publileaf' ),
	};
}

/**
 * Print what would disappear and ask for confirmation.
 *
 * @param \WP_Post $book  Editable book.
 * @param string   $error Reason code of a failed attempt, or empty.
 */
function render_delete_confirmation( \WP_Post $book, string $error ): void {
	$products = Catalogue\book_products( $book->ID );
	$blocker  = Catalogue\deletion_blocker( $book->ID, $products );
	$preorder = Catalogue\on_sale( Catalogue\preordered_products( $book->ID, $products ) );
	$files    = count( Import\edition_inventory( $book->ID ) );
	$back     = library_url( array( 'book' => $book->ID ) );
	?>
	<div class="wrap">
		<h1 style="overflow-wrap:anywhere">
			<?php
			/* translators: %s: Book title. */
			echo esc_html( sprintf( __( 'Delete “%s”?', 'publileaf' ), Assistant\draft_name( $book ) ) );
			?>
		</h1>
		<?php if ( $error ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( deletion_reason( $error ) ); ?></p></div>
		<?php endif; ?>
		<?php $retry = in_array( $error, array( 'offline_unconfirmed', 'offline_unconfirmed_on_sale', 'still_public', 'still_on_sale', 'storage_foreign' ), true ); ?>
		<?php if ( $blocker ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( deletion_reason( $blocker ) ); ?></p></div>
		<?php endif; ?>
		<?php if ( current_user_can( Catalogue\PUBLISH_BOOKS ) && ( $preorder || $retry || ( $blocker && ( $products['own'] || $products['lost'] || Catalogue\book_is_public( $book->ID ) ) ) ) ) : ?>
			<p><?php esc_html_e( 'Taking the book offline removes the catalogue entry, the cover and the reading sample from the website and stops the sale. Your files and earlier purchases stay.', 'publileaf' ); ?></p>
			<?php render_working_links( $book->ID ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="publileaf_take_offline">
				<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book->ID ); ?>">
				<?php wp_nonce_field( 'publileaf_take_offline_' . $book->ID ); ?>
				<?php submit_button( __( 'Take offline', 'publileaf' ), 'primary', 'submit', false ); ?>
			</form>
		<?php endif; ?>
		<?php if ( ! $blocker && ! $retry ) : ?>
			<p><?php esc_html_e( 'This removes for good:', 'publileaf' ); ?></p>
			<ul class="ul-disc">
				<li><?php esc_html_e( 'the draft with its title and book details', 'publileaf' ); ?></li>
				<?php if ( $files ) : ?>
					<li>
						<?php
						/* translators: %d: Number of stored book files. */
						echo esc_html( sprintf( _n( '%d stored book file, with its samples, covers and marked images', '%d stored book files, with their samples, covers and marked images', $files, 'publileaf' ), $files ) );
						?>
					</li>
				<?php endif; ?>
				<?php if ( Catalogue\book_is_public( $book->ID ) ) : ?>
					<li><?php esc_html_e( 'everything this book has online: book page, catalogue entry, cover and reading sample', 'publileaf' ); ?></li>
				<?php endif; ?>
				<?php if ( Copies\count_links( $book->ID, false ) ) : ?>
					<li><?php esc_html_e( 'all links to review copies and gifts of this book; they stop working', 'publileaf' ); ?></li>
				<?php endif; ?>
				<?php if ( array_sum( Reservations\counts( array( $book->ID ) )[ $book->ID ] ?? array() ) ) : ?>
					<li><?php esc_html_e( 'the email addresses of readers who want a message about this book', 'publileaf' ); ?></li>
				<?php endif; ?>
				<?php foreach ( $products['own'] as $product_id ) : ?>
					<li>
						<?php
						/* translators: %s: Product name. */
						echo esc_html( sprintf( __( 'the shop product “%s”, which nobody has ordered', 'publileaf' ), get_the_title( $product_id ) ) );
						if ( Commerce\was_adopted( $product_id ) ) {
							echo ' ' . esc_html__( '(It was in the shop before PubliLeaf took it over.)', 'publileaf' );
						}
						?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php foreach ( $products['adopted'] as $product_id ) : ?>
				<p>
					<?php
					/* translators: %s: Product name. */
					echo esc_html( sprintf( __( 'The shop product “%s” stays in the shop, without this book.', 'publileaf' ), get_the_title( $product_id ) ) );
					?>
				</p>
			<?php endforeach; ?>
			<p><strong><?php esc_html_e( 'This cannot be undone.', 'publileaf' ); ?></strong> <?php esc_html_e( 'Copies in backups of the website remain until those backups are removed.', 'publileaf' ); ?></p>
			<p><?php esc_html_e( 'A book that has been bought or ordered cannot be deleted. Take it offline instead: it leaves the website and the sale stops, and buyers keep their downloads.', 'publileaf' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="publileaf_delete_book">
				<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book->ID ); ?>">
				<?php wp_nonce_field( 'publileaf_delete_book_' . $book->ID ); ?>
				<p><label><input type="checkbox" name="confirm" value="1" required> <?php esc_html_e( 'I have my own copy of the files, or I no longer need them.', 'publileaf' ); ?></label></p>
				<?php submit_button( __( 'Delete for good', 'publileaf' ), 'delete', 'submit', false ); ?>
			</form>
		<?php endif; ?>
		<p><a href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'publileaf' ); ?></a></p>
	</div>
	<?php
}

/**
 * Say that links to copies go on when a book is taken offline.
 *
 * @param int $book_id Book.
 */
function render_working_links( int $book_id ): void {
	$count = Copies\count_links( $book_id, true );
	if ( $count ) {
		/* translators: %d: Number of links. */
		echo '<p>' . esc_html( sprintf( _n( '%d link to a review copy or gift of this book still works. If it should not, end it under “Review copies and gifts”.', '%d links to review copies or gifts of this book still work. If they should not, end them under “Review copies and gifts”.', $count, 'publileaf' ), $count ) ) . '</p>';
	}
}

/**
 * Read and authorize the book of a posted deletion form.
 *
 * @param string $action Nonce action without the book ID.
 */
function posted_deletion_book( string $action ): int {
	// The ID is needed to verify the object-bound nonce.
	// Only digits pass the filter below.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$requested = isset( $_POST['book_id'] ) && is_string( $_POST['book_id'] ) ? sanitize_text_field( wp_unslash( $_POST['book_id'] ) ) : '';
	$book_id   = filter_var( $requested, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( false === $book_id ) {
		deny_access();
	}
	check_admin_referer( $action . '_' . $book_id );
	if ( ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	return $book_id;
}

/**
 * Delete a confirmed book and return to the library.
 */
function handle_delete_book(): never {
	$book_id = posted_deletion_book( 'publileaf_delete_book' );
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
	if ( ! isset( $_POST['confirm'] ) || '1' !== $_POST['confirm'] ) {
		deny_access();
	}
	try {
		Catalogue\delete_book( $book_id );
		$target = library_url( array( 'deleted' => 1 ) );
	} catch ( Import\Epub_Error $error ) {
		$target = library_url(
			array(
				'book'         => $book_id,
				'delete'       => 1,
				'delete_error' => $error->getMessage(),
			)
		);
	}
	wp_safe_redirect( $target );
	exit;
}

/**
 * Take a book offline from its confirmation screen.
 */
function handle_take_offline(): never {
	$book_id = posted_deletion_book( 'publileaf_take_offline' );
	try {
		Catalogue\take_book_offline( $book_id );
		$target = library_url(
			array(
				'book'  => $book_id,
				'saved' => 1,
			)
		);
	} catch ( Import\Epub_Error $error ) {
		$target = library_url(
			array(
				'book'         => $book_id,
				'delete'       => 1,
				'delete_error' => $error->getMessage(),
			)
		);
	}
	wp_safe_redirect( $target );
	exit;
}
