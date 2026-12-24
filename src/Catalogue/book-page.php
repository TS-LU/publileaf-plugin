<?php
/**
 * One public address per approved book, rendered inside the active theme.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

const BOOK_PAGE_VAR        = 'publileaf_book_page';
const BOOK_PAGE_RULES      = 'publileaf_book_page_rules';
const BOOK_PAGE_RULESET    = '1';
const DEFAULT_PAGE_SEGMENT = 'books';

/**
 * Connect the book page to WordPress.
 */
function register_book_page_hooks(): void {
	add_filter( 'query_vars', __NAMESPACE__ . '\\book_page_query_vars' );
	add_filter( 'request', __NAMESPACE__ . '\\isolate_book_page_request' );
	add_action( 'init', __NAMESPACE__ . '\\register_book_page_rules', 20 );
	add_action( 'parse_query', __NAMESPACE__ . '\\mark_book_page_query' );
	add_filter( 'posts_pre_query', __NAMESPACE__ . '\\skip_book_page_posts', 10, 2 );
	add_filter( 'pre_handle_404', __NAMESPACE__ . '\\book_page_status', 10, 2 );
	add_filter( 'redirect_canonical', __NAMESPACE__ . '\\keep_book_page_address' );
	add_action( 'template_redirect', __NAMESPACE__ . '\\prepare_book_page' );
	add_filter( 'template_include', __NAMESPACE__ . '\\book_page_template' );
}

/**
 * First segment of pretty book page addresses.
 */
function book_page_segment(): string {
	$segment = sanitize_title( (string) apply_filters( 'publileaf_book_page_base', DEFAULT_PAGE_SEGMENT ) );
	return '' === $segment ? DEFAULT_PAGE_SEGMENT : $segment;
}

/**
 * Public address of an approved book, or an empty string.
 *
 * @param int $book_id Book ID.
 */
function book_page_url( int $book_id ): string {
	$listing = public_listing( $book_id );
	if ( ! $listing ) {
		return '';
	}
	if ( ! get_option( 'permalink_structure' ) ) {
		return add_query_arg( BOOK_PAGE_VAR, $book_id, home_url( '/' ) );
	}
	$slug = sanitize_title( $listing['title'] );
	$path = book_page_segment() . '/' . ( '' === $slug ? '' : $slug . '-' ) . $book_id;
	// Index permalinks need the "index.php/" root; rules are matched without it.
	return home_url( $GLOBALS['wp_rewrite']->root . user_trailingslashit( $path ) );
}

/**
 * Allow the book page query variable.
 *
 * @param array $vars Public query variables.
 */
function book_page_query_vars( array $vars ): array {
	$vars[] = BOOK_PAGE_VAR;
	return $vars;
}

/**
 * A book page request carries nothing but the book. Other query variables would let
 * core load an unrelated, possibly private object behind the public page.
 *
 * @param array $vars Parsed query variables.
 */
function isolate_book_page_request( array $vars ): array {
	if ( ! isset( $vars[ BOOK_PAGE_VAR ] ) ) {
		return $vars;
	}
	$value = $vars[ BOOK_PAGE_VAR ];
	return array( BOOK_PAGE_VAR => is_string( $value ) && '' !== $value ? $value : 'invalid' );
}

/**
 * Register the pretty address and refresh stored rules when needed.
 */
function register_book_page_rules(): void {
	$segment = book_page_segment();
	add_rewrite_rule( '^' . $segment . '/(?:[^/]*-)?([0-9]+)/?$', 'index.php?' . BOOK_PAGE_VAR . '=$matches[1]', 'top' );

	// Updates do not run the activation hook, so refresh the stored rules once per ruleset.
	$ruleset = BOOK_PAGE_RULESET . ':' . $segment;
	if ( get_option( BOOK_PAGE_RULES ) !== $ruleset ) {
		flush_rewrite_rules( false );
		update_option( BOOK_PAGE_RULES, $ruleset );
	}
}

/**
 * Drop the stored rules on deactivation.
 */
function deactivate(): void {
	// WordPress rebuilds the rules on the next request, without this plugin.
	delete_option( BOOK_PAGE_RULES );
	delete_option( 'rewrite_rules' );
	wp_clear_scheduled_hook( \PubliLeaf\Reservations\PURGE_HOOK );
	wp_unschedule_hook( \PubliLeaf\Reservations\SEND_HOOK );
	wp_unschedule_hook( \PubliLeaf\Commerce\DELIVERY_HOOK );
}

/**
 * Whether the main query asks for a book page.
 *
 * @param ?\WP_Query $query Query to test, defaults to the main query.
 */
function is_book_page( ?\WP_Query $query = null ): bool {
	$query ??= $GLOBALS['wp_query'] ?? null;
	return $query instanceof \WP_Query && $query->is_main_query() && '' !== (string) $query->get( BOOK_PAGE_VAR );
}

/**
 * The ID a classic theme's skip link points to when its header does not contain it.
 *
 * Such themes leave the target to their page template, which book pages replace.
 *
 * @param string $header Header output of the theme.
 */
function missing_skip_target( string $header ): string {
	$tags   = new \WP_HTML_Tag_Processor( $header );
	$target = '';
	$ids    = array();
	while ( $tags->next_tag() ) {
		$ids[] = (string) $tags->get_attribute( 'id' );
		$href  = (string) $tags->get_attribute( 'href' );
		if ( '' === $target && 'A' === $tags->get_tag() && str_starts_with( $href, '#' )
			&& false !== stripos( (string) $tags->get_attribute( 'class' ), 'skip' ) ) {
			$target = substr( $href, 1 );
		}
	}
	return in_array( $target, $ids, true ) ? '' : $target;
}

/**
 * The main element of a book page, with the classes and layout the theme gives its pages.
 *
 * A theme styles width, spacing and the title through these, so a book page looks like its other pages.
 *
 * @param string $content Markup inside the element.
 */
function book_page_main_block( string $content ): string {
	$template = get_block_template( get_stylesheet() . '//page' );
	$theme    = $template ? main_group_attributes( parse_blocks( $template->content ) ) : array();
	$classes  = trim( 'publileaf-page ' . ( is_string( $theme['className'] ?? null ) ? $theme['className'] : '' ) );
	$block    = array(
		'tagName'   => 'main',
		'className' => $classes,
		// Flex and grid are meant for several children, a book page has one.
		'layout'    => in_array( $theme['layout']['type'] ?? null, array( 'default', 'constrained' ), true ) ? $theme['layout'] : array( 'type' => 'constrained' ),
	);
	// The theme's own spacing. A group carries it in its markup, so it has to be written here.
	$spacing = is_array( $theme['style']['spacing'] ?? null ) ? $theme['style']['spacing'] : array();
	$css     = $spacing ? ( wp_style_engine_get_styles( array( 'spacing' => $spacing ) )['css'] ?? '' ) : '';
	if ( '' === $css && ! isset( $theme['className'] ) ) {
		$spacing['padding'] = array(
			'top'    => 'var:preset|spacing|60',
			'bottom' => 'var:preset|spacing|60',
		);
		$css                = 'padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60)';
	}
	if ( $spacing ) {
		$block['style'] = array( 'spacing' => $spacing );
	}
	$style = '' === $css ? '' : ' style="' . esc_attr( $css ) . '"';
	return '<!-- wp:group ' . serialize_block_attributes( $block ) . ' --><main class="wp-block-group ' . esc_attr( $classes ) . '"'
		. $style . '>' . $content . '</main><!-- /wp:group -->';
}

/**
 * Attributes of the first group that a template uses as its main element.
 *
 * @param array $blocks Parsed blocks.
 */
function main_group_attributes( array $blocks ): array {
	foreach ( $blocks as $block ) {
		if ( 'core/group' === $block['blockName'] && 'main' === ( $block['attrs']['tagName'] ?? '' ) ) {
			return $block['attrs'];
		}
		$found = main_group_attributes( $block['innerBlocks'] );
		if ( $found ) {
			return $found;
		}
	}
	return array();
}

/**
 * The requested book if it is approved, otherwise zero.
 */
function requested_book(): int {
	$id = filter_var( get_query_var( BOOK_PAGE_VAR ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	return is_int( $id ) && public_listing( $id ) ? $id : 0;
}

/**
 * Keep the request from being treated as the blog index.
 *
 * @param \WP_Query $query Current query.
 */
function mark_book_page_query( \WP_Query $query ): void {
	if ( is_book_page( $query ) ) {
		$query->is_home = false;
	}
}

/**
 * A book page needs no posts from the main query.
 *
 * @param ?array    $posts Preempted posts.
 * @param \WP_Query $query Current query.
 */
function skip_book_page_posts( ?array $posts, \WP_Query $query ): ?array {
	return is_book_page( $query ) ? array() : $posts;
}

/**
 * Answer with 200 for approved books and 404 for everything else.
 *
 * @param bool      $handled Whether the status was already handled.
 * @param \WP_Query $query   Current query.
 */
function book_page_status( bool $handled, \WP_Query $query ): bool {
	if ( ! is_book_page( $query ) ) {
		return $handled;
	}
	if ( requested_book() ) {
		status_header( 200 );
	} else {
		$query->set_404();
		status_header( 404 );
	}
	return true;
}

/**
 * Core canonical redirects do not know book pages.
 *
 * @param string|false $redirect Proposed redirect.
 */
function keep_book_page_address( string|false $redirect ): string|false {
	return is_book_page() ? false : $redirect;
}

/**
 * Ask the page cache of WordPress plugins not to keep this answer.
 */
function keep_out_of_page_cache(): void {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		// The constant name is defined by WordPress cache plugins.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		define( 'DONOTCACHEPAGE', true );
	}
}

/**
 * Set headers and page metadata.
 */
function prepare_book_page(): void {
	if ( ! is_book_page() ) {
		return;
	}
	// Withdrawal must take effect immediately, so the page is never cached.
	keep_out_of_page_cache();
	nocache_headers();

	$id = requested_book();
	if ( ! $id ) {
		return;
	}
	redirect_to_book_page( $id );
	wp_enqueue_style( 'publileaf-appearance' );
	add_filter( 'document_title_parts', __NAMESPACE__ . '\\book_page_title' );
	add_filter( 'wp_title', __NAMESPACE__ . '\\book_page_legacy_title', 10, 3 );
	add_filter( 'body_class', __NAMESPACE__ . '\\book_page_body_class' );
	add_action( 'wp_head', __NAMESPACE__ . '\\book_page_canonical' );
	add_action( 'wp_head', __NAMESPACE__ . '\\book_page_metadata' );
}

/**
 * Send renamed titles and old address forms to the current address.
 *
 * @param int $book_id Book ID.
 */
function redirect_to_book_page( int $book_id ): void {
	if ( ! get_option( 'permalink_structure' ) ) {
		return;
	}
	$url     = book_page_url( $book_id );
	$request = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$current = rawurldecode( (string) wp_parse_url( $request, PHP_URL_PATH ) );
	if ( 0 === strcasecmp( $current, rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) ) {
		return;
	}
	wp_parse_str( (string) wp_parse_url( $request, PHP_URL_QUERY ), $args );
	unset( $args[ BOOK_PAGE_VAR ] );
	wp_safe_redirect( $args ? add_query_arg( urlencode_deep( $args ), $url ) : $url, 301 );
	exit;
}

/**
 * Use the approved title as the document title.
 *
 * @param array $parts Title parts.
 */
function book_page_title( array $parts ): array {
	$listing = public_listing( requested_book() );
	if ( $listing ) {
		$parts['title'] = $listing['title'];
	}
	return $parts;
}

/**
 * Themes without title-tag support print wp_title(), which is empty for this route.
 *
 * @param string $title     Title assembled by core.
 * @param string $separator Separator chosen by the theme.
 * @param string $location  Side of the separator.
 */
function book_page_legacy_title( string $title, string $separator = '', string $location = '' ): string {
	$listing = public_listing( requested_book() );
	if ( ! $listing ) {
		return $title;
	}
	$name = esc_html( $listing['title'] );
	if ( '' === $separator ) {
		return $name;
	}
	return 'right' === $location ? $name . ' ' . $separator . ' ' : ' ' . $separator . ' ' . $name;
}

/**
 * Mark the page for themes.
 *
 * @param array $classes Body classes.
 */
function book_page_body_class( array $classes ): array {
	$classes[] = 'publileaf-book-page';
	return $classes;
}

/**
 * Print the canonical link.
 */
function book_page_canonical(): void {
	echo '<link rel="canonical" href="' . esc_url( book_page_url( requested_book() ) ) . '">' . "\n";
}

/**
 * Render approved books with the plugin template.
 *
 * @param string $template Theme template.
 */
function book_page_template( string $template ): string {
	return is_book_page() && requested_book() ? __DIR__ . '/book-page-template.php' : $template;
}

/**
 * Print one page in the design of the active block or classic theme.
 *
 * @param string $content Escaped markup of the main element.
 */
function theme_page( string $content ): void {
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
		echo $header . '<' . $tag . $anchor . ' class="publileaf-page publileaf-page-classic">' . $content . '</' . $tag . '>';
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
	$body = str_replace( '<!--publileaf-book-->', $content, get_the_block_template_html() );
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
}

/**
 * Show a page that belongs to one visitor: never cached, indexed or passed on as a referrer.
 *
 * @param string $title   Plain title.
 * @param string $content Escaped markup.
 * @param int    $status  HTTP status.
 */
function show_private_page( string $title, string $content, int $status = 200 ): never {
	global $wp_query;
	// The request is no list of posts, whatever WordPress made of the address.
	$wp_query->init_query_flags();
	$wp_query->posts             = array();
	$wp_query->post_count        = 0;
	$wp_query->post              = null;
	$wp_query->queried_object    = null;
	$wp_query->queried_object_id = 0;

	status_header( $status );
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by cache plugins.
		define( 'DONOTCACHEPAGE', true );
	}
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	wp_enqueue_style( 'publileaf-appearance' );
	add_filter( 'wp_robots', 'wp_robots_no_robots' );
	add_filter( 'document_title_parts', static fn( array $parts ): array => array( 'title' => $title ) + $parts );
	add_filter( 'wp_title', static fn(): string => esc_html( $title ) . ' ' );
	theme_page( $content );
	exit;
}
