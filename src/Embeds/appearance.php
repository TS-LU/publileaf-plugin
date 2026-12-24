<?php
/**
 * Allowlisted appearance options shared by public embeds and the block editor.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Embeds;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/theme.php';

function appearance_options(): array {
	return array(
		'book'    => array(
			'card'    => __( 'Book card', 'publileaf' ),
			'feature' => __( 'Featured book', 'publileaf' ),
			'detail'  => __( 'Book details', 'publileaf' ),
		),
		'catalog' => array(
			'grid'  => __( 'Book grid', 'publileaf' ),
			'list'  => __( 'Book list', 'publileaf' ),
			'shelf' => __( 'Cover gallery', 'publileaf' ),
		),
		'sample'  => array(
			'button' => __( 'Sample link', 'publileaf' ),
			'inline' => __( 'Inline reader', 'publileaf' ),
		),
		'styles'  => array(
			'theme'     => __( 'Website style', 'publileaf' ),
			'classic'   => __( 'Classic', 'publileaf' ),
			'modern'    => __( 'Modern', 'publileaf' ),
			'editorial' => __( 'Editorial', 'publileaf' ),
			'visual'    => __( 'Illustrated', 'publileaf' ),
		),
		'columns' => array(
			'auto' => __( 'Automatic', 'publileaf' ),
			'1'    => '1',
			'2'    => '2',
			'3'    => '3',
			'4'    => '4',
		),
	);
}

function normalize_appearance( string $type, array $attributes ): array {
	$options = appearance_options();
	$view    = $attributes['view'] ?? null;
	$style   = $attributes['style'] ?? null;
	$columns = $attributes['columns'] ?? null;
	return array(
		'view'             => is_string( $view ) && isset( $options[ $type ][ $view ] ) ? $view : array_key_first( $options[ $type ] ),
		'style'            => is_string( $style ) && isset( $options['styles'][ $style ] ) ? $style : 'theme',
		'columns'          => is_string( $columns ) && isset( $options['columns'][ $columns ] ) ? $columns : 'auto',
		'show_description' => ! in_array( $attributes['show_description'] ?? true, array( false, 0, '0', 'false', 'no' ), true ),
		'show_sample'      => ! in_array( $attributes['show_sample'] ?? true, array( false, 0, '0', 'false', 'no' ), true ),
	);
}

function register_appearance_style(): void {
	wp_register_style( 'publileaf-appearance', plugins_url( 'appearance.css', __FILE__ ), array(), \PubliLeaf\VERSION );
	wp_register_script( 'publileaf-lightbox', plugins_url( 'lightbox.js', __FILE__ ), array(), \PubliLeaf\VERSION, array( 'in_footer' => true ) );
	register_theme_compatibility();
}

/**
 * Load the script that opens samples over the page, and tell it where the reader is.
 *
 * Not when it is registered: plugins for several languages change the address of the website later.
 */
function enqueue_lightbox(): void {
	wp_enqueue_script( 'publileaf-lightbox' );
	if ( ! wp_scripts()->get_data( 'publileaf-lightbox', 'before' ) ) {
		$reader = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		wp_add_inline_script( 'publileaf-lightbox', 'window.publileafReaderPath = ' . wp_json_encode( $reader ) . ';', 'before' );
	}
}
