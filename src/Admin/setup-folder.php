<?php
/**
 * The part of the setup in which PubliLeaf makes its private folder itself.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Whether PubliLeaf may make a folder. Not while wp-config.php has a say, even with an empty line.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 */
function can_create_folder( string $status ): bool {
	return ! defined( 'PUBLILEAF_PRIVATE_DIR' ) && ( 'missing' === $status || folder_is_lost( $status ) );
}

/**
 * Whether the folder that PubliLeaf made is gone.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 */
function folder_is_lost( string $status ): bool {
	return 'invalid' === $status && Storage\uses_stored_folder();
}

/**
 * Make the folder that the setup suggests.
 */
function create_private_folder(): never {
	if ( ! can_run_setup() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_create_folder' );
	$uploads = 'uploads' === \PubliLeaf\request_string( INPUT_POST, 'folder_location', 'sanitize_key' );
	$path    = $uploads ? Storage\uploads_folder( true ) : setup_folder( 'missing' );
	$lost    = '1' === \PubliLeaf\request_string( INPUT_POST, 'folder_lost', 'sanitize_text_field' );
	$result  = Storage\create_folder( $path, $lost );
	wp_safe_redirect( 'created' === $result ? setup_url() : add_query_arg( 'publileaf_folder', $result, setup_url() ), 303 );
	exit;
}

/**
 * Take the word of a person who checked the folder.
 */
function confirm_private_folder(): never {
	if ( ! can_run_setup() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_confirm_folder' );
	if ( Storage\uses_stored_folder() && '1' === \PubliLeaf\request_string( INPUT_POST, 'folder_checked', 'sanitize_text_field' ) ) {
		// Tried once more: what the check finds counts for more than what a person says.
		run_probe();
		$directory = Storage\checkable_directory();
		if ( null !== $directory && Storage\confirm_folder() ) {
			update_option( Storage\CONFIRMED_OPTION, Storage\check_key( $directory ), false );
			if ( 'unknown' === Storage\place_result( $directory ) ) {
				Storage\note_place( $directory, 'confirmed' );
			}
		}
	}
	wp_safe_redirect( setup_url(), 303 );
	exit;
}

/**
 * Offer to make the folder.
 */
function render_create_folder(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses a sentence.
	$result = isset( $_GET['publileaf_folder'] ) ? sanitize_key( wp_unslash( $_GET['publileaf_folder'] ) ) : '';
	$reason = match ( $result ) {
		'taken'   => __( 'There is already something else at this place, so PubliLeaf left it alone. Please follow the steps below.', 'publileaf' ),
		'exposed' => __( 'The website showed files from the new folder to everybody, so PubliLeaf does not use it. Please follow the steps below and choose another place.', 'publileaf' ),
		'unprotected' => __( 'Protection of the uploads folder could not be verified. Ask your hosting provider to deny web access, or use a folder outside the website.', 'publileaf' ),
		'failed'  => __( 'WordPress may not create a protected folder at this place. Please follow the steps below or pass them on.', 'publileaf' ),
		default   => '',
	};
	if ( '' !== $reason ) {
		echo '<div class="notice notice-error inline" role="alert" data-publileaf-folder="' . esc_attr( $result ) . '"><p>' . esc_html( $reason ) . '</p></div>';
	}
	$lost = folder_is_lost( Storage\configured_directory_status() );
	if ( $lost ) {
		echo '<p>' . esc_html__( 'Missing folder:', 'publileaf' ) . ' <code>' . esc_html( Storage\configured_folder() ) . '</code></p>';
	}
	?>
	<h3><?php esc_html_e( 'Let PubliLeaf create the folder', 'publileaf' ); ?></h3>
	<p><?php esc_html_e( 'PubliLeaf creates a protected folder outside the website and checks that this website does not show it:', 'publileaf' ); ?> <code><?php echo esc_html( setup_folder( 'missing' ) ); ?></code></p>
	<p><?php esc_html_e( 'Include this folder in your backups. If the website runs in a container, the folder must lie on a volume that stays.', 'publileaf' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_create_folder">
		<?php wp_nonce_field( 'publileaf_create_folder' ); ?>
		<p><label><input type="radio" name="folder_location" value="outside" checked> <?php esc_html_e( 'Outside the website (recommended)', 'publileaf' ); ?></label></p>
		<p><label><input type="radio" name="folder_location" value="uploads"> <?php esc_html_e( 'Protected folder in WordPress uploads', 'publileaf' ); ?> <code><?php echo esc_html( Storage\uploads_folder() ); ?></code></label></p>
		<p><?php esc_html_e( 'The uploads option requires a successful web protection check. Apache and IIS protection files are added; other servers may need a rule from your hosting provider.', 'publileaf' ); ?></p>
		<?php if ( $lost ) : ?>
			<p><label><input type="checkbox" name="folder_lost" value="1" required> <?php esc_html_e( 'The missing folder held no books, or they cannot be restored.', 'publileaf' ); ?></label></p>
		<?php endif; ?>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Create the folder', 'publileaf' ); ?></button></p>
	</form>
	<h3><?php esc_html_e( 'Or set it up yourself', 'publileaf' ); ?></h3>
	<?php
}

/**
 * Ask for the one check that PubliLeaf cannot make.
 *
 * @param string $checked Result of run_probe().
 */
function render_confirm_folder( string $checked ): void {
	?>
	<p><?php esc_html_e( 'Private folder:', 'publileaf' ); ?> <code><?php echo esc_html( Storage\configured_folder() ); ?></code></p>
	<p><?php esc_html_e( 'If other domains or websites lie on the same hosting account, make sure that none of them points to this folder or to one above it. Your hosting provider can tell you.', 'publileaf' ); ?></p>
	<?php if ( 'not_found' !== $checked ) : ?>
		<p><?php echo esc_html( own_check_text() ); ?></p>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_confirm_folder">
		<?php wp_nonce_field( 'publileaf_confirm_folder' ); ?>
		<p><label><input type="checkbox" name="folder_checked" value="1" required> <?php esc_html_e( 'Neither this website nor any other domain shows this folder.', 'publileaf' ); ?></label></p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Use this folder', 'publileaf' ); ?></button></p>
	</form>
	<?php
}
