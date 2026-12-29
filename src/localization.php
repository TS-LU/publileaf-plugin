<?php
/**
 * PubliLeaf language selection when Luxembourgish is unavailable in WordPress.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Localization;

defined( 'ABSPATH' ) || exit;

const LANGUAGE_OPTION = 'publileaf_interface_language';
const LUXEMBOURGISH = 'lb_LU';

/** Shipped translation per language, for regional and formal variants such as de_AT. */
const NEAREST = array(
	'de' => 'de_DE',
	'fr' => 'fr_FR',
	'lb' => LUXEMBOURGISH,
);

function register_translation_hooks(): void {
	add_filter( 'gettext_publileaf', __NAMESPACE__ . '\\translate', 10, 2 );
	add_filter( 'gettext_with_context_publileaf', __NAMESPACE__ . '\\translate', 10, 3 );
	add_filter( 'ngettext_publileaf', __NAMESPACE__ . '\\translate_plural', 10, 4 );
	add_filter( 'ngettext_with_context_publileaf', __NAMESPACE__ . '\\translate_plural', 10, 5 );
	add_filter( 'load_script_translation_file', __NAMESPACE__ . '\\script_translation_file', 10, 3 );
}

/**
 * The shipped translation to use for a locale without one of its own, or an empty string.
 *
 * @param string $locale WordPress locale, such as de_AT or de_DE_formal.
 */
function nearest_translation( string $locale ): string {
	return NEAREST[ strtolower( (string) strtok( $locale, '_-' ) ) ] ?? '';
}

/**
 * Load the translation of the same language where a locale has none of its own.
 *
 * @param mixed  $file   Path to the MO file WordPress looks for.
 * @param string $domain Text domain.
 */
function nearest_translation_file( mixed $file, string $domain ): mixed {
	if ( 'publileaf' !== $domain || ! is_string( $file ) || ! preg_match( '~/publileaf-([A-Za-z0-9_-]+)\.mo\z~', $file, $found )
		|| is_readable( $file ) || is_readable( substr( $file, 0, -3 ) . '.l10n.php' ) ) {
		return $file;
	}
	$nearest = nearest_translation( $found[1] );
	return '' === $nearest ? $file : dirname( __DIR__ ) . "/languages/publileaf-$nearest.mo";
}

function public_language(): string {
	return normalize_language( get_option( LANGUAGE_OPTION ) );
}

/**
 * Write a text in the language another account reads PubliLeaf in.
 *
 * @param int      $user_id Account.
 * @param \Closure $write   Returns the text.
 */
function in_language_of( int $user_id, \Closure $write ): mixed {
	$switched = switch_to_user_locale( $user_id );
	chosen_language( normalize_language( get_user_option( LANGUAGE_OPTION, $user_id ) ) );
	try {
		return $write();
	} finally {
		chosen_language( null );
		if ( $switched ) {
			restore_previous_locale();
		}
	}
}

/**
 * Write a text in a stored language, such as the one a visitor read the website in.
 *
 * @param string   $locale WordPress locale, or lb_LU for the translation PubliLeaf brings along.
 * @param \Closure $write  Returns the text.
 */
function in_locale( string $locale, \Closure $write ): mixed {
	$switched = '' !== $locale && LUXEMBOURGISH !== $locale && switch_to_locale( $locale );
	chosen_language( normalize_language( $locale ) );
	try {
		return $write();
	} finally {
		chosen_language( null );
		if ( $switched ) {
			restore_previous_locale();
		}
	}
}

/**
 * The language set by in_language_of() or in_locale(), or null outside of it. With an argument it is changed.
 *
 * @param string|null ...$change New value.
 */
function chosen_language( ?string ...$change ): ?string {
	static $language = null;
	if ( $change ) {
		$language = $change[0];
	}
	return $language;
}

function interface_language(): string {
	$chosen = chosen_language();
	if ( null !== $chosen ) {
		return $chosen;
	}
	// API requests from the editor carry the same locale preference as WordPress core.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$editor_request = wp_is_json_request() && isset( $_GET['_locale'] ) && 'user' === sanitize_key( wp_unslash( $_GET['_locale'] ) );
	$public_reader  = doing_action( 'admin_post_publileaf_read_sample' ) || doing_action( 'admin_post_nopriv_publileaf_read_sample' );
	if ( ! $public_reader && ( is_admin() || $editor_request ) ) {
		return normalize_language( get_user_option( LANGUAGE_OPTION ) );
	}
	return public_language();
}

function translate( string $translation, string $text, string $context = '' ): string {
	if ( LUXEMBOURGISH !== interface_language() ) {
		return $translation;
	}
	$result = catalog()->translate( $text, $context, 'publileaf', LUXEMBOURGISH );
	return false === $result ? $text : $result;
}

function translate_plural( string $translation, string $single, string $plural, int $number, string $context = '' ): string {
	if ( LUXEMBOURGISH !== interface_language() ) {
		return $translation;
	}
	$result = catalog()->translate_plural( array( $single, $plural ), $number, $context, 'publileaf', LUXEMBOURGISH );
	return false === $result ? ( 1 === $number ? $single : $plural ) : $result;
}

function catalog(): \WP_Translation_Controller {
	static $catalog;
	if ( null === $catalog ) {
		$catalog = new \WP_Translation_Controller();
		$catalog->load_file( dirname( __DIR__ ) . '/languages/publileaf-lb_LU.mo', 'publileaf', LUXEMBOURGISH );
	}
	return $catalog;
}

function script_translation_file( string|false $file, string $handle, string $domain ): string|false {
	if ( 'publileaf' !== $domain || 'publileaf-block-editor' !== $handle ) {
		return $file;
	}
	$locale = LUXEMBOURGISH;
	if ( LUXEMBOURGISH !== interface_language() ) {
		// WordPress asks with false after it found no file for the locale itself.
		$locale = false === $file ? nearest_translation( determine_locale() ) : '';
	}
	return '' === $locale ? $file : dirname( __DIR__ ) . "/languages/publileaf-$locale-" . md5( 'src/Embeds/blocks.js' ) . '.json';
}

function normalize_language( mixed $value ): string {
	return LUXEMBOURGISH === $value ? LUXEMBOURGISH : '';
}

function ui_language_attribute(): string {
	return LUXEMBOURGISH === interface_language() ? ' lang="lb-LU"' : '';
}

function register_site_setting(): void {
	register_setting(
		'general',
		LANGUAGE_OPTION,
		array( 'type' => 'string', 'sanitize_callback' => __NAMESPACE__ . '\\normalize_language', 'default' => '' )
	);
	add_settings_field(
		LANGUAGE_OPTION,
		__( 'Public PubliLeaf language', 'publileaf' ),
		static function (): void {
			language_select( public_language() );
			echo '<p class="description">' . esc_html__( 'Applies to public PubliLeaf listings and readers on this site.', 'publileaf' ) . '</p>';
		},
		'general',
		'default',
		array( 'label_for' => LANGUAGE_OPTION )
	);
}

function profile_field( \WP_User $user ): void {
	?>
	<h2>PubliLeaf</h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( LANGUAGE_OPTION ); ?>"><?php esc_html_e( 'PubliLeaf language', 'publileaf' ); ?></label></th>
			<td>
				<?php language_select( normalize_language( get_user_option( LANGUAGE_OPTION, $user->ID ) ) ); ?>
				<p class="description"><?php esc_html_e( 'Applies to your PubliLeaf screens and blocks on this site.', 'publileaf' ); ?></p>
			</td>
		</tr>
	</table>
	<?php
}

function save_profile_language( int $user_id ): void {
	// WordPress verifies the profile form nonce before firing personal_options_update.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	$value = isset( $_POST[ LANGUAGE_OPTION ] ) && is_string( $_POST[ LANGUAGE_OPTION ] ) ? sanitize_text_field( wp_unslash( $_POST[ LANGUAGE_OPTION ] ) ) : null;
	if ( get_current_user_id() === $user_id && current_user_can( 'edit_user', $user_id ) && is_string( $value ) ) {
		update_user_option( $user_id, LANGUAGE_OPTION, normalize_language( $value ) );
	}
}

function language_select( string $selected ): void {
	?>
	<select id="<?php echo esc_attr( LANGUAGE_OPTION ); ?>" name="<?php echo esc_attr( LANGUAGE_OPTION ); ?>">
		<option value="" <?php selected( '', $selected ); ?>><?php esc_html_e( 'Use WordPress language', 'publileaf' ); ?></option>
		<option value="lb_LU" lang="lb" <?php selected( LUXEMBOURGISH, $selected ); ?>>Lëtzebuergesch</option>
	</select>
	<?php
}
