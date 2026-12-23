<?php
/**
 * Private template records with separately activated public configurations.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Embeds;

use PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

const SNIPPET_TYPE = 'publileaf_snippet';
const SNIPPET_META = '_publileaf_snippet';
const SNIPPET_SCHEMA = 1;

function register_snippet_type(): void {
	register_post_type(
		SNIPPET_TYPE,
		array(
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_in_rest'        => false,
			'show_ui'             => false,
			'rewrite'             => false,
			'query_var'           => false,
			'can_export'          => false,
			'supports'            => false,
			'capabilities'        => array(
				'edit_post'          => 'manage_options',
				'read_post'          => 'manage_options',
				'delete_post'        => 'manage_options',
				'edit_posts'         => 'manage_options',
				'edit_others_posts'  => 'manage_options',
				'read_private_posts' => 'manage_options',
				'publish_posts'      => 'do_not_allow',
			),
		)
	);
}

function snippet_types(): array {
	return array(
		'book'    => __( 'Single book', 'publileaf' ),
		'catalog' => __( 'Catalogue', 'publileaf' ),
		'sample'  => __( 'Reading sample', 'publileaf' ),
	);
}

function snippet_record( int $id ): ?array {
	$post = $id > 0 ? get_post( $id ) : null;
	if ( ! $post || SNIPPET_TYPE !== $post->post_type || 'draft' !== $post->post_status ) {
		return null;
	}
	$record = get_post_meta( $id, SNIPPET_META, true );
	return is_array( $record ) && SNIPPET_SCHEMA === ( $record['schema'] ?? null ) ? $record : null;
}

function snippet_config( array $input ): ?array {
	$type = $input['type'] ?? null;
	if ( ! is_string( $type ) || ! isset( snippet_types()[ $type ] ) ) {
		return null;
	}
	$book = filter_var( $input['book_id'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( 'catalog' !== $type && false === $book ) {
		return null;
	}
	return array( 'type' => $type, 'book_id' => 'catalog' === $type ? 0 : $book ) + normalize_appearance( $type, $input );
}

function render_snippet_config( array $input ): string {
	$config = snippet_config( $input );
	if ( ! $config || ( $config['book_id'] && ! Catalogue\public_listing( $config['book_id'] ) ) ) {
		return '';
	}
	$attributes = array( 'id' => $config['book_id'] ) + $config;
	return match ( $config['type'] ) {
		'book'    => Catalogue\book_shortcode( $attributes ),
		'catalog' => Catalogue\catalogue_shortcode( $attributes ),
		'sample'  => Catalogue\sample_shortcode( $attributes ),
	};
}

function snippet_shortcode( array|string $attributes = array() ): string {
	$id     = filter_var( ( (array) $attributes )['id'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	$active = false === $id ? null : ( snippet_record( $id )['active'] ?? null );
	return is_array( $active ) ? render_snippet_config( $active['config'] ?? array() ) : '';
}

function create_snippet( string $name, array $config ): int|\WP_Error {
	if ( ! current_user_can( 'manage_options' ) ) {
		return new \WP_Error( 'forbidden' );
	}
	$record = array(
		'schema'   => SNIPPET_SCHEMA,
		'revision' => 1,
		'modified' => time(),
		'draft'    => array( 'name' => $name, 'config' => $config ),
		'active'   => null,
		'archived' => false,
	);
	$id = wp_insert_post(
		array(
			'post_type'   => SNIPPET_TYPE,
			'post_status' => 'draft',
			'post_author' => get_current_user_id(),
			'post_title'  => wp_slash( $name ),
			'meta_input'  => array( SNIPPET_META => wp_slash( $record ) ),
		),
		true
	);
	return is_wp_error( $id ) || snippet_record( $id ) === $record ? $id : new \WP_Error( 'save_failed' );
}

function query_snippets( int $page ): \WP_Query {
	return new \WP_Query(
		array(
			'post_type'              => SNIPPET_TYPE,
			'post_status'            => 'draft',
			'meta_key'               => SNIPPET_META,
			'posts_per_page'         => 20,
			'paged'                  => $page,
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'update_post_term_cache' => false,
		)
	);
}

function update_snippet( int $id, array $previous, array $changes ): bool {
	if ( ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	$record             = array_replace( $previous, $changes );
	$record['revision'] = $previous['revision'] + 1;
	$record['modified'] = time();
	return (bool) update_post_meta( $id, SNIPPET_META, wp_slash( $record ), $previous );
}
