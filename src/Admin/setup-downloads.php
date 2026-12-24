<?php
/**
 * The part of the setup that points shop products at the book files after a move.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Commerce;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Point the products at the files in the present folder. Each file must match its checksum.
 */
function relink_from_setup(): never {
	if ( ! can_run_setup() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_relink' );
	$result = Commerce\available() ? Commerce\relink_stale( 20 ) : 'approve';
	wp_safe_redirect( add_query_arg( 'publileaf_relinked', $result, setup_url() ), 303 );
	exit;
}

/**
 * Say which products look for their files in another folder, and offer to put that right.
 */
function render_relink(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses a sentence.
	$result = isset( $_GET['publileaf_relinked'] ) ? sanitize_key( wp_unslash( $_GET['publileaf_relinked'] ) ) : '';
	$stale  = Commerce\available() && null !== Storage\verified_directory() ? Commerce\stale_products() : array();
	if ( ! $stale ) {
		if ( 'all' === $result ) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__( 'The downloads are repaired. Every repaired file matched its checksum.', 'publileaf' ) . '</p></div>';
		}
		return;
	}
	$names = array_map( 'get_the_title', array_slice( $stale, 0, 10 ) );
	$text  = sprintf(
		/* translators: %s: Names of products. */
		__( 'Buyers cannot download the book files of these products, for example because the private folder was moved: %s', 'publileaf' ),
		implode( ', ', $names ) . ( count( $stale ) > 10 ? ' …' : '' )
	);
	render_setup_result( 'downloads', 'attention', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	$message = match ( $result ) {
		'approve' => __( 'WooCommerce does not allow the present folder yet. Approve it there and try again.', 'publileaf' ),
		'files'   => __( 'PubliLeaf could not repair the products named above: their book files are missing or changed. Put the files back from a backup and try again.', 'publileaf' ),
		'more'    => __( 'PubliLeaf repaired a part and stopped before the server could cut it off. Choose “Repair the downloads” again to go on.', 'publileaf' ),
		default   => '',
	};
	if ( '' !== $message ) {
		echo '<p role="alert"><strong>' . esc_html( $message ) . '</strong></p>';
	}
	?>
	<p><?php esc_html_e( 'PubliLeaf can point them at the present folder. It first compares every file with its checksum. Earlier purchases stay valid. First approve the folder in WooCommerce.', 'publileaf' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_relink">
		<?php wp_nonce_field( 'publileaf_relink' ); ?>
		<p><button type="submit" class="button"><?php esc_html_e( 'Repair the downloads', 'publileaf' ); ?></button></p>
	</form>
	<?php
}
