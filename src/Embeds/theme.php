<?php
/**
 * Small additions for themes that keep part of their look outside their global styles.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Embeds;

defined( 'ABSPATH' ) || exit;

/**
 * Connect the additions of the active theme, if PubliLeaf knows it.
 */
function register_theme_compatibility(): void {
	// The avarello.lu theme sets the frame of its book cards and its shop fonts in its own style sheets.
	// The parent's name, so that a child theme of it gets the additions too.
	if ( 'avarello-creative' !== get_template() ) {
		return;
	}
	wp_add_inline_style( 'publileaf-appearance', avarello_card_css() );
	add_filter( 'publileaf_reader_look', __NAMESPACE__ . '\\avarello_reader_look' );
	add_action( 'publileaf_reader_styles', __NAMESPACE__ . '\\avarello_reader_styles' );
}

/**
 * The frame, cover edge and title colors of the theme's book cards.
 */
function avarello_card_css(): string {
	$card  = '.publileaf-book.publileaf-style-theme:not(:is(.publileaf-view-list, .publileaf-view-shelf) *)';
	$books = '.publileaf-book.publileaf-style-theme';
	return $card . '{border-color:#b8964f;border-radius:8px;outline:1px solid #c9ac7266;outline-offset:-6px;background:#fdfaf3;box-shadow:0 2px 10px #7a5c2418}'
		. $books . ' .publileaf-cover{box-shadow:2px 1px #e8d6b7,4px 2px #a88b67,7px 9px 14px #49382f40}'
		. 'body main ' . $books . ' :is(h2,h3) a{color:#a8321f;text-decoration-color:transparent}'
		. $books . ' :is(h2,h3) a:hover{text-decoration-color:currentColor}'
		. $books . ' .publileaf-sample-link{border-color:#a8321f;border-radius:999px;color:#a8321f}'
		. $books . ' .publileaf-sample-link:hover{background:#a8321f;color:#fdfaf3}'
		. 'body main ' . $books . ' > h1{color:#a8321f;font-size:clamp(29px,3.6vw,46px)}'
		. $books . ' .publileaf-book-price{color:#1f4a33}'
		. '.publileaf-catalogue-search :is(input,select){border-color:#967c52;border-radius:999px}'
		. '.publileaf-lightbox{border-color:#b8964f;background:#f9f4ea}';
}

/**
 * Paper, ink and accent of the theme's shop pages.
 *
 * @param array $look Values of the sample reader.
 */
function avarello_reader_look( array $look ): array {
	return array(
		'paper'   => '#f9f4ea',
		'ink'     => '#3d3a2e',
		'text'    => '"EB Garamond", Georgia, serif',
		'heading' => '"EB Garamond", Georgia, serif',
		'title'   => '#1f4a33',
		'accent'  => '#a8321f',
	) + $look;
}

/**
 * The theme's own font files and its rose divider, served by this website.
 */
function avarello_reader_styles(): void {
	// Large enough to read, in lines of about 75 characters.
	echo 'body{font-size:1.1875rem}main{max-width:38rem}';
	// The rose that stands under the titles of the website, in place of the plain line.
	$rose = 'assets/home/rose-divider.svg';
	if ( is_file( get_theme_file_path( $rose ) ) ) {
		printf( 'main h1::after{width:min(100%%,320px);height:28px;border:0;opacity:1;background:url("%s") center/contain no-repeat}', esc_url( get_theme_file_uri( $rose ) ) );
	}
	$subsets = array(
		'latin'     => 'U+0000-00FF,U+0131,U+0152-0153,U+02C6,U+02DA,U+02DC,U+2000-206F,U+20AC,U+2122',
		'latin-ext' => 'U+0100-024F,U+1E00-1EFF',
	);
	foreach ( $subsets as $subset => $range ) {
		foreach ( array( '400-normal', '400-italic', '600-normal' ) as $face ) {
			$file = 'assets/shop/fonts/eb-garamond-' . $subset . '-' . $face . '.woff2';
			if ( ! is_file( get_theme_file_path( $file ) ) ) {
				continue;
			}
			list( $weight, $style ) = explode( '-', $face );
			printf(
				'@font-face{font-family:"EB Garamond";font-weight:%d;font-style:%s;font-display:swap;src:url("%s") format("woff2");unicode-range:%s}',
				(int) $weight,
				esc_attr( $style ),
				esc_url( get_theme_file_uri( $file ) ),
				esc_attr( $range )
			);
		}
	}
}
