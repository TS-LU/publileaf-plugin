<?php
/**
 * The form on the book page, the pages behind the links in the mails, and the mails.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Reservations;

use PubliLeaf\Catalogue;
use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

// In the address: a book, 'sent', 'confirm' or 'unsubscribe'.
const PAGE_VAR = 'publileaf_notify';

/**
 * Address of one of the pages.
 *
 * @param string $page Book ID, 'sent', 'confirm' or 'unsubscribe'.
 * @param array  $args Further arguments.
 */
function page_url( string $page, array $args = array() ): string {
	return add_query_arg( array( PAGE_VAR => $page ) + $args, home_url( '/' ) );
}

/**
 * A value that shows that the form came from this website within the last day.
 *
 * @param int      $book_id Book.
 * @param int|null $time    Time to sign, or null for now.
 */
function form_token( int $book_id, ?int $time = null ): string {
	$time ??= time();
	return $time . '.' . hash_hmac( 'sha256', "reserve|$book_id|$time", wp_salt( 'nonce' ) );
}

/**
 * Whether a value from form_token() is genuine and recent.
 *
 * @param int    $book_id Book.
 * @param string $token   Sent value.
 */
function form_token_valid( int $book_id, string $token ): bool {
	$time = (int) strtok( $token, '.' );
	return $time <= time() && $time > time() - DAY_IN_SECONDS && hash_equals( form_token( $book_id, $time ), $token );
}

/**
 * The form of a book, or an empty string while it is not offered.
 *
 * @param int    $book_id Book.
 * @param string $message What went wrong with the last attempt.
 * @param string $email   Address typed then.
 */
function form_markup( int $book_id, string $message = '', string $email = '' ): string {
	if ( ! open( $book_id ) ) {
		return '';
	}
	wp_enqueue_style( 'publileaf-appearance' );
	$id  = wp_unique_id( 'publileaf-notify-' );
	$day = coming_day( $book_id );
	ob_start();
	?>
	<form class="publileaf-notify" method="post" action="<?php echo esc_url( page_url( (string) $book_id ) ); ?>"<?php echo Localization\ui_language_attribute(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute. ?>>
		<?php if ( '' !== $day ) : ?>
			<?php /* translators: %s: Date. */ ?>
			<p class="publileaf-notify-day"><strong><?php echo esc_html( sprintf( __( 'Coming out on %s', 'publileaf' ), $day ) ); ?></strong></p>
		<?php endif; ?>
		<?php if ( '' !== $message ) : ?>
			<p id="<?php echo esc_attr( $id ); ?>-error" class="publileaf-notify-error" role="alert"><?php echo esc_html( $message ); ?></p>
		<?php endif; ?>
		<input type="hidden" name="publileaf_token" value="<?php echo esc_attr( form_token( $book_id ) ); ?>">
		<p><label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Your email address', 'publileaf' ); ?></label>
			<input id="<?php echo esc_attr( $id ); ?>" type="email" name="publileaf_email" maxlength="254" autocomplete="email" autocapitalize="none" autocorrect="off" spellcheck="false" required value="<?php echo esc_attr( $email ); ?>"<?php echo '' === $message ? '' : ' aria-describedby="' . esc_attr( $id ) . '-error"'; ?>></p>
		<p class="publileaf-notify-trap" aria-hidden="true"><label for="<?php echo esc_attr( $id ); ?>-website"><?php esc_html_e( 'Leave this field empty', 'publileaf' ); ?></label>
			<input id="<?php echo esc_attr( $id ); ?>-website" type="text" name="publileaf_website" tabindex="-1" autocomplete="off"></p>
		<?php
		/**
		 * Lets another plugin add its own check to the form, see the filter publileaf_reservation_allowed.
		 *
		 * @param int $book_id Book.
		 */
		do_action( 'publileaf_reservation_form', $book_id );
		?>
		<p class="publileaf-notify-consent"><small><?php echo nl2br( esc_html( consent_text() ) ); ?> <?php echo wp_kses_post( get_the_privacy_policy_link() ); ?></small></p>
		<p><button type="submit" class="wp-element-button"><?php esc_html_e( 'Notify me', 'publileaf' ); ?></button></p>
	</form>
	<?php
	return (string) ob_get_clean();
}

/**
 * The form for a page of its own.
 *
 * @param array|string $attributes The book as id.
 */
function form_shortcode( array|string $attributes = array() ): string {
	$id = filter_var( ( (array) $attributes )['id'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	return is_int( $id ) ? Catalogue\without_shortcodes( form_markup( $id ) ) : '';
}

/**
 * A text value of the request, or an empty string.
 *
 * @param string $name Name of the field.
 */
function request_value( string $name ): string {
	// Every form carries a signed token of its own, checked by the caller. What the form sent counts before the address.
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	$value = $_POST[ $name ] ?? $_GET[ $name ] ?? '';
	// phpcs:enable
	return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
}

/**
 * Answer the addresses of this feature.
 */
function handle_page(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! isset( $_GET[ PAGE_VAR ] ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$page = is_string( $_GET[ PAGE_VAR ] ) ? sanitize_text_field( wp_unslash( $_GET[ PAGE_VAR ] ) ) : '';
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$post = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
	if ( 'sent' === $page ) {
		show_page( __( 'Please look into your mailbox', 'publileaf' ), '<p>' . esc_html__( 'If the address is right, you get an email in a few minutes. Open the link in it to confirm your address. If nothing arrives, look into the spam folder.', 'publileaf' ) . '</p>' );
	} elseif ( 'confirm' === $page || 'unsubscribe' === $page ) {
		handle_link( $page, $post );
	} elseif ( ctype_digit( $page ) && strlen( $page ) < 19 ) {
		handle_form( (int) $page, $post );
	}
	show_page( __( 'Page not found', 'publileaf' ), '<p>' . esc_html__( 'This address does not lead anywhere.', 'publileaf' ) . '</p>', 404 );
}

/**
 * Take the form in, or show it.
 *
 * @param int  $book_id Book.
 * @param bool $post    Whether the form was sent.
 */
function handle_form( int $book_id, bool $post ): never {
	$message = '';
	$status  = 200;
	$email   = '';
	if ( $post && in_use() ) {
		$email = substr( request_value( 'publileaf_email' ), 0, 254 );
		// Counted before anything else is looked at.
		if ( ! within_limit( 'visitor|' . visitor_address(), VISITOR_LIMIT, VISITOR_WINDOW ) ) {
			$result = 'try_later';
		} elseif ( ! form_token_valid( $book_id, request_value( 'publileaf_token' ) ) ) {
			$result = 'expired';
		} elseif ( '' !== request_value( 'publileaf_website' ) ) {
			// Only a program fills the hidden field. It learns nothing.
			$result = 'sent';
		} elseif (
			/**
			 * Another plugin's check of the form, such as a captcha. Anything but true refuses it.
			 *
			 * @param bool $allowed Whether the address may be taken in.
			 * @param int  $book_id Book.
			 */
			true !== apply_filters( 'publileaf_reservation_allowed', true, $book_id )
		) {
			$result = 'refused';
		} else {
			$result = reserve( $book_id, $email );
		}
		if ( 'sent' === $result ) {
			nocache_headers();
			wp_safe_redirect( page_url( 'sent' ), 303 );
			exit;
		}
		$messages                 = array(
			'invalid_email' => array( 422, __( 'Please check your email address.', 'publileaf' ) ),
			'expired'       => array( 422, __( 'The page was open for a long time. Please send the form again.', 'publileaf' ) ),
			'refused'       => array( 422, __( 'The security check did not work. Please send the form again.', 'publileaf' ) ),
			'try_later'     => array( 429, __( 'That did not work right now. Please try again later.', 'publileaf' ) ),
		);
		list( $status, $message ) = $messages[ $result ] ?? array( 200, '' );
	}
	$form = form_markup( $book_id, $message, $email );
	if ( '' === $form ) {
		$link = Catalogue\book_page_url( $book_id );
		show_page(
			__( 'Notifications are closed', 'publileaf' ),
			'<p>' . esc_html__( 'You cannot ask for a message about this book at the moment.', 'publileaf' ) . '</p>'
				. ( '' === $link ? '' : '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Go to the book', 'publileaf' ) . '</a></p>' ),
			'' === $link ? 404 : 200
		);
	}
	show_page( Catalogue\public_listing( $book_id )['title'], $form, $status );
}

/**
 * Ask before a link does something, because programs that check mails open every link. The mail
 * program's own button for unsubscribing sends the form right away.
 *
 * @param string $purpose 'confirm' or 'unsubscribe'.
 * @param bool   $post    Whether the button was pressed.
 */
function handle_link( string $purpose, bool $post ): never {
	$id    = request_value( 'r' );
	$id    = ctype_digit( $id ) && strlen( $id ) < 19 ? (int) $id : 0;
	$token = request_value( 't' );
	$entry = linked_entry( $purpose, $id, $token );
	if ( ! $entry ) {
		'confirm' === $purpose
			? show_page( __( 'This link is no longer valid', 'publileaf' ), '<p>' . esc_html__( 'It works for 7 days, and only the newest one counts. Enter your address on the page of the book again to get a new link.', 'publileaf' ) . '</p>', 404 )
			: show_page( __( 'This link is no longer valid', 'publileaf' ), '<p>' . esc_html__( 'Your address is deleted already, or the link was not copied completely. If you still get messages, open the link in the newest email.', 'publileaf' ) . '</p>', 404 );
	}
	$book  = (int) $entry->book_id;
	$title = public_title( $book );
	$link  = Catalogue\book_page_url( $book );
	$back  = '' === $link ? '' : '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Go to the book', 'publileaf' ) . '</a></p>';
	if ( $post ) {
		$done = 'confirm' === $purpose ? confirm( $id, $token ) : unsubscribe( $id, $token );
		if ( ! $done ) {
			show_page( __( 'That did not work', 'publileaf' ), '<p>' . esc_html__( 'Please open the link from the email again.', 'publileaf' ) . '</p>', 503 );
		}
		if ( 'confirm' === $purpose && '' !== $link && was_announced( $book ) ) {
			// Too late for the message, so the reader learns it here and the address is not needed.
			if ( ! forget_latecomer( $id ) ) {
				/* translators: %s: Book title. */
				show_page( __( 'The book is out', 'publileaf' ), '<p>' . esc_html( sprintf( __( 'The message about “%s” is already on its way to you or has been sent. Your address is deleted 30 days after that.', 'publileaf' ), $title ) ) . '</p>' . $back );
			}
			/* translators: %s: Book title. */
			show_page( __( 'The book is out', 'publileaf' ), '<p>' . esc_html( sprintf( __( '“%s” is out already, so you need no message. Your address was deleted.', 'publileaf' ), $title ) ) . '</p>' . $back );
		}
		'confirm' === $purpose
			/* translators: %s: Book title. */
			? show_page( __( 'Your address is confirmed', 'publileaf' ), '<p>' . esc_html( sprintf( __( 'You get one email when “%s” is out.', 'publileaf' ), $title ) ) . '</p>' . $back )
			/* translators: %s: Book title. */
			: show_page( __( 'You are unsubscribed', 'publileaf' ), '<p>' . esc_html( sprintf( __( 'Your address was deleted. You will get no message about “%s”.', 'publileaf' ), $title ) ) . '</p>' . $back );
	}
	if ( 'confirm' === $purpose ) {
		$heading = __( 'Confirm your address', 'publileaf' );
		/* translators: %s: Book title. */
		$text   = sprintf( __( 'Do you want one email when “%s” is out?', 'publileaf' ), $title );
		$button = __( 'Yes, notify me', 'publileaf' );
	} else {
		$heading = __( 'Unsubscribe', 'publileaf' );
		/* translators: %s: Book title. */
		$text   = sprintf( __( 'Do you want no message about “%s”? Your address is deleted then.', 'publileaf' ), $title );
		$button = __( 'Unsubscribe', 'publileaf' );
	}
	show_page(
		$heading,
		'<p>' . esc_html( $text ) . '</p><form method="post" action="' . esc_url( page_url( $purpose ) ) . '">'
			. '<input type="hidden" name="r" value="' . esc_attr( (string) $id ) . '"><input type="hidden" name="t" value="' . esc_attr( $token ) . '">'
			. '<p><button type="submit" class="wp-element-button">' . esc_html( $button ) . '</button></p></form>'
	);
}

/**
 * Show one page of this feature in the design of the website.
 *
 * @param string $title   Title.
 * @param string $content Escaped markup.
 * @param int    $status  HTTP status.
 */
function show_page( string $title, string $content, int $status = 200 ): never {
	Catalogue\show_private_page(
		$title,
		'<div class="publileaf-notice-page"' . Localization\ui_language_attribute() . '><h1 class="wp-block-post-title" dir="auto">' . esc_html( $title ) . '</h1>' . $content . '</div>',
		$status
	);
}

/**
 * Write one mail about an entry, in the language the reader used.
 *
 * @param object $entry Row of the table.
 * @param string $kind  'confirm' or 'known'.
 * @param string $token Token of a new entry.
 */
function send_entry_mail( object $entry, string $kind, string $token = '' ): bool {
	$book = (int) $entry->book_id;
	$id   = (string) $entry->id;

	list( $subject, $text ) = Localization\in_locale(
		(string) $entry->language,
		static function () use ( $kind, $book, $id, $token ): array {
			$title = Catalogue\public_listing( $book )['title'] ?? '';
			if ( 'confirm' === $kind ) {
				$url = page_url(
					'confirm',
					array(
						'r' => $id,
						't' => $token,
					)
				);
				return array(
					/* translators: %s: Book title. */
					sprintf( __( 'Please confirm: message about “%s”', 'publileaf' ), $title ),
					/* translators: %s: Book title. */
					sprintf( __( 'Somebody entered this address to get one email when the book “%s” is out. If that was you, please confirm it here:', 'publileaf' ), $title )
						. "\n" . $url . "\n\n"
						. __( 'The link works for 7 days. If it was not you, do nothing. The address is then deleted.', 'publileaf' ),
				);
			}
			return array(
				/* translators: %s: Book title. */
				sprintf( __( 'Message about “%s”', 'publileaf' ), $title ),
				/* translators: %s: Book title. */
				sprintf( __( 'Your address is on the list for the book “%s” already. You do not have to do anything.', 'publileaf' ), $title ),
			);
		}
	);
	return deliver_mail( $entry, $kind, $subject, $text, unsubscribe_url( $entry ) );
}

/**
 * Address of the page that removes an entry.
 *
 * @param object $entry Row of the table.
 */
function unsubscribe_url( object $entry ): string {
	return page_url(
		'unsubscribe',
		array(
			'r' => (string) $entry->id,
			't' => unsubscribe_token( $entry ),
		)
	);
}

/**
 * Send one mail to one reader as plain text, with the link to unsubscribe.
 *
 * @param object $entry   Row of the table.
 * @param string $kind    Kind of mail.
 * @param string $subject Subject.
 * @param string $text    Text.
 * @param string $stop    Address of the page to unsubscribe.
 */
function deliver_mail( object $entry, string $kind, string $subject, string $text, string $stop ): bool {
	$footer = Localization\in_locale( (string) $entry->language, static fn(): string => __( 'Unsubscribe and delete the address:', 'publileaf' ) );
	$mail   = array(
		'to'      => $entry->email,
		'subject' => sprintf( '[%s] %s', wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ), $subject ),
		'message' => $text . "\n\n" . $footer . "\n" . $stop . "\n",
		'headers' => array( 'List-Unsubscribe: <' . $stop . '>', 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' ),
	);
	/**
	 * A mail to a reader who asked for a message about a book. Return false to send none.
	 *
	 * @param array|false $mail    Keys to, subject, message and headers.
	 * @param string      $kind    'confirm', 'known' or 'release'.
	 * @param int         $book_id Book.
	 */
	$mail = apply_filters( 'publileaf_reservation_mail', $mail, $kind, (int) $entry->book_id );
	// Whoever answers false has decided that this mail is not needed, so it is not tried again.
	return false === $mail || ( is_array( $mail ) && isset( $mail['to'], $mail['subject'], $mail['message'] )
		&& hand_over_mail( $mail ) );
}

/**
 * Give a mail to WordPress.
 *
 * @param array $mail Keys to, subject, message and headers.
 */
function hand_over_mail( array $mail ): bool {
	add_action( 'phpmailer_init', __NAMESPACE__ . '\\drop_broken_header', PHP_INT_MAX );
	try {
		return wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'] ?? array() );
	} finally {
		remove_action( 'phpmailer_init', __NAMESPACE__ . '\\drop_broken_header', PHP_INT_MAX );
	}
}

/**
 * Leave the address for the mail program's own button out where it would arrive broken. When PHP itself sends
 * the mail, PHPMailer encodes every longer header, and mail programs then find no address in it. The link in
 * the text stays.
 *
 * @param \PHPMailer\PHPMailer\PHPMailer $mailer Mailer that is about to send.
 */
function drop_broken_header( $mailer ): void {
	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's name.
	if ( 'mail' !== $mailer->Mailer ) {
		return;
	}
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	foreach ( $mailer->getCustomHeaders() as list( $name, $value ) ) {
		if ( 'List-Unsubscribe' === $name && trim( $value ) !== $mailer->encodeHeader( trim( $value ) ) ) {
			$mailer->clearCustomHeader( 'List-Unsubscribe' );
			$mailer->clearCustomHeader( 'List-Unsubscribe-Post' );
		}
	}
}
