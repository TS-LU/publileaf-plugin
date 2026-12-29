<?php
/**
 * The part of the shop section for products that exist before their book file.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Print what applies to this book: put the file into its product, take a product over, or make one.
 *
 * @param int $book_id Book.
 * @return bool Whether a product waits, so that the form for a further product is left out.
 */
function render_waiting_product( int $book_id ): bool {
	$waiting = Commerce\waiting_product( $book_id );
	$edition = Import\edition( $book_id );
	$listed  = null !== Catalogue\public_listing( $book_id );
	if ( $waiting ) {
		render_file_for_product( $book_id, $waiting, $listed ? $edition : null );
		return true;
	}
	if ( metadata_exists( 'post', $book_id, Commerce\LINKED_META ) ) {
		render_product_takeover( $book_id );
		return false;
	}
	if ( $listed && ! $edition ) {
		?>
		<h3><?php esc_html_e( 'Product before the book is finished', 'publileaf' ); ?></h3>
		<p><?php esc_html_e( 'You can prepare the shop product now and put the book file into it later. Until then nobody can buy it.', 'publileaf' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php waiting_form_fields( $book_id ); ?>
			<p><label for="publileaf-waiting-price">
				<?php
				/* translators: %s: Currency symbol. */
				echo esc_html( sprintf( __( 'Price in %s', 'publileaf' ), html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ) );
				?>
				</label> <input type="text" id="publileaf-waiting-price" name="waiting_price" inputmode="decimal" autocomplete="off" maxlength="12" class="small-text"></p>
			<p><button class="button" name="waiting_step" value="prepare"><?php esc_html_e( 'Create product without a file', 'publileaf' ); ?></button></p>
		</form>
		<?php
	}
	return false;
}

/**
 * Print the hidden fields of these forms.
 *
 * @param int $book_id Book.
 */
function waiting_form_fields( int $book_id ): void {
	?>
	<input type="hidden" name="action" value="publileaf_waiting_product">
	<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
	<?php
	wp_nonce_field( 'publileaf_waiting_product_' . $book_id );
}

/**
 * Print the product that waits and, once there is one, the form that puts the file into it.
 *
 * @param int         $book_id Book.
 * @param \WC_Product $product Product.
 * @param array|null  $edition Current file of a listed book.
 */
function render_file_for_product( int $book_id, \WC_Product $product, ?array $edition ): void {
	$live = in_array( Commerce\shop_status( $product ), array( 'publish', 'future' ), true );
	?>
	<h3><?php esc_html_e( 'This product waits for its file', 'publileaf' ); ?></h3>
	<p>
		<?php echo esc_html( $product->get_name() . ' · #' . $product->get_id() ); ?>
		<a href="<?php echo esc_url( Commerce\edit_link( $product->get_id() ) ); ?>"><?php esc_html_e( 'Edit product', 'publileaf' ); ?></a>
	</p>
	<?php if ( ! $edition ) : ?>
		<p><?php esc_html_e( 'Nobody can buy it yet. Upload the book file and approve the catalogue entry. Then you can put the file into the product here.', 'publileaf' ); ?></p>
	<?php else : ?>
		<?php
		$format    = Import\edition_format( $edition );
		$unchecked = ! Catalogue\file_was_reviewed( $book_id, $format, $edition['digest'] );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php waiting_form_fields( $book_id ); ?>
			<input type="hidden" name="sale_product" value="<?php echo esc_attr( (string) $product->get_id() ); ?>">
			<input type="hidden" name="sale_edition" value="<?php echo esc_attr( $edition['digest'] ); ?>">
			<p>
				<?php
				/* translators: %s: The active book file format. */
				printf( esc_html__( 'Included edition: %s', 'publileaf' ), esc_html( strtoupper( $format ) ) );
				?>
			</p>
			<?php
			if ( $unchecked ) {
				render_unchecked_warning( $book_id );
			}
			if ( render_additional_formats( $book_id, $format ) || $unchecked ) {
				render_unchecked_box( 'publileaf-waiting-unchecked' );
			}
			render_sale_settings(
				'publileaf-waiting',
				Commerce\sale_settings( $product ),
				(bool) array_intersect( Commerce\MARKED_FORMATS, array( $format, ...array_column( Import\edition_inventory( $book_id ), 'format' ) ) )
			);
			?>
			<p><strong><?php esc_html_e( 'The files of a product cannot be changed afterwards.', 'publileaf' ); ?></strong>
				<?php
				if ( Commerce\preorder_book( $book_id ) && ! Commerce\is_released( $book_id ) ) {
					esc_html_e( 'The book is offered for preorder, so nobody can download it before its day.', 'publileaf' );
				} else {
					echo $live ? esc_html__( 'The product is published, so it is on sale at once.', 'publileaf' ) : esc_html__( 'The product stays a draft until you publish it.', 'publileaf' );
				}
				?>
				</p>
			<p><button class="button button-primary" name="waiting_step" value="give"><?php esc_html_e( 'Put the file into the product', 'publileaf' ); ?></button></p>
		</form>
	<?php endif; ?>
	<?php if ( ! empty( $product->get_meta( Commerce\RELEASE_META )['adopted'] ) && Commerce\can_import() ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php waiting_form_fields( $book_id ); ?>
			<p><?php esc_html_e( 'Did you take over the wrong product? As long as it has no file, you can give it back. It is then an ordinary shop product again. A price or limit you changed here stays.', 'publileaf' ); ?></p>
			<p><button class="button" name="waiting_step" value="let_go"><?php esc_html_e( 'Give product back', 'publileaf' ); ?></button></p>
		</form>
	<?php elseif ( empty( $product->get_meta( Commerce\RELEASE_META )['adopted'] ) ) : ?>
		<p><?php echo esc_html( Commerce\open_preorders( array( $product->get_id() ), false ) ? awaited_text() : __( 'If you do not need this product, move it to the trash in WooCommerce.', 'publileaf' ) ); ?></p>
		<?php
	endif;
}

/**
 * Print the offer to take the connected product over, or why that does not work.
 *
 * @param int $book_id Book.
 */
function render_product_takeover( int $book_id ): void {
	if ( ! Commerce\can_import() || ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) ) {
		return;
	}
	try {
		$product = Commerce\adoptable_product( $book_id );
	} catch ( Import\Epub_Error $error ) {
		// A product with files of its own sells already, and there is nothing to explain.
		if ( 'product_has_files' !== $error->getMessage() ) {
			echo '<p class="description">' . esc_html( sale_message( $error->getMessage() ) ) . '</p>';
		}
		return;
	}
	?>
	<h3><?php esc_html_e( 'Let PubliLeaf deliver this product', 'publileaf' ); ?></h3>
	<p><?php esc_html_e( 'The product has no file yet. If you take it over, you can put the book file into it here. Its name, price, categories and address stay as they are. Until it has its file, nobody can buy it.', 'publileaf' ); ?></p>
	<?php if ( Catalogue\product_sold( $product->get_id() ) ) : ?>
		<p><strong><?php esc_html_e( 'This product has been ordered before.', 'publileaf' ); ?></strong> <?php esc_html_e( 'Orders that are already paid do not get the book by themselves. Orders that are still open get it once they are paid.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php waiting_form_fields( $book_id ); ?>
		<p><button class="button" name="waiting_step" value="adopt"><?php esc_html_e( 'Take over product', 'publileaf' ); ?></button></p>
	</form>
	<?php
}

/**
 * Save one of these forms.
 */
function save_waiting_product(): never {
	$id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $id ) || ! Commerce\can_manage() || ! Catalogue\editable_draft( $id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_waiting_product_' . $id );
	$text   = static fn( string $name ): string => (string) \PubliLeaf\request_string( INPUT_POST, $name, 'sanitize_text_field' );
	$status = 'failed';
	try {
		switch ( $text( 'waiting_step' ) ) {
			case 'prepare':
				Commerce\prepare_product( $id, $text( 'waiting_price' ) );
				$status = 'prepared';
				break;
			case 'adopt':
				Commerce\adopt_product( $id );
				$status = 'adopted';
				break;
			case 'let_go':
				Commerce\let_go_product( $id );
				$status = 'let_go';
				break;
			case 'give':
				$product = (int) $text( 'sale_product' );
				$formats = filter_input(
					INPUT_POST,
					'sale_formats',
					FILTER_CALLBACK,
					array(
						'flags'   => FILTER_REQUIRE_ARRAY,
						'options' => 'sanitize_text_field',
					)
				);
				// First the limits, because the product may be on sale as soon as it has its file.
				Commerce\save_sale_settings(
					$id,
					$product,
					array(
						'limit'  => $text( 'sale_limit' ),
						'expiry' => $text( 'sale_expiry' ),
						'mark'   => '1' === $text( 'sale_mark' ),
						'name'   => '1' === $text( 'sale_name' ),
					)
				);
				Commerce\give_file( $id, $product, $text( 'sale_edition' ), is_array( $formats ) ? $formats : array(), '1' === $text( 'sale_unchecked' ) );
				$status = 'file_given';
				break;
		}
	} catch ( Import\Epub_Error $error ) {
		$status = $error->getMessage();
	} catch ( \Exception ) {
		// The shop's own errors can name private folders.
		$status = 'failed';
	}
	wp_safe_redirect(
		library_url(
			array(
				'book'            => $id,
				'commerce_status' => $status,
			)
		) . '#publileaf-shop',
		303
	);
	exit;
}
