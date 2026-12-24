<?php
/**
 * Say on the plugins screen that book products are still on sale or preorders are open.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * How many products that sell a book file are published.
 */
function products_on_sale(): int {
	$query = new \WP_Query(
		array(
			'post_type'      => array( 'product', 'product_variation' ),
			'post_status'    => 'publish',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Runs on the plugins screen only.
			'meta_key'       => Commerce\RELEASE_META,
			'fields'         => 'id=>parent',
			'posts_per_page' => -1,
		)
	);
	// A variation of a product that is not published is not on sale.
	return count( array_filter( $query->posts, static fn( $post ): bool => ! $post->post_parent || 'publish' === get_post_status( $post->post_parent ) ) );
}

/**
 * What to know before PubliLeaf is deactivated, or an empty string.
 */
function deactivation_text(): string {
	$count   = products_on_sale();
	$waiting = Commerce\waiting_orders();
	$text    = array();
	if ( $count ) {
		/* translators: %s: Number of products. */
		$text[] = sprintf( _n( '%s book product is on sale.', '%s book products are on sale.', $count, 'publileaf' ), number_format_i18n( $count ) );
		$text[] = __( 'Before you deactivate PubliLeaf, set book products to draft in WooCommerce. Without PubliLeaf, their downloads are no longer checked or marked.', 'publileaf' );
	}
	if ( $waiting ) {
		/* translators: %s: Number of orders. */
		$text[] = sprintf( _n( '%s preorder is waiting for its book.', '%s preorders are waiting for their books.', $waiting, 'publileaf' ), number_format_i18n( $waiting ) );
		$text[] = __( 'While PubliLeaf is deactivated, no preordered book is delivered, and whoever pays then can download the file at once. Deliver, refund or cancel these orders first.', 'publileaf' );
	}
	return implode( ' ', $text );
}

/**
 * Print the hint under PubliLeaf's row, next to the link that deactivates it.
 */
function render_deactivation_hint(): void {
	if ( ! Commerce\available() || ! current_user_can( 'deactivate_plugins' ) ) {
		return;
	}
	$text = deactivation_text();
	if ( '' === $text ) {
		return;
	}
	echo '<tr class="plugin-update-tr active publileaf-on-sale"><td colspan="' . (int) _get_list_table( 'WP_Plugins_List_Table' )->get_column_count() . '" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>'
		. esc_html( $text );
	if ( current_user_can( 'edit_products' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		echo ' <a href="' . esc_url( admin_url( 'edit.php?post_type=product&post_status=publish' ) ) . '">' . esc_html__( 'Open products', 'publileaf' ) . '</a>';
	}
	echo '</p></div></td></tr>';
}
