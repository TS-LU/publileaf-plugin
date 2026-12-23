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

function render_book_commerce( int $book_id ): void {
	if ( ! Commerce\can_manage() ) {
		return;
	}
	$edition = Import\edition( $book_id );
	$digest  = $edition['digest'] ?? '';
	$status  = filter_input( INPUT_GET, 'commerce_status' );
	$messages = array(
		'created'                  => __( 'WooCommerce product draft is ready.', 'publileaf' ),
		'published'                => __( 'WooCommerce product is published and linked to this book.', 'publileaf' ),
		'directory_unapproved'     => __( 'Approve the private folder in WooCommerce before offering this edition. PubliLeaf → Setup shows how.', 'publileaf' ),
		'force_downloads_required' => __( 'Select Force Downloads in WooCommerce before offering this edition.', 'publileaf' ),
		'product_not_ready'        => __( 'Check the product price and publication permissions in WooCommerce.', 'publileaf' ),
		'listing_required'          => __( 'Approve the catalogue entry before offering this edition.', 'publileaf' ),
		'storage_elsewhere'        => __( 'The private folder belongs to another website or an earlier address of this one, so nothing was changed. Ask the person who manages this website to look at PubliLeaf → Setup.', 'publileaf' ),
		'file_unchecked'           => __( 'Nothing was changed, because a file was not checked when the catalogue entry was approved. Check it and approve the entry again, or tick the box to sell it anyway.', 'publileaf' ),
	);
	?>
	<h2 id="publileaf-shop"><?php esc_html_e( 'WooCommerce book sale', 'publileaf' ); ?></h2>
	<?php if ( is_string( $status ) && '' !== $status ) : ?>
		<div class="notice <?php echo in_array( $status, array( 'created', 'published' ), true ) ? 'notice-success' : 'notice-warning'; ?> inline"><p><?php echo esc_html( $messages[ $status ] ?? __( 'The product could not be updated. Check the edition and store settings.', 'publileaf' ) ); ?></p></div>
	<?php endif; ?>
	<?php if ( '' === $digest || ! Catalogue\public_listing( $book_id ) ) : ?>
		<p><?php esc_html_e( 'Upload a private book edition and approve its catalogue entry before creating a product.', 'publileaf' ); ?></p>
		<?php return; ?>
	<?php endif; ?>
	<?php
	$selected = (int) filter_input( INPUT_GET, 'sale_product', FILTER_VALIDATE_INT );
	$products = get_posts(
		array(
			'post_type'      => 'product',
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
			if ( ! is_array( $record ) || $book_id !== ( $record['book'] ?? null ) || ! current_user_can( 'edit_product', $product->get_id() ) ) {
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
			if ( ! $item || ! current_user_can( 'edit_product', $product_id ) ) {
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
		<button class="button" name="product_operation" value="create"><?php esc_html_e( 'Create WooCommerce draft', 'publileaf' ); ?></button>
	</form>
	<?php if ( $product ) : ?>
		<h3><?php echo esc_html( $product->get_name() . ' · #' . $product->get_id() ); ?></h3>
		<p><a href="<?php echo esc_url( get_edit_post_link( $product->get_id(), 'raw' ) ); ?>"><?php esc_html_e( 'Edit price and download settings in WooCommerce', 'publileaf' ); ?></a></p>
		<?php if ( current_user_can( 'publish_products' ) ) : ?>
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
 * Whether a product holds a file that nobody checked and that nobody chose to sell anyway.
 *
 * @param int         $book_id Book.
 * @param \WC_Product $product Book product.
 */
function product_has_unchecked_files( int $book_id, \WC_Product $product ): bool {
	$record = (array) $product->get_meta( Commerce\RELEASE_META );
	try {
		return 'publish' !== $product->get_status() && ! Commerce\release_marked( Commerce\ACCEPTED_META, $product->get_id(), $record )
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
 * @return bool Whether one of the files offered was not checked.
 */
function render_additional_formats( int $book_id, string $current_format ): bool {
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
			<select id="publileaf-sale-<?php echo esc_attr( $format ); ?>" name="sale_formats[<?php echo esc_attr( $format ); ?>]">
				<option value=""><?php esc_html_e( 'Do not include', 'publileaf' ); ?></option>
				<?php foreach ( $choices as $digest => $file ) : ?>
					<?php
					$label = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $file['modified'] ) . ' · ' . substr( $digest, 0, 12 );
					if ( ! Catalogue\file_was_reviewed( $book_id, $format, $digest ) ) {
						$unchecked = true;
						$label    .= ' · ' . __( 'not checked', 'publileaf' );
					}
					?>
					<option value="<?php echo esc_attr( $digest ); ?>"><?php echo esc_html( $label ); ?></option>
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
	$digest    = filter_input( INPUT_POST, 'sale_edition' );
	$operation = filter_input( INPUT_POST, 'product_operation' );
	$selected  = (int) filter_input( INPUT_POST, 'sale_product', FILTER_VALIDATE_INT );
	$formats   = filter_input( INPUT_POST, 'sale_formats', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY ) ?? array();
	$product   = 0;
	$status    = 'failed';
	if ( is_string( $digest ) && is_array( $formats ) && in_array( $operation, array( 'create', 'publish' ), true ) ) {
		$confirmed = '1' === filter_input( INPUT_POST, 'sale_unchecked' );
		try {
			$product = Commerce\save_product( $id, $digest, 'publish' === $operation, $formats, $selected, $confirmed );
			$status = 'publish' === $operation ? 'published' : 'created';
		} catch ( Import\Epub_Error $error ) {
			$status = $error->getMessage();
		} catch ( \Exception ) {
			// Native exceptions can include internal paths. Do not send them to the browser.
		}
	}
	$args = array( 'book' => $id, 'commerce_status' => $status, 'sale_product' => $product ?: $selected );
	wp_safe_redirect( library_url( $args ) . '#publileaf-shop', 303 );
	exit;
}
