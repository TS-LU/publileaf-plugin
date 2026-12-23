<?php
/**
 * Gutenberg blocks backed by the same public renderers as the shortcodes.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Embeds;

use PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

function register_blocks(): void {
	wp_register_script(
		'publileaf-block-editor',
		plugins_url( 'blocks.js', __FILE__ ),
		array( 'wp-api-fetch', 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-server-side-render' ),
		\PubliLeaf\VERSION,
		true
	);
	wp_set_script_translations( 'publileaf-block-editor', 'publileaf', dirname( __DIR__, 2 ) . '/languages' );
	wp_localize_script(
		'publileaf-block-editor',
		'publileafBlockOptions',
		appearance_options()
	);

	register_block_type(
		__DIR__ . '/book',
		array( 'render_callback' => static fn( array $attributes ): string => Catalogue\book_shortcode( shortcode_appearance( $attributes ) + array( 'id' => $attributes['bookId'] ?? 0 ) ) )
	);
	register_block_type(
		__DIR__ . '/catalog',
		array( 'render_callback' => static fn( array $attributes ): string => Catalogue\catalogue_shortcode( shortcode_appearance( $attributes ) ) )
	);
	register_block_type(
		__DIR__ . '/sample',
		array( 'render_callback' => static fn( array $attributes ): string => Catalogue\sample_shortcode( shortcode_appearance( $attributes ) + array( 'id' => $attributes['bookId'] ?? 0 ) ) )
	);
	register_block_type(
		__DIR__ . '/snippet',
		array( 'render_callback' => static fn( array $attributes ): string => snippet_shortcode( array( 'id' => $attributes['snippetId'] ?? 0 ) ) )
	);
}

function shortcode_appearance( array $attributes ): array {
	return array(
		'view'             => $attributes['view'] ?? null,
		'style'            => $attributes['preset'] ?? null,
		'columns'          => $attributes['columns'] ?? null,
		'show_description' => $attributes['showDescription'] ?? true,
		'show_sample'      => $attributes['showSample'] ?? true,
	);
}

function register_book_picker(): void {
	register_rest_route(
		'publileaf/v1',
		'/approved-books',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ),
			'callback'            => __NAMESPACE__ . '\\approved_books_for_picker',
			'args'                => array(
				'search'   => array(
					'type'              => 'string',
					'default'           => '',
					'maxLength'         => 200,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'selected' => array(
					'type'    => 'integer',
					'default' => 0,
					'minimum' => 0,
				),
			),
		)
	);
	register_rest_route(
		'publileaf/v1',
		'/active-snippets',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ) || current_user_can( 'edit_pages' ),
			'callback'            => __NAMESPACE__ . '\\active_snippets_for_picker',
			'args'                => array(
				'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
				'selected' => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ),
			),
		)
	);
}

function approved_books_for_picker( \WP_REST_Request $request ): \WP_REST_Response {
	return private_picker_response( approved_book_choices( $request['search'], (int) $request['selected'] ) );
}

function approved_book_choices( string $search, int $selected ): array {
	$results = array();
	if ( $selected && ( $listing = Catalogue\public_listing( $selected ) ) ) {
		$results[ $selected ] = array( 'id' => $selected, 'title' => $listing['title'] );
	}

	$args = array(
		'post_type'              => Catalogue\BOOK_TYPE,
		'post_status'            => 'draft',
		'meta_key'               => Catalogue\PUBLIC_LISTING_META,
		'posts_per_page'         => 30,
		'orderby'                => 'ID',
		'order'                  => 'DESC',
		'update_post_term_cache' => false,
	);
	if ( '' !== $search ) {
		// Search the approved metadata, never the private WordPress post title.
		$args['meta_query'] = array(
			array(
				'key'     => Catalogue\PUBLIC_LISTING_META,
				'value'   => $search,
				'compare' => 'LIKE',
			),
		);
	}

	$query = new \WP_Query( $args );
	foreach ( $query->posts as $book ) {
		$listing = Catalogue\public_listing( $book->ID );
		if ( $listing && ( '' === $search || 1 === preg_match( '/' . preg_quote( $search, '/' ) . '/iu', $listing['title'] ) ) ) {
			$results[ $book->ID ] = array( 'id' => $book->ID, 'title' => $listing['title'] );
		}
	}

	return array_values( $results );
}

function active_snippets_for_picker( \WP_REST_Request $request ): \WP_REST_Response {
	$query    = query_snippets( (int) $request['page'] );
	$selected = (int) $request['selected'];
	$ids      = $selected ? array_unique( array_merge( array( $selected ), $query->posts ) ) : $query->posts;
	$items    = array();
	$types    = snippet_types();
	foreach ( $ids as $id ) {
		$active = snippet_record( $id )['active'] ?? null;
		$config = is_array( $active ) ? snippet_config( $active['config'] ?? array() ) : null;
		if ( ! $config ) {
			continue;
		}
		$item = array(
			'id'    => $id,
			'title' => $active['name'],
			'type'  => $types[ $config['type'] ],
		);
		if ( current_user_can( 'manage_options' ) ) {
			$item['edit'] = \PubliLeaf\Admin\snippets_url( array( 'template' => $id ) );
		}
		$items[] = $item;
	}
	return private_picker_response( array( 'items' => $items, 'more' => (int) $request['page'] < $query->max_num_pages ) );
}

function private_picker_response( array $data ): \WP_REST_Response {
	$response = new \WP_REST_Response( $data );
	$response->header( 'Cache-Control', 'private, no-store' );
	return $response;
}
