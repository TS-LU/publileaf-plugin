<?php
/**
 * Tell buyers how to get a bought book onto their device.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Formats of the book files a product sells, by the ID of the download.
 *
 * @param mixed $product Product.
 * @return array<string, string>
 */
function sold_formats( $product ): array {
	$record = $product instanceof \WC_Product ? $product->get_meta( RELEASE_META ) : null;
	try {
		return is_array( $record ) ? array_map( static fn( array $file ): string => $file['format'], release_files( $record ) ) : array();
	} catch ( Import\Epub_Error ) {
		return array();
	}
}

/**
 * Formats of the books among downloads that a buyer has access to.
 *
 * @param array $downloads Downloads as WooCommerce lists them, with 'product_id' and 'download_id'.
 * @return string[]
 */
function download_formats( array $downloads ): array {
	$formats = array();
	foreach ( $downloads as $download ) {
		$formats[] = sold_formats( wc_get_product( $download['product_id'] ?? 0 ) )[ $download['download_id'] ?? '' ] ?? '';
	}
	return array_unique( array_filter( $formats ) );
}

/**
 * Formats of the books in an order that can be downloaded now.
 *
 * @param mixed $order Order.
 * @return string[]
 */
function order_formats( $order ): array {
	return $order instanceof \WC_Order && $order->is_download_permitted() ? download_formats( $order->get_downloadable_items() ) : array();
}

/**
 * What to do with each format, in plain sentences.
 *
 * @param string[] $formats Formats.
 * @return array<string, string>
 */
function buyer_help( array $formats ): array {
	$help = array(
		'epub' => __( 'On a phone, tablet or computer, open the file with a reading app such as Apple Books. For a tolino or Kobo, connect the e-reader by cable and copy the file onto it. For a Kindle, use Amazon’s “Send to Kindle”.', 'publileaf' ),
		'pdf'  => __( 'Opens on any computer, tablet or phone. The pages keep their size, so a large screen is best.', 'publileaf' ),
		'cbz'  => __( 'Open the comic with a comic reading app on a phone, tablet or computer. Some e-readers also take the file by cable.', 'publileaf' ),
	);
	return array_intersect_key( $help, array_flip( $formats ) );
}

/**
 * Print the help on a shop page.
 *
 * @param string[] $formats Formats.
 */
function render_buyer_help( array $formats ): void {
	$help = buyer_help( $formats );
	if ( ! $help ) {
		return;
	}
	echo '<details class="publileaf-buyer-help"><summary>' . esc_html__( 'How to get your book onto your device', 'publileaf' ) . '</summary>';
	echo '<p>' . esc_html__( 'Download the file and keep a copy of it, because the shop may limit how often and how long you can download it.', 'publileaf' ) . '</p><ul>';
	foreach ( $help as $format => $text ) {
		echo '<li><strong>' . esc_html( strtoupper( $format ) ) . ':</strong> ' . esc_html( $text ) . '</li>';
	}
	echo '</ul></details>';
}

/**
 * Help on the order page and after checkout, once the order can be downloaded.
 *
 * @param mixed $order Order.
 */
function order_buyer_help( $order ): void {
	render_buyer_help( order_formats( $order ) );
}

/**
 * Help under the list of downloads in the account.
 *
 * @param mixed $has_downloads Whether the list has entries.
 */
function account_buyer_help( $has_downloads ): void {
	render_buyer_help( $has_downloads ? download_formats( wc_get_customer_available_downloads( get_current_user_id() ) ) : array() );
}

/**
 * Help in the email that brings the downloads.
 *
 * @param mixed $order         Order.
 * @param bool  $sent_to_admin Whether the shop gets this email.
 * @param bool  $plain_text    Whether the email has no markup.
 */
function email_buyer_help( $order, bool $sent_to_admin = false, bool $plain_text = false ): void {
	$help = $sent_to_admin ? array() : buyer_help( order_formats( $order ) );
	if ( ! $help ) {
		return;
	}
	$title = __( 'How to get your book onto your device', 'publileaf' );
	echo $plain_text ? "\n" . esc_html( $title ) . "\n" : '<p><strong>' . esc_html( $title ) . '</strong></p>';
	foreach ( $help as $format => $text ) {
		$line = strtoupper( $format ) . ': ' . $text;
		echo $plain_text ? esc_html( $line ) . "\n" : '<p>' . esc_html( $line ) . '</p>';
	}
}
