<?php
/**
 * The screen that takes shop products over as books.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Address of the import screen.
 *
 * @param array $args Further query arguments.
 */
function shop_import_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => 'publileaf-shop-import' ) + $args, admin_url( 'admin.php' ) );
}

/**
 * Where the outcome of the current user's last run waits.
 */
function shop_import_result_key(): string {
	return 'publileaf_shop_import_' . get_current_user_id();
}

/**
 * What the import would take from a product, in words.
 *
 * @param \WC_Product $product Product.
 */
function shop_import_contents( \WC_Product $product ): string {
	$parts = array( __( 'Title and description', 'publileaf' ) );
	if ( $product->get_image_id() ) {
		$parts[] = __( 'picture', 'publileaf' );
	}
	$formats = array();
	foreach ( $product->is_downloadable() ? $product->get_downloads() : array() as $download ) {
		$format = strtolower( pathinfo( (string) wp_parse_url( $download->get_file(), PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		if ( in_array( $format, Commerce\IMPORT_FORMATS, true ) && '' !== Commerce\uploaded_file_path( $download->get_file() ) ) {
			$formats[ $format ] = strtoupper( $format );
		}
	}
	if ( $formats ) {
		/* translators: %s: Comma-separated file format names. */
		$parts[] = sprintf( __( 'book file (%s)', 'publileaf' ), implode( ', ', $formats ) );
	}
	return implode( ', ', $parts );
}

/**
 * What ticking the row does.
 *
 * @param \WC_Product $product Product.
 * @param int         $known   Book with the same title, or 0.
 */
function shop_import_happening( \WC_Product $product, int $known ): string {
	if ( ! $known ) {
		return shop_import_contents( $product );
	}
	/* translators: %s: Book title. */
	return sprintf( __( 'Connect with your book “%s”. No new book is made.', 'publileaf' ), get_the_title( $known ) );
}

/**
 * The list of products without a book.
 */
function render_shop_import(): void {
	if ( ! Commerce\can_import() ) {
		deny_access();
	}
	// A page number of a list has no side effects.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$page   = max( 1, isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
	$found  = Commerce\import_candidates( $page );
	$result = get_transient( shop_import_result_key() );
	delete_transient( shop_import_result_key() );
	?>
	<div class="wrap publileaf-form-screen">
		<h1><?php esc_html_e( 'Import from shop', 'publileaf' ); ?></h1>
		<p><?php esc_html_e( 'Tick the products that are books. Each becomes a private draft. The product stays as it is: its price, files and orders do not change. Nothing becomes public until you approve it.', 'publileaf' ); ?></p>
		<?php render_shop_import_result( is_array( $result ) ? $result : array() ); ?>
		<?php if ( ! $found['products'] ) : ?>
			<p><?php esc_html_e( 'There is no product without a book.', 'publileaf' ); ?></p>
		<?php else : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="publileaf_shop_import">
			<?php wp_nonce_field( 'publileaf_shop_import' ); ?>
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Product', 'publileaf' ); ?></th>
					<th scope="col"><?php esc_html_e( 'What happens', 'publileaf' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $found['products'] as $product ) : ?>
					<?php
					$id    = $product->get_id();
					$known = Commerce\title_match( $product->get_name() );
					?>
					<tr>
						<td><label>
							<input type="checkbox" name="products[<?php echo esc_attr( (string) $id ); ?>]" value="<?php echo esc_attr( (string) $known ); ?>">
							<?php echo wp_kses_post( $product->get_image( array( 40, 60 ), array( 'style' => 'vertical-align:middle;margin:0 8px' ) ) ); ?>
							<strong><?php echo esc_html( $product->get_name() ); ?></strong>
						</label></td>
						<td><?php echo esc_html( shop_import_happening( $product, $known ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p><button class="button button-primary"><?php esc_html_e( 'Import the ticked products', 'publileaf' ); ?></button></p>
		</form>
			<?php
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => shop_import_url( array( 'paged' => '%#%' ) ),
						'format'  => '',
						'current' => $page,
						'total'   => $found['pages'],
					)
				)
			);
			?>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Say what the last run did.
 *
 * @param array $result 'books' by ID, 'connected' count, 'failed', 'started' and 'skipped' names.
 */
function render_shop_import_result( array $result ): void {
	if ( ! $result ) {
		return;
	}
	if ( $result['books'] ) {
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'These drafts were made. Add the author and check the details:', 'publileaf' ) . '</p><ul>';
		foreach ( $result['books'] as $book ) {
			echo '<li><a href="' . esc_url( book_url( $book ) ) . '">' . esc_html( get_the_title( $book ) ) . '</a></li>';
		}
		echo '</ul></div>';
	}
	if ( $result['connected'] ) {
		/* translators: %d: Number of products. */
		echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( _n( '%d product was connected with its book.', '%d products were connected with their books.', $result['connected'], 'publileaf' ), $result['connected'] ) ) . '</p></div>';
	}
	if ( $result['skipped'] ) {
		/* translators: %s: Comma-separated file names. */
		echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'These sale files could not be copied into the book. Upload them in the book if you need them: %s', 'publileaf' ), implode( ', ', $result['skipped'] ) ) ) . '</p></div>';
	}
	if ( ! empty( $result['started'] ) ) {
		/* translators: %s: Comma-separated product names. */
		echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'Another account started to import these products and did not finish. Ask that person or an administrator to import them: %s', 'publileaf' ), implode( ', ', $result['started'] ) ) ) . '</p></div>';
	}
	if ( $result['failed'] ) {
		/* translators: %s: Comma-separated product names. */
		echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'These products were not imported. Reload the list and try again: %s', 'publileaf' ), implode( ', ', $result['failed'] ) ) ) . '</p></div>';
	}
}

/**
 * Take over or connect the ticked products.
 */
function save_shop_import(): never {
	if ( ! Commerce\can_import() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_shop_import' );
	$chosen = filter_input( INPUT_POST, 'products', FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY );
	$result = array(
		'books'     => array(),
		'connected' => 0,
		'skipped'   => array(),
		'failed'    => array(),
		'started'   => array(),
	);
	foreach ( array_slice( is_array( $chosen ) ? $chosen : array(), 0, Commerce\IMPORTS_PER_PAGE, true ) as $product_id => $book_id ) {
		// Copying a large book takes longer than a usual request.
		wc_set_time_limit( 120 );
		try {
			if ( $book_id > 0 ) {
				Commerce\link_product( (int) $product_id, (int) $book_id );
				++$result['connected'];
			} else {
				$imported          = Commerce\import_product( (int) $product_id );
				$result['books'][] = $imported['book'];
				$result['skipped'] = array_merge( $result['skipped'], $imported['skipped'] );
			}
		} catch ( Import\Epub_Error $error ) {
			// A second send of the same form finds its products connected already.
			if ( 'product_linked' !== $error->getMessage() ) {
				// A title is only said for a product this account may see.
				$visible           = wc_get_product( (int) $product_id ) && current_user_can( 'edit_post', (int) $product_id );
				$list              = 'import_started' === $error->getMessage() ? 'started' : 'failed';
				$result[ $list ][] = $visible ? get_the_title( (int) $product_id ) : '#' . (int) $product_id;
			}
		}
		set_transient( shop_import_result_key(), $result, HOUR_IN_SECONDS );
	}
	wp_safe_redirect( shop_import_url(), 303 );
	exit;
}

/**
 * The connected product on the book's screen, with the way to disconnect it.
 *
 * @param int $book_id Book.
 */
function render_linked_product( int $book_id ): void {
	$id = (int) get_post_meta( $book_id, Commerce\LINKED_META, true );
	if ( ! $id || ! Commerce\can_import() ) {
		return;
	}
	// A deleted product, or one this account may not see, is only a number.
	$visible = wc_get_product( $id ) && current_user_can( 'edit_post', $id );
	?>
	<p>
		<?php
		/* translators: %s: Product name. */
		echo esc_html( sprintf( __( 'This book is connected with the shop product “%s”. Once the product is published and the book page is approved, the page shows its price and leads there.', 'publileaf' ), $visible ? get_the_title( $id ) : '#' . $id ) );
		?>
		<?php if ( $visible ) : ?>
			<a href="<?php echo esc_url( (string) get_edit_post_link( $id, 'raw' ) ); ?>"><?php esc_html_e( 'Edit product', 'publileaf' ); ?></a>
		<?php endif; ?>
	</p>
	<?php
	if ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		echo '<p>' . esc_html__( 'This book is online. Ask someone who may publish books.', 'publileaf' ) . '</p>';
		return;
	}
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_shop_unlink">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<?php wp_nonce_field( 'publileaf_shop_unlink_' . $book_id ); ?>
		<p><button class="button"><?php esc_html_e( 'Disconnect product', 'publileaf' ); ?></button></p>
	</form>
	<?php
}

/**
 * Disconnect a book from its product.
 */
function save_shop_unlink(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Commerce\can_import() || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_shop_unlink_' . $book_id );
	// The button is not shown then; a page opened before the book went online can still send it.
	if ( Catalogue\public_listing( $book_id ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		deny_access();
	}
	Commerce\unlink_product( $book_id );
	wp_safe_redirect( library_url( array( 'book' => $book_id ) ) . '#publileaf-shop', 303 );
	exit;
}
