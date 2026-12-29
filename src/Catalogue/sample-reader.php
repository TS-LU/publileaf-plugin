<?php
/**
 * Standalone and embedded readers for approved excerpt snapshots.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

use PubliLeaf\Import;
use PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/reader-settings.php';

const SAMPLE_VAR = 'publileaf_sample';

/**
 * Connect the public address of the reader to WordPress.
 */
function register_reader_hooks(): void {
	add_filter( 'query_vars', __NAMESPACE__ . '\\sample_query_vars' );
	add_action( 'parse_request', __NAMESPACE__ . '\\serve_sample_address' );
}

/**
 * Allow the query variable of the reader.
 *
 * @param array $vars Public query variables.
 */
function sample_query_vars( array $vars ): array {
	$vars[] = SAMPLE_VAR;
	return $vars;
}

/**
 * Answer a request for the reader or one of its page images.
 *
 * @param \WP $request Parsed request.
 */
function serve_sample_address( \WP $request ): void {
	if ( isset( $request->query_vars[ SAMPLE_VAR ] ) ) {
		keep_out_of_page_cache();
		send_sample( filter_var( $request->query_vars[ SAMPLE_VAR ], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) );
	}
}

function inline_reader_url( int $book_id, ?int $section = null ): string {
	$args = array( 'view' => 'inline' );
	if ( null !== $section ) {
		$args['section'] = $section;
	}
	return add_query_arg( $args, reader_url( $book_id ) );
}

function sample_jpeg( array $unit ): array {
	$encoded = $unit['jpeg'] ?? null;
	$bytes   = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
	$size    = $bytes && strlen( $bytes ) <= 400000 ? @getimagesizefromstring( $bytes ) : false;
	if ( 'image/jpeg' !== ( $size['mime'] ?? '' ) ) {
		return array();
	}
	return array(
		'bytes'  => $bytes,
		'width'  => $size[0],
		'height' => $size[1],
	);
}

/**
 * Prints the pictures of a section of text: each has its own address, bound to this approval.
 *
 * @param int    $id       Book.
 * @param int    $page     Position of the section.
 * @param string $revision Start of the approval's revision.
 * @return \Closure Gets the number and the data of a picture and returns its markup.
 */
function figure_tag( int $id, int $page, string $revision ): \Closure {
	return static function ( int $number, array $picture ) use ( $id, $page, $revision ): string {
		$jpeg    = $picture['image'] ?? sample_jpeg( $picture );
		$address = add_query_arg(
			array(
				'figure' => $number,
				'rev'    => $revision,
			),
			reader_url( $id, $page )
		);
		return $jpeg
			? sprintf( '<img src="%s" alt="%s" width="%d" height="%d" loading="lazy">', esc_url( $address ), esc_attr( $picture['alt'] ), (int) $jpeg['width'], (int) $jpeg['height'] )
			: '';
	};
}

/**
 * Say in plain words that there is no sample here. The same answer for every reason.
 */
function unavailable_sample(): never {
	status_header( 404 );
	header( 'Content-Type: text/html; charset=UTF-8' );
	reader_inline_style( 'publileaf-reader-unavailable', ':root{color-scheme:light dark}body{font:1.125rem/1.6 system-ui,sans-serif;padding:1rem}' );
	ob_start();
	wp_print_styles( array( 'publileaf-reader-unavailable' ) );
	$style = (string) ob_get_clean();
	header( "Content-Security-Policy: default-src 'none'; " . style_policy( $style ) . "; base-uri 'none'; form-action 'none'; frame-ancestors 'self'" );
	$switched_locale = switch_to_locale( get_locale() );
	$message         = __( 'This reading sample is not available.', 'publileaf' );

	// A framed view must not lead anywhere else.
	$inline = in_array( \PubliLeaf\request_string( INPUT_GET, 'view', 'sanitize_text_field' ), array( 'inline', 'overlay' ), true );
	$link   = $inline ? '' : sprintf( '<p><a href="%s">%s</a></p>', esc_url( home_url( '/' ) ), esc_html__( 'Go to the website', 'publileaf' ) );
	printf(
		'<!doctype html><html %s><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>%s</title>%s</head><body><main><p>%s</p>%s</main></body></html>',
		Localization\LUXEMBOURGISH === Localization\public_language() ? 'lang="lb-LU" dir="ltr"' : get_language_attributes(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed or escaped by WordPress.
		esc_html( $message ),
		$style, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed above.
		esc_html( $message ),
		$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	);
	if ( $switched_locale ) {
		restore_previous_locale();
	}
	exit;
}

/**
 * The address of the reader in earlier versions. Links that still name it keep working.
 */
function serve_sample(): never {
	send_sample( filter_input( INPUT_GET, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) );
}

/**
 * Answer with the reader or a page image of an approved sample, or with 404.
 *
 * @param mixed $id Book as validated by the caller.
 */
function send_sample( mixed $id ): never {
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'X-Content-Type-Options: nosniff' );

	$image = filter_input( INPUT_GET, 'image', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( null !== $image ) {
		// An address from an earlier approval must not show a page of the current one.
		$revision = \PubliLeaf\request_string( INPUT_GET, 'rev', 'sanitize_text_field' );
		$current  = is_int( $id ) ? ( sample_approval( $id )['revision'] ?? '' ) : '';
		$figure   = filter_input( INPUT_GET, 'figure', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		$bytes    = is_int( $image ) && false !== $figure && '' !== $current && ( ! is_string( $revision ) || str_starts_with( $current, $revision ) )
			? sample_image( $id, $image, $figure ) : '';
		if ( '' === $bytes ) {
			status_header( 404 );
			exit;
		}
		respond_with_public_image( $bytes );
	}

	$sample = is_int( $id ) ? approved_sample( $id ) : array();
	if ( ! $sample ) {
		unavailable_sample();
	}

	$inline = 'inline' === \PubliLeaf\request_string( INPUT_GET, 'view', 'sanitize_text_field' );
	// The reader over a page of this website: everything of the standalone reader, framed by this site only.
	$overlay  = 'overlay' === \PubliLeaf\request_string( INPUT_GET, 'view', 'sanitize_text_field' );
	$sections = array_keys( $sample );
	$previous = null;
	$next     = null;
	if ( $inline ) {
		$section  = filter_input( INPUT_GET, 'section', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) ?? $sections[0];
		$position = array_search( $section, $sections, true );
		if ( false === $position ) {
			unavailable_sample();
		}
		$previous = $sections[ $position - 1 ] ?? null;
		$next     = $sections[ $position + 1 ] ?? null;
		$sample   = array( $section => $sample[ $section ] );
	}

	// The policy names each style by its content, so they are written before the headers.
	ob_start();
	reader_inline_style(
		'publileaf-reader-base',
		<<<'CSS'
		:root { color-scheme:light dark; }
		body { background:Canvas; color:CanvasText; font:1.125rem/1.6 system-ui,sans-serif; margin:0; padding:1rem; overflow-wrap:anywhere; }
		main { max-width:42rem; margin-inline:auto; }
		img { display:block; max-width:100%; height:auto; }
		nav { display:flex; flex-wrap:wrap; gap:.5rem 1rem; margin-block:1rem; }
		.publileaf-mark { display:inline-block; border:1px solid; margin:0; padding:0 .5rem; font-size:.8rem; letter-spacing:.08em; text-transform:uppercase; }
CSS
	);
	if ( ! $inline ) {
		reader_style();
	}
	reader_theme_style();
	wp_print_styles( array( 'publileaf-reader-base', 'publileaf-reader-settings', 'publileaf-reader-variables', 'publileaf-reader-theme', 'publileaf-reader-paper' ) );
	$styles = (string) ob_get_clean();

	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'X-Frame-Options: ' . ( $inline || $overlay ? 'SAMEORIGIN' : 'DENY' ) );
	// Only the standalone reader runs a script; the framed sample stays sandboxed without one.
	$ancestors = $overlay ? "'self'" : "'none'";
	header( "Content-Security-Policy: default-src 'none'; img-src 'self'" . policy_source( home_url() ) . "; font-src 'self'; " . style_policy( $styles ) . "; base-uri 'none'; form-action 'none'; " . ( $inline ? "frame-ancestors 'self'" : reader_script_policy() . "; frame-ancestors $ancestors" ) );
	if ( 'head' === sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
		exit;
	}
	// A public page: signed-in readers get it in the language of the website too.
	$switched_locale = switch_to_locale( get_locale() );
	// A public listing names the book and gives it a page to return to.
	$listing   = public_listing( $id );
	$sample_of = __( 'Reading sample', 'publileaf' );
	$language  = sample_language( $id );
	$lang      = '' === $language ? '' : ' lang="' . esc_attr( $language ) . '"';
	$revision  = substr( sample_approval( $id )['revision'] ?? '', 0, 12 );
	?>
<!doctype html>
<html <?php
if ( Localization\LUXEMBOURGISH === Localization\public_language() ) {
	echo 'lang="lb-LU" dir="ltr"';
} else {
	language_attributes();
}
?>>
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( $listing ? $listing['title'] . ' – ' . $sample_of : $sample_of ); ?></title>
	<?php echo $styles; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Printed above by the reader itself. ?>
</head>
<body>
	<main>
		<?php if ( $listing && ! $inline && ! $overlay ) : ?>
			<nav><a href="<?php echo esc_url( book_page_url( $id ) ); ?>"><?php esc_html_e( 'Back to the book', 'publileaf' ); ?></a></nav>
		<?php endif; ?>
		<?php if ( $listing ) : ?>
			<p><strong><?php echo esc_html( $sample_of ); ?></strong></p>
		<?php endif; ?>
		<h1 dir="auto"><?php echo esc_html( $listing ? $listing['title'] : $sample_of ); ?></h1>
		<?php
		// Pictures are pages of the book, text comes in sections.
		$pages = isset( reset( $sample )['jpeg'] );
		if ( ! $inline ) {
			reader_settings( $id, $pages );
		}
		?>
		<?php if ( null !== $previous || null !== $next ) : ?>
			<nav aria-label="<?php echo esc_attr( $pages ? __( 'Sample pages', 'publileaf' ) : __( 'Sample sections', 'publileaf' ) ); ?>">
				<?php if ( null !== $previous ) : ?>
					<a rel="prev" href="<?php echo esc_url( inline_reader_url( $id, $previous ) ); ?>"><?php echo esc_html( $pages ? __( 'Previous page', 'publileaf' ) : __( 'Previous section', 'publileaf' ) ); ?></a>
				<?php endif; ?>
				<?php if ( null !== $next ) : ?>
					<a rel="next" href="<?php echo esc_url( inline_reader_url( $id, $next ) ); ?>"><?php echo esc_html( $pages ? __( 'Next page', 'publileaf' ) : __( 'Next section', 'publileaf' ) ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
		<?php foreach ( $sample as $page => $unit ) : ?>
			<section id="publileaf-section-<?php echo (int) $page; ?>" data-position="<?php echo (int) $page; ?>">
				<?php $name = Import\section_name( $unit, (int) $page ); ?>
				<h2<?php echo Import\has_book_name( $unit ) ? $lang : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?> dir="auto"><?php echo esc_html( $name ); ?></h2>
				<?php if ( isset( $unit['jpeg'] ) ) : ?>
					<?php $jpeg = $unit['image'] ?? sample_jpeg( $unit ); ?>
					<?php if ( $jpeg ) : ?>
						<?php $own_alt = ! in_array( $unit['page_type'] ?? null, array( 'cbz', 'pdf' ), true ) && '' !== ( $unit['alt'] ?? '' ); ?>
						<img<?php echo $own_alt ? $lang : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?> src="<?php echo esc_url( add_query_arg( 'rev', $revision, reader_url( $id, (int) $page ) ) ); ?>" alt="<?php echo esc_attr( Import\sample_image_alt( $unit, (int) $page ) ); ?>" dir="auto" width="<?php echo (int) $jpeg['width']; ?>" height="<?php echo (int) $jpeg['height']; ?>">
					<?php endif; ?>
				<?php else : ?>
					<p class="publileaf-mark"><?php echo esc_html( $sample_of ); ?></p>
					<div<?php echo $lang; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?> dir="auto"><?php echo without_repeated_heading( Import\sample_text_markup( $unit, figure_tag( $id, (int) $page, $revision ) ), $name ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Cleaned there. ?></div>
				<?php endif; ?>
			</section>
		<?php endforeach; ?>
		<?php if ( ! $inline ) : ?>
			<div class="publileaf-end">
				<p><?php esc_html_e( 'End of the reading sample', 'publileaf' ); ?></p>
				<?php if ( $listing ) : ?>
					<p><a id="publileaf-to-book" href="<?php echo esc_url( book_page_url( $id ) ); ?>"><?php esc_html_e( 'Go to the book', 'publileaf' ); ?></a></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</main>
	<?php
	if ( ! $inline ) {
		reader_script();
	}
	?>
</body>
</html>
	<?php
	if ( $switched_locale ) {
		restore_previous_locale();
	}
	exit;
}

/**
 * Cleaned sample text without a first heading that only repeats the name of the section.
 *
 * @param string $markup Cleaned markup of a section.
 * @param string $name   Name shown above it.
 */
function without_repeated_heading( string $markup, string $name ): string {
	if ( ! preg_match( '/\A\s*<h([1-6])(?:\s[^<>]*)?>([^<]*)<\/h\1>/', $markup, $found ) ) {
		return $markup;
	}
	$plain = static fn( string $text ): string => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	return $plain( $found[2] ) === $plain( $name ) ? substr( $markup, strlen( $found[0] ) ) : $markup;
}
