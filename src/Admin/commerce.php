<?php
/**
 * Explicit WooCommerce actions for the current private edition.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * What came of a sale form, in words.
 *
 * @param string $status Result or reason code.
 */
function sale_message( string $status ): string {
	$messages = array(
		'created'                  => __( 'WooCommerce product draft is ready.', 'publileaf' ),
		'published'                => __( 'WooCommerce product is published and linked to this book.', 'publileaf' ),
		'saved'                    => __( 'Download limits and copy mark saved.', 'publileaf' ),
		'prepared'                 => __( 'The product draft is ready. Put the book file into it here once it is finished.', 'publileaf' ),
		'adopted'                  => __( 'The product belongs to this book now. Put the book file into it here once it is finished.', 'publileaf' ),
		'let_go'                   => __( 'The product is the shop product it was before.', 'publileaf' ),
		'file_given'               => __( 'The product has its file.', 'publileaf' ),
		'invalid_price'            => __( 'Nothing was saved. Enter the price as a number with at most two decimals, such as 12.50.', 'publileaf' ),
		'price_missing'            => __( 'Enter a price in WooCommerce first. The product is published, so it is on sale as soon as it has its file.', 'publileaf' ),
		'preorders_open'           => __( 'Buyers have preordered this book and wait for it, so its product stays. Give it its file, or cancel or refund these orders in WooCommerce first.', 'publileaf' ),
		'preorder_offered'         => __( 'This book is offered for preorder. Take no more preorders under PubliLeaf, Preorders first.', 'publileaf' ),
		'product_waits'            => __( 'This book has a product already that waits for its file.', 'publileaf' ),
		'file_sold'                => __( 'Another product of this book has the same files already. Delete that product if nobody bought it, then try again.', 'publileaf' ),
		'product_has_files'        => __( 'This product has files of its own. Remove them in WooCommerce first if nobody bought it.', 'publileaf' ),
		'product_shipped'          => __( 'PubliLeaf can deliver only products that are not shipped. If this product is an e-book, tick “Virtual” for it in WooCommerce.', 'publileaf' ),
		'product_not_simple'       => __( 'PubliLeaf can deliver a simple product or a single variation, not a whole product with variations or a group.', 'publileaf' ),
		'not_waiting'              => __( 'Nothing was changed. This product does not wait for a file any more. What applies to it now is shown here.', 'publileaf' ),
		'product_had_files'        => __( 'This product has sold a file of PubliLeaf before, so it cannot be taken over again. Buyers keep exactly that file. Create a new product for this book.', 'publileaf' ),
		'product_linked'           => __( 'This book or this product is connected already. Disconnect it first.', 'publileaf' ),
		'product_conflict'         => __( 'This product cannot get this file, because its files are fixed. Create a new product for the new file.', 'publileaf' ),
		'edition_changed'          => __( 'Nothing was changed, because the book has a new file since you opened this page. Check it and try again.', 'publileaf' ),
		'product_missing'          => __( 'The connected product does not exist any more. Disconnect it here.', 'publileaf' ),
		'publish_right'            => __( 'This book is online. Ask someone who may publish books.', 'publileaf' ),
		'settings_kept'            => __( 'This product already exists, so its download settings were not changed. Change them below it and save.', 'publileaf' ),
		'directory_unapproved'     => __( 'Approve the private folder in WooCommerce before offering this edition. PubliLeaf → Setup shows how.', 'publileaf' ),
		'force_downloads_required' => __( 'Select Force Downloads in WooCommerce before offering this edition.', 'publileaf' ),
		'product_not_ready'        => __( 'Check the product price and publication permissions in WooCommerce.', 'publileaf' ),
		'listing_required'         => __( 'Approve the catalogue entry before offering this edition.', 'publileaf' ),
		'storage_elsewhere'        => __( 'The private folder belongs to another website or an earlier address of this one, so nothing was changed. Ask the person who manages this website to look at PubliLeaf → Setup.', 'publileaf' ),
		'file_unchecked'           => __( 'Nothing was changed, because a file was not checked when the catalogue entry was approved. Check it and approve the entry again, or tick the box to sell it anyway.', 'publileaf' ),
	);
	return $messages[ $status ] ?? __( 'The product could not be updated. Check the edition and store settings.', 'publileaf' );
}

function render_book_commerce( int $book_id ): void {
	if ( ! Commerce\can_manage() ) {
		return;
	}
	$edition = Import\edition( $book_id );
	$digest  = $edition['digest'] ?? '';
	$status  = \PubliLeaf\request_string( INPUT_GET, 'commerce_status', 'sanitize_text_field' );
	?>
	<h2 id="publileaf-shop"><?php esc_html_e( 'WooCommerce book sale', 'publileaf' ); ?></h2>
	<?php render_linked_product( $book_id ); ?>
	<?php if ( is_string( $status ) && '' !== $status ) : ?>
		<div class="notice <?php echo in_array( $status, array( 'created', 'published', 'saved', 'prepared', 'adopted', 'file_given', 'let_go' ), true ) ? 'notice-success' : 'notice-warning'; ?> inline"><p><?php echo esc_html( sale_message( $status ) ); ?></p></div>
	<?php endif; ?>
	<?php
	if ( render_waiting_product( $book_id ) ) {
		return;
	}
	?>
	<?php if ( '' === $digest || ! Catalogue\public_listing( $book_id ) ) : ?>
		<p><?php esc_html_e( 'Upload a private book edition and approve its catalogue entry before creating a product.', 'publileaf' ); ?></p>
		<?php return; ?>
	<?php endif; ?>
	<?php
	$selected = (int) filter_input( INPUT_GET, 'sale_product', FILTER_VALIDATE_INT );
	$products = get_posts(
		array(
			'post_type'      => Commerce\PRODUCT_TYPES,
			'post_status'    => array( 'draft', 'pending', 'publish', 'private', 'future' ),
			'posts_per_page' => 20,
			'fields'         => 'ids',
			'meta_key'       => Commerce\RELEASE_BOOK_META,
			'meta_value'     => $book_id,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		)
	);
	try {
		$product = $selected > 0 ? wc_get_product( $selected ) : Commerce\linked_product( $book_id, $digest );
		if ( $product ) {
			$record = $product->get_meta( Commerce\RELEASE_META );
			if ( ! is_array( $record ) || $book_id !== ( $record['book'] ?? null ) || ! Commerce\can_edit_product( $product->get_id() ) ) {
				$product = null;
			}
		}
	} catch ( Import\Epub_Error ) {
		echo '<p>' . esc_html__( 'The product could not be updated. Check the edition and store settings.', 'publileaf' ) . '</p>';
		return;
	}
	?>
	<?php if ( $products ) : ?>
		<ul>
		<?php foreach ( $products as $product_id ) : ?>
			<?php
			$item = wc_get_product( $product_id );
			if ( ! $item || ! Commerce\can_edit_product( $product_id ) ) {
				continue;
			}
			try {
				$formats = array_column( Commerce\release_files( (array) $item->get_meta( Commerce\RELEASE_META ) ), 'format' );
			} catch ( Import\Epub_Error ) {
				continue;
			}
			?>
			<li><a href="<?php echo esc_url( add_query_arg( 'sale_product', $product_id, remove_query_arg( 'commerce_status' ) ) . '#publileaf-shop' ); ?>"><?php echo esc_html( $item->get_name() . ' · ' . strtoupper( implode( ', ', $formats ) ) . ' · #' . $product_id ); ?></a></li>
		<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<p><?php esc_html_e( 'Each product keeps its file selection. Create a separate product to offer new versions without changing previous purchases.', 'publileaf' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php commerce_form_fields( $book_id, $digest ); ?>
		<p>
			<?php
			/* translators: %s: The active book file format. */
			printf( esc_html__( 'Included edition: %s', 'publileaf' ), esc_html( strtoupper( Import\edition_format( $edition ) ) ) );
			?>
		</p>
		<?php
		$unchecked = ! Catalogue\file_was_reviewed( $book_id, Import\edition_format( $edition ), $digest );
		if ( $unchecked ) {
			render_unchecked_warning( $book_id );
		}
		if ( render_additional_formats( $book_id, Import\edition_format( $edition ) ) || $unchecked ) {
			render_unchecked_box( 'publileaf-sale-unchecked' );
		}
		?>
		<?php
		// A new file of a book that a variation sells starts with what that variation has.
		$before = Commerce\replaced_variation( $book_id );
		render_sale_settings(
			'publileaf-sale',
			$before ? Commerce\sale_settings( $before ) : Commerce\DEFAULT_SALE_SETTINGS,
			(bool) array_intersect( Commerce\MARKED_FORMATS, array( Import\edition_format( $edition ), ...array_column( Import\edition_inventory( $book_id ), 'format' ) ) )
		);
		?>
		<button class="button" name="product_operation" value="create"><?php esc_html_e( 'Create WooCommerce draft', 'publileaf' ); ?></button>
	</form>
	<?php if ( $product ) : ?>
		<h3><?php echo esc_html( $product->get_name() . ' · #' . $product->get_id() ); ?></h3>
		<p><a href="<?php echo esc_url( Commerce\edit_link( $product->get_id() ) ); ?>"><?php esc_html_e( 'Edit price and download settings in WooCommerce', 'publileaf' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php commerce_form_fields( $book_id, $digest ); ?>
			<input type="hidden" name="sale_product" value="<?php echo esc_attr( (string) $product->get_id() ); ?>">
			<?php
			try {
				$included = array_column( Commerce\release_files( (array) $product->get_meta( Commerce\RELEASE_META ) ), 'format' );
			} catch ( Import\Epub_Error ) {
				$included = array();
			}
			render_sale_settings( 'publileaf-product', Commerce\sale_settings( $product ), (bool) array_intersect( Commerce\MARKED_FORMATS, $included ) );
			?>
			<button class="button" name="product_operation" value="settings"><?php esc_html_e( 'Save download settings', 'publileaf' ); ?></button>
		</form>
		<?php if ( current_user_can( 'publish_products' ) && current_user_can( Catalogue\PUBLISH_BOOKS ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php commerce_form_fields( $book_id, $digest ); ?>
				<input type="hidden" name="sale_product" value="<?php echo esc_attr( (string) $product->get_id() ); ?>">
				<?php
				if ( product_has_unchecked_files( $book_id, $product ) ) {
					render_unchecked_warning( $book_id );
					render_unchecked_box( 'publileaf-publish-unchecked' );
				}
				?>
				<button class="button" name="product_operation" value="publish"><?php esc_html_e( 'Publish and link WooCommerce product', 'publileaf' ); ?></button>
			</form>
		<?php endif; ?>
	<?php endif; ?>
	<?php
}

/**
 * The download limits and the copy mark of a book product.
 *
 * @param string $id       Start of the IDs of the fields.
 * @param array  $settings 'limit', 'expiry', 'mark' and 'name' as they are now.
 * @param bool   $markable Whether there is a file that can carry a mark.
 */
function render_sale_settings( string $id, array $settings, bool $markable ): void {
	$numbers = array(
		'limit'  => __( 'Downloads per bought book file', 'publileaf' ),
		'expiry' => __( 'Days a download stays available', 'publileaf' ),
	);
	foreach ( $numbers as $name => $label ) {
		echo '<p><label for="' . esc_attr( $id . '-' . $name ) . '">' . esc_html( $label ) . '</label> ';
		echo '<input type="number" min="0" max="3650" step="1" class="small-text" id="' . esc_attr( $id . '-' . $name ) . '" name="sale_' . esc_attr( $name ) . '" value="' . esc_attr( (string) $settings[ $name ] ) . '"></p>';
	}
	echo '<p class="description">' . esc_html__( '0 means no limit. Changes apply to orders paid from now on.', 'publileaf' ) . '</p>';
	if ( ! $markable ) {
		return;
	}
	echo '<p><label><input type="checkbox" id="' . esc_attr( $id ) . '-mark" name="sale_mark" value="1"' . checked( $settings['mark'], true, false ) . '> ' . esc_html__( 'Mark purchased copies individually (optional)', 'publileaf' ) . '</label></p>';
	echo '<p class="description">' . esc_html__( 'EPUB and comic files get a page with the code at the end and a note inside the file. PDF files are delivered without a mark. A mark discourages passing a book on but cannot prevent it.', 'publileaf' ) . '</p>';
	echo '<p><label><input type="checkbox" id="' . esc_attr( $id ) . '-name" name="sale_name" value="1"' . checked( $settings['name'], true, false ) . '> ' . esc_html__( 'Also show the name of the buyer on that page', 'publileaf' ) . '</label></p>';
	echo '<p class="description">' . esc_html__( 'The name is personal data inside every copy. Say so in your privacy policy. Buyers are told on the product page, in the cart and at checkout. No email or postal address is written into a file.', 'publileaf' ) . '</p>';
}

/**
 * Whether a product holds a file that nobody checked and that nobody chose to sell anyway.
 *
 * @param int         $book_id Book.
 * @param \WC_Product $product Book product.
 */
function product_has_unchecked_files( int $book_id, \WC_Product $product ): bool {
	$record = (array) $product->get_meta( Commerce\RELEASE_META );
	try {
		return 'publish' !== Commerce\shop_status( $product ) && ! Commerce\release_marked( Commerce\ACCEPTED_META, $product->get_id(), $record )
			&& Commerce\has_unchecked_files( $book_id, Commerce\release_files( $record ) );
	} catch ( Import\Epub_Error ) {
		// A product with a damaged record is refused when it is saved.
		return false;
	}
}

function render_unchecked_warning( int $book_id ): void {
	$text = Catalogue\has_reviewed_files( $book_id )
		? __( 'This is not the file that was checked when the catalogue entry was approved. Check it and approve the entry again before you sell it.', 'publileaf' )
		: __( 'PubliLeaf has no note of which file was checked when the catalogue entry was approved. Check the file and approve the entry again before you sell it.', 'publileaf' );
	echo '<div class="notice notice-warning inline" data-publileaf-hint="unchecked"><p>' . esc_html( $text ) . '</p></div>';
}

/**
 * The box that lets the merchant sell a file nobody checked.
 *
 * @param string $id Unique ID of the field.
 */
function render_unchecked_box( string $id ): void {
	echo '<p><label><input type="checkbox" id="' . esc_attr( $id ) . '" name="sale_unchecked" value="1"> ' . esc_html__( 'Sell it although a file was not checked.', 'publileaf' ) . '</label></p>';
}

function commerce_form_fields( int $book_id, string $digest ): void {
	?>
	<input type="hidden" name="action" value="publileaf_save_product">
	<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
	<input type="hidden" name="sale_edition" value="<?php echo esc_attr( $digest ); ?>">
	<?php wp_nonce_field( 'publileaf_save_product_' . $book_id ); ?>
	<?php
}

/**
 * The choice of further formats.
 *
 * @param int    $book_id        Book.
 * @param string $current_format Format of the current file.
 * @param array  $chosen         Digests to select, by format.
 * @return bool Whether one of the files offered was not checked.
 */
function render_additional_formats( int $book_id, string $current_format, array $chosen = array() ): bool {
	$inventory = Import\edition_inventory( $book_id );
	$unchecked = false;
	foreach ( array_diff( array( 'epub', 'cbz', 'pdf' ), array( $current_format ) ) as $format ) {
		$choices = array_filter( $inventory, static fn( array $file ): bool => $file['format'] === $format );
		if ( ! $choices ) {
			continue;
		}
		?>
		<p><label for="publileaf-sale-<?php echo esc_attr( $format ); ?>">
			<?php
			/* translators: %s: Additional book file format. */
			printf( esc_html__( 'Additional %s download', 'publileaf' ), esc_html( strtoupper( $format ) ) );
			?>
		</label>
			<select id="publileaf-sale-<?php echo esc_attr( $format ); ?>" style="max-width:100%" name="sale_formats[<?php echo esc_attr( $format ); ?>]">
				<option value=""><?php esc_html_e( 'Do not include', 'publileaf' ); ?></option>
				<?php foreach ( $choices as $digest => $file ) : ?>
					<?php
					$label = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $file['modified'] ) . ' · ' . substr( $digest, 0, 12 );
					if ( ! Catalogue\file_was_reviewed( $book_id, $format, $digest ) ) {
						$unchecked = true;
						$label    .= ' · ' . __( 'not checked', 'publileaf' );
					}
					?>
					<option value="<?php echo esc_attr( $digest ); ?>"<?php selected( $chosen[ $format ] ?? '', $digest ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
	}
	return $unchecked;
}

function save_book_product(): never {
	$id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $id ) || ! Commerce\can_manage() || ! Catalogue\editable_draft( $id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_save_product_' . $id );
	$digest    = \PubliLeaf\request_string( INPUT_POST, 'sale_edition', 'sanitize_text_field' );
	$operation = \PubliLeaf\request_string( INPUT_POST, 'product_operation', 'sanitize_text_field' );
	$selected  = (int) filter_input( INPUT_POST, 'sale_product', FILTER_VALIDATE_INT );
	$formats   = filter_input(
		INPUT_POST,
		'sale_formats',
		FILTER_CALLBACK,
		array(
			'flags'   => FILTER_REQUIRE_ARRAY,
			'options' => 'sanitize_text_field',
		)
	) ?? array();
	$product   = 0;
	$status    = 'failed';
	if ( is_string( $digest ) && is_array( $formats ) && in_array( $operation, array( 'create', 'publish', 'settings' ), true ) ) {
		$confirmed = '1' === \PubliLeaf\request_string( INPUT_POST, 'sale_unchecked', 'sanitize_text_field' );
		$settings  = array(
			'limit'  => \PubliLeaf\request_string( INPUT_POST, 'sale_limit', 'sanitize_text_field' ),
			'expiry' => \PubliLeaf\request_string( INPUT_POST, 'sale_expiry', 'sanitize_text_field' ),
			'mark'   => '1' === \PubliLeaf\request_string( INPUT_POST, 'sale_mark', 'sanitize_text_field' ),
			'name'   => '1' === \PubliLeaf\request_string( INPUT_POST, 'sale_name', 'sanitize_text_field' ),
		);
		try {
			if ( 'settings' === $operation ) {
				Commerce\save_sale_settings( $id, $selected, $settings );
				$status = 'saved';
			} else {
				$product = Commerce\save_product( $id, $digest, 'publish' === $operation, $formats, $selected, $confirmed, $settings );
				$status  = 'publish' === $operation ? 'published' : 'created';
				// An existing product is returned as it is, whatever the form to create one said.
				if ( 'create' === $operation && ! Commerce\has_sale_settings( wc_get_product( $product ), $settings ) ) {
					$status = 'settings_kept';
				}
			}
		} catch ( Import\Epub_Error $error ) {
			$status = $error->getMessage();
		} catch ( \Exception ) {
			// Native exceptions can include internal paths. Do not send them to the browser.
		}
	}
	$args = array(
		'book'            => $id,
		'commerce_status' => $status,
		'sale_product'    => $product ?: $selected,
	);
	wp_safe_redirect( library_url( $args ) . '#publileaf-shop', 303 );
	exit;
}
