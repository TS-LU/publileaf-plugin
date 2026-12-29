<?php
/**
 * The switches, the choice of book in a product, and the shop line in the book list.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * The two switches under Settings, General. Both are off until somebody turns them on.
 */
function register_shop_display_settings(): void {
	if ( ! Commerce\available() ) {
		return;
	}
	$switches = array(
		Commerce\SAMPLE_BUTTON_OPTION => array(
			__( 'PubliLeaf: reading sample in the shop', 'publileaf' ),
			__( 'Show the “Reading sample” button on the product page of a book with an approved sample', 'publileaf' ),
		),
		Commerce\PRODUCT_COVER_OPTION => array(
			__( 'PubliLeaf: cover in the shop', 'publileaf' ),
			__( 'Show the approved cover of a book as the picture of its product', 'publileaf' ),
		),
	);
	foreach ( $switches as $option => list( $title, $label ) ) {
		register_setting(
			'general',
			$option,
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);
		add_settings_field(
			$option,
			$title,
			static function () use ( $option, $label ): void {
				printf(
					'<label><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s> %3$s</label>',
					esc_attr( $option ),
					checked( (bool) get_option( $option ), true, false ),
					esc_html( $label )
				);
				if ( Commerce\SAMPLE_BUTTON_OPTION === $option ) {
					echo '<p class="description">' . esc_html__( 'If your theme builds the product page itself and the button does not appear, place the shortcode [publileaf_product_sample] there and leave this switch off.', 'publileaf' ) . '</p>';
				}
				if ( Commerce\PRODUCT_COVER_OPTION === $option ) {
					echo '<p class="description">' . esc_html__( 'The picture stored in the product stays as it is and comes back when you switch this off.', 'publileaf' ) . '</p>';
					render_link_takeover();
				}
			},
			'general'
		);
	}
}

/**
 * Offer to take over the connections of the earlier add-on plugins, once there are any.
 */
function render_link_takeover(): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One cheap look for old rows on the settings screen.
	$old = $wpdb->get_var( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_avarello_publileaf_book', '_avarello_publileaf_cover') LIMIT 1" );
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
	if ( null === $old || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$taken = filter_input( INPUT_GET, 'publileaf_taken', FILTER_VALIDATE_INT );
	if ( is_int( $taken ) ) {
		/* translators: %d: Number of products. */
		echo '<p><strong>' . esc_html( sprintf( _n( '%d product connected.', '%d products connected.', $taken, 'publileaf' ), $taken ) ) . '</strong></p>';
	}
	printf(
		'<p><a class="button" href="%s">%s</a></p><p class="description">%s</p>',
		esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=publileaf_take_over_links' ), 'publileaf_take_over_links' ) ),
		esc_html__( 'Take over product connections', 'publileaf' ),
		esc_html__( 'Connects products to their books as an earlier add-on plugin had them. What you have chosen in PubliLeaf stays, and the old fields are not changed.', 'publileaf' )
	);
}

/**
 * Run the takeover and come back.
 */
function take_over_links(): never {
	check_admin_referer( 'publileaf_take_over_links' );
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'publileaf' ), 403 );
	}
	$count = Commerce\take_over_shop_links();
	wp_safe_redirect( admin_url( 'options-general.php?publileaf_taken=' . $count ), 303 );
	exit;
}

/**
 * The books the current user can choose from: ID => title.
 *
 * @return array<int, string>
 */
function shop_book_choices(): array {
	static $books = null;
	if ( null === $books ) {
		$books = array();
		$page  = 1;
		do {
			$query = Catalogue\query_drafts( $page );
			foreach ( $query->posts as $book ) {
				$books[ $book->ID ] = wp_specialchars_decode( (string) Assistant\book_summary( $book )['title'], ENT_QUOTES );
			}
		} while ( $page++ < (int) $query->max_num_pages );
	}
	return $books;
}

/**
 * Print the select of a book.
 *
 * @param string $id    Field ID.
 * @param string $name  Field name.
 * @param int    $book  Chosen book.
 * @param string $none  Label of no choice.
 */
function render_book_select( string $id, string $name, int $book, string $none ): void {
	$choices = shop_book_choices();
	if ( $book && ! isset( $choices[ $book ] ) ) {
		/* translators: %d: Book number. */
		$choices[ $book ] = sprintf( __( 'Book %d', 'publileaf' ), $book );
	}
	printf( '<select id="%s" name="%s" style="max-width:100%%"><option value="0">%s</option>', esc_attr( $id ), esc_attr( $name ), esc_html( $none ) );
	foreach ( $choices as $choice => $title ) {
		printf( '<option value="%d"%s>%s</option>', (int) $choice, selected( $book, $choice, false ), esc_html( $title ) );
	}
	echo '</select>';
}

/**
 * The box in a product: which book it shows, and where its sample and cover are set up.
 */
function add_shop_book_box(): void {
	if ( ! Commerce\available() || ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		return;
	}
	add_meta_box(
		'publileaf-shown-book',
		'PubliLeaf',
		static function ( \WP_Post $post ): void {
			$chosen = (int) get_post_meta( $post->ID, Commerce\SHOWN_BOOK_META, true );
			$book   = Commerce\own_shown_book( $post->ID );
			echo '<p><label for="publileaf-shown-book">' . esc_html__( 'Book this product shows', 'publileaf' ) . '</label></p><p>';
			render_book_select( 'publileaf-shown-book-field', 'publileaf_shown_book', $chosen, __( 'Automatic', 'publileaf' ) );
			echo '</p>';
			if ( $book && Catalogue\editable_draft( $book ) ) {
				printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( wizard_url( $book, 'resume' ) ), esc_html__( 'Set up reading sample and cover', 'publileaf' ) );
			}
			echo '<p class="description">' . esc_html__( 'The pages of the reading sample and the cover are set in PubliLeaf, not here.', 'publileaf' ) . '</p>';
		},
		'product',
		'side'
	);
}

/**
 * Keep a posted choice on a product or variation. WooCommerce has checked the nonce and rights.
 *
 * @param \WC_Product $product Product or variation.
 * @param mixed       $value   Posted book.
 */
function set_shown_book( \WC_Product $product, mixed $value ): void {
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		return;
	}
	$book = absint( $value );
	if ( ! $book ) {
		$product->delete_meta_data( Commerce\SHOWN_BOOK_META );
	} elseif ( (int) $product->get_meta( Commerce\SHOWN_BOOK_META ) !== $book && Catalogue\editable_draft( $book ) ) {
		$product->update_meta_data( Commerce\SHOWN_BOOK_META, $book );
	}
}

/**
 * The choice made in the product.
 *
 * @param \WC_Product $product Product.
 */
function save_product_book( \WC_Product $product ): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by WooCommerce before this hook.
	if ( isset( $_POST['publileaf_shown_book'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		set_shown_book( $product, is_string( $_POST['publileaf_shown_book'] ) ? sanitize_text_field( wp_unslash( $_POST['publileaf_shown_book'] ) ) : '' );
	}
}

/**
 * The choice made in an edition.
 *
 * @param \WC_Product_Variation $variation Variation.
 * @param int                   $loop      Position of the variation.
 */
function save_variation_book( \WC_Product_Variation $variation, int $loop ): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by WooCommerce before this hook.
	if ( isset( $_POST['publileaf_variation_book'][ $loop ] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		set_shown_book( $variation, is_string( $_POST['publileaf_variation_book'][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST['publileaf_variation_book'][ $loop ] ) ) : '' );
	}
}

/**
 * On an edition: a book of its own. Without one it shows that of the product.
 *
 * @param int      $loop      Position of the variation.
 * @param array    $data      Variation data.
 * @param \WP_Post $variation Variation.
 */
function render_variation_book( $loop, $data, $variation ): void {
	if ( ! Commerce\available() || ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		return;
	}
	echo '<p class="form-row form-row-full"><label for="publileaf_variation_book_' . (int) $loop . '">' . esc_html__( 'PubliLeaf book of this edition', 'publileaf' ) . '</label>';
	render_book_select(
		'publileaf_variation_book_' . (int) $loop,
		'publileaf_variation_book[' . (int) $loop . ']',
		(int) get_post_meta( $variation->ID, Commerce\SHOWN_BOOK_META, true ),
		__( 'Same as the product', 'publileaf' )
	);
	echo '</p>';
}

/**
 * The shop line of a book in the list.
 *
 * @param int        $book_id Book.
 * @param array|null $state   From Commerce\shop_state().
 */
function render_shop_line( int $book_id, ?array $state ): void {
	if ( ! $state ) {
		return;
	}
	printf(
		'<p class="publileaf-shop-state"><strong>%s</strong> · %s · <a href="%s">%s</a></p>',
		$state['live'] ? esc_html__( 'In the shop', 'publileaf' ) : esc_html__( 'Product not published yet', 'publileaf' ),
		Catalogue\approved_sample( $book_id ) ? esc_html__( 'Reading sample is on', 'publileaf' ) : esc_html__( 'No reading sample', 'publileaf' ),
		esc_url( $state['url'] ),
		$state['live'] ? esc_html__( 'View in shop', 'publileaf' ) : esc_html__( 'Edit product', 'publileaf' )
	);
}
