<?php
/**
 * Administrator workspace for reusable book, catalogue and sample embeds.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Embeds;

defined( 'ABSPATH' ) || exit;

function enqueue_snippet_editor(): void {
	wp_enqueue_style( 'publileaf-appearance' );
	enqueue_library_styles();
	wp_enqueue_script( 'publileaf-snippet-editor', plugins_url( 'snippets.js', __FILE__ ), array(), \PubliLeaf\VERSION, true );
}

function snippets_url( array $args = array() ): string {
	return add_query_arg( array( 'page' => 'publileaf-snippets' ) + $args, admin_url( 'admin.php' ) );
}

function render_snippets(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		deny_access();
	}
	$id     = (int) filter_input( INPUT_GET, 'template', FILTER_VALIDATE_INT );
	$record = Embeds\snippet_record( $id );
	$kind   = \PubliLeaf\request_string( INPUT_GET, 'kind', 'sanitize_text_field' );
	$types  = Embeds\snippet_types();
	$status = \PubliLeaf\request_string( INPUT_GET, 'template_status', 'sanitize_text_field' );
	?>
	<div class="wrap publileaf-form-screen">
		<h1><?php esc_html_e( 'Embed templates', 'publileaf' ); ?></h1>
		<?php if ( 'saved' === $status || 'activated' === $status || 'archived' === $status || 'duplicated' === $status ) : ?>
			<div class="notice notice-success"><p><?php esc_html_e( 'Template updated.', 'publileaf' ); ?></p></div>
		<?php elseif ( $status ) : ?>
			<div class="notice notice-error"><p><?php echo 'stale' === $status ? esc_html__( 'This template changed. Review the current version and try again.', 'publileaf' ) : esc_html__( 'The template could not be updated. Check the name and source.', 'publileaf' ); ?></p></div>
		<?php endif; ?>
		<?php
		if ( $record || ( ! $id && is_string( $kind ) && isset( $types[ $kind ] ) ) ) {
			render_snippet_editor( $id, $record, $record['draft']['config']['type'] ?? $kind );
		} else {
			render_snippet_list( $types );
		}
		?>
	</div>
	<?php
}

function render_snippet_list( array $types ): void {
	$page  = max( 1, (int) filter_input( INPUT_GET, 'template_page', FILTER_VALIDATE_INT ) );
	$query = Embeds\query_snippets( $page );
	?>
	<p><?php esc_html_e( 'Create a template to use the same settings on several pages.', 'publileaf' ); ?></p>
	<p>
		<?php foreach ( $types as $kind => $label ) : ?>
			<a class="button" href="<?php echo esc_url( snippets_url( array( 'kind' => $kind ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</p>
	<?php if ( ! $query->posts && 1 === $page ) : ?>
		<p><?php esc_html_e( 'You have no templates yet. Use one of the buttons above to make the first one.', 'publileaf' ); ?></p>
	<?php elseif ( ! $query->posts ) : ?>
		<p><?php esc_html_e( 'No templates on this page.', 'publileaf' ); ?></p>
	<?php else : ?>
		<div class="publileaf-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Embed templates', 'publileaf' ); ?>">
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Template name', 'publileaf' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Layout', 'publileaf' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Style', 'publileaf' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'publileaf' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last edited', 'publileaf' ); ?></th>
			</tr></thead>
			<tbody>
			<?php $options = Embeds\appearance_options(); ?>
			<?php foreach ( $query->posts as $id ) : ?>
				<?php
				$record = Embeds\snippet_record( $id );
				$config = Embeds\snippet_config( $record['draft']['config'] ?? array() );
				if ( ! $config ) {
					continue;
				}
				$status = $record['archived'] ? __( 'Archived', 'publileaf' ) : __( 'Draft', 'publileaf' );
				if ( $record['active'] ) {
					$status = $record['active'] === $record['draft'] ? __( 'Active', 'publileaf' ) : __( 'Active with draft changes', 'publileaf' );
				}
				?>
				<tr>
					<th scope="row"><a href="<?php echo esc_url( snippets_url( array( 'template' => $id ) ) ); ?>"><?php echo esc_html( $record['draft']['name'] ); ?></a></th>
					<td><?php echo esc_html( $options[ $config['type'] ][ $config['view'] ] ); ?></td>
					<td><?php echo esc_html( $options['styles'][ $config['style'] ] ); ?></td>
					<td><?php echo esc_html( $status ); ?></td>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $record['modified'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
	<?php endif; ?>
	<p>
		<?php if ( $page > 1 ) : ?>
			<a href="<?php echo esc_url( snippets_url( array( 'template_page' => $page - 1 ) ) ); ?>"><?php esc_html_e( 'Previous page', 'publileaf' ); ?></a>
		<?php endif; ?>
		<?php if ( $page < $query->max_num_pages ) : ?>
			<a href="<?php echo esc_url( snippets_url( array( 'template_page' => $page + 1 ) ) ); ?>"><?php esc_html_e( 'Next page', 'publileaf' ); ?></a>
		<?php endif; ?>
	</p>
	<?php
}

function render_snippet_editor( int $id, ?array $record, string $kind ): void {
	$config = $record['draft']['config'] ?? array();
	$source = filter_input( INPUT_GET, 'source_book', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! $id && 'book' === $kind && is_int( $source ) && Catalogue\public_listing( $source ) ) {
		$config['book_id'] = $source;
	}
	$options = Embeds\appearance_options();
	$types   = Embeds\snippet_types();
	?>
	<p><a href="<?php echo esc_url( snippets_url() ); ?>"><?php esc_html_e( 'Back to templates', 'publileaf' ); ?></a></p>
	<h2><?php echo esc_html( $types[ $kind ] ); ?></h2>
	<?php if ( 'catalog' !== $kind ) : ?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="publileaf-snippets">
			<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
			<input type="hidden" name="template" value="<?php echo esc_attr( (string) $id ); ?>">
			<p><label for="publileaf-template-search"><?php esc_html_e( 'Find an approved book by title', 'publileaf' ); ?></label>
				<input id="publileaf-template-search" name="book_search" type="search" maxlength="200" value="<?php echo esc_attr( snippet_book_search() ); ?>">
				<button class="button"><?php esc_html_e( 'Search books', 'publileaf' ); ?></button></p>
		</form>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php snippet_form_fields( $id, $record ); ?>
		<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
		<p><label for="publileaf-template-name"><?php esc_html_e( 'Template name', 'publileaf' ); ?></label>
			<input id="publileaf-template-name" name="template_name" type="text" class="regular-text" maxlength="200" value="<?php echo esc_attr( $record['draft']['name'] ?? '' ); ?>" required></p>
		<?php if ( 'catalog' !== $kind ) : ?>
			<?php
			$books = wp_list_pluck( Embeds\approved_book_choices( snippet_book_search(), $config['book_id'] ?? 0 ), 'title', 'id' );
			snippet_select( 'book_id', __( 'Choose book', 'publileaf' ), array( '' => __( 'No book selected', 'publileaf' ) ) + $books, $config['book_id'] ?? '' );
			?>
		<?php endif; ?>
		<?php
		snippet_select( 'view', __( 'Layout', 'publileaf' ), $options[ $kind ], $config['view'] ?? array_key_first( $options[ $kind ] ) );
		snippet_select( 'style', __( 'Style', 'publileaf' ), $options['styles'], $config['style'] ?? 'theme' );
		if ( 'catalog' === $kind ) {
			snippet_select( 'columns', __( 'Maximum columns', 'publileaf' ), $options['columns'], $config['columns'] ?? 'auto' );
		}
		?>
		<?php if ( 'sample' !== $kind ) : ?>
			<p><label><input name="show_description" type="checkbox" value="yes" <?php checked( $config['show_description'] ?? true ); ?>> <?php esc_html_e( 'Show description', 'publileaf' ); ?></label></p>
			<p><label><input name="show_sample" type="checkbox" value="yes" <?php checked( $config['show_sample'] ?? true ); ?>> <?php esc_html_e( 'Show reading sample link', 'publileaf' ); ?></label></p>
		<?php endif; ?>
		<?php submit_button( __( 'Save template draft', 'publileaf' ), 'primary', 'save_draft', true ); ?>
		<input type="hidden" name="operation" value="save">
	</form>
	<?php
	if ( ! $record ) {
		return;
	}
	?>
	<h2><?php esc_html_e( 'Saved draft preview', 'publileaf' ); ?></h2>
	<?php
	$preview = Embeds\render_snippet_config( $config );
	if ( '' === $preview ) {
		$missing = match ( $kind ) {
			'catalog' => __( 'There is nothing to show yet. As soon as a book is online, it appears here.', 'publileaf' ),
			'sample'  => __( 'There is nothing to show yet. Choose a book above that has a public reading sample, then save the template.', 'publileaf' ),
			default   => __( 'There is nothing to show yet. Choose a book above that is online, then save the template.', 'publileaf' ),
		};
		echo '<p>' . esc_html( $missing ) . '</p>';
	} else {
		// The shared embed renderers escape all markup.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $preview;
	}
	?>
	<h2><?php esc_html_e( 'Use this template', 'publileaf' ); ?></h2>
	<p><?php esc_html_e( 'Paste the shortcode into a Shortcode block or field. Activating a draft updates all placements of this template. Archiving hides them.', 'publileaf' ); ?></p>
	<p><label for="publileaf-template-shortcode"><?php esc_html_e( 'Template shortcode', 'publileaf' ); ?></label>
		<input id="publileaf-template-shortcode" class="regular-text code" type="text" value="<?php echo esc_attr( '[publileaf_snippet id="' . $id . '"]' ); ?>" readonly>
		<span hidden><button id="publileaf-copy-shortcode" type="button" class="button"><?php esc_html_e( 'Copy shortcode', 'publileaf' ); ?></button></span></p>
	<p id="publileaf-copy-status" role="status" data-copied="<?php esc_attr_e( 'Shortcode copied.', 'publileaf' ); ?>" data-fallback="<?php esc_attr_e( 'The shortcode is selected. Copy it using your keyboard or browser menu.', 'publileaf' ); ?>"></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php snippet_form_fields( $id, $record ); ?>
		<button class="button button-primary" name="operation" value="activate"><?php esc_html_e( 'Activate saved draft', 'publileaf' ); ?></button>
		<button class="button" name="operation" value="duplicate"><?php esc_html_e( 'Duplicate as draft', 'publileaf' ); ?></button>
		<?php if ( ! $record['archived'] ) : ?>
			<button class="button" name="operation" value="archive"><?php esc_html_e( 'Archive template', 'publileaf' ); ?></button>
		<?php endif; ?>
	</form>
	<?php
}

function snippet_book_search(): string {
	$search = \PubliLeaf\request_string( INPUT_GET, 'book_search', 'sanitize_text_field' );
	return is_string( $search ) ? wp_html_excerpt( sanitize_text_field( $search ), 200 ) : '';
}

function snippet_select( string $name, string $label, array $choices, int|string $selected ): void {
	?>
	<p><label for="publileaf-template-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label>
		<select id="publileaf-template-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>">
			<?php foreach ( $choices as $value => $text ) : ?>
				<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $selected, $value ); ?>><?php echo esc_html( $text ); ?></option>
			<?php endforeach; ?>
		</select>
	</p>
	<?php
}

function snippet_form_fields( int $id, ?array $record ): void {
	?>
	<input type="hidden" name="action" value="publileaf_save_snippet">
	<input type="hidden" name="template" value="<?php echo esc_attr( (string) $id ); ?>">
	<input type="hidden" name="revision" value="<?php echo esc_attr( (string) ( $record['revision'] ?? 0 ) ); ?>">
	<?php wp_nonce_field( 'publileaf_save_snippet_' . $id ); ?>
	<?php
}

function save_snippet(): never {
	if ( ! current_user_can( 'manage_options' ) ) {
		deny_access();
	}
	$id = max( 0, (int) filter_input( INPUT_POST, 'template', FILTER_VALIDATE_INT ) );
	check_admin_referer( 'publileaf_save_snippet_' . $id );
	$record    = Embeds\snippet_record( $id );
	$revision  = filter_input( INPUT_POST, 'revision', FILTER_VALIDATE_INT );
	$operation = \PubliLeaf\request_string( INPUT_POST, 'operation', 'sanitize_text_field' );
	$status    = 'failed';

	if ( $id && ( ! $record || $revision !== $record['revision'] ) ) {
		$status = 'stale';
	} elseif ( 'save' === $operation ) {
		$kind   = $record['draft']['config']['type'] ?? \PubliLeaf\request_string( INPUT_POST, 'kind', 'sanitize_text_field' );
		$name   = sanitize_text_field( \PubliLeaf\request_string( INPUT_POST, 'template_name', 'sanitize_text_field' ) ?: '' );
		$config = Embeds\snippet_config(
			array(
				'type'             => $kind,
				'book_id'          => \PubliLeaf\request_string( INPUT_POST, 'book_id', 'sanitize_text_field' ),
				'view'             => \PubliLeaf\request_string( INPUT_POST, 'view', 'sanitize_text_field' ),
				'style'            => \PubliLeaf\request_string( INPUT_POST, 'style', 'sanitize_text_field' ),
				'columns'          => \PubliLeaf\request_string( INPUT_POST, 'columns', 'sanitize_text_field' ),
				'show_description' => 'yes' === \PubliLeaf\request_string( INPUT_POST, 'show_description', 'sanitize_text_field' ),
				'show_sample'      => 'yes' === \PubliLeaf\request_string( INPUT_POST, 'show_sample', 'sanitize_text_field' ),
			)
		);
		if ( preg_match( '/\A.{1,200}\z/us', $name ) && $config
			&& ( ! $config['book_id'] || $config['book_id'] === ( $record['draft']['config']['book_id'] ?? 0 ) || Catalogue\public_listing( $config['book_id'] ) ) ) {
			if ( $record ) {
				$status = Embeds\update_snippet(
					$id,
					$record,
					array(
						'draft' => array(
							'name'   => $name,
							'config' => $config,
						),
					)
				) ? 'saved' : 'stale';
			} else {
				$new_id = Embeds\create_snippet( $name, $config );
				if ( is_int( $new_id ) ) {
					$id     = $new_id;
					$status = 'saved';
				}
			}
		}
	} elseif ( $record ) {
		if ( 'activate' === $operation ) {
			$config = Embeds\snippet_config( $record['draft']['config'] );
			if ( $config && ( ! $config['book_id'] || Catalogue\public_listing( $config['book_id'] ) ) ) {
				$status = Embeds\update_snippet(
					$id,
					$record,
					array(
						'active'   => $record['draft'],
						'archived' => false,
					)
				) ? 'activated' : 'stale';
			}
		} elseif ( 'archive' === $operation ) {
			$status = Embeds\update_snippet(
				$id,
				$record,
				array(
					'active'   => null,
					'archived' => true,
				)
			) ? 'archived' : 'stale';
		} elseif ( 'duplicate' === $operation ) {
			/* translators: %s: Template name. */
			$name   = wp_html_excerpt( sprintf( __( 'Copy of %s', 'publileaf' ), $record['draft']['name'] ), 200 );
			$new_id = Embeds\create_snippet( $name, $record['draft']['config'] );
			if ( is_int( $new_id ) ) {
				$id     = $new_id;
				$status = 'duplicated';
			}
		}
	}

	$args = array(
		'template'        => $id,
		'template_status' => $status,
	);
	if ( ! $id && isset( $kind ) && is_string( $kind ) && isset( Embeds\snippet_types()[ $kind ] ) ) {
		$args['kind'] = $kind;
	}
	wp_safe_redirect( snippets_url( $args ), 303 );
	exit;
}
