<?php
/**
 * Reading settings for the standalone sample reader. Nothing is stored on the website.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Queue CSS for one isolated document without printing the site's unrelated asset queue.
 *
 * @param string $handle Reader-specific handle.
 * @param string $css    Trusted CSS; dynamic values must be checked before this call.
 */
function reader_inline_style( string $handle, string $css ): void {
	wp_register_style( $handle, false, array(), \PubliLeaf\VERSION );
	wp_enqueue_style( $handle );
	wp_add_inline_style( $handle, $css );
}

/**
 * Colors, scaling and the layout of the settings panel.
 */
function reader_style(): void {
	reader_inline_style(
		'publileaf-reader-settings',
		<<<'CSS'
		[hidden] { display:none !important; }
		:root[data-scheme="light"] { color-scheme:light; }
		:root[data-scheme="dark"] { color-scheme:dark; }
		:root[data-scheme="sepia"] { color-scheme:light; }
		:root[data-scheme="sepia"] body { background:#f4ecd8; color:#3b2f1e; }
		:root[data-scheme="sepia"] a { color:#6b3d0a; }
		section { font-size:calc(1em * var(--publileaf-scale, 1)); }
		:root.publileaf-scaled section:has(img) { overflow-x:auto; }
		:root.publileaf-scaled section img { max-width:none; width:calc(min(100%, var(--publileaf-page, 100%)) * var(--publileaf-scale)); }
		.publileaf-end { margin-block:3rem 1rem; border-top:1px solid; padding-top:1rem; text-align:center; }
		.publileaf-end a { display:inline-flex; align-items:center; min-height:2.75rem; border:1px solid; border-radius:999px; padding:0 1.5rem; text-decoration:none; }
		.settings { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem 1rem; font-size:1rem; }
		.settings fieldset { display:flex; flex-wrap:wrap; align-items:center; gap:.5rem; border:0; margin:0; padding:0; }
		.settings legend { float:left; padding:0; margin-inline-end:.25rem; }
		.settings button, .settings select, .settings label { min-height:2.75rem; font:inherit; }
		.settings button[aria-disabled="true"] { opacity:.5; }
		.settings label { display:flex; align-items:center; gap:.4rem; }
		@media (max-width:40rem) {
			.settings { gap:.25rem .5rem; font-size:.85rem; }
			.settings fieldset { gap:.25rem; }
			.settings legend { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
			.settings button, .settings select { padding-inline:.6rem; }
			body h1 { font-size:1.5rem; margin-block:.5rem; }
			body main > p { margin-block:.5rem; }
		}
CSS
	);
}

/**
 * A color or font of the theme's global styles as a CSS value, or an empty string.
 *
 * @param mixed $value Value from the global styles.
 */
function theme_value( mixed $value ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$value = preg_replace_callback(
		'/\Avar:preset\|([a-z-]+)\|([A-Za-z0-9-]+)\z/',
		static fn( array $found ): string => 'var(--wp--preset--' . $found[1] . '--' . $found[2] . ')',
		$value
	);
	// Nothing that could end the declaration or the style element, and nothing that loads a file.
	if ( false !== stripos( $value, 'url(' ) || str_contains( $value, '//' ) ) {
		return '';
	}
	return preg_match( '#\A[A-Za-z0-9/(),.%"\' _\#-]{1,200}\z#', $value ) ? $value : '';
}

/**
 * The reader in the colors and fonts of the website. A chosen reading color still wins.
 */
function reader_theme_style(): void {
	$styles = wp_get_global_styles();
	$look   = array(
		'paper'   => theme_value( $styles['color']['background'] ?? null ),
		'ink'     => theme_value( $styles['color']['text'] ?? null ),
		'text'    => theme_value( $styles['typography']['fontFamily'] ?? null ),
		'heading' => theme_value( $styles['elements']['heading']['typography']['fontFamily'] ?? null ),
		'title'   => theme_value( $styles['elements']['heading']['color']['text'] ?? null ),
		'accent'  => theme_value( $styles['elements']['link']['color']['text'] ?? null ),
	);
	/**
	 * Colors and fonts of the sample reader, for themes that keep them outside their global styles.
	 *
	 * @param array $look Values for paper, ink, text, heading, title and accent.
	 */
	$look = (array) apply_filters( 'publileaf_reader_look', $look );
	$look = array_filter( array_map( __NAMESPACE__ . '\\theme_value', $look ) );

	// Colors belong together: without paper and ink the reader keeps following the device.
	if ( ! isset( $look['paper'], $look['ink'] ) ) {
		unset( $look['paper'], $look['ink'], $look['title'], $look['accent'] );
	}
	wp_print_font_faces();
	// Themes using the existing CSS hook are collected into the WordPress inline-style API.
	ob_start();
	do_action( 'publileaf_reader_styles' );
	$theme_css  = wp_strip_all_tags( (string) ob_get_clean() );
	$properties = '';
	foreach ( $look as $name => $value ) {
		$properties .= '--publileaf-' . sanitize_key( $name ) . ':' . $value . ';';
	}
	reader_inline_style( 'publileaf-reader-variables', wp_strip_all_tags( wp_get_global_stylesheet( array( 'variables' ) ) ) . $theme_css . ':root{' . $properties . '}' );
	reader_inline_style(
		'publileaf-reader-theme',
		<<<'CSS'
		body { font-family:var(--publileaf-text, system-ui, sans-serif); }
		h1, h2, h3 { font-family:var(--publileaf-heading, inherit); line-height:1.2; }
		h1 { text-align:center; font-weight:400; }
		h1::after { content:""; display:block; width:min(60%, 14rem); margin:.5rem auto 0; border-top:1px solid; opacity:.45; }
		button, select { border:1px solid; border-radius:999px; background:transparent; color:inherit; padding:.25rem 1rem; }
		.publileaf-mark { border-radius:999px; opacity:.75; }
		option { background:Canvas; color:CanvasText; }
CSS
	);
	if ( ! isset( $look['paper'] ) ) {
		return;
	}
	reader_inline_style(
		'publileaf-reader-paper',
		<<<'CSS'
		:root:not([data-scheme="light"]):not([data-scheme="sepia"]):not([data-scheme="dark"]),
		:root[data-scheme="auto"] { color-scheme:light; }
		:root:not([data-scheme="light"]):not([data-scheme="sepia"]):not([data-scheme="dark"]) body { background:var(--publileaf-paper, Canvas); color:var(--publileaf-ink, CanvasText); }
		:root:not([data-scheme="light"]):not([data-scheme="sepia"]):not([data-scheme="dark"]) :is(h1, h2, h3) { color:var(--publileaf-title, inherit); }
		:root:not([data-scheme="light"]):not([data-scheme="sepia"]):not([data-scheme="dark"]) a { color:var(--publileaf-accent, LinkText); }
CSS
	);
}

/**
 * Text size or zoom, colors and an opt-in reading place. The script reveals the panel.
 *
 * @param int  $book_id Book whose place is remembered.
 * @param bool $images  Whether the sample consists of page images.
 */
function reader_settings( int $book_id, bool $images ): void {
	?>
	<div class="settings" id="publileaf-settings" data-site="<?php echo esc_attr( trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ) ); ?>" data-book="<?php echo (int) $book_id; ?>" data-kind="<?php echo $images ? 'images' : 'text'; ?>" hidden>
		<fieldset>
			<legend><?php echo esc_html( $images ? __( 'Zoom', 'publileaf' ) : __( 'Text size', 'publileaf' ) ); ?></legend>
			<button type="button" data-step="-1"><?php esc_html_e( 'Smaller', 'publileaf' ); ?></button>
			<output></output>
			<button type="button" data-step="1"><?php esc_html_e( 'Larger', 'publileaf' ); ?></button>
			<button type="button" data-step="0"><?php esc_html_e( 'Standard size', 'publileaf' ); ?></button>
		</fieldset>
		<label>
			<?php esc_html_e( 'Colors', 'publileaf' ); ?>
			<select>
				<option value="auto"><?php esc_html_e( 'Automatic', 'publileaf' ); ?></option>
				<option value="light"><?php esc_html_e( 'Light', 'publileaf' ); ?></option>
				<option value="sepia"><?php esc_html_e( 'Sepia', 'publileaf' ); ?></option>
				<option value="dark"><?php esc_html_e( 'Dark', 'publileaf' ); ?></option>
			</select>
		</label>
		<label><input type="checkbox"> <?php esc_html_e( 'Remember my place on this device', 'publileaf' ); ?></label>
	</div>
	<p id="publileaf-error" role="alert" hidden><?php esc_html_e( 'Some pages could not be loaded.', 'publileaf' ); ?> <a href="<?php echo esc_url( reader_url( $book_id ) ); ?>"><?php esc_html_e( 'Reload the sample', 'publileaf' ); ?></a></p>
	<p><a id="publileaf-continue" data-label="<?php /* translators: %d: Position in reading order. */ echo esc_attr( $images ? __( 'Continue at page %d', 'publileaf' ) : __( 'Continue at section %d', 'publileaf' ) ); ?>" hidden></a></p>
	<?php
}

/**
 * The origin of an address as a further source of a content policy, or nothing where the page
 * itself comes from there. The reader is served by the website and, for older links, by wp-admin.
 *
 * @param string $url Address of a file the reader loads.
 */
function policy_source( string $url ): string {
	$origin = static function ( string $address ): string {
		$parts = wp_parse_url( $address );
		return isset( $parts['scheme'], $parts['host'] )
			? $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '';
	};
	$source = $origin( $url );
	return '' === $source || $source === $origin( is_admin() ? admin_url() : home_url() ) || preg_match( '/[\s;,\'"]/', $source ) ? '' : ' ' . $source;
}

/**
 * Style sources of a page: exactly the styles written into its head, each by its content.
 *
 * @param string $head Markup of the head, as it is sent.
 */
function style_policy( string $head ): string {
	preg_match_all( '~<style\b[^>]*+>((?:[^<]++|<(?!/style[\s/>]))*+)</style[^>]*+>~i', str_replace( array( "\r\n", "\r" ), "\n", $head ), $found );
	$hashes = array_map(
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The form a content policy asks for.
		static fn( string $css ): string => "'sha256-" . base64_encode( hash( 'sha256', $css, true ) ) . "'",
		array_unique( $found[1] )
	);
	return 'style-src ' . ( $hashes ? implode( ' ', $hashes ) : "'none'" );
}

/**
 * Script sources of the standalone reader: this site, and the plugin's own host if it differs.
 */
function reader_script_policy(): string {
	return "script-src 'self'" . policy_source( plugins_url( 'reader.js', __FILE__ ) );
}

/**
 * The only script of the standalone reader.
 */
function reader_script(): void {
	wp_enqueue_script(
		'publileaf-reader',
		plugins_url( 'reader.js', __FILE__ ),
		array(),
		\PubliLeaf\VERSION . '-' . filemtime( __DIR__ . '/reader.js' ),
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
	wp_print_scripts( array( 'publileaf-reader' ) );
}
