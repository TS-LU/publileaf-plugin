<?php
/**
 * Private book library inside WordPress admin.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

function register_menu(): void {
	$library_hook = add_menu_page(
		__( 'My books', 'publileaf' ),
		'PubliLeaf',
		Catalogue\EDIT_BOOKS,
		'publileaf',
		__NAMESPACE__ . '\\render_library',
		'dashicons-book'
	);
	add_action( 'load-' . $library_hook, __NAMESPACE__ . '\\authorize_library' );
	// Name the first entry after its screen instead of repeating the plugin name.
	add_submenu_page( 'publileaf', __( 'My books', 'publileaf' ), __( 'My books', 'publileaf' ), Catalogue\EDIT_BOOKS, 'publileaf' );
	add_submenu_page( 'publileaf', __( 'New book', 'publileaf' ), __( 'New book', 'publileaf' ), Catalogue\EDIT_BOOKS, new_book_page() );
	if ( \PubliLeaf\Commerce\can_import() ) {
		add_submenu_page(
			'publileaf',
			__( 'Import from shop', 'publileaf' ),
			__( 'Import from shop', 'publileaf' ),
			Catalogue\EDIT_BOOKS,
			'publileaf-shop-import',
			__NAMESPACE__ . '\\render_shop_import'
		);
	}
	add_submenu_page(
		'publileaf',
		__( 'Help', 'publileaf' ),
		__( 'Help', 'publileaf' ),
		Catalogue\EDIT_BOOKS,
		'publileaf-help',
		__NAMESPACE__ . '\\render_help'
	);
	add_submenu_page(
		'publileaf',
		__( 'Setup', 'publileaf' ),
		__( 'Setup', 'publileaf' ),
		setup_capability(),
		'publileaf-hosting',
		__NAMESPACE__ . '\\render_setup'
	);
	$snippets_hook = add_submenu_page(
		'publileaf',
		__( 'Embed templates', 'publileaf' ),
		__( 'Embed templates', 'publileaf' ),
		'manage_options',
		'publileaf-snippets',
		__NAMESPACE__ . '\\render_snippets'
	);
	add_action( 'load-' . $snippets_hook, __NAMESPACE__ . '\\enqueue_snippet_editor' );
}

/**
 * Where an account lands after signing in.
 *
 * WordPress sends accounts that cannot write posts to their profile. Whoever manages nothing but
 * books gets their books instead, unless the login or another plugin names a page of its own.
 *
 * @param mixed $to        Where WordPress would send the account.
 * @param mixed $requested The page the login asked for, or an empty string.
 * @param mixed $user      The account that signed in, or why it did not.
 * @return mixed
 */
function login_destination( mixed $to, mixed $requested, mixed $user ): mixed {
	$usual = array( '', 'wp-admin/', admin_url() );
	// A page that was asked for stays, and so does one that another plugin has chosen.
	if ( ! $user instanceof \WP_User || ! in_array( $requested, $usual, true ) || ! in_array( $to, $usual, true )
		|| ! $user->has_cap( Catalogue\EDIT_BOOKS ) || $user->has_cap( 'edit_posts' ) ) {
		return $to;
	}
	$books = array_merge( $user->roles, array( 'read', 'level_0', Catalogue\EDIT_BOOKS, Catalogue\EDIT_OTHERS_BOOKS, Catalogue\PUBLISH_BOOKS ) );
	return array_diff( array_keys( array_filter( $user->allcaps ) ), $books ) ? $to : admin_url( 'admin.php?page=publileaf' );
}

/**
 * Ask to sign in again, and lead back to where the form was sent from. Nothing is saved.
 */
function send_to_sign_in(): never {
	$from = wp_get_referer();
	wp_safe_redirect( wp_login_url( $from ? $from : admin_url( 'admin.php?page=publileaf' ) ) );
	exit;
}

/**
 * The menu address of the upload step, taken from the one place that knows it.
 */
function new_book_page(): string {
	return str_replace( admin_url(), '', wizard_url( 0, 'upload' ) );
}

/**
 * Mark "New book" in the menu while its screen is open.
 *
 * @param string|null $submenu_file Current submenu entry.
 * @param string|null $parent_file  Current top level entry; another plugin's filter may leave none.
 */
function current_submenu( ?string $submenu_file, ?string $parent_file = '' ): ?string {
	if ( 'publileaf' !== $parent_file ) {
		return $submenu_file;
	}
	// It is that screen if the request carries what its address carries, and names no book.
	parse_str( (string) wp_parse_url( new_book_page(), PHP_URL_QUERY ), $wanted );
	foreach ( $wanted as $key => $value ) {
		if ( \PubliLeaf\request_string( INPUT_GET, $key, 'sanitize_text_field' ) !== $value ) {
			return $submenu_file;
		}
	}
	return \PubliLeaf\request_string( INPUT_GET, 'book', 'sanitize_text_field' ) || \PubliLeaf\request_string( INPUT_GET, 'publileaf_book', 'sanitize_text_field' ) ? $submenu_file : new_book_page();
}

/** Per-account choice between the assistant ('easy') and the one-page editor ('advanced'). */
const VIEW_OPTION = 'publileaf_view';

function library_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => 'publileaf' ) + $args, admin_url( 'admin.php' ) );
}

/**
 * Address of one step of the assistant in wp-admin.
 *
 * @param int    $book_id Draft, or 0 for a new book.
 * @param string $step    Step of the assistant, or 'resume'.
 */
function wizard_url( int $book_id, string $step ): string {
	return Assistant\step_url( library_url(), $book_id, $step );
}

/**
 * Where a finished book opens from the list: the view this account used last.
 *
 * @param int $book_id Draft.
 */
function book_url( int $book_id ): string {
	return 'advanced' === get_user_option( VIEW_OPTION )
		? library_url( array( 'book' => $book_id ) )
		: wizard_url( $book_id, 'resume' );
}

/**
 * Remember the view when someone follows the link to the other one.
 */
function remember_view(): void {
	// A display preference of the current account, like the list modes of WordPress itself.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$view = isset( $_GET['publileaf_view'] ) && is_string( $_GET['publileaf_view'] ) ? sanitize_key( $_GET['publileaf_view'] ) : '';
	if ( 'easy' === $view || 'advanced' === $view ) {
		update_user_option( get_current_user_id(), VIEW_OPTION, $view );
	}
}

/**
 * Where the assistant lives in wp-admin and where its "my books" links lead.
 */
function assistant_addresses(): array {
	return array(
		'base_url'   => library_url(),
		'done_url'   => library_url(),
		// The advanced editor, for what the steps do not ask.
		'editor_url' => library_url(),
	);
}

function requested_book_id(): int {
	// This view selector has no side effects. The load hook checks object access.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	return isset( $_GET['book'] ) && is_string( $_GET['book'] ) ? absint( $_GET['book'] ) : 0;
}

function authorize_library(): void {
	$assisted = '' !== Assistant\requested_step();
	$book_id  = $assisted ? Assistant\requested_book() : requested_book_id();
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) || ( $book_id && ! Catalogue\editable_draft( $book_id ) ) ) {
		deny_access();
	}
	remember_view();
	if ( $assisted ) {
		// Saves and redirects before anything is printed.
		Assistant\handle_request( assistant_addresses() );
		Assistant\enqueue_assets();
		// Each step is its own page and needs its own title.
		add_filter(
			'admin_title',
			static function ( string $admin_title ): string {
				$own = Assistant\page_title();
				return '' === $own ? $admin_title : $own . ' ‹ ' . $admin_title;
			}
		);
	}
	enqueue_library_styles();
}

function render_library(): void {
	if ( '' !== Assistant\requested_step() ) {
		echo '<div class="wrap publileaf-assistant-page">';
		Assistant\render( assistant_addresses() );
		echo '</div>';
		return;
	}

	$book_id = requested_book_id();

	// These query arguments only affect presentation.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$page  = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	$saved = isset( $_GET['saved'] ) && '1' === $_GET['saved'];
	$error = isset( $_GET['error'] ) && is_string( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	$book = $book_id ? Catalogue\editable_draft( $book_id ) : null;
	if ( $book_id && ! $book ) {
		deny_access();
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only chooses what is shown.
	if ( $book && isset( $_GET['delete'] ) ) {
		render_delete_confirmation( $book, isset( $_GET['delete_error'] ) && is_string( $_GET['delete_error'] ) ? sanitize_key( wp_unslash( $_GET['delete_error'] ) ) : '' );
		return;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ( ! $book ) {
		render_library_list( $page, $saved, $error );
		return;
	}

	?>
	<div class="wrap publileaf-form-screen">
		<h1><?php esc_html_e( 'Edit book draft', 'publileaf' ); ?></h1>
		<?php render_library_notices( $saved, $error ); ?>
		<p><a href="<?php echo esc_url( library_url() ); ?>"><?php esc_html_e( 'Back to my books', 'publileaf' ); ?></a></p>
		<p><a href="<?php echo esc_url( add_query_arg( 'publileaf_view', 'easy', wizard_url( $book_id, 'resume' ) ) ); ?>"><?php esc_html_e( 'Continue with the publishing assistant', 'publileaf' ); ?></a></p>
		<?php render_book_title_form( $book ); ?>
		<?php render_public_listing( $book_id ); ?>
		<?php render_edition( $book_id ); ?>
		<?php render_public_cover( $book_id ); ?>
		<?php render_variants( $book_id ); ?>
		<?php render_book_commerce( $book_id ); ?>
		<?php render_book_history( $book_id ); ?>
		<?php render_reservation_settings( $book_id ); ?>
		<?php render_delete_link( $book_id ); ?>
	</div>
	<?php
}

/**
 * Print the outcome of the last save.
 *
 * @param bool   $saved Whether a draft was saved.
 * @param string $error Error code, or empty.
 */
function render_library_notices( bool $saved, string $error ): void {
	?>
	<?php if ( $saved ) : ?>
		<div class="notice notice-success"><p><?php esc_html_e( 'Draft saved.', 'publileaf' ); ?></p></div>
	<?php endif; ?>
	<?php if ( $error ) : ?>
		<div class="notice notice-error"><p>
			<?php echo 'invalid_title' === $error
				? esc_html__( 'Enter a book title of up to 200 characters.', 'publileaf' )
				: esc_html__( 'The draft could not be saved. Try again.', 'publileaf' ); ?>
		</p></div>
	<?php endif; ?>
	<?php
}

/**
 * Print the start screen: one way to add a book, then the books.
 *
 * @param int    $page  Page number.
 * @param bool   $saved Whether a draft was saved.
 * @param string $error Error code, or empty.
 */
function render_library_list( int $page, bool $saved, string $error ): void {
	?>
	<div class="wrap publileaf-books">
		<div class="publileaf-books-head">
			<h1><?php esc_html_e( 'My books', 'publileaf' ); ?></h1>
			<a class="button button-primary button-hero" href="<?php echo esc_url( wizard_url( 0, 'upload' ) ); ?>"><?php esc_html_e( 'Add a book', 'publileaf' ); ?></a>
		</div>
		<?php render_library_notices( $saved, $error ); ?>
		<?php if ( isset( $_GET['deleted'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success"><p><?php esc_html_e( 'The book and its files were deleted.', 'publileaf' ); ?></p></div>
		<?php endif; ?>
		<?php render_archive_notice(); ?>
		<?php render_account_usage(); ?>
		<?php render_book_list( $page, requested_book_filter(), requested_book_search() ); ?>
		<p class="description"><?php esc_html_e( 'Your files stay private. Readers only see what has been approved.', 'publileaf' ); ?></p>
		<details class="publileaf-title-only">
			<summary><?php esc_html_e( 'Create a draft without a file', 'publileaf' ); ?></summary>
			<?php render_book_title_form( null ); ?>
		</details>
		<?php render_deleted_books(); ?>
	</div>
	<?php
}

/**
 * Print the title form of a draft.
 *
 * @param \WP_Post|null $book Existing draft, or null for a new one.
 */
function render_book_title_form( ?\WP_Post $book ): void {
	$book_id = $book->ID ?? 0;
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_save_book">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<?php wp_nonce_field( 'publileaf_save_book_' . $book_id ); ?>
		<p><label for="publileaf-title"><?php esc_html_e( 'Book title', 'publileaf' ); ?></label></p>
		<p><input type="text" class="regular-text" name="title" id="publileaf-title" maxlength="200" required value="<?php echo esc_attr( $book ? Assistant\draft_name( $book ) : '' ); ?>"></p>
		<?php submit_button( __( 'Save draft', 'publileaf' ) ); ?>
	</form>
	<?php
}

function save_book(): void {
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		deny_access();
	}

	// The ID is needed to verify the object-bound nonce.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	$requested_id = isset( $_POST['book_id'] ) && is_string( $_POST['book_id'] ) ? sanitize_text_field( wp_unslash( $_POST['book_id'] ) ) : '';
	$book_id      = filter_var( $requested_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
	if ( false === $book_id ) {
		deny_access();
	}

	check_admin_referer( 'publileaf_save_book_' . $book_id );
	// The catalogue validates and sanitizes the unslashed title.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$title = isset( $_POST['title'] ) && is_string( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';

	$save = static function () use ( $book_id, $title ) {
		$result = Catalogue\save_draft( $book_id, $title );
		if ( $book_id && ! is_wp_error( $result ) ) {
			Assistant\rename_details( $book_id, $title );
		}
		return $result;
	};
	try {
		// Both names change together, and not while the book is published or saved elsewhere.
		$result = $book_id ? with_book_lock( $book_id, $save ) : $save();
	} catch ( Import\Epub_Error $error ) {
		$result = new \WP_Error( 'forbidden' === $error->getMessage() ? 'forbidden' : 'busy' );
	}

	$args = array();
	if ( $book_id ) {
		$args['book'] = $book_id;
	}
	if ( is_wp_error( $result ) ) {
		$code = $result->get_error_code();
		if ( 'forbidden' === $code ) {
			deny_access();
		}
		$args['error'] = 'invalid_title' === $code ? 'invalid_title' : 'save_failed';
	} else {
		$args = array(
			'book'  => $result,
			'saved' => '1',
		);
	}

	wp_safe_redirect( library_url( $args ), 303 );
	exit;
}

function deny_access(): never {
	wp_die( esc_html__( 'This page or draft is unavailable.', 'publileaf' ), '', array( 'response' => 403 ) );
	exit;
}
