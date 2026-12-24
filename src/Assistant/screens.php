<?php
/**
 * The screens of the book assistant, for wp-admin and for pages that embed them.
 *
 * A host page calls handle_request() before any output, enqueue_assets() for the head and
 * render() where the assistant should appear, each time with the same addresses:
 * 'base_url' is the page itself, 'done_url' is where "my books" leads. A host that has its
 * own editor for further book settings names it as 'editor_url'; wp-admin does.
 *
 * Where the server cannot render PDFs, enqueue_assets() also asks for a script module; the
 * host page has to print script modules, as wp_head() and wp_footer() do.
 *
 * Nothing here is inline: no style or script elements and attributes, so the screens also
 * work under a content security policy that allows only files from the site itself.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Assistant;

use PubliLeaf\Admin;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/** Sections shown as cards before the rest moves behind a link. */
const CARDS_SHOWN = 48;

/**
 * Load the style sheet and the script of the screens. Call before the page prints its head.
 */
function enqueue_assets(): void {
	wp_enqueue_style( 'publileaf-assistant', plugins_url( 'assistant.css', __FILE__ ), array(), \PubliLeaf\VERSION );
	// The heartbeat keeps a form usable after signing in again. A site may have removed it.
	$needs = wp_script_is( 'heartbeat', 'registered' ) ? array( 'heartbeat' ) : array();
	wp_enqueue_script( 'publileaf-assistant', plugins_url( 'assistant.js', __FILE__ ), $needs, \PubliLeaf\VERSION, true );
	if ( Admin\pdf_renders_in_browser() ) {
		wp_enqueue_script_module( 'publileaf-pdf-upload', Admin\pdf_script_url(), array(), \PubliLeaf\VERSION );
	}
}

/**
 * Address of one step.
 *
 * @param string $base_url Page that shows the assistant.
 * @param int    $book_id  Draft, or 0 for a new book.
 * @param string $step     One of STEPS, or 'resume' for the first step that needs work.
 * @param array  $extra    Further query arguments.
 */
function step_url( string $base_url, int $book_id, string $step, array $extra = array() ): string {
	$book = $book_id ? array( 'publileaf_book' => $book_id ) : array();
	return add_query_arg( $book + array( 'publileaf_step' => $step ) + $extra, $base_url );
}

/**
 * The step named in the address, or an empty string.
 */
function requested_step(): string {
	// Presentation only: every step checks the book and what may be saved.
	$step = filter_input( INPUT_GET, 'publileaf_step' );
	return in_array( $step, array( ...STEPS, SELL_STEP, 'resume' ), true ) ? $step : '';
}

/**
 * The book named in the address, or 0.
 */
function requested_book(): int {
	$book = filter_input( INPUT_GET, 'publileaf_book' );
	return is_string( $book ) ? absint( $book ) : 0;
}

/**
 * Print the assistant.
 *
 * @param array $args 'base_url', 'done_url' and optionally 'editor_url', see the file description.
 */
function render( array $args ): void {
	$book_id = requested_book();
	$book    = $book_id ? Catalogue\editable_draft( $book_id ) : null;
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) || ( $book_id && ! $book ) ) {
		echo '<p>' . esc_html__( 'This page or draft is unavailable.', 'publileaf' ) . '</p>';
		return;
	}

	$state   = $book ? read_state( $book_id ) : null;
	$reached = $state ? (int) array_search( $state['step'], STEPS, true ) : 0;
	$step    = shown_step( $state, $book_id );
	if ( can_sell( $book_id, $state ) ) {
		$reached = count( STEPS );
	}
	$screen = array(
		'base'    => (string) $args['base_url'],
		'done'    => (string) ( $args['done_url'] ?? $args['base_url'] ),
		'editor'  => ! empty( $args['editor_url'] ) && $book_id ? add_query_arg( 'book', $book_id, $args['editor_url'] ) : '',
		'book'    => $book_id,
		'title'   => (string) ( $state['progress']['details']['title'] ?? $book->post_title ?? '' ),
		'state'   => $state,
		'step'    => $step,
		'reached' => $reached,
		'notice'  => requested_notice(),
	);

	printf( '<div class="publileaf-assistant" data-step="%s">', esc_attr( $step ) );
	if ( $book_id ) {
		render_interrupted( $screen );
	}
	if ( 'publish' === $step && 'published' === $screen['notice'] ) {
		render_done( $screen );
	} else {
		match ( $step ) {
			'upload'  => render_upload_step( $screen ),
			'details' => render_details_step( $screen ),
			'sample'  => render_sample_step( $screen ),
			'publish' => render_publish_step( $screen ),
			'sell'    => render_sell_step( $screen ),
		};
		if ( $screen['editor'] ) {
			// Series and shop links are entered only there, and they need the publish permission.
			$label = current_user_can( Catalogue\PUBLISH_BOOKS )
				? __( 'More settings (series, shop links)', 'publileaf' )
				: __( 'More settings', 'publileaf' );
			// The argument tells wp-admin that the other view was chosen. Other editors ignore it.
			echo '<p class="pla-more"><a href="' . esc_url( add_query_arg( 'publileaf_view', 'advanced', $screen['editor'] ) ) . '">' . esc_html( $label ) . '</a></p>';
		}
	}
	echo '</div><!-- /publileaf-assistant -->';
}

/**
 * Say that a step of this book stopped, and offer to take it up or to dismiss it.
 *
 * It is a form of its own, above the form of the step.
 *
 * @param array $screen Screen data from render().
 */
function render_interrupted( array $screen ): void {
	$job = Import\interrupted_job( $screen['book'] );
	if ( ! $job ) {
		return;
	}
	printf( '<form class="pla-notice is-problem" method="post" action="%s">', esc_url( step_url( $screen['base'], $screen['book'], $screen['step'] ) ) );
	wp_nonce_field( nonce_action( $screen['step'], $screen['book'] ), 'publileaf_nonce', false );
	printf( '<input type="hidden" name="publileaf_book" value="%d">', (int) $screen['book'] );
	echo '<p role="status">' . esc_html( Import\interrupted_message( $job ) ) . '</p><p class="pla-actions">';
	echo '<button type="submit" class="pla-link" name="publileaf_do" value="discard">' . esc_html__( 'Discard', 'publileaf' ) . '</button> ';
	// Page pictures of a PDF made in the browser are gone, so the person sends them again.
	$again = 'sample' !== $job['step'] ? step_url( $screen['base'], $screen['book'], 'upload' )
		: ( 'pdf' === Import\edition_format( $screen['state']['edition'] ) && Admin\pdf_renders_in_browser()
			? step_url( $screen['base'], $screen['book'], 'sample', array( 'publileaf_chosen' => implode( ',', $job['positions'] ) ) )
			: '' );
	if ( '' === $again ) {
		echo '<button type="submit" class="pla-button" name="publileaf_do" value="retry">' . esc_html__( 'Try again', 'publileaf' ) . '</button>';
	} else {
		echo '<a class="pla-button" href="' . esc_url( $again ) . '">' . esc_html__( 'Try again', 'publileaf' ) . '</a>';
	}
	echo '</p></form>';
}

/**
 * The step to show: the one in the address, but none before the book has reached it.
 *
 * @param array|null $state   State from read_state(), or null for a new book.
 * @param int        $book_id Draft, or 0 for a new book.
 */
function shown_step( ?array $state, int $book_id = 0 ): string {
	if ( SELL_STEP === requested_step() && can_sell( $book_id, $state ) ) {
		return SELL_STEP;
	}
	$reached   = $state ? (int) array_search( $state['step'], STEPS, true ) : 0;
	$requested = array_search( requested_step(), STEPS, true );
	return STEPS[ false === $requested ? $reached : min( $reached, $requested ) ];
}

/**
 * The result of the last action named in the address, or an empty string.
 */
function requested_notice(): string {
	$notice = filter_input( INPUT_GET, 'publileaf_notice' );
	return is_string( $notice ) ? sanitize_key( $notice ) : '';
}

/**
 * What the current screen is, for the title of the page around the assistant. Empty when
 * the assistant is not shown.
 */
function page_title(): string {
	$book_id = requested_book();
	if ( '' === requested_step() || ! current_user_can( Catalogue\EDIT_BOOKS )
		|| ( $book_id && ! Catalogue\editable_draft( $book_id ) ) ) {
		return '';
	}
	$step = shown_step( $book_id ? read_state( $book_id ) : null, $book_id );
	if ( 'publish' === $step && 'published' === requested_notice() ) {
		return Catalogue\book_page_url( $book_id )
			? online_heading( $book_id )
			: offline_heading( $book_id );
	}
	/* translators: 1: Current step number, 2: Number of steps, 3: Name of the step. */
	return sprintf( __( 'Step %1$d of %2$d: %3$s', 'publileaf' ), (int) array_search( $step, visible_steps(), true ) + 1, count( visible_steps() ), step_labels( true )[ $step ] );
}

/**
 * Names of the four steps.
 *
 * @param bool $optional Also name the optional step that sells the book.
 */
function step_labels( bool $optional = false ): array {
	return array(
		'upload'  => __( 'File', 'publileaf' ),
		'details' => __( 'Details', 'publileaf' ),
		'sample'  => __( 'Reading sample', 'publileaf' ),
		'publish' => __( 'Publish', 'publileaf' ),
	) + ( $optional ? array( SELL_STEP => __( 'Sell', 'publileaf' ) ) : array() );
}

/**
 * Open the form of a step and print its hidden fields.
 *
 * @param array  $screen     Screen data from render().
 * @param string $operation  Operation of the form's main button, or an empty string.
 * @param string $attributes Further, already escaped attributes.
 */
function render_form_start( array $screen, string $operation, string $attributes = '' ): void {
	$url = step_url( $screen['base'], $screen['book'], $screen['step'] );
	printf(
		'<form id="publileaf-step" class="pla-form" method="post" action="%s" data-busy="%s"%s>',
		esc_url( $url ),
		esc_attr__( 'Please wait …', 'publileaf' ),
		$attributes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller.
	);
	wp_nonce_field( nonce_action( $screen['step'], $screen['book'] ), 'publileaf_nonce', false );
	printf( '<input type="hidden" name="publileaf_book" value="%d">', (int) $screen['book'] );
	if ( $screen['state'] ) {
		$revision = $screen['state'][ 'publish' === $screen['step'] ? 'shown' : 'revision' ];
		printf( '<input type="hidden" name="publileaf_revision" value="%s">', esc_attr( $revision ) );
	}
	if ( $operation ) {
		printf( '<input type="hidden" name="publileaf_do" value="%s">', esc_attr( $operation ) );
	}
}

/**
 * Print the book's name, the way out, the four steps and what happened last.
 *
 * @param array  $screen Screen data.
 * @param string $leave  'save' for a button that keeps what was entered, otherwise a link.
 */
function render_frame( array $screen, string $leave = '' ): void {
	echo '<div class="pla-top"><p class="pla-book">' . esc_html( '' !== $screen['title'] ? $screen['title'] : __( 'New book', 'publileaf' ) ) . '</p>';
	if ( 'save' === $leave ) {
		echo '<button type="submit" class="pla-link" name="publileaf_later" value="1" data-publileaf-pdf-later>' . esc_html__( 'Save and continue later', 'publileaf' ) . '</button>';
	} else {
		echo '<a class="pla-link" href="' . esc_url( $screen['done'] ) . '">' . esc_html__( 'Back to my books', 'publileaf' ) . '</a>';
	}
	echo '</div>';
	render_steps( $screen );
	render_notice( $screen );
	render_returned( $screen );
}

/**
 * Show why the book was sent back, on every step until it is saved for approval again.
 *
 * @param array $screen Screen data.
 */
function render_returned( array $screen ): void {
	$reason = $screen['state']['progress']['returned']['reason'] ?? '';
	if ( '' === $reason ) {
		return;
	}
	echo '<div class="pla-notice is-problem"><p><strong>' . esc_html(
		own_book( $screen['book'] )
			? __( 'Your book was sent back. Please change this and save it for approval again:', 'publileaf' )
			: __( 'This book was sent back with this reason:', 'publileaf' )
	) . '</strong></p><p>' . nl2br( esc_html( $reason ) ) . '</p></div>';
}

/**
 * Print the steps and where the book is among them.
 *
 * @param array $screen Screen data.
 */
function render_steps( array $screen ): void {
	$labels  = step_labels( true );
	$steps   = visible_steps();
	$current = (int) array_search( $screen['step'], $steps, true );
	$sold    = count( STEPS ) === $screen['reached'] && is_on_sale( $screen['book'], $screen['state']['digest'] );
	?>
	<nav class="pla-steps" aria-label="<?php esc_attr_e( 'Publishing steps', 'publileaf' ); ?>">
		<ol>
			<?php
			foreach ( $steps as $position => $step ) :
				$done   = $position !== $current && ( $position < max( $screen['reached'], $current ) || ( SELL_STEP === $step && $sold ) );
				$class  = $position === $current ? 'is-current' : ( $done ? 'is-done' : 'is-open' );
				$linked = $position !== $current && $position <= $screen['reached'];
				?>
				<li class="<?php echo esc_attr( $class ); ?>"<?php echo $position === $current ? ' aria-current="step"' : ''; ?>>
					<?php if ( $linked ) : ?>
						<a href="<?php echo esc_url( step_url( $screen['base'], $screen['book'], $step ) ); ?>">
					<?php endif; ?>
					<span class="pla-step-number" aria-hidden="true"><?php echo $done ? '✓' : (int) $position + 1; ?></span>
					<span class="pla-step-name"><?php echo esc_html( $labels[ $step ] ); ?></span>
					<?php if ( $done ) : ?>
						<span class="pla-hidden-text"><?php esc_html_e( 'done', 'publileaf' ); ?></span>
					<?php endif; ?>
					<?php echo $linked ? '</a>' : ''; ?>
					<span class="pla-hidden-text pla-step-spoken"><?php echo esc_html( $done ? $labels[ $step ] . ' ' . __( 'done', 'publileaf' ) : $labels[ $step ] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ol>
	</nav>
	<p class="pla-steps-line">
		<?php
		/* translators: 1: Current step number, 2: Number of steps, 3: Name of the step. */
		printf( esc_html__( 'Step %1$d of %2$d: %3$s', 'publileaf' ), (int) $current + 1, count( $steps ), esc_html( $labels[ $screen['step'] ] ) );
		?>
	</p>
	<?php
}

/**
 * Say what the last action did.
 *
 * @param array $screen Screen data.
 */
function render_notice( array $screen ): void {
	$notice = $screen['notice'];
	if ( '' === $notice || 'published' === $notice ) {
		return;
	}
	$calm = array(
		'duplicate'  => __( 'You already uploaded this file. Continue with its existing draft.', 'publileaf' ),
		'requested'  => __( 'Draft saved for approval.', 'publileaf' ),
		'returned'   => __( 'The book was sent back. Its author sees your reason.', 'publileaf' ),
		'on_sale'    => __( 'The book is on sale now. Its page shows the price and leads to the shop.', 'publileaf' ),
		'sale_saved' => __( 'Saved.', 'publileaf' ),
	);
	if ( isset( $calm[ $notice ] ) ) {
		echo '<p class="pla-notice" role="status" tabindex="-1" autofocus>' . esc_html( $calm[ $notice ] ) . '</p>';
		return;
	}
	echo '<p class="pla-notice is-problem" role="alert" tabindex="-1" autofocus>' . esc_html( problem_message( $notice, $screen ) ) . '</p>';
}

/**
 * Explain why the last action did not succeed.
 *
 * @param string $reason Reason code.
 * @param array  $screen Screen data.
 */
function problem_message( string $reason, array $screen ): string {
	// A text book is chosen by sections, a book of pictures by pages.
	$count   = count( $screen['state']['edition']['metadata']['spine'] ?? array() );
	$text    = 'reflowable' === ( $screen['state']['edition']['metadata']['profile'] ?? '' );
	$message = match ( $reason ) {
		'stale'             => __( 'This draft changed. Review the current version and try again.', 'publileaf' ),
		'too_large'         => 'sample' === $screen['step']
			? __( 'These pages are too large for this server. Choose fewer pages.', 'publileaf' )
			: \PubliLeaf\Admin\too_large_message(),
		'invalid_details'   => __( 'Enter a title. The title and the name can have up to 200 characters, the description up to 1000.', 'publileaf' ),
		'invalid_isbn'      => __( 'This ISBN does not fit. Copy all 10 or 13 digits exactly as you got them, or leave the field empty.', 'publileaf' ),
		'invalid_selection' => sprintf(
			/* translators: %d: Most sections or pages a reading sample may contain. */
			$text ? __( 'Choose at least one section and at most %d, so that part of the book stays private.', 'publileaf' ) : __( 'Choose at least one page and at most %d, so that part of the book stays private.', 'publileaf' ),
			Import\sample_limit( $count )
		),
		'sample_limit'      => $text ? __( 'This selection shows too much of the book. Choose fewer or shorter sections.', 'publileaf' ) : __( 'This selection shows too much of the book. Choose fewer pages.', 'publileaf' ),
		'invalid_price'     => __( 'Enter the price with digits only, for example 12.50.', 'publileaf' ),
		'sale_changed'      => __( 'The sale of this book was changed in the meantime. Nothing was saved. Check the current entries below.', 'publileaf' ),
		'sold_already'      => __( 'This book already sells through another product of your shop. Nothing was changed.', 'publileaf' ),
		'price_missing'     => __( 'Enter a price first. For a free book, enter 0.', 'publileaf' ),
		'missing_reason'    => __( 'Write what should be changed, so that the author knows what to do.', 'publileaf' ),
		'publish_failed'    => __( 'Not everything could be published. Check the ticks below and try again.', 'publileaf' ),
		default             => \PubliLeaf\Admin\known_error_message( $reason )
			?? ( SELL_STEP === $screen['step'] ? \PubliLeaf\Admin\sale_message( $reason ) : null )
			?? ( 'upload' === $screen['step']
				? \PubliLeaf\Admin\import_error_message( $reason )
				: __( 'This step could not be saved. Check your choices and try again.', 'publileaf' ) ),
	};

	// After a failed publication the person needs to know what anyone can see right now.
	$online = 'publish' === $screen['step'] && 'stale' !== $reason && current_user_can( Catalogue\PUBLISH_BOOKS )
		? online_parts( $screen['book'] )
		: array();
	/* translators: %s: Names of the parts, such as the book page and the cover. */
	return $online ? $message . ' ' . sprintf( __( 'Online now: %s.', 'publileaf' ), wp_sprintf( '%l', $online ) ) : $message;
}

/**
 * Print the heading of a step and one sentence about it.
 *
 * @param string $heading The question of the step.
 * @param string $intro   What the answer is used for.
 */
function render_question( string $heading, string $intro ): void {
	echo '<h1>' . esc_html( $heading ) . '</h1><p class="pla-intro">' . esc_html( $intro ) . '</p>';
}

/**
 * Print a cover picture on top of a placeholder that carries the title.
 *
 * @param string $url   Picture, or an empty string.
 * @param string $title Book title.
 */
function render_cover( string $url, string $title ): void {
	echo '<span class="pla-cover" aria-hidden="true"><span>' . esc_html( $title ) . '</span>';
	if ( $url ) {
		echo '<img src="' . esc_url( $url ) . '" alt="" decoding="async">';
	}
	echo '</span>';
}

/**
 * Print why no file can be uploaded yet, and for whoever can change that the way to the setup.
 */
function render_setup_needed(): void {
	if ( ! Admin\can_run_setup() ) {
		echo '<p class="pla-notice is-problem">' . esc_html__( 'Books cannot be uploaded yet. Please ask the person who manages this website to finish the PubliLeaf setup.', 'publileaf' ) . '</p>';
		return;
	}
	echo '<p class="pla-notice is-problem">' . esc_html( Admin\blocked_reason() ) . '</p>';
	echo '<a class="pla-button is-primary" href="' . esc_url( Admin\setup_url() ) . '">' . esc_html__( 'Set up now', 'publileaf' ) . '</a>';
}

/**
 * Print the file step.
 *
 * @param array $screen Screen data.
 */
function render_upload_step( array $screen ): void {
	$files = accepted_files();
	$size  = size_format( $files['max_bytes'] );
	$has   = ! empty( $screen['state']['digest'] );
	$ready = null !== Storage\upload_directory();

	$too_large = \PubliLeaf\Admin\too_large_message();

	render_form_start(
		$screen,
		'upload',
		sprintf(
			' enctype="multipart/form-data" data-upload data-max-bytes="%d" data-too-large="%s" data-failed="%s" data-expired="%s"',
			(int) $files['max_bytes'],
			esc_attr( $too_large ),
			esc_attr__( 'The file did not arrive. Check your internet connection and choose the file again. If this happens again, tell the person who manages this website.', 'publileaf' ),
			esc_attr__( 'The file was not saved, because you signed in again or this page was open too long. Reload the page and choose the file again.', 'publileaf' )
		)
			. pdf_attributes( 'upload' )
	);
	render_frame( $screen );
	render_question(
		__( 'Choose your book file', 'publileaf' ),
		__( 'The finished file, as you saved it from your writing or drawing program.', 'publileaf' )
	);

	if ( $has ) {
		echo '<div class="pla-note"><p>' . esc_html__( 'Your file is saved and private. Choose another file only to replace it.', 'publileaf' ) . '</p>';
		echo '<a class="pla-button is-primary" href="' . esc_url( step_url( $screen['base'], $screen['book'], 'details' ) ) . '">' . esc_html__( 'Continue', 'publileaf' ) . '</a></div>';
	}
	if ( ! $ready ) {
		render_setup_needed();
		echo '</form>';
		return;
	}
	Admin\render_unchecked_note( 'pla-notice' );

	if ( ! $screen['book'] ) {
		printf( '<input type="hidden" name="publileaf_token" value="%s">', esc_attr( bin2hex( random_bytes( 16 ) ) ) );
	}
	?>
	<label class="pla-drop" for="publileaf-file">
		<svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true" focusable="false"><path d="M12 16V4M7 9l5-5 5 5M4 17v3h16v-3"/></svg>
		<strong><?php esc_html_e( 'Drag the file here or tap', 'publileaf' ); ?></strong>
		<span>
			<?php
			echo esc_html(
				in_array( 'pdf', $files['extensions'], true )
					/* translators: %s: Largest file size that can be uploaded. */
					? sprintf( __( 'EPUB (novels, text), CBZ (comics) or PDF, at most %s', 'publileaf' ), $size )
					/* translators: %s: Largest file size that can be uploaded. */
					: sprintf( __( 'EPUB (novels, text) or CBZ (comics), at most %s', 'publileaf' ), $size )
			);
			?>
		</span>
		<input type="file" id="publileaf-file" name="epub" accept="<?php echo esc_attr( '.' . implode( ',.', $files['extensions'] ) ); ?>" required>
	</label>
	<div class="pla-busy" hidden>
		<p class="pla-busy-text" role="status" data-uploading="<?php esc_attr_e( 'Uploading your file. Please keep this page open.', 'publileaf' ); ?>" data-checking="<?php esc_attr_e( 'Your file has arrived and is being checked. Please wait a moment.', 'publileaf' ); ?>"><?php esc_html_e( 'Uploading your file. Please keep this page open.', 'publileaf' ); ?></p>
		<p class="pla-progress" hidden><progress max="1" value="0" aria-label="<?php esc_attr_e( 'Upload progress', 'publileaf' ); ?>"></progress><span aria-hidden="true"></span><button type="button" class="pla-link"><?php esc_html_e( 'Cancel upload', 'publileaf' ); ?></button></p>
	</div>
	<p class="pla-warning" role="alert" hidden></p>
	<?php Admin\pdf_form_status(); ?>
	<p class="pla-actions pla-send"><button type="submit" class="pla-button is-primary"><?php esc_html_e( 'Upload file', 'publileaf' ); ?></button></p>
	<p class="pla-note">
		<strong><?php esc_html_e( 'Only you see this file.', 'publileaf' ); ?></strong>
		<?php esc_html_e( 'Nothing is published before you allow it in the last step.', 'publileaf' ); ?>
	</p>
	<details class="pla-help">
		<summary><?php esc_html_e( 'I do not know which file to take', 'publileaf' ); ?></summary>
		<p><?php esc_html_e( 'Take the file you would also give to readers. Word files do not work as they are: save the book as EPUB 3 first. In LibreOffice choose File → Export As → Export as EPUB, and Pages can export EPUB too.', 'publileaf' ); ?></p>
		<?php if ( in_array( 'pdf', $files['extensions'], true ) ) : ?>
			<p><?php echo esc_html( pdf_advice() ); ?></p>
		<?php endif; ?>
		<?php if ( ! $screen['book'] ) : ?>
			<p><label><input type="checkbox" name="publileaf_separate" value="1"> <?php esc_html_e( 'Create a separate draft even if I already uploaded this file', 'publileaf' ); ?></label></p>
		<?php endif; ?>
	</details>
	</form>
	<?php
}

/**
 * Why an EPUB made from the manuscript serves readers better than a PDF.
 */
function pdf_advice(): string {
	return __( 'The pages of a PDF keep their size and are hard to read on a phone. If you still have the manuscript of a text book, save it as EPUB 3 and upload that file instead.', 'publileaf' );
}

/**
 * The attributes that let the browser prepare PDF pages, as a string for render_form_start().
 *
 * @param string $mode   'upload' or 'sample'.
 * @param string $digest  Digest of the stored edition, for samples.
 * @param int    $book_id Book of that edition, for samples.
 */
function pdf_attributes( string $mode, string $digest = '', int $book_id = 0 ): string {
	ob_start();
	Admin\pdf_form_attributes( $mode, $digest, $book_id );
	return (string) ob_get_clean();
}

/**
 * Print the details step.
 *
 * @param array $screen Screen data.
 */
function render_details_step( array $screen ): void {
	$book     = get_post( $screen['book'] );
	$edition  = $screen['state']['edition'];
	$metadata = $edition['metadata'];
	$details  = $screen['state']['progress']['details'] ?? Catalogue\public_listing( $screen['book'] ) ?? array(
		'title'   => ! empty( $metadata['title'] ) ? $metadata['title'] : $book->post_title,
		'author'  => implode( ', ', $metadata['authors'] ?? array() ),
		'summary' => '',
	);
	$cover    = private_preview_url( $screen['book'], $edition );
	// A refused step comes back as it was typed.
	$details = ( in_array( $screen['notice'], REFUSED_ENTRIES, true ) ? typed_details( $screen['book'] ) : array() ) + $details;
	// Drafts from before the field have no entry of their own and keep the public one.
	$shown = shown_isbn( $screen['book'], $screen['state']['progress'] );
	$isbn  = $details['isbn'] ?? $shown;
	/* translators: 1: Characters used, 2: Most characters. */
	$count = __( '%1$d of %2$d characters', 'publileaf' );

	render_form_start( $screen, 'details' );
	// Pressing Enter saves and continues, not "save and continue later" above the form.
	echo '<button type="submit" class="pla-default" tabindex="-1" aria-hidden="true">' . esc_html__( 'Save and continue', 'publileaf' ) . '</button>';
	render_frame( $screen, 'save' );
	render_question(
		__( 'Are these details right?', 'publileaf' ),
		__( 'We read them from your file. This is exactly what people will see on the website.', 'publileaf' )
	);
	if ( 'pdf' === Import\edition_format( $edition ) ) {
		printf(
			'<p class="pla-note">%s <a href="%s">%s</a></p>',
			esc_html( pdf_advice() ),
			esc_url( step_url( $screen['base'], $screen['book'], 'upload' ) ),
			esc_html__( 'Choose another file', 'publileaf' )
		);
	}
	?>
	<div class="pla-columns">
		<div class="pla-fields">
			<label class="pla-field"><?php esc_html_e( 'Title', 'publileaf' ); ?>
				<input type="text" name="publileaf_title" maxlength="200" required value="<?php echo esc_attr( $details['title'] ); ?>"></label>
			<label class="pla-field"><?php esc_html_e( 'Who is the book by?', 'publileaf' ); ?>
				<input type="text" name="publileaf_author" maxlength="200" value="<?php echo esc_attr( $details['author'] ); ?>"></label>
			<label class="pla-field"><?php esc_html_e( 'What is it about?', 'publileaf' ); ?>
				<span class="pla-aside"><?php esc_html_e( '(2 to 3 sentences)', 'publileaf' ); ?></span>
				<textarea name="publileaf_summary" maxlength="1000" rows="4" data-count="<?php echo esc_attr( $count ); ?>"><?php echo esc_textarea( $details['summary'] ); ?></textarea></label>
			<p class="pla-count"><?php echo esc_html( sprintf( $count, mb_strlen( $details['summary'] ), 1000 ) ); ?></p>
			<label class="pla-field">ISBN
				<span class="pla-aside"><?php esc_html_e( '(if your book has one)', 'publileaf' ); ?></span>
				<input type="text" name="publileaf_isbn" maxlength="40" autocomplete="off" value="<?php echo esc_attr( $isbn ); ?>"></label>
			<input type="hidden" name="publileaf_isbn_seen" value="<?php echo esc_attr( $shown ); ?>">
		</div>
		<div class="pla-side">
			<p class="pla-label"><?php esc_html_e( 'Cover', 'publileaf' ); ?></p>
			<?php if ( $cover ) : ?>
				<?php render_cover( $cover, $details['title'] ); ?>
				<p class="pla-aside"><?php esc_html_e( 'Taken from your file', 'publileaf' ); ?></p>
			<?php else : ?>
				<p class="pla-aside"><?php esc_html_e( 'Your file has no cover picture.', 'publileaf' ); ?></p>
				<p class="pla-aside"><?php esc_html_e( 'To add one, give the book a cover picture in your writing program, export it again and upload the new file one step back.', 'publileaf' ); ?></p>
			<?php endif; ?>
		</div>
	</div>
	<p class="pla-actions">
		<a class="pla-button" href="<?php echo esc_url( step_url( $screen['base'], $screen['book'], 'upload' ) ); ?>"><?php esc_html_e( 'Back', 'publileaf' ); ?></a>
		<button type="submit" class="pla-button is-primary"><?php esc_html_e( 'Save and continue', 'publileaf' ); ?></button>
	</p>
	</form>
	<?php
}

/**
 * Name one section or page of the reading order.
 *
 * @param string $profile  Kind of edition.
 * @param int    $position Position in reading order, starting at 1.
 * @param array  $unit     What is known about it, see Import\section_name(). May be empty.
 */
function section_label( string $profile, int $position, array $unit = array() ): string {
	if ( 'reflowable' === $profile ) {
		return Import\section_name( $unit, $position );
	}
	/* translators: %d: Position in reading order. */
	return sprintf( __( 'Page %d', 'publileaf' ), $position );
}

/**
 * Print the reading sample step.
 *
 * @param array $screen Screen data.
 */
function render_sample_step( array $screen ): void {
	$book_id = $screen['book'];
	$edition = $screen['state']['edition'];
	$sample  = $screen['state']['sample'];
	$profile = (string) ( $edition['metadata']['profile'] ?? '' );
	$count   = count( $edition['metadata']['spine'] ?? array() );
	$limit   = Import\sample_limit( $count );
	$pdf     = 'pdf' === Import\edition_format( $edition );
	$browser = $pdf && Admin\pdf_renders_in_browser();
	// A sample of an earlier file may still be online. Going on without a new one keeps it there.
	$onward = Catalogue\approved_sample( $book_id ) ? __( 'Keep the sample that is online', 'publileaf' ) : __( 'Continue without a sample', 'publileaf' );
	$skip   = '<button type="submit" class="pla-link" name="publileaf_do" value="skip" formnovalidate data-publileaf-pdf-skip>'
		. esc_html( $onward ) . '</button>';

	render_form_start(
		$screen,
		'sample',
		$browser ? ' enctype="multipart/form-data"' . pdf_attributes( 'sample', $screen['state']['digest'], $book_id ) : ''
	);
	printf( '<input type="hidden" name="publileaf_edition" value="%s">', esc_attr( $screen['state']['digest'] ) );
	echo '<button type="submit" class="pla-default" tabindex="-1" aria-hidden="true">' . esc_html__( 'Save sample and continue', 'publileaf' ) . '</button>';
	render_frame( $screen, 'save' );
	render_question(
		__( 'What may people read first?', 'publileaf' ),
		'reflowable' === $profile ? __( 'Tap the sections that everyone may read for free. The rest stays private.', 'publileaf' ) : __( 'Tap the pages that everyone may read for free. The rest stays private.', 'publileaf' )
	);
	// The count alone would promise more than a text book allows.
	if ( 'reflowable' === $profile ) {
		echo '<p class="pla-note pla-share">' . esc_html__( 'For a text-based book, the sample may show at most 40 percent of the text.', 'publileaf' ) . '</p>';
		echo '<p class="pla-note">' . esc_html__( 'The sample leaves out very large and very small pictures, drawings and any picture after the twelfth.', 'publileaf' ) . '</p>';
		echo '<p class="pla-aside">' . esc_html__( 'The sample shows your text without your own design, such as fonts and colours. Whoever buys the book gets your file unchanged.', 'publileaf' ) . '</p>';
	}
	$back = '<a class="pla-button" href="' . esc_url( step_url( $screen['base'], $book_id, 'details' ) ) . '">' . esc_html__( 'Back', 'publileaf' ) . '</a>';

	if ( $count < 2 ) {
		$too_few = 'reflowable' === $profile ? __( 'This edition has too few sections for a limited sample.', 'publileaf' ) : __( 'This edition has too few pages for a limited sample.', 'publileaf' );
		echo '<p class="pla-note">' . esc_html( $too_few ) . '</p>';
		echo '<p class="pla-actions">' . wp_kses_post( $back ) . $skip . '</p></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped text.
		return;
	}

	$outline   = Import\section_outline( $book_id, $edition );
	$sizes     = $outline['sizes'];
	$language  = Catalogue\language_tag( $edition['metadata']['language'] ?? '' );
	$budget    = $sizes ? Import\sample_text_limit( array_sum( $sizes ) ) : 0;
	$suggested = Import\suggested_positions( $profile, $count, $sizes, $outline['pictured'] );
	$oversized = array_filter( $sizes, static fn( int $size ): bool => $size > $budget && $size >= Import\SAMPLE_SHORT_SECTION );
	// Said only where it is true. An empty suggestion can also mean that the text starts far from
	// the front, and in a picture book the title alone does not fit while its pages do.
	$long_text = array_sum( $oversized ) > array_sum( $sizes ) / 2;
	$suggest   = '1' === filter_input( INPUT_GET, 'publileaf_suggest' );
	$selected  = $sample && ! $suggest ? array_keys( $sample ) : $suggested;
	// A refused choice comes back as it was ticked.
	$chosen = array_filter(
		array_map( 'absint', explode( ',', (string) filter_input( INPUT_GET, 'publileaf_chosen' ) ) ),
		static fn( int $position ): bool => $position >= 1 && $position <= $count
	);
	if ( $chosen && ! $suggest ) {
		$selected = array_values( array_unique( $chosen ) );
	}
	$all    = '1' === filter_input( INPUT_GET, 'publileaf_all' ) || ( $selected && max( $selected ) > CARDS_SHOWN );
	$shown  = $all ? $count : min( $count, CARDS_SHOWN );
	$stored = null !== Storage\verified_directory();
	$visual = 'reflowable' !== $profile && $stored;
	$used   = array_sum( array_intersect_key( $sizes, array_flip( $selected ) ) );
	if ( $budget ) {
		/* translators: 1: Sections selected, 2: How full the sample is, in percent. */
		$tally  = __( 'Selected: %1$d. The sample is %2$d percent full.', 'publileaf' );
		$second = (int) ceil( 100 * $used / $budget );
	} else {
		/* translators: 1: Sections selected, 2: Most that a sample may contain. */
		$tally  = __( '%1$d of %2$d possible selected', 'publileaf' );
		$second = $limit;
	}
	$too_long = __( 'That would show too much of the text. Remove a section first or choose a shorter one.', 'publileaf' );
	/* translators: 1: Most sections or pages a reading sample may contain, 2: How many the book has. */
	$most = 'reflowable' === $profile ? __( 'The reading sample may have at most %1$d of the %2$d sections. Remove one first.', 'publileaf' ) : __( 'The reading sample may have at most %1$d of the %2$d pages. Remove one first.', 'publileaf' );
	$full = sprintf( $most, $limit, $count );
	$more = __( 'That is more than half of your book. You can still continue.', 'publileaf' );
	$half = $count / 2;
	?>
	<div class="pla-tally">
		<strong class="pla-tally-text" role="status" data-template="<?php echo esc_attr( $tally ); ?>"><?php echo esc_html( sprintf( $tally, count( $selected ), $second ) ); ?></strong>
		<progress max="<?php echo $budget ? 100 : (int) $limit; ?>" value="<?php echo $budget ? (int) min( 100, $second ) : count( $selected ); ?>" aria-hidden="true"></progress>
		<?php if ( $suggested ) : ?>
			<a class="pla-link" data-suggest href="<?php echo esc_url( step_url( $screen['base'], $book_id, 'sample', array( 'publileaf_suggest' => 1 ) ) ); ?>"><?php esc_html_e( 'Take our suggestion', 'publileaf' ); ?></a>
		<?php endif; ?>
	</div>
	<?php if ( $long_text ) : ?>
		<p class="pla-note"><?php esc_html_e( 'Most of your text is in sections longer than a reading sample may be. Split your book into shorter chapters and upload it again.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<ul class="pla-sections<?php echo $visual && ! $browser ? ' has-pictures' : ''; ?>" data-limit="<?php echo (int) $limit; ?>"<?php echo $budget ? ' data-budget="' . (int) $budget . '"' : ''; ?>>
		<?php for ( $position = 1; $position <= $shown; $position++ ) : ?>
			<li>
				<?php
				$peek = array(
					'book'     => $book_id,
					'digest'   => $screen['state']['digest'],
					'profile'  => $profile,
					'position' => $position,
					'name'     => section_label( $profile, $position, ( $sample[ $position ] ?? array() ) + array( 'title' => $outline['names'][ $position ] ?? '' ) ),
					'excerpt'  => $outline['excerpts'][ $position ] ?? '',
					'pictured' => in_array( $position, $outline['pictured'], true ),
					'format'   => Import\edition_format( $edition ),
					'browser'  => $browser,
					'language' => $language,
				);
				// The picture of a page stands above its tick box, the first words of a text below it.
				if ( $stored && 'reflowable' !== $profile ) {
					render_peek( $peek );
				}
				?>
				<label class="pla-section">
					<input type="checkbox" name="publileaf_sections[]" value="<?php echo (int) $position; ?>"<?php echo in_array( $position, $selected, true ) ? ' checked' : ''; ?><?php echo in_array( $position, $suggested, true ) ? ' data-suggested' : ''; ?><?php echo isset( $sizes[ $position ] ) ? ' data-size="' . (int) $sizes[ $position ] . '"' : ''; ?>>
					<?php render_section_name( 'strong', $profile, $position, ( $sample[ $position ] ?? array() ) + array( 'title' => $outline['names'][ $position ] ?? '' ), $language ); ?>
					<?php if ( $sizes && ! ( $sizes[ $position ] ?? 0 ) ) : ?>
						<span class="pla-aside pla-empty"><?php esc_html_e( 'No text', 'publileaf' ); ?></span>
					<?php endif; ?>
				</label>
				<?php
				if ( $stored && 'reflowable' === $profile ) {
					render_peek( $peek );
				}
				?>
			</li>
		<?php endfor; ?>
	</ul>
	<?php if ( $browser && $stored ) : ?>
		<p class="pla-aside pla-peek-note"><?php esc_html_e( 'For a preview your browser loads the whole PDF. With a large file this takes a moment.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<?php if ( $stored ) : ?>
		<template class="pla-lightbox-template">
			<dialog class="pla-lightbox" aria-labelledby="pla-lightbox-title">
				<div class="pla-lightbox-bar">
					<h2 class="pla-lightbox-title" id="pla-lightbox-title"></h2>
					<button type="button" class="pla-button pla-lightbox-close"><?php esc_html_e( 'Close', 'publileaf' ); ?></button>
				</div>
				<div class="pla-lightbox-stage" data-loading="<?php esc_attr_e( 'Loading the preview.', 'publileaf' ); ?>" data-failed="<?php esc_attr_e( 'The preview cannot be shown right now.', 'publileaf' ); ?>"></div>
				<p class="pla-lightbox-status" role="status"></p>
				<p class="pla-lightbox-warning" role="alert"></p>
				<div class="pla-lightbox-bar">
					<button type="button" class="pla-button pla-lightbox-previous"><?php echo 'reflowable' === $profile ? esc_html__( 'Previous section', 'publileaf' ) : esc_html__( 'Previous page', 'publileaf' ); ?></button>
					<label class="pla-tick"><input type="checkbox" class="pla-lightbox-tick"><span><?php esc_html_e( 'Free to read', 'publileaf' ); ?></span></label>
					<button type="button" class="pla-button pla-lightbox-next"><?php echo 'reflowable' === $profile ? esc_html__( 'Next section', 'publileaf' ) : esc_html__( 'Next page', 'publileaf' ); ?></button>
				</div>
			</dialog>
		</template>
	<?php endif; ?>
	<?php if ( $shown < $count ) : ?>
		<p><a class="pla-link" href="<?php echo esc_url( step_url( $screen['base'], $book_id, 'sample', array( 'publileaf_all' => 1 ) ) ); ?>">
			<?php
			/* translators: %d: Number of sections or pages. */
			printf( esc_html__( 'Show all %d', 'publileaf' ), (int) $count );
			?>
		</a></p>
	<?php endif; ?>
	<p class="pla-warning pla-limit" role="alert" data-message="<?php echo esc_attr( $full ); ?>" data-too-long="<?php echo esc_attr( $too_long ); ?>"></p>
	<?php
	if ( $browser ) {
		echo '<div class="pla-note">';
		Admin\pdf_form_status();
		echo '</div>';
	}
	?>
	<p class="pla-actions pla-sample-actions">
		<?php
		echo wp_kses_post( $back );
		if ( ! $sample ) {
			echo $skip; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped text.
		} elseif ( $browser ) {
			// Keeping the sample must not wait for the pages to be prepared again.
			echo '<button type="submit" class="pla-link" name="publileaf_do" value="skip" formnovalidate data-publileaf-pdf-skip>'
				. esc_html__( 'Keep the current sample', 'publileaf' ) . '</button>';
		}
		?>
		<span class="pla-way-on">
			<?php if ( ! $budget ) : ?>
				<span class="pla-share-hint" role="status" data-half="<?php echo esc_attr( (string) $half ); ?>" data-message="<?php echo esc_attr( $more ); ?>"><?php echo count( $selected ) > $half ? esc_html( $more ) : ''; ?></span>
			<?php endif; ?>
			<button type="submit" class="pla-button is-primary"><?php esc_html_e( 'Save sample and continue', 'publileaf' ); ?></button>
		</span>
	</p>
	</form>
	<?php
}

/**
 * Print what opens the large preview of one page or section, next to its tick box: a small
 * picture of the page, or the first words of a section of text. It never ticks anything.
 *
 * @param array $unit 'book', 'digest', 'profile', 'position', 'name', 'excerpt', 'pictured',
 *                    'format', 'browser' and 'language'.
 */
function render_peek( array $unit ): void {
	$text = 'reflowable' === $unit['profile'];
	/* translators: %s: Name of a page or section. */
	$label = sprintf( __( 'Show preview: %s', 'publileaf' ), $unit['name'] );
	if ( $unit['browser'] ) {
		// The PDF script draws the picture; without it there is nothing to show.
		printf(
			'<button type="button" class="pla-peek" data-peek="canvas" data-page="%1$d" data-name="%2$s" aria-label="%3$s"><span class="pla-peek-picture"></span><span class="pla-peek-open">%4$s</span></button>',
			(int) $unit['position'],
			esc_attr( $unit['name'] ),
			esc_attr( $label ),
			esc_html__( 'Preview', 'publileaf' )
		);
		return;
	}
	$epub    = 'epub' === $unit['format'];
	$address = $epub
		? page_preview_url( $unit['book'], $unit['digest'], $unit['position'] )
		: Admin\private_cover_url( $unit['book'], $unit['digest'], $unit['position'] );
	// The first words are part of what the link shows, so they belong to its name as well.
	$words = $text && ! $unit['pictured'] && '' !== $unit['excerpt'];
	printf(
		'<a class="pla-peek%1$s" href="%2$s" target="_blank" data-peek="%3$s" data-name="%4$s"%5$s>',
		$text ? ' is-text' : '',
		esc_url( $address ),
		$text ? 'frame' : 'image',
		esc_attr( $unit['name'] ),
		$words ? '' : ' aria-label="' . esc_attr( $label ) . '"'
	);
	if ( ! $text ) {
		printf( '<img src="%s" alt="" loading="lazy" decoding="async">', esc_url( $address ) );
	} elseif ( $unit['pictured'] ) {
		printf( '<img src="%s" alt="" loading="lazy" decoding="async">', esc_url( page_preview_url( $unit['book'], $unit['digest'], $unit['position'], true ) ) );
	} elseif ( '' !== $unit['excerpt'] ) {
		printf(
			'<span class="pla-excerpt"%1$s dir="auto">%2$s</span>',
			'' !== $unit['language'] ? ' lang="' . esc_attr( $unit['language'] ) . '"' : '',
			esc_html( $unit['excerpt'] )
		);
	}
	printf(
		' <span class="pla-peek-open">%1$s%2$s</span></a>',
		esc_html__( 'Preview', 'publileaf' ),
		$words ? '<span class="pla-hidden-text">: ' . esc_html( $unit['name'] ) . '</span>' : ''
	);
}

/**
 * Print a section name, marked with the book's language when it comes from the book.
 *
 * @param string $tag      'strong' or 'h3'.
 * @param string $profile  Kind of edition.
 * @param int    $position Position in reading order.
 * @param array  $unit     See section_label().
 * @param string $language Language tag of the book, or empty.
 */
function render_section_name( string $tag, string $profile, int $position, array $unit, string $language ): void {
	$name       = section_label( $profile, $position, $unit );
	$own        = 'reflowable' === $profile && Import\has_book_name( $unit );
	$attributes = '';
	if ( $own ) {
		$attributes = ( '' !== $language ? ' lang="' . esc_attr( $language ) . '"' : '' ) . ' dir="auto"';
	}
	printf( '<%1$s%2$s>%3$s</%1$s>', tag_escape( $tag ), $attributes, esc_html( $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
}

/**
 * Print what readers will get of the sample.
 *
 * @param int    $book_id Draft.
 * @param string $profile Layout profile of the edition.
 * @param array  $sample  Private reading sample.
 */
function render_sample_reading( int $book_id, string $profile, array $sample ): void {
	$language = Catalogue\language_tag( Import\edition( $book_id )['metadata']['language'] ?? '' );
	?>
	<details class="pla-reading">
		<summary><?php esc_html_e( 'Read the sample', 'publileaf' ); ?></summary>
		<?php foreach ( $sample as $position => $unit ) : ?>
			<?php render_section_name( 'h3', $profile, (int) $position, $unit, $language ); ?>
			<?php if ( isset( $unit['jpeg'] ) ) : ?>
				<img src="<?php echo esc_url( sample_image_url( $book_id, (int) $position ) ); ?>" alt="<?php echo esc_attr( Import\sample_image_alt( $unit, (int) $position ) ); ?>" loading="lazy">
				<?php if ( ! isset( $unit['page_type'] ) && '' !== ( $unit['alt'] ?? '' ) ) : ?>
					<?php /* translators: %s: Text alternative of a picture. */ ?>
					<p class="description"><?php printf( esc_html__( 'Image description: %s', 'publileaf' ), esc_html( $unit['alt'] ) ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<div<?php echo '' !== $language ? ' lang="' . esc_attr( $language ) . '"' : ''; ?> dir="auto"><?php echo Import\sample_text_markup( $unit, static fn( int $number, array $picture ): string => sprintf( '<img src="%s" alt="%s" loading="lazy">', esc_url( sample_image_url( $book_id, (int) $position, $number ) ), esc_attr( $picture['alt'] ) ) . Import\picture_description( $picture['alt'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Cleaned there. ?></div>
			<?php endif; ?>
		<?php endforeach; ?>
	</details>
	<?php
}

/**
 * Print one tick of the publish step.
 *
 * @param string $part    'page', 'cover' or 'sample'.
 * @param bool   $checked Whether it starts ticked.
 * @param string $heading What happens.
 * @param string $detail  What exactly is shown.
 */
function render_tick( string $part, bool $checked, string $heading, string $detail ): void {
	?>
	<label class="pla-tick">
		<input type="checkbox" name="publileaf_show[]" value="<?php echo esc_attr( $part ); ?>"<?php checked( $checked ); ?>>
		<span><strong><?php echo esc_html( $heading ); ?></strong><span><?php echo esc_html( $detail ); ?></span></span>
	</label>
	<input type="hidden" name="publileaf_shown[]" value="<?php echo esc_attr( $part ); ?>">
	<?php
}

/**
 * Print the publish step: what others will see, and what may be shown.
 *
 * @param array $screen Screen data.
 */
function render_publish_step( array $screen ): void {
	$book_id = $screen['book'];
	$state   = $screen['state'];
	$details = $state['progress']['details'];
	$profile = (string) ( $state['edition']['metadata']['profile'] ?? '' );
	$listing = Catalogue\public_listing( $book_id );
	$may     = current_user_can( Catalogue\PUBLISH_BOOKS );
	$waiting = ! $may && is_waiting( $state );
	$cover   = publish_preview_url( $book_id, $state );

	render_form_start( $screen, '' );
	render_frame( $screen );
	// Whoever may not publish has nothing to tick and is asked something else.
	if ( $may ) {
		render_question(
			__( 'All correct? Then put it on the website', 'publileaf' ),
			__( 'Unticked means it stays private. You can change or withdraw everything later.', 'publileaf' )
		);
	} elseif ( $waiting ) {
		render_question(
			__( 'Your book is waiting for approval', 'publileaf' ),
			__( 'You do not have to do anything. An administrator checks it and puts it online.', 'publileaf' )
		);
	} else {
		render_question(
			__( 'All correct? Then ask for approval', 'publileaf' ),
			__( 'An administrator checks your book and puts it online.', 'publileaf' )
		);
	}
	if ( $listing && ! $waiting ) {
		echo '<p class="pla-note">' . esc_html(
			$may
				? __( 'What is online now stays until you save your changes.', 'publileaf' )
				: __( 'What is online now stays until an administrator approves your changes.', 'publileaf' )
		) . '</p>';
	}
	if ( ! empty( $listing['isbn'] ) && '' === shown_isbn( $book_id, $state['progress'] ) ) {
		/* translators: %s: ISBN. */
		echo '<p class="pla-note"><strong>' . esc_html( sprintf( __( 'Your changes take the ISBN %s off the book page.', 'publileaf' ), $listing['isbn'] ) ) . '</strong></p>';
	}
	$file_warning = $may ? Catalogue\file_warning( $book_id ) : '';
	if ( $file_warning ) {
		echo '<p class="pla-note" role="status" data-publileaf-hint="file"><strong>' . esc_html( $file_warning ) . '</strong></p>';
	}
	?>
	<div class="pla-columns">
		<div class="pla-preview">
			<p class="pla-aside"><?php esc_html_e( 'This is what others see', 'publileaf' ); ?></p>
			<?php render_cover( $cover, $details['title'] ); ?>
			<p class="pla-preview-title"><?php echo esc_html( $details['title'] ); ?></p>
			<?php if ( $details['author'] ) : ?>
				<p class="pla-aside"><?php echo esc_html( $details['author'] ); ?></p>
			<?php endif; ?>
			<?php $isbn = shown_isbn( $book_id, $state['progress'] ); ?>
			<?php if ( $isbn ) : ?>
				<p class="pla-aside"><?php echo esc_html( 'ISBN ' . $isbn ); ?></p>
			<?php endif; ?>
			<?php if ( $details['summary'] ) : ?>
				<p><?php echo nl2br( esc_html( $details['summary'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( $state['sample'] ) : ?>
				<?php render_sample_reading( $book_id, $profile, $state['sample'] ); ?>
			<?php endif; ?>
		</div>
		<div class="pla-ticks">
			<?php if ( $may ) : ?>
				<?php render_publish_ticks( $screen ); ?>
				<?php render_send_back( $screen ); ?>
			<?php endif; ?>
			<p class="pla-note"><?php esc_html_e( 'The whole book file is not published. It stays private.', 'publileaf' ); ?></p>
		</div>
	</div>
	<p class="pla-actions">
		<a class="pla-button" href="<?php echo esc_url( step_url( $screen['base'], $book_id, 'sample' ) ); ?>"><?php esc_html_e( 'Back', 'publileaf' ); ?></a>
		<?php if ( $may ) : ?>
			<button type="submit" class="pla-button is-primary" name="publileaf_do" value="publish"><?php echo $listing ? esc_html__( 'Save changes', 'publileaf' ) : esc_html__( 'Publish now', 'publileaf' ); ?></button>
		<?php elseif ( $waiting ) : ?>
			<a class="pla-button is-primary" href="<?php echo esc_url( $screen['done'] ); ?>"><?php esc_html_e( 'To my books', 'publileaf' ); ?></a>
		<?php else : ?>
			<button type="submit" class="pla-button is-primary" name="publileaf_do" value="request"><?php esc_html_e( 'Save for approval', 'publileaf' ); ?></button>
		<?php endif; ?>
	</p>
	</form>
	<?php
}

/**
 * Offer to send a waiting book back to its author, with a reason.
 *
 * @param array $screen Screen data.
 */
function render_send_back( array $screen ): void {
	if ( own_book( $screen['book'] ) ) {
		return;
	}
	$refused = in_array( $screen['notice'], array( 'missing_reason', 'stale' ), true );
	$typed   = $refused ? (string) ( typed_details( $screen['book'] )['reason'] ?? '' ) : '';
	if ( ! is_waiting( $screen['state'] ) ) {
		// The book changed while somebody wrote. The text is not lost with it.
		if ( '' !== $typed ) {
			echo '<label class="pla-field">' . esc_html__( 'This book is no longer waiting for approval, so your text was not sent. You can copy it here:', 'publileaf' )
				. '<textarea readonly rows="4">' . esc_textarea( $typed ) . '</textarea></label>';
		}
		return;
	}
	?>
	<details class="pla-help"<?php echo 'missing_reason' === $screen['notice'] || '' !== $typed ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Not ready yet? Send it back', 'publileaf' ); ?></summary>
		<label class="pla-field"><?php esc_html_e( 'What should be changed?', 'publileaf' ); ?>
			<textarea name="publileaf_reason" maxlength="1000" rows="4"><?php echo esc_textarea( $typed ); ?></textarea></label>
		<p class="pla-aside"><?php esc_html_e( 'The author gets your text by email and sees it with the book. Nothing is published.', 'publileaf' ); ?></p>
		<p><button type="submit" class="pla-button" name="publileaf_do" value="return"><?php esc_html_e( 'Send back', 'publileaf' ); ?></button></p>
	</details>
	<?php
}

/**
 * Print the ticks of the parts this book has.
 *
 * @param array $screen Screen data.
 */
function render_publish_ticks( array $screen ): void {
	$book_id = $screen['book'];
	$state   = $screen['state'];
	$choices = publish_choices( $book_id, $state );
	render_tick( 'page', $choices['page'], __( 'Show the book page', 'publileaf' ), __( 'Title, name and short text', 'publileaf' ) );

	$source = cover_source( $book_id, $state );
	if ( isset( $choices['cover'] ) ) {
		$detail = 'file' === $source ? __( 'The picture from the book file', 'publileaf' ) : __( 'The picture that is online now', 'publileaf' );
		render_tick( 'cover', $choices['cover'], __( 'Show the cover', 'publileaf' ), $detail );
	}
	if ( isset( $choices['cover'] ) && 'file' === $source ) {
		$public = Catalogue\public_cover( $book_id );
		$alt    = $public && $public['digest'] === $state['digest'] ? $public['alt'] : '';
		?>
		<details class="pla-help">
			<summary><?php esc_html_e( 'Describe the cover for people who cannot see it', 'publileaf' ); ?></summary>
			<label class="pla-field"><?php esc_html_e( 'Cover alternative text', 'publileaf' ); ?>
				<?php /* translators: %s: Book title. */ ?>
				<input type="text" name="publileaf_alt" maxlength="200" value="<?php echo esc_attr( $alt ); ?>" placeholder="<?php echo esc_attr( sprintf( __( 'Cover of “%s”', 'publileaf' ), $state['progress']['details']['title'] ) ); ?>"></label>
		</details>
		<?php
	}
	$public = Catalogue\public_cover( $book_id );
	$kept   = $public && $public['digest'] === $state['digest'] && is_kept_cover( $public, $state );
	if ( Catalogue\has_cover_picture( $book_id, $state['edition'] ) && 'file' !== $source && ! $kept ) {
		echo '<p class="pla-note">' . esc_html__( 'The cover picture in the book file cannot be used. It may be too large or damaged. The book can be published without it.', 'publileaf' ) . '</p>';
	}

	if ( isset( $choices['sample'] ) ) {
		$profile = (string) ( $state['edition']['metadata']['profile'] ?? '' );
		$parts   = array_map( static fn( $position, array $unit ): string => section_label( $profile, (int) $position, $unit ), array_keys( $state['sample'] ), $state['sample'] );
		render_tick(
			'sample',
			$choices['sample'],
			__( 'Allow the reading sample', 'publileaf' ),
			/* translators: %s: List of sections or pages. */
			$parts ? sprintf( __( '%s, each page marked “Reading sample”', 'publileaf' ), wp_sprintf( '%l', $parts ) ) : __( 'The sample that is online now', 'publileaf' )
		);
	}
}

/**
 * Whether the person looking at a book is the one who added it. Someone who approves another
 * person's book is not told that it is theirs.
 *
 * @param int $book_id Draft.
 */
function own_book( int $book_id ): bool {
	return (int) get_post_field( 'post_author', $book_id ) === get_current_user_id();
}

/**
 * The heading once a book is online.
 *
 * @param int $book_id Published draft.
 */
function online_heading( int $book_id ): string {
	return own_book( $book_id ) ? __( 'Your book is online', 'publileaf' ) : __( 'The book is online', 'publileaf' );
}

/**
 * The heading when the book page stays offline.
 *
 * @param int $book_id Saved draft.
 */
function offline_heading( int $book_id ): string {
	return own_book( $book_id ) ? __( 'Your book page is not online', 'publileaf' ) : __( 'The book page is not online', 'publileaf' );
}

/**
 * Print what happened after publishing.
 *
 * @param array $screen Screen data.
 */
function render_done( array $screen ): void {
	$book_id = $screen['book'];
	$page    = Catalogue\book_page_url( $book_id );
	$title   = $screen['title'];
	?>
	<div class="publileaf-done">
		<span class="pla-done-mark" aria-hidden="true">✓</span>
		<?php if ( $page ) : ?>
			<h1 tabindex="-1" autofocus><?php echo esc_html( online_heading( $book_id ) ); ?></h1>
			<?php /* translators: %s: Book title. */ ?>
			<p class="pla-intro"><?php echo esc_html( sprintf( __( '“%s” is now visible to everyone.', 'publileaf' ), $title ) ); ?></p>
		<?php else : ?>
			<h1 tabindex="-1" autofocus><?php echo esc_html( offline_heading( $book_id ) ); ?></h1>
			<?php /* translators: %s: Book title. */ ?>
			<p class="pla-intro"><?php echo esc_html( sprintf( __( '“%s” is saved. You can publish it again at any time.', 'publileaf' ), $title ) ); ?></p>
			<?php $still = online_parts( $book_id ); ?>
			<?php if ( $still ) : ?>
				<?php /* translators: %s: Names of the parts, such as the cover and the reading sample. */ ?>
				<p class="pla-note"><?php echo esc_html( sprintf( __( 'Still public without the page: %s. Remove these ticks too if nothing should be visible.', 'publileaf' ), wp_sprintf( '%l', $still ) ) ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<p class="pla-actions">
			<?php if ( $page ) : ?>
				<a class="pla-button is-primary" href="<?php echo esc_url( $page ); ?>"><?php esc_html_e( 'View the book on the website', 'publileaf' ); ?></a>
			<?php endif; ?>
			<a class="pla-button" href="<?php echo esc_url( add_query_arg( 'publileaf_book', $book_id, $screen['done'] ) ); ?>"><?php esc_html_e( 'To my books', 'publileaf' ); ?></a>
		</p>
		<?php if ( $page ) : ?>
			<?php render_next_steps( $screen ); ?>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Offer what an online book can be used for, as far as this account can do it.
 *
 * @param array $screen Screen data.
 */
function render_next_steps( array $screen ): void {
	$book_id = $screen['book'];
	$links   = array();
	if ( current_user_can( 'manage_options' ) ) {
		$links[] = array(
			\PubliLeaf\Admin\snippets_url(
				array(
					'kind'        => 'book',
					'source_book' => $book_id,
				)
			),
			__( 'show it on a page', 'publileaf' ),
		);
	}
	if ( can_sell( $book_id, $screen['state'] ) ) {
		$links[] = array( step_url( $screen['base'], $book_id, SELL_STEP ), __( 'sell it in the shop', 'publileaf' ) );
	} elseif ( $screen['editor'] ) {
		$links[] = array( $screen['editor'], __( 'add series and shop links', 'publileaf' ) );
	}
	if ( $links ) {
		echo '<p class="pla-next">' . esc_html__( 'Next you can:', 'publileaf' );
		foreach ( $links as list( $url, $label ) ) {
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</p>';
	}
}
