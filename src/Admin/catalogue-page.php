<?php
/**
 * A page for the books on the website with one click.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Pages that already show the catalogue and that this person may see, newest first.
 *
 * @return \WP_Post[]
 */
function catalogue_pages(): array {
	$pages = get_posts(
		array(
			'post_type'   => 'page',
			'post_status' => array( 'publish', 'private', 'future', 'pending', 'draft' ),
			's'           => 'publileaf',
			'numberposts' => 50,
		)
	);
	return array_values(
		array_filter(
			$pages,
			static fn( \WP_Post $page ): bool => ( 'publish' === $page->post_status || current_user_can( 'read_post', $page->ID ) )
				&& ( has_block( 'publileaf/catalog', $page )
					|| has_shortcode( $page->post_content, 'publileaf_catalogue' ) || has_shortcode( $page->post_content, 'publileaf_catalog' ) )
		)
	);
}

/**
 * Create a page with the catalogue. It stays a draft until someone publishes it.
 *
 * @return int Page ID, or 0.
 */
function create_catalogue_draft(): int {
	$page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => __( 'Books', 'publileaf' ),
			'post_content' => '<!-- wp:publileaf/catalog /-->',
		)
	);
	return is_wp_error( $page ) ? 0 : $page;
}

/**
 * Handle the button on the help page and open the page in the editor.
 */
function create_catalogue_page(): never {
	if ( ! current_user_can( 'publish_pages' ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_create_catalogue_page' );
	// A repeated request opens the page of the first one.
	$pages = array_filter( catalogue_pages(), static fn( \WP_Post $page ): bool => current_user_can( 'edit_post', $page->ID ) );
	$page  = $pages ? reset( $pages )->ID : create_catalogue_draft();
	if ( ! $page || ! current_user_can( 'edit_post', $page ) ) {
		wp_die( esc_html__( 'The page could not be created. Create a page yourself and add the block “PubliLeaf Catalogue”.', 'publileaf' ) );
	}
	wp_safe_redirect( get_edit_post_link( $page, 'raw' ), 303 );
	exit;
}

/**
 * Say which pages show the books, or offer to prepare one.
 */
function render_catalogue_page_offer(): void {
	if ( ! current_user_can( 'publish_pages' ) ) {
		return;
	}
	$pages = catalogue_pages();
	if ( ! $pages ) {
		?>
		<p><?php esc_html_e( 'PubliLeaf can prepare a page for your books. It stays a draft until you publish it.', 'publileaf' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="publileaf_create_catalogue_page">
			<?php wp_nonce_field( 'publileaf_create_catalogue_page' ); ?>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Create the page', 'publileaf' ); ?></button></p>
		</form>
		<?php
		return;
	}
	?>
	<p><?php esc_html_e( 'These pages show your books:', 'publileaf' ); ?></p>
	<ul class="ul-disc">
		<?php foreach ( $pages as $page ) : ?>
			<li>
				<?php echo esc_html( '' === $page->post_title ? __( '(no title)', 'publileaf' ) : $page->post_title ); ?>:
				<?php if ( 'publish' === $page->post_status ) : ?>
					<a href="<?php echo esc_url( get_permalink( $page ) ); ?>"><?php esc_html_e( 'View page', 'publileaf' ); ?></a>
				<?php elseif ( current_user_can( 'edit_post', $page->ID ) ) : ?>
					<a href="<?php echo esc_url( get_edit_post_link( $page->ID, 'raw' ) ); ?>"><?php esc_html_e( 'Visitors cannot see it yet. Open and publish it', 'publileaf' ); ?></a>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php
}
