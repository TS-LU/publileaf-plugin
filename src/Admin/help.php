<?php
/**
 * Short, task-based help inside the plugin.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

/**
 * The help screen. Every role that can edit books may read it.
 */
function render_help(): void {
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		deny_access();
	}
	$admin     = current_user_can( 'manage_options' );
	$publisher = current_user_can( Catalogue\PUBLISH_BOOKS );
	$limit     = size_format( min( Import\Book_Archive::MAX_ARCHIVE_BYTES, wp_max_upload_size() ) );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Help', 'publileaf' ); ?></h1>

		<h2><?php esc_html_e( 'Add a book', 'publileaf' ); ?></h2>
		<ol>
			<li><?php esc_html_e( 'Choose the finished file of your book: EPUB, CBZ or PDF, without copy protection.', 'publileaf' ); ?></li>
			<li><?php esc_html_e( 'Check title, author and description. They are taken from the file where possible.', 'publileaf' ); ?></li>
			<li><?php esc_html_e( 'Choose what readers may see as a reading sample, or go on without one.', 'publileaf' ); ?></li>
			<li><?php echo $publisher ? esc_html__( 'Review everything and publish the book.', 'publileaf' ) : esc_html__( 'Review everything and save the book for approval. An administrator publishes it.', 'publileaf' ); ?></li>
		</ol>
		<p><?php esc_html_e( 'Your work is saved after every step, so you can stop and continue later.', 'publileaf' ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( wizard_url( 0, 'upload' ) ); ?>"><?php esc_html_e( 'Add a book', 'publileaf' ); ?></a></p>

		<h2><?php esc_html_e( 'Show books on your website', 'publileaf' ); ?></h2>
		<?php render_catalogue_page_offer(); ?>
		<?php if ( current_user_can( 'edit_pages' ) ) : ?>
			<p>
				<?php
				/* translators: 1: Name of the catalogue block, 2: name of the single book block. */
				printf( esc_html__( 'Edit a page, press the plus button and search for “PubliLeaf”. The block “%1$s” shows all published books, “%2$s” shows one.', 'publileaf' ), esc_html( _x( 'PubliLeaf Catalogue', 'block title', 'publileaf' ) ), esc_html( _x( 'PubliLeaf Book', 'block title', 'publileaf' ) ) );
				?>
			</p>
			<p><?php esc_html_e( 'If your editor has no blocks, put this text into the page:', 'publileaf' ); ?> <code>[publileaf_catalogue]</code></p>
		<?php else : ?>
			<p><?php esc_html_e( 'The person who manages the website can put your books on a page.', 'publileaf' ); ?></p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'What visitors can see', 'publileaf' ); ?></h2>
		<p><?php esc_html_e( 'Your original files stay private. Visitors see only what has been approved: the catalogue entry, the cover and the reading sample. Each of them can be withdrawn again.', 'publileaf' ); ?></p>

		<h2><?php esc_html_e( 'If an upload does not work', 'publileaf' ); ?></h2>
		<ul class="ul-disc">
			<li><?php esc_html_e( 'Check the file type and that the file has no copy protection (DRM).', 'publileaf' ); ?></li>
			<li>
				<?php
				/* translators: %s: A file size. */
				printf( esc_html__( 'The file must not be larger than %s.', 'publileaf' ), esc_html( $limit ) );
				?>
			</li>
			<li><?php esc_html_e( 'Export the book again from your writing program and try the new file.', 'publileaf' ); ?></li>
		</ul>

		<h2><?php esc_html_e( 'Language', 'publileaf' ); ?></h2>
		<p><a href="<?php echo esc_url( get_edit_profile_url() . '#' . Localization\LANGUAGE_OPTION ); ?>"><?php esc_html_e( 'Choose your own language in your profile', 'publileaf' ); ?></a></p>
		<?php if ( $admin ) : ?>
			<p><a href="<?php echo esc_url( admin_url( 'options-general.php#' . Localization\LANGUAGE_OPTION ) ); ?>"><?php esc_html_e( 'Choose the language visitors see under Settings → General', 'publileaf' ); ?></a></p>
		<?php endif; ?>
		<?php if ( can_run_setup() ) : ?>
			<h2><?php esc_html_e( 'Setup', 'publileaf' ); ?></h2>
			<p><a href="<?php echo esc_url( setup_url() ); ?>"><?php esc_html_e( 'See whether the server and the shop are ready', 'publileaf' ); ?></a></p>
		<?php endif; ?>
	</div>
	<?php
}
