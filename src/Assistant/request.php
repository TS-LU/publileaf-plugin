<?php
/**
 * The forms of the book assistant.
 *
 * Every post is checked for a signed-in author, their own book and a nonce before anything
 * is saved, and answered with a redirect, so reloading a page sends nothing again.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Assistant;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

// Reasons after which the details step shows what was typed.
const REFUSED_ENTRIES = array( 'invalid_details', 'invalid_isbn' );

/**
 * Name of the nonce of one step of one book.
 *
 * @param string $step    One of STEPS.
 * @param int    $book_id Draft, or 0 for a new book.
 */
function nonce_action( string $step, int $book_id ): string {
	return 'publileaf_assistant_' . $step . '_' . $book_id;
}

/**
 * Handle a form of the assistant and redirect. Call before any output.
 *
 * @param array $args 'base_url' and 'done_url', as for render().
 */
function handle_request( array $args ): void {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( 'POST' !== $method || '' === requested_step() ) {
		return;
	}
	$base      = (string) $args['base_url'];
	$done      = (string) ( $args['done_url'] ?? $base );
	$operation = \PubliLeaf\request_string( INPUT_POST, 'publileaf_do', 'sanitize_text_field' );
	if ( ! is_string( $operation ) ) {
		// PHP drops the whole request when it is larger than it accepts. Nothing is saved here.
		if ( in_array( requested_step(), array( 'upload', 'sample' ), true ) && Import\request_too_large() ) {
			redirect( step_url( $base, requested_book(), requested_step(), array( 'publileaf_notice' => 'too_large' ) ) );
		}
		return;
	}

	$book    = filter_input( INPUT_POST, 'publileaf_book', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	$book_id = is_int( $book ) ? $book : 0;
	$step    = in_array( $operation, array( 'upload', 'sample' ), true ) ? $operation : ( OPERATIONS[ $operation ] ?? '' );
	if ( in_array( $operation, array( 'sell', 'sell_draft' ), true ) ) {
		$step = SELL_STEP;
	}
	// The notice of a stopped step stands on every step, so its form carries that step.
	if ( in_array( $operation, array( 'retry', 'discard' ), true ) && $book_id ) {
		$step = requested_step();
	}
	if ( '' === $step || ! current_user_can( Catalogue\EDIT_BOOKS )
		|| ( $book_id && ! Catalogue\editable_draft( $book_id ) ) || ( ! $book_id && 'upload' !== $step )
		|| ( SELL_STEP === $step && ! \PubliLeaf\Commerce\can_manage() )
		|| ( in_array( $operation, REVIEWS, true ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) ) {
		wp_die( esc_html__( 'This page or draft is unavailable.', 'publileaf' ), '', array( 'response' => 403 ) );
	}
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) \PubliLeaf\request_string( INPUT_POST, 'publileaf_nonce', 'sanitize_text_field' ) ) ), nonce_action( $step, $book_id ) ) ) {
		refuse_expired_form();
	}

	if ( in_array( $operation, array( 'retry', 'discard' ), true ) ) {
		settle_job( $base, $book_id, $step, $operation );
	}

	if ( in_array( $operation, array( 'sell', 'sell_draft' ), true ) ) {
		save_sale( $base, $book_id, 'sell' === $operation );
	}

	if ( 'upload' === $operation ) {
		upload_file( $base, $book_id );
	}

	$later = null !== \PubliLeaf\request_string( INPUT_POST, 'publileaf_later', 'sanitize_text_field' );
	$event = '';
	try {
		if ( 'sample' === $operation ) {
			save_sample( $book_id, $later );
		} else {
			$event = save_step( $book_id, $operation, (string) \PubliLeaf\request_string( INPUT_POST, 'publileaf_revision', 'sanitize_text_field' ), posted_input( $operation ) );
		}
	} catch ( Import\Epub_Error $error ) {
		$back = array( 'publileaf_notice' => $error->getMessage() );
		if ( 'sample' === $operation ) {
			$back += kept_ticks( $error->getMessage(), posted_list( 'publileaf_sections' ) );
		}
		// A mistake in the entries is corrected where it was made, not typed again.
		if ( 'details' === $operation && in_array( $error->getMessage(), REFUSED_ENTRIES, true ) ) {
			keep_typed_details( $book_id, posted_input( $operation ) );
		}
		// Neither is a reason somebody wrote while the book changed.
		if ( 'return' === $operation ) {
			keep_typed_details( $book_id, posted_input( $operation ) );
		}
		redirect( step_url( $base, $book_id, $step, $back ) );
	}
	if ( in_array( $operation, array( 'details', 'return' ), true ) ) {
		delete_transient( typed_details_key( $book_id ) );
	}
	if ( '' !== $event ) {
		send_mails( $book_id, $event, step_url( $base, $book_id, 'publish' ) );
	}
	if ( $later ) {
		redirect( $done );
	}
	$notices = array(
		'request' => array( 'publileaf_notice' => 'requested' ),
		'publish' => array( 'publileaf_notice' => 'published' ),
		'return'  => array( 'publileaf_notice' => 'returned' ),
	);
	redirect( step_url( $base, $book_id, 'details' === $operation ? 'sample' : 'publish', $notices[ $operation ] ?? array() ) );
}

/**
 * Where a refused details step is kept for the next page, separately for each account and book.
 *
 * @param int $book_id Book ID.
 */
function typed_details_key( int $book_id ): string {
	return 'publileaf_step_typed_' . get_current_user_id() . '_' . $book_id;
}

/**
 * Keep what was typed into a refused details step for a short while. It is only shown back in
 * the fields.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $input   Posted values, see posted_input().
 */
function keep_typed_details( int $book_id, array $input ): void {
	// Cut far above what any field accepts, so one request cannot store much.
	$typed = array_map( static fn( string $value ): string => mb_substr( $value, 0, 5000 ), array_filter( $input, 'is_string' ) );
	set_transient( typed_details_key( $book_id ), $typed, 10 * MINUTE_IN_SECONDS );
}

/**
 * The entries of the last refused details step, or an empty array.
 *
 * @param int $book_id Draft the caller checked.
 */
function typed_details( int $book_id ): array {
	$typed = get_transient( typed_details_key( $book_id ) );
	return is_array( $typed ) ? $typed : array();
}

/**
 * Take up or dismiss the step of a book that stopped.
 *
 * @param string $base      Page that shows the assistant.
 * @param int    $book_id   Draft the caller checked.
 * @param string $step      Step the person was on.
 * @param string $operation 'retry' or 'discard'.
 */
function settle_job( string $base, int $book_id, string $step, string $operation ): never {
	try {
		if ( 'retry' === $operation ) {
			Import\retry_sample( $book_id );
			$step = 'publish';
		} else {
			Import\discard_job( $book_id );
		}
	} catch ( Import\Epub_Error $error ) {
		redirect( step_url( $base, $book_id, $step, array( 'publileaf_notice' => $error->getMessage() ) ) );
	}
	redirect( step_url( $base, $book_id, $step ) );
}

/**
 * A form from before a new sign-in, or from a page that was open for more than a day.
 * Nothing is saved, and the answer says so in words an author understands.
 */
function refuse_expired_form(): never {
	$message = '<p>' . esc_html__( 'Nothing was saved this time, because you signed in again or this page was open too long. Everything you saved before is still there.', 'publileaf' ) . '</p>'
		. '<p>' . esc_html__( 'Go back, reload the page and send it again.', 'publileaf' ) . '</p>';
	// Not every browser brings typed text back with "Back", so it is shown here to copy.
	$fields = array(
		'publileaf_title'   => __( 'Title', 'publileaf' ),
		'publileaf_author'  => __( 'Who is the book by?', 'publileaf' ),
		'publileaf_summary' => __( 'What is it about?', 'publileaf' ),
		'publileaf_isbn'    => 'ISBN',
		'publileaf_alt'     => __( 'Cover alternative text', 'publileaf' ),
		'publileaf_reason'  => __( 'What should be changed?', 'publileaf' ),
		'publileaf_price'   => __( 'Price', 'publileaf' ),
	);
	$typed  = '';
	foreach ( $fields as $name => $label ) {
		$value = \PubliLeaf\request_string( INPUT_POST, $name, 'sanitize_textarea_field' );
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$typed .= '<p><label>' . esc_html( $label ) . '<br><textarea readonly rows="3" style="width:100%">' . esc_textarea( $value ) . '</textarea></label></p>';
		}
	}
	if ( '' !== $typed ) {
		$message .= '<p>' . esc_html__( 'If your text is gone there, you can copy it from here:', 'publileaf' ) . '</p>' . $typed;
	}
	wp_die(
		// Every part is escaped above.
		$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		esc_html__( 'Please send this again', 'publileaf' ),
		array(
			'response'  => 403,
			'back_link' => true,
		)
	);
}

/**
 * Give an open form its new key over WordPress's heartbeat, so that signing in again does not
 * cost anyone what they typed.
 *
 * @param array $response Heartbeat response.
 * @param array $data     What the open page sent.
 */
function refresh_form_nonce( array $response, array $data ): array {
	$form = $data['publileaf_assistant'] ?? null;
	if ( ! is_array( $form ) || ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		return $response;
	}
	$step = (string) ( $form['step'] ?? '' );
	$book = absint( $form['book'] ?? 0 );
	if ( in_array( $step, visible_steps(), true ) && ( ! $book || Catalogue\editable_draft( $book ) ) ) {
		$response['publileaf_assistant'] = wp_create_nonce( nonce_action( $step, $book ) );
	}
	return $response;
}

/**
 * The ticks that go back with a refused sample choice.
 *
 * @param string $refusal Why it was refused.
 * @param array  $ticked  Posted positions.
 */
function kept_ticks( string $refusal, array $ticked ): array {
	$ticked = array_filter( array_map( 'absint', $ticked ) );
	// After a new file they would mean other sections, and a very long list does not fit into an address.
	if ( in_array( $refusal, array( 'stale', 'edition_changed' ), true ) || count( $ticked ) > 100 ) {
		return array();
	}
	return array( 'publileaf_chosen' => implode( ',', $ticked ) );
}

/**
 * Leave the request with the next page to show.
 *
 * @param string $url Address on this site.
 */
function redirect( string $url ): never {
	// The file step sends in the background to show its progress, and opens the page itself.
	if ( isset( $_SERVER['HTTP_X_PUBLILEAF_UPLOAD'] ) ) {
		nocache_headers();
		wp_send_json( array( 'url' => wp_validate_redirect( $url, home_url( '/' ) ) ) );
	}
	wp_safe_redirect( $url, 303 );
	exit;
}

/**
 * Start a book from the posted file, or replace the file of an existing one.
 *
 * @param string $base    Page that shows the assistant.
 * @param int    $book_id Draft, or 0 for a new book.
 */
function upload_file( string $base, int $book_id ): never {
	// The nonce was checked by the caller. The importer validates the upload and the file.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$upload = isset( $_FILES['epub'] ) && is_array( $_FILES['epub'] ) ? $_FILES['epub'] : array();
	$status = 'saved';
	try {
		if ( $book_id ) {
			Import\import_uploaded_book( $book_id, $upload );
		} else {
			list( $book_id, $status ) = Import\start_book(
				$upload,
				(string) \PubliLeaf\request_string( INPUT_POST, 'publileaf_token', 'sanitize_text_field' ),
				'1' === \PubliLeaf\request_string( INPUT_POST, 'publileaf_separate', 'sanitize_text_field' )
			);
		}
	} catch ( Import\Epub_Error $error ) {
		\PubliLeaf\Admin\remember_rejection( $error );
		redirect( step_url( $base, $book_id, 'upload', array( 'publileaf_notice' => $error->getMessage() ) ) );
	}
	$notice = 'duplicate' === $status ? array( 'publileaf_notice' => 'duplicate' ) : array();
	redirect( step_url( $base, $book_id, read_state( $book_id )['step'], $notice ) );
}

/**
 * A posted list of short values.
 *
 * @param string $name Field name.
 * @return string[]
 */
function posted_list( string $name ): array {
	$list = filter_input(
		INPUT_POST,
		$name,
		FILTER_CALLBACK,
		array(
			'flags'   => FILTER_REQUIRE_ARRAY,
			'options' => 'sanitize_text_field',
		)
	);
	return is_array( $list ) ? array_filter( $list, 'is_string' ) : array();
}

/**
 * What save_step() needs from the form.
 *
 * @param string $operation Save operation.
 */
function posted_input( string $operation ): array {
	if ( 'details' === $operation ) {
		return array(
			'title'     => \PubliLeaf\request_string( INPUT_POST, 'publileaf_title', 'sanitize_text_field' ),
			'author'    => \PubliLeaf\request_string( INPUT_POST, 'publileaf_author', 'sanitize_text_field' ),
			'summary'   => \PubliLeaf\request_string( INPUT_POST, 'publileaf_summary', 'sanitize_textarea_field' ),
			'isbn'      => \PubliLeaf\request_string( INPUT_POST, 'publileaf_isbn', 'sanitize_text_field' ),
			// Hidden: what the field showed when the form was filled in.
			'isbn_seen' => \PubliLeaf\request_string( INPUT_POST, 'publileaf_isbn_seen', 'sanitize_text_field' ),
		);
	}
	if ( 'return' === $operation ) {
		return array( 'reason' => \PubliLeaf\request_string( INPUT_POST, 'publileaf_reason', 'sanitize_textarea_field' ) );
	}
	if ( 'publish' !== $operation ) {
		return array();
	}
	$input = array( 'alt' => \PubliLeaf\request_string( INPUT_POST, 'publileaf_alt', 'sanitize_text_field' ) );
	$shown = posted_list( 'publileaf_shown' );
	$show  = posted_list( 'publileaf_show' );
	foreach ( array( 'page', 'cover', 'sample' ) as $part ) {
		if ( in_array( $part, $shown, true ) ) {
			$input[ $part ] = in_array( $part, $show, true );
		}
	}
	return $input;
}

/**
 * Build the reading sample from the ticked sections.
 *
 * @param int  $book_id Draft the caller checked.
 * @param bool $later   Whether the person is leaving. Then nothing ticked saves nothing.
 * @throws Import\Epub_Error 'stale' or a reason of the sample.
 */
function save_sample( int $book_id, bool $later ): void {
	$chosen = posted_list( 'publileaf_sections' );
	if ( $later && ! $chosen ) {
		return;
	}
	$state = read_state( $book_id );
	if ( array_search( 'sample', STEPS, true ) > array_search( $state['step'], STEPS, true )
		|| \PubliLeaf\request_string( INPUT_POST, 'publileaf_edition', 'sanitize_text_field' ) !== $state['digest'] ) {
		throw new Import\Epub_Error( 'stale' );
	}
	// Leaving without the script: there are no page images to build a sample from.
	if ( $later && 'pdf' === Import\edition_format( $state['edition'] ) && \PubliLeaf\Admin\pdf_renders_in_browser()
		&& null === \PubliLeaf\request_string( INPUT_POST, 'publileaf_pdf_digest', 'sanitize_text_field' ) ) {
		return;
	}
	$count = count( $state['edition']['metadata']['spine'] ?? array() );
	Import\generate_sample( $book_id, $state['digest'], Import\parse_positions( implode( ',', $chosen ), $count ) );
}

/**
 * Address of a picture of the private reading sample.
 *
 * @param int  $book_id  Draft.
 * @param int  $position Position of the section or page.
 * @param ?int $figure   Number of a picture inside a text, or null for the page itself.
 */
function sample_image_url( int $book_id, int $position, ?int $figure = null ): string {
	$url = add_query_arg(
		array(
			'action'   => 'publileaf_sample_image',
			'book_id'  => $book_id,
			'position' => $position,
		),
		admin_url( 'admin-post.php' )
	);
	if ( null !== $figure ) {
		$url = add_query_arg( 'figure', $figure, $url );
	}
	return wp_nonce_url( $url, 'publileaf_sample_image_' . $book_id );
}

/**
 * Show one picture of the private reading sample to someone who may edit the book.
 */
function serve_sample_image(): never {
	$book_id = filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		wp_die( esc_html__( 'This page or draft is unavailable.', 'publileaf' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'publileaf_sample_image_' . $book_id );
	$unit = read_state( $book_id )['sample'][ (int) \PubliLeaf\request_string( INPUT_GET, 'position', 'sanitize_text_field' ) ] ?? array();
	// A picture inside a text has its number within the section.
	$figure = filter_input( INPUT_GET, 'figure', FILTER_VALIDATE_INT );
	if ( null !== $figure ) {
		$unit = is_int( $figure ) ? $unit['images'][ $figure ] ?? array() : array();
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Stored sample pictures are encoded this way.
	$image = base64_decode( (string) ( $unit['jpeg'] ?? '' ), true );
	if ( ! $image ) {
		nocache_headers();
		status_header( 404 );
		exit;
	}
	Catalogue\respond_with_cover( $image );
}
