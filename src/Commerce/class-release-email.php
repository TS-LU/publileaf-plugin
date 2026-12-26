<?php
/**
 * The email a buyer gets when a preordered book comes out. Loaded once WooCommerce sends emails.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Looks like the other emails of the shop and can be changed beside them.
 */
final class Release_Email extends \WC_Email {
	/**
	 * Name it for the list of emails.
	 */
	public function __construct() {
		$this->id             = 'publileaf_release';
		$this->customer_email = true;
		$this->title          = __( 'Preordered book is out (PubliLeaf)', 'publileaf' );
		$this->description    = __( 'Goes to the buyer with the link on the day a preordered book comes out. If you switch it off, WooCommerce’s email about the completed order goes out instead, but only once the whole order is completed.', 'publileaf' );
		$this->placeholders   = array( '{order_number}' => '' );
		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Your preordered e-book is out', 'publileaf' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'Your e-book is here', 'publileaf' );
	}

	/**
	 * Send it.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function trigger( \WC_Order $order ): bool {
		$this->setup_locale();
		$this->object                         = $order;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_number}'] = $order->get_order_number();
		try {
			return $this->is_enabled() && $this->get_recipient()
				&& $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		} finally {
			$this->restore_locale();
		}
	}

	/**
	 * What it says above the links.
	 */
	private function intro(): string {
		$more = awaited_items( $this->object ) ? ' ' . __( 'You get another email for each book that is still to come.', 'publileaf' ) : '';
		return __( 'A book you preordered is out. You can download it with the link below.', 'publileaf' ) . $more;
	}

	/**
	 * With markup.
	 */
	public function get_content_html() {
		ob_start();
		// phpcs:disable WooCommerce.Commenting.CommentHooks, WordPress.NamingConventions.PrefixAllGlobals -- Hooks of WooCommerce's own emails.
		do_action( 'woocommerce_email_header', $this->get_heading(), $this );
		echo '<p>' . esc_html( $this->intro() ) . '</p>';
		do_action( 'woocommerce_email_order_details', $this->object, false, false, $this );
		do_action( 'woocommerce_email_order_meta', $this->object, false, false, $this );
		echo wp_kses_post( wpautop( wptexturize( $this->get_additional_content() ) ) );
		do_action( 'woocommerce_email_footer', $this );
		// phpcs:enable
		return (string) ob_get_clean();
	}

	/**
	 * As plain text.
	 */
	public function get_content_plain() {
		ob_start();
		echo esc_html( wp_strip_all_tags( $this->get_heading() ) ) . "\n\n" . esc_html( $this->intro() ) . "\n\n";
		// phpcs:disable WooCommerce.Commenting.CommentHooks, WordPress.NamingConventions.PrefixAllGlobals -- Hooks of WooCommerce's own emails.
		do_action( 'woocommerce_email_order_details', $this->object, false, true, $this );
		do_action( 'woocommerce_email_order_meta', $this->object, false, true, $this );
		// phpcs:enable
		echo "\n\n" . esc_html( wp_strip_all_tags( $this->get_additional_content() ) );
		return (string) ob_get_clean();
	}
}
