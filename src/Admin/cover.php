<?php
/**
 * Administrator controls for publishing only the cover derivative.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

function render_public_cover( int $book_id ): void {
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		return;
	}

	$edition     = Import\edition( $book_id );
	$published   = get_post_meta( $book_id, Catalogue\PUBLIC_COVER_META, true );
	$has_picture = Catalogue\has_cover_picture( $book_id, $edition );

	if ( ! $has_picture && ! $published ) {
		return;
	}
	$status = \PubliLeaf\request_string( INPUT_GET, 'cover_status', 'sanitize_text_field' );
	$format = Import\edition_format( $edition );
	$digest = Catalogue\cover_digest( $book_id, $edition );

	$can_preview = $has_picture && null !== Storage\verified_directory();
	$unprepared  = $can_preview && 'pdf' === $format && pdf_renders_in_browser()
		&& ! Import\Browser_Pdf::knows( $book_id, $digest );
	$can_preview = $can_preview && ! $unprepared;
	// Without a PDF renderer only the first page was kept at upload.
	$page_count = 'epub' === $format || ( 'pdf' === $format && pdf_renders_in_browser() ) ? 1 : count( $edition['metadata']['spine'] ?? array() );
	$page       = filter_input(
		INPUT_GET,
		'cover_page',
		FILTER_VALIDATE_INT,
		array(
			'options' => array(
				'min_range' => 1,
				'max_range' => $page_count,
			),
		)
	);
	if ( ! is_int( $page ) ) {
		$page = ( $published['digest'] ?? null ) === $digest ? ( $published['page'] ?? 1 ) : 1;
		$page = min( $page, max( 1, $page_count ) );
	}
	?>
	<h2><?php esc_html_e( 'Public cover', 'publileaf' ); ?></h2>
	<?php if ( 'approved' === $status || 'withdrawn' === $status ) : ?>
		<div class="notice notice-success"><p><?php echo 'approved' === $status ? esc_html__( 'Cover approved.', 'publileaf' ) : esc_html__( 'Cover withdrawn.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'busy' === $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'This book is being processed right now. Wait a moment and try again.', 'publileaf' ); ?></p></div>
	<?php elseif ( is_string( $status ) && $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'The cover could not be updated. Check that the alternative text is filled in, reload the page and try again.', 'publileaf' ); ?></p></div>
	<?php endif; ?>
	<?php if ( $published ) : ?>
		<p><?php esc_html_e( 'Use this shortcode to place the approved cover on a page.', 'publileaf' ); ?> <code><?php echo esc_html( '[publileaf_cover id="' . $book_id . '"]' ); ?></code></p>
		<?php if ( $digest !== $published['digest'] ) : ?>
			<p><?php esc_html_e( 'The approved cover is from the previous edition.', 'publileaf' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( $unprepared ) : ?>
		<p><?php esc_html_e( 'This PDF could not be prepared. Keep JavaScript switched on and upload the PDF file again for this book.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<?php if ( $page_count > 1 && $can_preview ) : ?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="publileaf">
			<input type="hidden" name="book" value="<?php echo esc_attr( (string) $book_id ); ?>">
			<p><label for="publileaf-cover-page"><?php echo 'pdf' === $format ? esc_html__( 'PDF page as cover', 'publileaf' ) : esc_html__( 'Comic page as cover', 'publileaf' ); ?></label>
				<input id="publileaf-cover-page" name="cover_page" type="number" min="1" max="<?php echo esc_attr( (string) $page_count ); ?>" value="<?php echo esc_attr( (string) $page ); ?>" required>
				<button class="button"><?php esc_html_e( 'Select cover page', 'publileaf' ); ?></button></p>
		</form>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_save_cover">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<input type="hidden" name="edition" value="<?php echo esc_attr( $digest ); ?>">
		<input type="hidden" name="cover_page" value="<?php echo esc_attr( (string) $page ); ?>">
		<input type="hidden" name="cover_seen" value="<?php echo esc_attr( Import\Browser_Pdf::cover_mark( $book_id, $digest ) ); ?>">
		<?php wp_nonce_field( 'publileaf_save_cover_' . $book_id ); ?>
		<?php if ( $can_preview ) : ?>
			<?php
			$preview_url = private_cover_url( $book_id, $digest, $page );
			?>
			<p><a href="<?php echo esc_url( $preview_url ); ?>"><?php esc_html_e( 'Preview the cover privately', 'publileaf' ); ?></a></p>
			<p><?php esc_html_e( 'This approval makes only the cover image publicly accessible.', 'publileaf' ); ?></p>
			<p><label for="publileaf-cover-alt"><?php esc_html_e( 'Cover alternative text', 'publileaf' ); ?></label>
			<input id="publileaf-cover-alt" name="cover_alt" type="text" class="regular-text" maxlength="200" value="<?php echo esc_attr( $published['alt'] ?? '' ); ?>"></p>
			<button class="button button-primary" name="cover_operation" value="approve"><?php esc_html_e( 'Approve public cover', 'publileaf' ); ?></button>
		<?php endif; ?>
		<?php if ( $published ) : ?>
			<button class="button" name="cover_operation" value="withdraw"><?php esc_html_e( 'Withdraw public cover', 'publileaf' ); ?></button>
		<?php endif; ?>
	</form>
	<?php
}

function save_public_cover(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_save_cover_' . $book_id );

	$status = 'failed';
	try {
		$operation = \PubliLeaf\request_string( INPUT_POST, 'cover_operation', 'sanitize_text_field' );
		if ( 'approve' === $operation ) {
			$digest = \PubliLeaf\request_string( INPUT_POST, 'edition', 'sanitize_text_field' );
			$alt    = \PubliLeaf\request_string( INPUT_POST, 'cover_alt', 'sanitize_text_field' );
			$page   = filter_input( INPUT_POST, 'cover_page', FILTER_VALIDATE_INT ) ?? 1;
			if ( ! is_int( $page ) || $page < 1 ) {
				throw new Import\Epub_Error( 'invalid_selection' );
			}
			$seen = \PubliLeaf\request_string( INPUT_POST, 'cover_seen', 'sanitize_text_field' );
			Catalogue\approve_cover( $book_id, is_string( $digest ) ? $digest : '', is_string( $alt ) ? $alt : '', $page, is_string( $seen ) ? $seen : '' );
			$status = 'approved';
		} elseif ( 'withdraw' === $operation ) {
			withdraw_public_part( $book_id, 'cover' );
			$status = 'withdrawn';
		}
	} catch ( Import\Epub_Error $error ) {
		// Return a neutral message rather than storage details.
		$status = 'upload_busy' === $error->getMessage() ? 'busy' : 'failed';
	}
	$args = array(
		'book'         => $book_id,
		'cover_status' => $status,
	);
	wp_safe_redirect( library_url( $args ), 303 );
	exit;
}

function private_cover_url( int $book_id, string $digest, int $page ): string {
	return wp_nonce_url(
		add_query_arg(
			array(
				'action'     => 'publileaf_preview_cover',
				'book_id'    => $book_id,
				'edition'    => $digest,
				'cover_page' => $page,
			),
			admin_url( 'admin-post.php' )
		),
		'publileaf_preview_cover_' . $book_id
	);
}

function preview_cover(): never {
	$book_id = filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_preview_cover_' . $book_id );
	$digest = \PubliLeaf\request_string( INPUT_GET, 'edition', 'sanitize_text_field' );
	try {
		$page = filter_input( INPUT_GET, 'cover_page', FILTER_VALIDATE_INT ) ?? 1;
		if ( ! is_int( $page ) || $page < 1 ) {
			throw new Import\Epub_Error( 'invalid_selection' );
		}
		$image = Catalogue\cover_candidate( $book_id, is_string( $digest ) ? $digest : '', $page, true );
	} catch ( Import\Epub_Error ) {
		nocache_headers();
		status_header( 404 );
		exit;
	}
	Catalogue\respond_with_cover( $image );
}
