<?php
/**
 * Book page inside the active block or classic theme.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Embeds;

defined( 'ABSPATH' ) || exit;

( static function (): void {
	$id         = requested_book();
	$appearance = Embeds\normalize_appearance( 'book', array( 'view' => 'detail' ) );
	$book       = listing_markup( $id, public_listing( $id ), $appearance, 'h1' );

	if ( ! wp_is_block_theme() ) {
		ob_start();
		get_header();
		$header = (string) ob_get_clean();
		// Some themes open their main landmark in the header; a second one must not follow.
		$tag    = preg_match( '/<main[\s>]/i', $header ) ? 'div' : 'main';
		$target = missing_skip_target( $header );
		$anchor = '' === $target ? '' : ' id="' . esc_attr( $target ) . '"';
		// The theme's own header output, then the listing renderer, which escapes every value.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $header . '<' . $tag . $anchor . ' class="publileaf-page publileaf-page-classic">' . $book . '</' . $tag . '>';
		get_footer();
		return;
	}

	// Let core assemble the block template so that it adds its wrapper and skip link.
	// The listing replaces a marker afterwards, so no shortcode in it is ever run.
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core globals read by get_the_block_template_html().
	$GLOBALS['_wp_current_template_content'] = '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
		. book_page_main_block( '<!--publileaf-book-->' )
		. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
	// Rendered before the head so that block styles are queued in time.
	$body = str_replace( '<!--publileaf-book-->', $book, get_the_block_template_html() );
	?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
	<?php
	wp_body_open();
	// Theme blocks and the escaped listing.
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo $body;
	wp_footer();
	?>
</body>
</html>
	<?php
} )();
