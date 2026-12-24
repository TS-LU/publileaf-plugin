<?php
/**
 * What discourages passing sold copies on, without DRM: a download limit, an expiry date and, if
 * chosen for a book product, a mark with a code of the order in every copy.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Import;
use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

// On a product: copies bought from now on are marked.
const MARK_META = '_publileaf_mark_copies';
// On a product: the owner page of those copies also names the buyer.
const NAME_META = '_publileaf_mark_name';
// On an order: the code of its marked copies, and for each book product whether it was marked.
const COPY_CODE_META     = '_publileaf_copy_code';
const COPY_PRODUCTS_META = '_publileaf_copy_products';
const COPY_FAILED_META   = '_publileaf_copy_failed';
// The choice "Copy code" in the order search.
// On an order line: the buyer was shown, before ordering, that the copy will name them.
const NAME_ANNOUNCED_META = '_publileaf_name_announced';
// How long a download waits for another one of the same file.
const COPY_WAIT_SECONDS = 10;
// Marked copies of one bought file that may be on their way at once.
const COPY_SLOTS         = 4;
const COPY_SEARCH_FILTER = 'publileaf_copy';
const MARKED_FORMATS     = array( 'epub', 'cbz' );
// What a new book product gets. 0 means no limit.
const DEFAULT_SALE_SETTINGS = array(
	'limit'  => 5,
	'expiry' => 365,
	'mark'   => false,
	'name'   => false,
);

/**
 * A number of downloads or days from a form; 0 means no limit.
 *
 * @param mixed $value    Entered value.
 * @param int   $fallback Used when the value is not a whole number.
 */
function copy_number( $value, int $fallback ): int {
	$value = is_scalar( $value ) ? trim( (string) $value ) : '';
	return ctype_digit( $value ) ? min( 3650, (int) $value ) : $fallback;
}

/**
 * Give a book product its limits and its copy mark. They apply to orders paid afterwards.
 *
 * @param \WC_Product $product  Book product.
 * @param array       $settings 'limit', 'expiry', 'mark' and 'name' as chosen.
 * @param array       $fallback Used where nothing usable was chosen.
 */
function apply_sale_settings( \WC_Product $product, array $settings = array(), array $fallback = DEFAULT_SALE_SETTINGS ): void {
	$limit  = copy_number( $settings['limit'] ?? null, $fallback['limit'] );
	$expiry = copy_number( $settings['expiry'] ?? null, $fallback['expiry'] );
	// WooCommerce writes no limit as -1.
	$product->set_download_limit( $limit > 0 ? $limit : -1 );
	$product->set_download_expiry( $expiry > 0 ? $expiry : -1 );
	if ( isset( $settings['price'] ) ) {
		apply_price( $product, $settings['price'] );
	}
	if ( $settings['mark'] ?? $fallback['mark'] ) {
		$product->update_meta_data( MARK_META, 'yes' );
	} else {
		$product->delete_meta_data( MARK_META );
	}
	if ( $settings['name'] ?? $fallback['name'] ) {
		$product->update_meta_data( NAME_META, 'yes' );
	} else {
		$product->delete_meta_data( NAME_META );
	}
}

/**
 * The limits and the copy mark a product has now.
 *
 * @param \WC_Product $product Book product.
 */
function sale_settings( \WC_Product $product ): array {
	return array(
		'limit'  => max( 0, (int) $product->get_download_limit() ),
		'expiry' => max( 0, (int) $product->get_download_expiry() ),
		'mark'   => 'yes' === $product->get_meta( MARK_META ),
		'name'   => 'yes' === $product->get_meta( NAME_META ),
	);
}

/**
 * Change limits, copy mark and, if given, the price of an existing product of a book.
 *
 * @param int   $book_id    Book.
 * @param int   $product_id Product made from it.
 * @param array $settings   'limit', 'expiry' and 'mark' as chosen, and optionally 'price' from read_price().
 * @throws Import\Epub_Error 'forbidden' or 'product_not_ready'.
 */
function save_sale_settings( int $book_id, int $product_id, array $settings ): void {
	if ( ! can_manage() ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	Import\with_edition_lock(
		$book_id,
		static function () use ( $book_id, $product_id, $settings ): void {
			$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
			$record  = $product ? $product->get_meta( RELEASE_META ) : null;
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability for one product.
			if ( ! is_array( $record ) || ( $record['book'] ?? null ) !== $book_id || ! can_edit_product( $product_id ) ) {
				throw new Import\Epub_Error( 'product_not_ready' );
			}
			apply_sale_settings( $product, $settings, sale_settings( $product ) );
			$product->save();
		}
	);
}

/**
 * Whether a product already has what was chosen; an empty field stands for the default.
 *
 * @param \WC_Product $product  Book product.
 * @param array       $settings 'limit', 'expiry' and 'mark' as chosen.
 */
function has_sale_settings( \WC_Product $product, array $settings ): bool {
	$current = sale_settings( $product );
	return copy_number( $settings['limit'] ?? null, DEFAULT_SALE_SETTINGS['limit'] ) === $current['limit']
		&& copy_number( $settings['expiry'] ?? null, DEFAULT_SALE_SETTINGS['expiry'] ) === $current['expiry']
		&& (bool) ( $settings['mark'] ?? false ) === $current['mark']
		&& (bool) ( $settings['name'] ?? false ) === $current['name'];
}

/**
 * Whether new copies of a product are marked.
 *
 * @param \WC_Product $product Any product.
 */
function marks_copies( \WC_Product $product ): bool {
	if ( 'yes' !== $product->get_meta( MARK_META ) ) {
		return false;
	}
	try {
		// Buyers are told before the file is there.
		if ( awaits_file( $product->get_id(), $product->get_meta( RELEASE_META ) ) ) {
			return true;
		}
		return (bool) array_intersect( MARKED_FORMATS, array_column( release_files( (array) $product->get_meta( RELEASE_META ) ), 'format' ) );
	} catch ( Import\Epub_Error ) {
		return false;
	}
}

/**
 * Whether new copies of a product also name the buyer.
 *
 * @param \WC_Product $product Any product.
 */
function names_buyer( \WC_Product $product ): bool {
	return 'yes' === $product->get_meta( NAME_META ) && marks_copies( $product );
}

/**
 * The name for the owner page: the billing name of the order, unless it was anonymised.
 *
 * @param \WC_Order $order Order.
 */
function buyer_name( \WC_Order $order ): string {
	if ( 'yes' === $order->get_meta( '_anonymized' ) ) {
		return '';
	}
	// Characters that XML and the picture cannot hold are dropped.
	$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F\x{FFFE}\x{FFFF}]+/u', ' ', $order->get_formatted_billing_full_name() ) );
	// Long enough for any real name, short enough for the page.
	return 1 === preg_match( '/\A.{0,60}/us', $name, $start ) ? trim( $start[0] ) : '';
}

/**
 * The code of an order, or an empty string when none of its copies are marked.
 *
 * Reads the order anew, because the object an email was started with can be older than the code.
 *
 * @param \WC_Order $order Order.
 */
function copy_code( \WC_Order $order ): string {
	$current = wc_get_order( $order->get_id() );
	return $current ? (string) $current->get_meta( COPY_CODE_META ) : '';
}

/**
 * Note on the order line that the buyer was told their name will be in the copy. Both checkouts
 * build their lines from the cart, which shows it. A later change of the product, or an order made
 * by hand, does not put a name into a file.
 *
 * @param mixed $item Order line being made from the cart.
 * @param mixed $key  Cart item key.
 * @param mixed $values Cart item.
 */
function note_announced_name( $item, $key = '', $values = array() ): void {
	$product = $values['data'] ?? null;
	if ( ! $item instanceof \WC_Order_Item_Product ) {
		return;
	}
	if ( $product instanceof \WC_Product && names_buyer( $product ) ) {
		$item->update_meta_data( NAME_ANNOUNCED_META, 'yes' );
	} else {
		$item->delete_meta_data( NAME_ANNOUNCED_META );
	}
}

/**
 * Settle the mark of a book that somebody gives a buyer by hand without it being ordered.
 *
 * What was ordered is settled with its payment, except for a line added to the order afterwards.
 *
 * @param mixed $download Permission about to be saved, returned unchanged.
 * @param mixed $product  Product of the permission.
 * @param mixed $order    Order it is given for.
 */
function note_given_copy( $download, $product = null, $order = null ) {
	if ( $product instanceof \WC_Product && $order instanceof \WC_Order && is_array( $product->get_meta( RELEASE_META ) ) ) {
		$settled = is_array( $order->get_meta( COPY_PRODUCTS_META ) ) || $order->get_data_store()->get_download_permissions_granted( $order );
		foreach ( $settled ? array() : $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && in_array( $product->get_id(), array( $item->get_product_id(), $item->get_variation_id() ), true ) ) {
				return $download;
			}
		}
		settle_copies( $order->get_id(), $product );
	}
	return $download;
}

/**
 * Settle at the time of payment which books of an order are marked, so that a later change of a
 * product does not change what this buyer gets.
 *
 * @param int $order_id Order whose download permissions were just granted.
 */
function note_order_copy( $order_id ): void {
	settle_copies( (int) $order_id );
}

/**
 * Decide what is still open for an order, one request at a time: two notices of the same payment
 * must not make two codes.
 *
 * @param int              $order_id Order.
 * @param \WC_Product|null $given    Book given by hand, instead of the ordered ones.
 */
function settle_copies( int $order_id, ?\WC_Product $given = null ): void {
	static $late = array();

	$name = download_lock_name( $order_id ) . '_order';
	// A payment is not held up for good: after one wait it goes on without the lock.
	$late[ $name ] = '0' === database_lock( $name, empty( $late[ $name ] ) ? COPY_WAIT_SECONDS : 0 );
	try {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			// Another request may have decided while this one waited.
			$order->read_meta_data( true );
			decide_copies( $order, $given );
		}
	} finally {
		database_unlock( $name );
	}
}

/**
 * Note on an order which of its books are marked, and give it a code if one is.
 *
 * @param \WC_Order        $order Order as it is now.
 * @param \WC_Product|null $given Book given by hand, instead of the ordered ones.
 */
function decide_copies( \WC_Order $order, ?\WC_Product $given ): void {
	$decided = $order->get_meta( COPY_PRODUCTS_META );
	$decided = is_array( $decided ) ? $decided : array();
	$known   = count( $decided );
	if ( $given && ! isset( $decided[ $given->get_id() ] ) ) {
		$decided[ $given->get_id() ] = marks_copies( $given ) ? 'yes' : 'no';
	}
	foreach ( $given ? array() : $order->get_items() as $item ) {
		$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : false;
		if ( $product && ! isset( $decided[ $product->get_id() ] ) && is_array( $product->get_meta( RELEASE_META ) ) ) {
			$marked                        = 'yes' === $item->get_meta( NAME_ANNOUNCED_META ) && names_buyer( $product ) ? 'name' : 'yes';
			$decided[ $product->get_id() ] = marks_copies( $product ) ? $marked : 'no';
		}
	}
	if ( count( $decided ) === $known ) {
		return;
	}
	if ( array_intersect( array( 'yes', 'name' ), $decided ) && '' === (string) $order->get_meta( COPY_CODE_META ) ) {
		// Random, so that it says nothing about the buyer or the order number.
		$order->update_meta_data( COPY_CODE_META, strtoupper( implode( '-', str_split( bin2hex( random_bytes( 6 ) ), 4 ) ) ) );
	}
	$order->update_meta_data( COPY_PRODUCTS_META, $decided );
	$order->save();
}

/**
 * The file to send for a download: a marked copy that lives as long as the request, or the file itself.
 *
 * @param string      $path     Checked file of the edition.
 * @param mixed       $order    Order of the download.
 * @param \WC_Product $product  Product of the download.
 * @param mixed       $download Permission the download runs on.
 * @throws Import\Epub_Error 'copy_mark_failed'; an unmarked file is then not sent instead.
 */
function marked_download( string $path, $order, \WC_Product $product, $download = null ): string {
	if ( ! $order instanceof \WC_Order ) {
		return $path;
	}
	$format  = pathinfo( $path, PATHINFO_EXTENSION );
	$decided = $order->get_meta( COPY_PRODUCTS_META );
	$mode    = is_array( $decided ) ? (string) ( $decided[ $product->get_id() ] ?? '' ) : '';
	$marked  = in_array( $format, MARKED_FORMATS, true ) && ( 'yes' === $mode || 'name' === $mode );
	// The shop refuses these after asking for the path. No copy is written for them, and the name
	// of no file makes sure that nothing is sent should the shop ever let one through.
	$refused = $marked ? $path . '.refused' : $path;
	if ( download_will_be_refused( $order, $download ) ) {
		return $refused;
	}
	$permission = $download instanceof \WC_Customer_Download ? (int) $download->get_id() : 0;
	if ( $permission && $marked ) {
		// Each copy takes room until it is sent, so only a few of one bought file exist at once.
		if ( ! hold_copy_slot( $permission ) ) {
			throw new Import\Epub_Error( 'copy_mark_failed' );
		}
		// Downloads may have been used up while this request waited.
		$download->get_data_store()->read( $download );
		if ( download_will_be_refused( $order, $download ) ) {
			return $refused;
		}
	}
	// Made before the lock below, so that no request waits while another one writes its copy.
	$file = $marked ? make_marked_copy( $path, $order, $format, $mode ) : $path;
	if ( $permission ) {
		// The shop counts after this and only then sends. One request at a time gets that far,
		// so that requests sent together cannot all pass the count.
		if ( ! lock_download( $permission ) ) {
			throw new Import\Epub_Error( 'copy_mark_failed' );
		}
		// The shop goes on to check and count on this same object, so it is read anew rather than
		// compared with a second one.
		$download->get_data_store()->read( $download );
		if ( download_will_be_refused( $order, $download ) ) {
			return $refused;
		}
	}
	return $file;
}

/**
 * A marked copy of a file that lives as long as the request.
 *
 * @param string    $path   Checked file of the edition.
 * @param \WC_Order $order  Order of the download.
 * @param string    $format 'epub' or 'cbz'.
 * @param string    $mode   'yes', or 'name' to name the buyer too.
 * @throws Import\Epub_Error 'copy_mark_failed'.
 */
function make_marked_copy( string $path, \WC_Order $order, string $format, string $mode ): string {
	try {
		$code = (string) $order->get_meta( COPY_CODE_META );
		wc_set_time_limit( 120 );
		$switched = switch_to_locale( get_locale() );
		$heading  = __( 'Your copy', 'publileaf' );
		$notice   = __( 'This copy was made for one order and carries the code below. It names no person. Please do not pass it on.', 'publileaf' );
		$name     = 'name' === $mode ? buyer_name( $order ) : '';
		if ( '' !== $name ) {
			/* translators: %s: Name of the buyer. */
			$notice = sprintf( __( 'This copy was made for %s and carries the code below. Please do not pass it on.', 'publileaf' ), $name );
		}
		$language = str_replace( '_', '-', '' === Localization\interface_language() ? get_locale() : Localization\interface_language() );
		if ( $switched ) {
			restore_previous_locale();
		}
		return Import\marked_copy( $path, $format, $code, $heading, $notice, $language );
	} catch ( \Throwable ) {
		note_failed_copy( $order );
		throw new Import\Epub_Error( 'copy_mark_failed' );
	}
}

/**
 * Hold a download permission while the shop counts the download.
 *
 * @param int $permission Id of the download permission.
 */
function lock_download( int $permission ): bool {
	$name = download_lock_name( $permission );
	if ( '0' === database_lock( $name, COPY_WAIT_SECONDS ) ) {
		return false;
	}
	$GLOBALS['publileaf_download_lock'] = $name;
	return true;
}

/**
 * Hold whatever a copy is made for until the request ends or database_unlock() gives it back.
 *
 * @param string $what Short name, unique for the link or task.
 */
function lock_copy( string $what ): bool {
	return '0' !== database_lock( download_lock_name( $what ), COPY_WAIT_SECONDS );
}

/**
 * Let the next request for the same bought file pass. The shop asks for the download method after
 * it counted and before it sends, so no request waits for a running transfer.
 *
 * @param mixed $method Download method, returned unchanged.
 */
function release_download_lock( $method ) {
	if ( isset( $GLOBALS['publileaf_download_lock'] ) ) {
		database_unlock( $GLOBALS['publileaf_download_lock'] );
		unset( $GLOBALS['publileaf_download_lock'] );
	}
	return $method;
}

/**
 * Hold one of the places for a marked copy of a bought file until the request ends.
 *
 * @param int $permission Id of the download permission.
 */
function hold_copy_slot( int $permission ): bool {
	for ( $round = 0; $round <= COPY_WAIT_SECONDS; ++$round ) {
		for ( $slot = 0; $slot < COPY_SLOTS; ++$slot ) {
			if ( '0' !== database_lock( download_lock_name( $permission ) . '_' . $slot, 0 ) ) {
				return true;
			}
		}
		// Waiting on one place in turn is the pause before all of them are tried again.
		if ( $round < COPY_WAIT_SECONDS && '0' !== database_lock( download_lock_name( $permission ) . '_' . ( $round % COPY_SLOTS ), 1 ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Name of the database lock of a download permission or link, apart from other websites on the server.
 *
 * @param int|string $what Id of the download permission, or another short name.
 */
function download_lock_name( int|string $what ): string {
	global $wpdb;
	return 'publileaf_copy_' . md5( DB_NAME . $wpdb->prefix ) . '_' . $what;
}

/**
 * Take a named lock of the database, which the end of the request releases at the latest.
 *
 * A database without named locks answers nothing; it must not stop every download.
 *
 * @param string $name    Lock name.
 * @param int    $seconds How long to wait for it.
 * @return string|null '1' when held, '0' when another request holds it.
 */
function database_lock( string $name, int $seconds ): ?string {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$answer = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $seconds ) );
	if ( '1' === $answer ) {
		register_shutdown_function( __NAMESPACE__ . '\\database_unlock', $name );
	}
	return $answer;
}

/**
 * Give a named lock back.
 *
 * @param string $name Lock name.
 */
function database_unlock( string $name ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
}

/**
 * The checks of WooCommerce's download handler that follow the question for the path.
 *
 * @param \WC_Order $order    Order of the download.
 * @param mixed     $download Permission the download runs on.
 */
function download_will_be_refused( \WC_Order $order, $download ): bool {
	if ( ! $order->is_download_permitted() ) {
		return true;
	}
	if ( ! $download instanceof \WC_Customer_Download ) {
		return false;
	}
	// A shop may ask buyers with an account to log in first.
	if ( $download->get_user_id() && 'yes' === get_option( 'woocommerce_downloads_require_login' )
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability for a bought file.
		&& ( ! is_user_logged_in() || ! current_user_can( 'download_file', $download ) ) ) {
		return true;
	}
	$remaining = $download->get_downloads_remaining();
	$expires   = $download->get_access_expires();
	// A range request may finish a download that used up the last one.
	return ( '' !== $remaining && 0 >= (int) $remaining && ! isset( $_SERVER['HTTP_RANGE'] ) )
		|| ( $expires && $expires->getTimestamp() < strtotime( 'midnight', time() ) );
}

/**
 * Tell the shop once that a buyer got no file.
 *
 * @param \WC_Order $order Order of the download.
 */
function note_failed_copy( \WC_Order $order ): void {
	if ( $order->get_meta( COPY_FAILED_META ) ) {
		return;
	}
	$order->update_meta_data( COPY_FAILED_META, 'yes' );
	$order->save();
	$order->add_order_note( __( 'PubliLeaf could not prepare a marked copy for a download of this order, so no file was sent. Check the free disk space of the server and PubliLeaf → Setup. If it keeps failing, send the buyer the file yourself.', 'publileaf' ) );
}

/**
 * Tell buyers before they order.
 */
function copy_mark_product_note(): void {
	global $product;
	$note = $product instanceof \WC_Product ? copy_mark_note( $product ) : '';
	if ( '' !== $note ) {
		echo '<p class="publileaf-copy-note">' . esc_html( $note ) . '</p>';
	}
}

/**
 * What the product page says about the mark, or an empty string.
 *
 * @param \WC_Product $product Product.
 */
function copy_mark_note( \WC_Product $product ): string {
	if ( names_buyer( $product ) ) {
		return __( 'Each downloaded EPUB or comic of this book shows your name and a code of your order.', 'publileaf' );
	}
	return marks_copies( $product ) ? __( 'Each downloaded EPUB or comic of this book carries a code of your order, without your name or address.', 'publileaf' ) : '';
}

/**
 * Say in cart and checkout that a book will show the buyer's name, because a buyer can get there
 * without seeing the product page.
 *
 * @param array $data Details shown with the cart item.
 * @param array $item Cart item.
 */
function copy_mark_cart_note( array $data, array $item ): array {
	$product = $item['data'] ?? null;
	if ( $product instanceof \WC_Product && names_buyer( $product ) ) {
		$data[] = array(
			'key'   => __( 'Copy mark', 'publileaf' ),
			'value' => __( 'EPUB and comic files show your name', 'publileaf' ),
		);
	}
	return $data;
}

/**
 * Repeat the code in the order email.
 *
 * @param mixed $order         Order.
 * @param bool  $sent_to_admin Whether the shop gets this email.
 * @param bool  $plain_text    Whether the email has no markup.
 */
function copy_mark_email_note( $order, bool $sent_to_admin = false, bool $plain_text = false ): void {
	$code = $order instanceof \WC_Order ? copy_code( $order ) : '';
	if ( '' === $code ) {
		return;
	}
	/* translators: %s: Order code. */
	$text = sprintf( __( 'Marked books of this order carry the code %s in their EPUB and comic files.', 'publileaf' ), $code );
	echo $plain_text ? "\n" . esc_html( $text ) . "\n" : '<p>' . esc_html( $text ) . '</p>';
}

/**
 * Show the code on the order screen.
 *
 * @param \WC_Order $order Order.
 */
function copy_mark_admin_note( \WC_Order $order ): void {
	$code = copy_code( $order );
	if ( '' !== $code ) {
		/* translators: %s: Order code. */
		echo '<p class="publileaf-copy-code">' . esc_html( sprintf( __( 'Copy code: %s', 'publileaf' ), $code ) ) . '</p>';
	}
}

/**
 * Let the order search find the order of a copy by its code.
 *
 * @param string[] $keys Order fields that are searched.
 */
function search_copy_codes( array $keys ): array {
	$keys[] = COPY_CODE_META;
	return $keys;
}

/**
 * Offer the code as its own choice in the order search, which also works where the shop searches
 * orders with a full text index and leaves other order fields out.
 *
 * @param array $choices Choices of the order search.
 */
function copy_search_choice( array $choices ): array {
	$choices[ COPY_SEARCH_FILTER ] = __( 'Copy code', 'publileaf' );
	return $choices;
}

/**
 * The search behind that choice.
 *
 * @param mixed  $where  Condition so far.
 * @param mixed  $term   Searched text.
 * @param string $choice Chosen search.
 * @param mixed  $query  Order query.
 */
function copy_search_condition( $where, $term, string $choice, $query ) {
	global $wpdb;
	if ( COPY_SEARCH_FILTER !== $choice ) {
		return $where;
	}
	$orders = esc_sql( $query->get_table_name( 'orders' ) );
	$meta   = esc_sql( $query->get_table_name( 'meta' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names of the shop, escaped above.
	return $wpdb->prepare( "`$orders`.id IN ( SELECT order_id FROM `$meta` WHERE meta_key = %s AND meta_value LIKE %s )", COPY_CODE_META, '%' . $wpdb->esc_like( (string) $term ) . '%' );
}

/**
 * The code belongs to the data a buyer can ask for.
 *
 * @param array $data  Exported fields.
 * @param mixed $order Order.
 */
function export_copy_code( array $data, $order ): array {
	$code = $order instanceof \WC_Order ? copy_code( $order ) : '';
	if ( '' !== $code ) {
		$data[] = array(
			'name'  => __( 'Copy code', 'publileaf' ),
			'value' => $code,
		);
	}
	return $data;
}
