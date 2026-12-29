<?php
/**
 * Make, list and end links to review copies and gifts.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Copies;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

const COPY_PAGE      = 'publileaf-copies';
const LINKS_PER_PAGE = 50;

/**
 * Add the screen for accounts that may publish books.
 */
function register_copy_page(): void {
	if ( current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		$screen = add_submenu_page( 'publileaf', __( 'Review copies and gifts', 'publileaf' ), __( 'Review copies and gifts', 'publileaf' ), Catalogue\EDIT_BOOKS, COPY_PAGE, __NAMESPACE__ . '\\render_copy_page', 4 );
		add_action( 'load-' . $screen, __NAMESPACE__ . '\\handle_copy_form' );
	}
}

/**
 * Address of the screen.
 *
 * @param array $args Further query arguments.
 */
function copy_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => COPY_PAGE ) + $args, admin_url( 'admin.php' ) );
}

/**
 * The book the screen is about, or null for the list of all links.
 */
function copy_book(): ?int {
	$book_id = filter_input( INPUT_GET, 'book', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ( is_int( $book_id ) && ! Copies\may_give( $book_id ) ) ) {
		deny_access();
	}
	return is_int( $book_id ) ? $book_id : null;
}

/**
 * Make a link before the page is printed. It is shown in the same answer, because it exists only there.
 */
function handle_copy_form(): void {
	$book_id = copy_book();
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( null !== $book_id && 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		check_admin_referer( 'publileaf_create_copy_' . $book_id );
		$result = create_copy_link( $book_id );
		add_action( 'publileaf_new_copy_link', static fn() => render_new_link( $result ) );
	}
}

/**
 * Print the screen.
 */
function render_copy_page(): void {
	$book_id = copy_book();
	echo '<div class="wrap">';
	if ( is_int( $book_id ) ) {
		echo '<p><a href="' . esc_url( copy_url() ) . '">' . esc_html__( 'All books', 'publileaf' ) . '</a></p><h1>' . esc_html( get_post( $book_id )->post_title ) . '</h1>';
		do_action( 'publileaf_new_copy_link' );
		render_copy_form( $book_id );
	} else {
		$description = sprintf(
			/* translators: %d: Downloads allowed for each file format. */
			__( 'Give one person a copy of a book: you make a link and send it yourself. Every link works for one book, for a limited time and for %d downloads of each file. The book does not have to be public yet.', 'publileaf' ),
			Copies\download_limit()
		);
		echo '<h1>' . esc_html__( 'Review copies and gifts', 'publileaf' ) . '</h1><p>' . esc_html( $description ) . '</p>';
		render_book_choice( COPY_PAGE, __( 'Make a link for this book', 'publileaf' ) );
	}
	$notices = array(
		'revoked' => __( 'The link has ended. Copies that were downloaded already stay with the person.', 'publileaf' ),
		'deleted' => __( 'The entry was deleted.', 'publileaf' ),
		'failed'  => __( 'That did not work. Reload the page and try again.', 'publileaf' ),
	);
	$status  = (string) \PubliLeaf\request_string( INPUT_GET, 'copy_status', 'sanitize_text_field' );
	if ( isset( $notices[ $status ] ) ) {
		echo '<div class="notice notice-' . ( 'failed' === $status ? 'error' : 'success' ) . '"><p>' . esc_html( $notices[ $status ] ) . '</p></div>';
	}
	render_links( $book_id ?? 0 );
	echo '</div>';
}

/**
 * Make the link the form asks for.
 *
 * @param int $book_id Book.
 */
function create_copy_link( int $book_id ): array {
	$formats = filter_input(
		INPUT_POST,
		'sale_formats',
		FILTER_CALLBACK,
		array(
			'flags'   => FILTER_REQUIRE_ARRAY,
			'options' => 'sanitize_text_field',
		)
	);
	return Copies\create(
		$book_id,
		(string) \PubliLeaf\request_string( INPUT_POST, 'copy_request', 'sanitize_text_field' ),
		(string) \PubliLeaf\request_string( INPUT_POST, 'copy_kind', 'sanitize_text_field' ),
		(string) \PubliLeaf\request_string( INPUT_POST, 'copy_label', 'sanitize_text_field' ),
		(int) filter_input( INPUT_POST, 'copy_days', FILTER_VALIDATE_INT ),
		(string) \PubliLeaf\request_string( INPUT_POST, 'copy_edition', 'sanitize_text_field' ),
		is_array( $formats ) ? $formats : array()
	);
}

/**
 * Show the new link once, or say why there is none.
 *
 * @param string[] $result Answer of Copies\create().
 */
function render_new_link( array $result ): void {
	if ( isset( $result['url'] ) ) {
		echo '<div class="notice notice-success"><p><strong>' . esc_html__( 'Copy the link now. It is shown only this once.', 'publileaf' ) . '</strong></p><p><label for="publileaf-new-link">' . esc_html__( 'Link', 'publileaf' ) . '</label></p><p><input id="publileaf-new-link" class="large-text code" readonly onfocus="this.select()" value="' . esc_attr( $result['url'] ) . '"></p><p>'
			. esc_html__( 'Send it to one person only. Whoever has the link can download the book. PubliLeaf sends nothing itself.', 'publileaf' ) . '</p></div>';
		return;
	}
	$errors = array(
		'edition_changed' => __( 'The book file was replaced meanwhile. Check the choice below and make the link again.', 'publileaf' ),
		'file_missing'    => __( 'No link was made, because a book file cannot be read. Check PubliLeaf → Setup.', 'publileaf' ),
		'shown_before'    => __( 'This link was made already and cannot be shown again. If you did not copy it, end it below and make a new one.', 'publileaf' ),
	);
	echo '<div class="notice notice-error"><p>' . esc_html( $errors[ $result['error'] ] ?? __( 'No link was made. Try again. If it happens again, tell the person who manages this website.', 'publileaf' ) ) . '</p></div>';
}

/**
 * Print the form for a new link.
 *
 * @param int $book_id Book.
 */
function render_copy_form( int $book_id ): void {
	echo '<h2>' . esc_html__( 'New link', 'publileaf' ) . '</h2>';
	$edition = Import\edition( $book_id );
	if ( ! $edition ) {
		echo '<p>' . esc_html__( 'Upload the book file first. Then you can make a link.', 'publileaf' ) . '</p>';
		return;
	}
	$format = Import\edition_format( $edition );
	?>
	<form method="post" action="<?php echo esc_url( copy_url( array( 'book' => $book_id ) ) ); ?>">
		<?php wp_nonce_field( 'publileaf_create_copy_' . $book_id ); ?>
		<input type="hidden" name="copy_request" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
		<input type="hidden" name="copy_edition" value="<?php echo esc_attr( $edition['digest'] ); ?>">
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Kind of copy', 'publileaf' ); ?></legend>
			<p><label><input type="radio" name="copy_kind" value="review" checked> <?php esc_html_e( 'Review copy', 'publileaf' ); ?></label></p>
			<p><label><input type="radio" name="copy_kind" value="gift"> <?php esc_html_e( 'Gift', 'publileaf' ); ?></label></p>
		</fieldset>
		<p><label for="publileaf-copy-label"><?php esc_html_e( 'Your note (optional)', 'publileaf' ); ?></label><br>
			<input id="publileaf-copy-label" name="copy_label" class="regular-text" maxlength="100" aria-describedby="publileaf-copy-label-help"></p>
		<p class="description" id="publileaf-copy-label-help"><?php esc_html_e( 'Only accounts that manage this book see it. It helps you to find the link again, for example “Book blog, March”.', 'publileaf' ); ?></p>
		<p><label for="publileaf-copy-days"><?php esc_html_e( 'The link works for', 'publileaf' ); ?></label>
			<select id="publileaf-copy-days" name="copy_days">
				<?php foreach ( Copies\VALID_DAYS as $days ) : ?>
					<?php /* translators: %s: Number of days. */ ?>
					<option value="<?php echo esc_attr( (string) $days ); ?>"<?php selected( $days, Copies\DEFAULT_DAYS ); ?>><?php echo esc_html( sprintf( _n( '%s day', '%s days', $days, 'publileaf' ), number_format_i18n( $days ) ) ); ?></option>
				<?php endforeach; ?>
			</select></p>
		<p>
			<?php
			/* translators: %s: File format, such as EPUB. */
			echo esc_html( sprintf( __( 'The current file is included: %s', 'publileaf' ), strtoupper( $format ) ) );
			?>
		</p>
		<?php render_additional_formats( $book_id, $format ); ?>
		<p><?php esc_html_e( 'EPUB and comic files get a page that names them as a review copy or a gift, with a code of this link. PDF files are sent without a mark.', 'publileaf' ); ?></p>
		<?php submit_button( __( 'Make link', 'publileaf' ) ); ?>
	</form>
	<?php
}

/**
 * Print the links of one book or of every book of this account.
 *
 * @param int $book_id Book, or 0 for all.
 */
function render_links( int $book_id ): void {
	global $wpdb;
	$page  = max( 1, (int) filter_input( INPUT_GET, 'paged', FILTER_VALIDATE_INT ) );
	$where = $book_id ? $wpdb->prepare( ' AND l.book_id = %d', $book_id ) : '';
	if ( ! current_user_can( Catalogue\EDIT_OTHERS_BOOKS ) ) {
		$where .= $wpdb->prepare( ' AND p.post_author = %d', get_current_user_id() );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed text of this plugin.
	$links = Copies\in_use() ? $wpdb->get_results( $wpdb->prepare( "SELECT l.*, p.post_title FROM %i l JOIN $wpdb->posts p ON p.ID = l.book_id WHERE p.post_type = %s$where ORDER BY l.id DESC LIMIT %d OFFSET %d", Copies\table(), Catalogue\BOOK_TYPE, LINKS_PER_PAGE + 1, ( $page - 1 ) * LINKS_PER_PAGE ) ) : array();
	if ( ! $links ) {
		return;
	}
	$states = array(
		'expired' => __( 'Expired', 'publileaf' ),
		'revoked' => __( 'Ended by you', 'publileaf' ),
	);
	?>
	<h2><?php esc_html_e( 'Links', 'publileaf' ); ?></h2>
	<div style="overflow-x:auto;position:relative"><table class="widefat striped">
		<thead><tr>
			<?php if ( ! $book_id ) : ?>
				<th scope="col"><?php esc_html_e( 'Book', 'publileaf' ); ?></th>
			<?php endif; ?>
			<th scope="col"><?php esc_html_e( 'Your note', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Code in the file', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Downloads', 'publileaf' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Works until', 'publileaf' ); ?></th>
			<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'publileaf' ); ?></span></th>
		</tr></thead>
		<tbody>
		<?php foreach ( array_slice( $links, 0, LINKS_PER_PAGE ) as $link ) : ?>
			<?php
			$state = Copies\state( $link );
			$kind  = 'review' === $link->kind ? __( 'Review copy', 'publileaf' ) : __( 'Gift', 'publileaf' );
			$used  = array();
			foreach ( array_keys( Copies\link_files( $link ) ) as $format ) {
				$used[] = strtoupper( $format ) . ': ' . number_format_i18n( (int) $link->{ $format . '_downloads' } ) . '/' . number_format_i18n( Copies\download_limit() );
			}
			?>
			<tr>
				<?php if ( ! $book_id ) : ?>
					<td><a href="<?php echo esc_url( copy_url( array( 'book' => $link->book_id ) ) ); ?>"><?php echo esc_html( $link->post_title ); ?></a></td>
				<?php endif; ?>
				<td><?php echo esc_html( $kind . ( '' === $link->label ? '' : ' · ' . $link->label ) ); ?></td>
				<td style="white-space:nowrap"><code><?php echo esc_html( $link->code ); ?></code></td>
				<td><?php echo esc_html( implode( ', ', $used ) ); ?></td>
				<td><?php echo esc_html( $states[ $state ] ?? get_date_from_gmt( $link->expires, get_option( 'date_format' ) ) ); ?></td>
				<td>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="publileaf_end_copy">
						<input type="hidden" name="link" value="<?php echo esc_attr( $link->id ); ?>">
						<input type="hidden" name="back" value="<?php echo esc_attr( (string) $book_id ); ?>">
						<input type="hidden" name="step" value="<?php echo 'open' === $state ? 'revoke' : 'delete'; ?>">
						<?php wp_nonce_field( 'publileaf_end_copy_' . $link->id, '_wpnonce', false ); ?>
						<button type="submit" class="button"><?php echo 'open' === $state ? esc_html__( 'End link', 'publileaf' ) : esc_html__( 'Delete entry', 'publileaf' ); ?></button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	<p><?php esc_html_e( 'Keep an entry as long as you want to know which link a copy came from. The code leads back to it.', 'publileaf' ); ?></p>
	<?php
	render_page_links( copy_url( $book_id ? array( 'book' => $book_id ) : array() ), $page, count( $links ) > LINKS_PER_PAGE );
}

/**
 * End a link, or delete one that has ended.
 */
function end_copy(): never {
	$id = filter_input( INPUT_POST, 'link', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $id ) || ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_end_copy_' . $id );
	$delete = 'delete' === \PubliLeaf\request_string( INPUT_POST, 'step', 'sanitize_text_field' );
	$done   = $delete ? Copies\forget( $id ) : Copies\revoke( $id );
	$book   = (int) filter_input( INPUT_POST, 'back', FILTER_VALIDATE_INT );
	$status = $delete ? 'deleted' : 'revoked';
	wp_safe_redirect( copy_url( array_filter( array( 'book' => $book ) ) + array( 'copy_status' => $done ? $status : 'failed' ) ), 303 );
	exit;
}


/**
 * Allow the website owner to choose the download allowance under Settings, General.
 */
function register_copy_link_setting(): void {
	register_setting(
		'general',
		Copies\DOWNLOAD_LIMIT_OPTION,
		array(
			'type'              => 'integer',
			'sanitize_callback' => 'PubliLeaf\\Copies\\normalize_download_limit',
			'default'           => Copies\MOST_DOWNLOADS,
		)
	);
	add_settings_field(
		Copies\DOWNLOAD_LIMIT_OPTION,
		__( 'PubliLeaf: downloads per review or gift link', 'publileaf' ),
		static function (): void {
			printf(
				'<input type="number" id="%1$s" name="%1$s" value="%2$d" min="1" max="255" step="1" class="small-text">',
				esc_attr( Copies\DOWNLOAD_LIMIT_OPTION ),
				(int) Copies\download_limit()
			);
			echo '<p class="description">' . esc_html__( 'Downloads allowed per file format, from 1 to 255. Applies to existing and new links. Default: 5.', 'publileaf' ) . '</p>';
		},
		'general',
		'default',
		array( 'label_for' => Copies\DOWNLOAD_LIMIT_OPTION )
	);
}
