<?php
/**
 * Guided first setup: what is ready, what is missing and what to do about it.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register;
use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Commerce;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

const SETUP_HINT_OPTION = 'publileaf_setup_hint_hidden';

/**
 * Address of the setup screen.
 */
function setup_url(): string {
	return add_query_arg( 'page', 'publileaf-hosting', admin_url( 'admin.php' ) );
}

/**
 * The capability for the setup. Its steps name server paths and accounts and change wp-config.php,
 * so on a network they are for network administrators only.
 */
function setup_capability(): string {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

/**
 * Whether the current user may open the setup.
 */
function can_run_setup(): bool {
	return current_user_can( setup_capability() );
}

/**
 * Explain a storage status in plain words.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 */
function storage_explanation( string $status ): string {
	return match ( $status ) {
		'ready'       => __( 'Your original book files are stored privately.', 'publileaf' ),
		'missing'     => __( 'There is no private folder yet. PubliLeaf needs one to keep your original book files.', 'publileaf' ),
		'invalid'     => Storage\uses_stored_folder() ? __( 'The private folder that PubliLeaf created was not found. If your books are in it, have it restored before you set up a new one.', 'publileaf' ) : __( 'The folder named in wp-config.php was not found, is not a full path or is only a link to another folder.', 'publileaf' ),
		'overlap'     => __( 'The folder is inside the website, so visitors might be able to open your files. Choose a folder outside it.', 'publileaf' ),
		'permissions' => __( 'The folder is not protected correctly. WordPress must be able to write to it, and nobody else may read it.', 'publileaf' ),
		'foreign'     => __( 'The private folder belongs to another website, or to this one under an earlier address. Until you decide, PubliLeaf changes and deletes nothing in it. Downloads and reading samples keep working.', 'publileaf' ),
		default       => __( 'The folder is set up. One check remains that only you can make: no web address may open it.', 'publileaf' ),
	};
}

/**
 * The name the instructions give the private folder. It differs for each installation,
 * because two installations on one server must never share a folder.
 */
function private_folder_name(): string {
	return 'publileaf-private-' . substr( hash( 'sha256', untrailingslashit( wp_normalize_path( ABSPATH ) ) ), 0, 8 );
}

/**
 * Whether PubliLeaf has a folder to itself.
 *
 * @param string $folder Full path of an existing folder.
 */
function is_dedicated_folder( string $folder ): bool {
	$folder = untrailingslashit( wp_normalize_path( $folder ) );
	if ( private_folder_name() === basename( $folder ) ) {
		return true;
	}
	$permissions = fileperms( $folder );
	$entries     = is_readable( $folder ) ? scandir( $folder ) : false;
	// Folders directly under the root belong to the system, and sticky ones such as /tmp to everybody.
	if ( substr_count( $folder, '/' ) < 2 || false === $permissions || ( $permissions & 01000 ) || false === $entries ) {
		return false;
	}
	$entries = array_diff( $entries, array( '.', '..' ) );
	// An empty folder must belong to WordPress already, or the command could take over a system folder.
	if ( ! $entries ) {
		return function_exists( 'posix_geteuid' ) && fileowner( $folder ) === posix_geteuid();
	}
	foreach ( $entries as $entry ) {
		// Book folders, upload locks, the note of the owner and the leftovers of an interrupted request.
		if ( ! preg_match( '/\A(site-\d+-book-\d+|site-\d+-user-\d+\.lock|publication-[A-Za-z0-9]+|publileaf-probe-[a-f0-9]+(\.txt)?|publileaf-owner\.json|publileaf-check\.lock|owner-[A-Za-z0-9]+)\z/', $entry ) ) {
			return false;
		}
	}
	return true;
}

/**
 * The configured folder, if the instructions can keep using it.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 */
function kept_folder( string $status ): ?string {
	if ( ! in_array( $status, array( 'permissions', 'http_unverified' ), true ) || '' === Storage\configured_folder() ) {
		return null;
	}
	$folder = realpath( Storage\configured_folder() );
	// The permissions command changes the owner, so it must never name a folder that something else uses.
	if ( false === $folder || ( 'permissions' === $status && ! is_dedicated_folder( $folder ) ) ) {
		return null;
	}
	return $folder;
}

/**
 * Whether a folder looks like the start of a website.
 *
 * @param string $folder Full path.
 */
function has_start_page( string $folder ): bool {
	foreach ( array( 'index.php', 'index.html', 'index.htm' ) as $page ) {
		// The server may forbid looking there. The folder names then have to do.
		if ( @is_file( trailingslashit( $folder ) . $page ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return true;
		}
	}
	return false;
}

/**
 * An example for a new private folder that no website on this server is likely to serve.
 *
 * Further domains often live in subfolders of another site, so the folder next to this
 * site's web root can be inside the web root of another one.
 *
 * @param string $web_root Full path of this site's web root.
 */
function example_folder( string $web_root ): string {
	$web_root = untrailingslashit( wp_normalize_path( $web_root ) );
	$parts    = explode( '/', $web_root );
	$parent   = dirname( $web_root );
	$names    = array( 'public_html', 'private_html', 'htdocs', 'httpdocs', 'httpsdocs', 'www', 'wwwroot', 'html', 'public', 'webroot', 'web', 'docroot' );
	foreach ( $parts as $depth => $part ) {
		// Hosting panels keep one folder per customer below /var/www, which is not served as a whole then.
		$panel = '/var/www' === implode( '/', array_slice( $parts, 0, $depth + 1 ) )
			&& in_array( $parts[ $depth + 1 ] ?? '', array( 'vhosts', 'clients' ), true );
		if ( ! $panel && in_array( strtolower( $part ), $names, true ) ) {
			$parent = implode( '/', array_slice( $parts, 0, $depth ) );
			break;
		}
	}
	// Tools that keep every release in a folder of its own delete the old ones with all that is in them.
	if ( preg_match( '#\A(.*?)/releases/#', $parent . '/', $found ) ) {
		$parent = $found[1];
	}
	// Climb above every folder on the way up that looks like a website.
	$folder = $parent;
	$above  = dirname( $folder );
	while ( '' !== $folder && $above !== $folder ) {
		if ( has_start_page( $folder ) ) {
			$parent = $above;
		}
		$folder = $above;
		$above  = dirname( $folder );
	}
	// The root or a system folder of a server of one's own: use the place the installation guide names.
	if ( in_array( $parent, array( '', '/', '/usr', '/var', '/var/www', '/srv', '/srv/www', '/srv/http' ), true ) ) {
		$parent = '/var/lib';
	}
	return trailingslashit( $parent ) . private_folder_name();
}

/**
 * The folder shown in the instructions: the configured one if it is usable, otherwise an example.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 */
function setup_folder( string $status ): string {
	$kept = kept_folder( $status );
	if ( null !== $kept ) {
		return $kept;
	}

	// Only an example. The server owner decides where the folder goes.
	$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
	$web_root      = '' !== $document_root ? realpath( $document_root ) : false;
	$wordpress     = realpath( ABSPATH );
	if ( false === $web_root || ( false !== $wordpress && str_starts_with( Storage\normalized_directory( $web_root ), Storage\normalized_directory( $wordpress ) ) ) ) {
		$web_root = false !== $wordpress ? $wordpress : ABSPATH;
	}
	$example = example_folder( $web_root );
	// The folder in use belongs to someone else, so it is not the one to suggest.
	return 'foreign' === $status && realpath( $example ) === Storage\confirmed_folder() ? $example . '-copy' : $example;
}

/**
 * The account that runs PHP, so that the example command gives the folder to the right owner.
 *
 * @return array{0:string,1:string} User and group name.
 */
function php_account(): array {
	if ( function_exists( 'posix_geteuid' ) && function_exists( 'posix_getegid' ) && function_exists( 'posix_getpwuid' ) && function_exists( 'posix_getgrgid' ) ) {
		$user  = posix_getpwuid( posix_geteuid() );
		$group = posix_getgrgid( posix_getegid() );
		if ( $user && $group ) {
			return array( $user['name'], $group['name'] );
		}
	}
	return array( 'www-data', 'www-data' );
}

/**
 * How a person checks the folder from the web.
 */
function own_check_text(): string {
	return __( 'Check that no web address opens the folder: put harmless test files into it, named like your books, for example test.epub and test.jpg, and try to open them in a browser while signed out. Also check that no other website or redirect points to the folder. Then delete the test files.', 'publileaf' );
}

/**
 * The steps that lead from the current storage status to a usable private folder.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 * @return array<int,array{0:string,1:string,2:bool}> Instruction, text to copy and whether the step is done.
 */
function storage_steps( string $status ): array {
	$folder               = setup_folder( $status );
	list( $user, $group ) = php_account();
	$argument             = preg_match( '/\A[A-Za-z0-9_.\/-]+\z/', $folder ) ? $folder : "'" . str_replace( "'", "'\\''", $folder ) . "'";
	$value                = addcslashes( $folder, "'\\" );
	$configured           = null !== kept_folder( $status );

	$steps = array(
		array(
			__( 'Create a folder for this WordPress installation alone. It must not lie inside any website on this server, and nothing else may use it, so never a shared one such as /tmp. Only the account that runs WordPress may read and write it (permissions 0700). On a server with a command line:', 'publileaf' ),
			sprintf( 'sudo install -d -m 0700 -o %s -g %s %s', $user, $group, $argument ),
			'http_unverified' === $status,
		),
		array(
			__( 'Open wp-config.php and add this line above the line that loads wp-settings.php. If the line is already there, replace it.', 'publileaf' ),
			"define( 'PUBLILEAF_PRIVATE_DIR', '" . $value . "' );",
			$configured,
		),
		array(
			own_check_text(),
			'',
			false,
		),
		array(
			__( 'Only if none of the test files could be opened, add this second line. If it is already there, replace it:', 'publileaf' ),
			"define( 'PUBLILEAF_VERIFIED_DIR', '" . $value . "' );",
			false,
		),
		array(
			__( 'Then open PubliLeaf → Setup in WordPress and choose “Check again”.', 'publileaf' ),
			'',
			false,
		),
	);
	// The folder that PubliLeaf made needs no lines in wp-config.php, only its permissions back.
	return $configured && Storage\uses_stored_folder() ? array( $steps[0], $steps[4] ) : $steps;
}

/**
 * Why the steps do not use the folder named in wp-config.php, or an empty string.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 */
function folder_warning( string $status ): string {
	if ( 'permissions' !== $status || null !== kept_folder( $status ) ) {
		return '';
	}
	return is_readable( Storage\configured_folder() )
		? __( 'Other things may be using this folder, so choose a new one for PubliLeaf.', 'publileaf' )
		: __( 'WordPress cannot look into this folder. If your books are already in it, give it back to the account that runs WordPress. Otherwise choose a new folder.', 'publileaf' );
}

/**
 * The same steps as plain text, for someone who has to pass the work on.
 *
 * @param array<int,array{0:string,1:string,2:bool}> $steps   Steps from storage_steps().
 * @param string                                     $warning Sentence from folder_warning().
 */
function setup_request_text( array $steps, string $warning = '' ): string {
	$lines = array(
		__( 'Private storage for the WordPress plugin PubliLeaf has to be set up on this website. These are the steps:', 'publileaf' ),
		home_url( '/' ),
		'',
	);
	if ( '' !== $warning && defined( 'PUBLILEAF_PRIVATE_DIR' ) ) {
		// The copied text stands alone, so it has to name the folder it warns about.
		/* translators: %s: Folder path. */
		array_push( $lines, sprintf( __( 'Folder named in wp-config.php now: %s', 'publileaf' ), PUBLILEAF_PRIVATE_DIR ), $warning, '' );
	}
	foreach ( $steps as $position => list( $instruction, $code ) ) {
		$lines[] = ( $position + 1 ) . '. ' . $instruction;
		if ( '' !== $code ) {
			$lines[] = '   ' . $code;
		}
	}
	return implode( "\n", $lines );
}

/**
 * PHP features that books need and this server does not have.
 *
 * @return string[]
 */
function missing_php_features(): array {
	$missing = array();
	if ( ! class_exists( 'ZipArchive' ) ) {
		$missing[] = 'ZIP';
	}
	if ( ! class_exists( 'DOMDocument' ) ) {
		$missing[] = 'DOM';
	}
	if ( ! function_exists( 'imagettftext' ) ) {
		$missing[] = 'GD (FreeType)';
	}
	return $missing;
}

/**
 * Check the shop settings that selling a book depends on.
 *
 * @return array{0:string,1:string} Check state and explanation.
 */
function store_check(): array {
	if ( ! Commerce\available() ) {
		return array( 'optional', __( 'Only needed if you want to sell books. It works with WooCommerce.', 'publileaf' ) );
	}
	$problems = array();
	if ( 'force' !== get_option( 'woocommerce_file_download_method', 'force' ) ) {
		$problems[] = __( 'Choose “Force downloads” as the file download method.', 'publileaf' );
	}
	$folder = Storage\verified_directory();
	if ( null !== $folder ) {
		$register = wc_get_container()->get( Register::class );
		if ( Register::MODE_ENABLED !== $register->get_mode() || ! $register->is_valid_path( trailingslashit( $folder ) . 'book.epub' ) ) {
			/* translators: %s: A folder path. */
			$problems[] = sprintf( __( 'Turn on approved download directories and add your private folder: %s', 'publileaf' ), $folder );
		}
	}
	if ( $problems ) {
		return array( 'attention', implode( ' ', $problems ) );
	}
	if ( null === $folder ) {
		return array( 'unchecked', __( 'Set up the private storage first.', 'publileaf' ) );
	}
	return array( 'ready', __( 'WooCommerce is set up for book downloads. Make a test purchase before your first real sale.', 'publileaf' ) );
}

/**
 * Print one result with its state in words.
 *
 * @param string $check Stable name of the check.
 * @param string $state One of ready, attention, optional and unchecked.
 * @param string $text  Explanation.
 */
function render_setup_result( string $check, string $state, string $text ): void {
	list( $label, $class ) = match ( $state ) {
		'ready'     => array( __( 'Ready', 'publileaf' ), 'notice-success' ),
		'attention' => array( __( 'Needs attention', 'publileaf' ), 'notice-warning' ),
		'optional'  => array( __( 'Optional', 'publileaf' ), 'notice-info' ),
		default     => array( __( 'Not checked', 'publileaf' ), 'notice-info' ),
	};
	printf(
		'<div class="notice %s inline" data-publileaf-check="%s" data-state="%s"><p><strong>%s</strong><br>%s</p></div>',
		esc_attr( $class ),
		esc_attr( $check ),
		esc_attr( $state ),
		esc_html( $label ),
		esc_html( $text )
	);
}

/**
 * Try the folder from the website and keep the finding.
 *
 * @return string State of the check, 'unproven' if only its own test file could not be read, or an
 *                empty string if the folder could not be tried.
 */
function run_probe(): string {
	$directory = Storage\checkable_directory();
	if ( null === $directory ) {
		return '';
	}
	$result = Storage\probe( $directory );
	Storage\record_probe( $directory, $result );
	// The first check without a finding is what the owner confirmed in wp-config.php.
	if ( 'ready' === Storage\configured_directory_status() && ! get_option( Storage\CONFIRMED_OPTION ) ) {
		update_option( Storage\CONFIRMED_OPTION, Storage\check_key( $directory ), false );
	}
	return empty( $result['unproven'] ) ? $result['state'] : 'unproven';
}

/**
 * Say what the check could tell when it did not open the folder.
 *
 * @param string $state Result of run_probe().
 */
function render_probe_note( string $state ): void {
	if ( '' === $state ) {
		return;
	}
	$text = match ( $state ) {
		'not_found' => __( 'PubliLeaf could not open a test file from this folder through the addresses of this website. It cannot try other domains, aliases or redirects on the server.', 'publileaf' ),
		'unproven'  => __( 'PubliLeaf could not read its own test file in your uploads folder through this website, so only your own check counts here.', 'publileaf' ),
		default     => __( 'PubliLeaf could not try all addresses of this website, so only your own check counts here.', 'publileaf' ),
	};
	echo '<p class="description" data-publileaf-check="web" data-state="' . esc_attr( $state ) . '">' . esc_html( $text ) . '</p>';
}

/**
 * Say at an upload that the folder could not be checked from the web at this place. Uploads stay open.
 *
 * @param string $css Classes of the box.
 */
function render_unchecked_note( string $css ): void {
	$directory = Storage\verified_directory();
	if ( null === $directory || 'unknown' !== Storage\place_result( $directory ) ) {
		return;
	}
	echo '<div class="' . esc_attr( $css ) . '" data-publileaf-hint="unchecked">';
	if ( can_run_setup() ) {
		echo '<p>' . esc_html__( 'PubliLeaf could not check whether your private folder can be opened on the web. Uploading works, but please check the folder yourself.', 'publileaf' ) . ' ';
		echo '<a href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Open the setup', 'publileaf' ) . '</a></p>';
	} else {
		echo '<p>' . esc_html__( 'PubliLeaf could not check whether book files stay private on this website. Uploading works. Please tell the person who manages this website.', 'publileaf' ) . '</p>';
	}
	echo '</div>';
}

/**
 * After a check without a result, whoever manages the website can say that they checked.
 */
function render_place_confirmation(): void {
	$directory = Storage\verified_directory();
	if ( null === $directory || 'unknown' !== Storage\place_result( $directory ) ) {
		return;
	}
	?>
	<p><?php esc_html_e( 'Check that no web address opens the private folder, and wait until the address of this website leads to this server. Only then choose “I have checked it”.', 'publileaf' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_confirm_storage">
		<?php wp_nonce_field( 'publileaf_confirm_storage' ); ?>
		<p><button type="submit" class="button"><?php esc_html_e( 'I have checked it', 'publileaf' ); ?></button></p>
	</form>
	<?php
}

/**
 * The setup screen's part for a folder that the website shows.
 *
 * @param string $state Result of run_probe().
 */
function render_exposed_folder( string $state ): void {
	$directory = (string) Storage\checkable_directory();
	render_setup_result( 'storage', 'attention', exposed_message( (string) Storage\exposed_url( $directory ) ) );
	?>
	<?php if ( 'unknown' === $state ) : ?>
		<p data-publileaf-check="web" data-state="unknown"><?php esc_html_e( 'The last check could not try all addresses of this website, so this warning stays.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<p><?php esc_html_e( 'Move the folder to a place that no website on this server serves, or ask the person who manages this website to do it. Put the new path into both PubliLeaf lines of wp-config.php, or add the lines if they are missing, then choose “Check again”. Until then PubliLeaf accepts no new book files.', 'publileaf' ); ?></p>
	<?php if ( Commerce\available() ) : ?>
		<p><?php esc_html_e( 'If you sell books, also approve the new folder in WooCommerce and then choose “Repair the downloads” on this screen. Until then those books cannot be bought.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<p><a class="button button-primary" href="<?php echo esc_url( setup_url() ); ?>"><?php esc_html_e( 'Check again', 'publileaf' ); ?></a></p>
	<?php if ( 'unproven' === $state ) : ?>
		<p data-publileaf-check="web" data-state="unproven"><?php esc_html_e( 'This time no address opened the folder. PubliLeaf cannot take the warning back by itself, because it also cannot read its own test file in your uploads folder. The server may protect the uploads, a firewall may refuse the server’s requests to itself, or the address of this website may still lead to another server.', 'publileaf' ); ?></p>
		<p><?php esc_html_e( 'Wait until the address of this website leads to this server. Then copy one book file into the private folder as test.jpg, test.pdf, test.epub, test.cbz, test.json and test (without an ending), with the same owner and permissions as the book files. Open each on another device, under the address in the warning above. If one of them appears or downloads, the folder is still open. Remove the copies afterwards, or ask your hosting provider to check. Only then choose “I have checked it”.', 'publileaf' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="publileaf_confirm_storage">
			<input type="hidden" name="publileaf_release" value="1">
			<?php wp_nonce_field( 'publileaf_confirm_storage' ); ?>
			<p><button type="submit" class="button"><?php esc_html_e( 'I have checked it', 'publileaf' ); ?></button></p>
		</form>
	<?php endif; ?>
	<?php
}

/**
 * The warning for a folder that the website shows.
 *
 * @param string $url Address of the folder.
 */
function exposed_message( string $url ): string {
	/* translators: %s: A web address. */
	return sprintf( __( 'Warning: files in your private folder can be opened on the web, at addresses that start with %s. Anyone could download your books.', 'publileaf' ), $url );
}

/**
 * Warn on PubliLeaf screens. No requests are made here, the setup screen does that.
 */
function render_storage_warning(): void {
	$screen = get_current_screen();
	if ( ! $screen || ! str_contains( $screen->id, 'publileaf' ) || str_ends_with( $screen->id, 'publileaf-hosting' ) || ! can_run_setup() ) {
		return;
	}
	$directory = Storage\checkable_directory();
	if ( null === $directory ) {
		return;
	}
	$note = Storage\place_note( $directory );
	if ( 'unknown' === ( $note['state'] ?? '' ) || ! empty( $note['retry'] ) ) {
		echo '<div class="notice notice-warning" role="alert"><p>' . esc_html__( 'The storage check could not reach this website. PubliLeaf will try again. Please check the setup if this message persists.', 'publileaf' ) . ' <a href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Open the setup', 'publileaf' ) . '</a></p></div>';
	}
	$key = Storage\check_key( $directory );
	$url = Storage\exposed_url( $directory );
	if ( null !== $url ) {
		echo '<div class="notice notice-error" role="alert" data-publileaf-hint="exposed"><p>' . esc_html( exposed_message( $url ) ) . ' ';
		echo esc_html__( 'PubliLeaf accepts no new book files until the folder has been moved.', 'publileaf' ) . ' ';
		echo '<a href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Check again', 'publileaf' ) . '</a></p></div>';
		return;
	}
	$status = Storage\configured_directory_status();
	if ( 'foreign' === $status ) {
		echo '<div class="notice notice-error" role="alert" data-publileaf-hint="foreign"><p>' . esc_html( storage_explanation( $status ) ) . ' ';
		echo '<a href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Decide in the setup', 'publileaf' ) . '</a></p></div>';
		return;
	}
	if ( 'ready' !== $status ) {
		return;
	}
	if ( 'unconfirmed' === Storage\owner_state( $directory ) ) {
		echo '<div class="notice notice-warning" data-publileaf-hint="unconfirmed"><p>' . esc_html__( 'PubliLeaf removes no book files until you have confirmed that no other website uses the private folder.', 'publileaf' ) . ' ';
		echo '<a href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Decide in the setup', 'publileaf' ) . '</a></p></div>';
	}
	$confirmed = get_option( Storage\CONFIRMED_OPTION );
	if ( ! $confirmed ) {
		update_option( Storage\CONFIRMED_OPTION, $key, false );
		return;
	}
	if ( $confirmed === $key ) {
		return;
	}
	?>
	<div class="notice notice-warning" data-publileaf-hint="changed">
		<p><?php esc_html_e( 'The private folder or the website address has changed since the folder was checked. Check again that no web address opens it.', 'publileaf' ); ?></p>
		<p><a href="<?php echo esc_url( setup_url() ); ?>"><?php esc_html_e( 'See whether the server and the shop are ready', 'publileaf' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="publileaf_confirm_storage">
			<?php wp_nonce_field( 'publileaf_confirm_storage' ); ?>
			<p><button type="submit" class="button"><?php esc_html_e( 'I have checked it', 'publileaf' ); ?></button></p>
		</form>
	</div>
	<?php
}

/**
 * Remember that the folder was checked for its present place and website address.
 */
function confirm_storage(): never {
	if ( ! can_run_setup() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_confirm_storage' );
	$directory = Storage\checkable_directory();
	$release   = '1' === \PubliLeaf\request_string( INPUT_POST, 'publileaf_release', 'sanitize_text_field' );
	if ( null !== $directory && $release ) {
		release_storage( $directory );
	} elseif ( null !== $directory ) {
		// The person's word settles a check without a result, not one that finds the folder open
		// now. After it, uploads no longer try the folder again, so it is tried here.
		run_probe();
		if ( null === Storage\exposed_url( $directory ) ) {
			update_option( Storage\CONFIRMED_OPTION, Storage\check_key( $directory ), false );
			if ( 'unknown' === Storage\place_result( $directory ) ) {
				Storage\note_place( $directory, 'confirmed' );
			}
		}
	}
	$warned = null !== $directory && null !== Storage\exposed_url( $directory );
	wp_safe_redirect( $release || $warned ? setup_url() : library_url(), 303 );
	exit;
}

/**
 * Take back a warning that the check can no longer decide: made anew, it finds no address that opens
 * the folder and only misses its own test file among the uploads. The person says that they looked.
 *
 * @param string $directory Full path of the folder.
 */
function release_storage( string $directory ): void {
	$known = Storage\exposed_url( $directory );
	if ( null === $known || 'unproven' !== run_probe() ) {
		return;
	}
	// Another request may have found something while this check ran.
	Storage\forget_notes();
	if ( Storage\exposed_url( $directory ) !== $known ) {
		return;
	}
	delete_site_option( Storage\EXPOSED_OPTION );
	update_option( Storage\CONFIRMED_OPTION, Storage\check_key( $directory ), false );
	Storage\note_place( $directory, 'confirmed' );
}

/**
 * Make the folder this website's own, after someone said that nothing else uses it.
 */
function take_over_storage(): never {
	if ( ! can_run_setup() ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_claim_storage' );
	$directory = Storage\verified_directory();
	if ( null !== $directory && '1' === \PubliLeaf\request_string( INPUT_POST, 'storage_mine', 'sanitize_text_field' ) ) {
		Storage\write_owner( $directory, true );
	}
	wp_safe_redirect( setup_url(), 303 );
	exit;
}

/**
 * The setup screen's part for a folder that belongs to another installation.
 *
 * @param bool $exposed Whether the warning about an open folder stands above, with its own steps.
 */
function render_foreign_folder( bool $exposed = false ): void {
	$note = Storage\owner_note( (string) Storage\verified_directory() );
	if ( $exposed ) {
		echo '<p>' . esc_html( storage_explanation( 'foreign' ) ) . '</p>';
	} else {
		render_setup_result( 'storage', 'attention', storage_explanation( 'foreign' ) );
	}
	if ( $note ) {
		/* translators: %s: A website address without http. */
		echo '<p>' . esc_html( sprintf( __( 'Address noted in the folder: %s', 'publileaf' ), $note['address'] ) ) . '</p>';
	}
	?>
	<h3><?php esc_html_e( 'This website has moved', 'publileaf' ); ?></h3>
	<p><?php esc_html_e( 'Choose this after a new address, a new server or a new database, if no other website uses the folder.', 'publileaf' ); ?></p>
	<?php
	render_take_over_form();
	if ( $exposed ) {
		return;
	}
	?>
	<h3><?php esc_html_e( 'This website is a copy', 'publileaf' ); ?></h3>
	<p><?php esc_html_e( 'Give the copy a folder of its own, so that nothing done here can remove a file of the original. If the copy is to keep the books, copy everything in the old folder into the new one and then confirm above that no other website uses it.', 'publileaf' ); ?></p>
	<?php if ( Commerce\available() ) : ?>
		<p><?php esc_html_e( 'If you sell books, also approve the new folder in WooCommerce and then choose “Repair the downloads” on this screen. Until then those books cannot be bought.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<?php
	render_storage_steps( 'foreign' );
}

/**
 * The setup screen's part for books that nobody has noted the folder for.
 */
function render_unconfirmed_folder(): void {
	?>
	<h3><?php esc_html_e( 'Is the folder used by this website alone?', 'publileaf' ); ?></h3>
	<p><?php esc_html_e( 'The folder held books before PubliLeaf began to note which website it belongs to. A copy of this website, for example for testing, may use the same folder. Until you confirm, PubliLeaf removes no book files. If this website is such a copy, do not confirm, but give it a folder of its own.', 'publileaf' ); ?></p>
	<?php
	render_take_over_form();
}

/**
 * The statement that makes the folder this website's own.
 */
function render_take_over_form(): void {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_claim_storage">
		<?php wp_nonce_field( 'publileaf_claim_storage' ); ?>
		<p><?php esc_html_e( 'A copy of this website with an older version of PubliLeaf ignores which website the folder belongs to and can delete the original files. Give every copy a folder of its own.', 'publileaf' ); ?></p>
		<p><label><input type="checkbox" name="storage_mine" value="1" required> <?php esc_html_e( 'No other website uses this folder.', 'publileaf' ); ?></label></p>
		<p><button type="submit" class="button"><?php esc_html_e( 'Use the folder for this website', 'publileaf' ); ?></button></p>
	</form>
	<?php
}

/**
 * Print the storage instructions.
 *
 * @param string $status Status code from Storage\configured_directory_status().
 */
function render_storage_steps( string $status ): void {
	$steps = storage_steps( $status );
	?>
	<p><?php esc_html_e( 'These steps need access to your server.', 'publileaf' ); ?></p>
	<ol>
		<?php foreach ( $steps as list( $instruction, $code, $done ) ) : ?>
			<li>
				<?php echo esc_html( $instruction ); ?>
				<?php if ( $done ) : ?>
					<strong><?php esc_html_e( 'Done.', 'publileaf' ); ?></strong>
				<?php elseif ( '' !== $code ) : ?>
					<p><code style="user-select: all; word-break: break-all;"><?php echo esc_html( $code ); ?></code></p>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
	<?php if ( null === kept_folder( $status ) ) : ?>
		<p class="description"><?php esc_html_e( 'The folder path is only an example. Your hosting provider may require another place.', 'publileaf' ); ?></p>
	<?php endif; ?>
	<p><a class="button button-primary" href="<?php echo esc_url( setup_url() ); ?>"><?php esc_html_e( 'Check again', 'publileaf' ); ?></a></p>
	<h3><label for="publileaf-setup-request"><?php esc_html_e( 'No access to your server?', 'publileaf' ); ?></label></h3>
	<p id="publileaf-setup-request-help"><?php esc_html_e( 'Copy this text and send it to your hosting provider or to the person who manages your website.', 'publileaf' ); ?></p>
	<textarea id="publileaf-setup-request" class="large-text code" rows="14" readonly aria-describedby="publileaf-setup-request-help"><?php echo esc_textarea( setup_request_text( $steps, folder_warning( $status ) ) ); ?></textarea>
	<?php
}

/**
 * The setup screen.
 */
function render_setup(): void {
	if ( ! can_run_setup() ) {
		deny_access();
	}

	// Runs on every visit without a nonce, so that a finding shows without anyone pressing a button.
	// It needs the setup capability, asks only this website for its own test file and records what it saw.
	$checked = run_probe();
	$status  = Storage\configured_directory_status();
	$ready   = 'ready' === $status;
	$missing = missing_php_features();
	$limit   = min( Import\Book_Archive::MAX_ARCHIVE_BYTES, wp_max_upload_size() );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Setup', 'publileaf' ); ?></h1>
		<p><?php esc_html_e( 'Here you see whether this website is ready for your books, and what to do if it is not.', 'publileaf' ); ?></p>
		<?php if ( $ready && ! $missing ) : ?>
			<p><a class="button button-primary" href="<?php echo esc_url( wizard_url( 0, 'upload' ) ); ?>"><?php esc_html_e( 'Add a book', 'publileaf' ); ?></a></p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Private storage', 'publileaf' ); ?></h2>
		<?php
		$verified = Storage\verified_directory();
		$owner    = null === $verified ? '' : Storage\owner_state( $verified );
		if ( 'exposed' === $status ) {
			render_exposed_folder( $checked );
			// A copy that followed the advice to move the folder would take it from the original.
			if ( 'unconfirmed' === $owner || 'foreign' === $owner ) {
				echo '<p><strong>' . esc_html__( 'If this website is a copy of another one, do not move the folder, because the original uses it. Give the copy a folder of its own.', 'publileaf' ) . '</strong></p>';
			}
			// Deleting a book asks for the confirmation also while the web shows the folder.
			if ( 'unconfirmed' === $owner ) {
				render_unconfirmed_folder();
			} elseif ( 'foreign' === $owner ) {
				render_foreign_folder( true );
			}
		} elseif ( 'foreign' === $status ) {
			render_foreign_folder();
			render_probe_note( $checked );
		} else {
			$explanation = trim( storage_explanation( $status ) . ' ' . folder_warning( $status ) );
			render_setup_result( 'storage', $ready ? 'ready' : 'attention', $explanation );
			render_probe_note( $checked );
			if ( $ready ) {
				render_place_confirmation();
			}
			if ( 'http_unverified' === $status && Storage\uses_stored_folder() ) {
				render_confirm_folder( $checked );
			} elseif ( ! $ready ) {
				if ( can_create_folder( $status ) ) {
					render_create_folder();
				}
				render_storage_steps( $status );
			} elseif ( 'unconfirmed' === $owner ) {
				render_unconfirmed_folder();
			}
		}
		render_disk_space();
		?>

		<h2><?php esc_html_e( 'Server requirements', 'publileaf' ); ?></h2>
		<?php
		if ( $missing ) {
			/* translators: %s: Names of PHP extensions. */
			$text = sprintf( __( 'Missing in PHP: %s. Ask your hosting provider to turn this on.', 'publileaf' ), implode( ', ', $missing ) );
		} else {
			/* translators: %s: A file size. */
			$text = sprintf( __( 'PHP has what PubliLeaf needs. The largest book file you can upload is %s.', 'publileaf' ), size_format( $limit ) );
			if ( $limit < Import\Book_Archive::MAX_ARCHIVE_BYTES ) {
				/* translators: %s: A file size. */
				$text .= ' ' . sprintf( __( 'Your hosting provider can raise this limit to %s.', 'publileaf' ), size_format( Import\Book_Archive::MAX_ARCHIVE_BYTES ) );
			}
		}
		render_setup_result( 'server', $missing ? 'attention' : 'ready', $text );
		?>

		<h2><?php esc_html_e( 'PDF books', 'publileaf' ); ?></h2>
		<?php
		if ( Import\Pdf_Process::available() ) {
			render_setup_result( 'pdf', 'ready', __( 'You can upload PDF files, and reading samples are made automatically.', 'publileaf' ) );
		} else {
			render_setup_result( 'pdf', 'optional', __( 'PDF books work: the pages are prepared in the browser of the person uploading. With the programs Poppler and Bubblewrap and the setting PUBLILEAF_PDF_TOOLS_DIR the server does this itself.', 'publileaf' ) );
		}
		?>

		<h2><?php esc_html_e( 'Signing in', 'publileaf' ); ?></h2>
		<?php
		list( $state, $text ) = sign_in_check();
		render_setup_result( 'sign-in', $state, $text );
		?>

		<h2><?php esc_html_e( 'Selling books', 'publileaf' ); ?></h2>
		<?php
		list( $state, $text ) = store_check();
		render_setup_result( 'store', $state, $text );
		render_relink();
		?>
		<p class="description"><?php esc_html_e( 'Payment providers charge their own fees for each sale. PubliLeaf adds none.', 'publileaf' ); ?></p>
		<?php if ( Commerce\available() && 'ready' !== $state ) : ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=products&section=downloadable' ) ); ?>"><?php esc_html_e( 'Open the download settings', 'publileaf' ); ?></a> ·
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=products&section=download_urls' ) ); ?>"><?php esc_html_e( 'Open approved download directories', 'publileaf' ); ?></a></p>
		<?php endif; ?>

		<?php render_support_report(); ?>
	</div>
	<?php
}

/**
 * Why uploads are closed, for someone who can change that.
 */
function blocked_reason(): string {
	return match ( Storage\configured_directory_status() ) {
		'exposed' => __( 'Your private folder can be opened on the web, so PubliLeaf accepts no new book files for now.', 'publileaf' ),
		'foreign' => __( 'The private folder belongs to another website or an earlier address of this one, so PubliLeaf accepts no new book files for now.', 'publileaf' ),
		default   => __( 'Before you can upload books, PubliLeaf needs a private folder for your files.', 'publileaf' ),
	};
}

/**
 * Say why no book can be uploaded and who can change that.
 */
function render_storage_blocked(): void {
	if ( ! can_run_setup() ) {
		echo '<p>' . esc_html__( 'Books cannot be uploaded yet. Please ask the person who manages this website to finish the PubliLeaf setup.', 'publileaf' ) . '</p>';
		return;
	}
	echo '<p>' . esc_html( blocked_reason() ) . '</p>';
	echo '<p><a class="button button-primary" href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Set up now', 'publileaf' ) . '</a></p>';
}

/**
 * Point to the setup from the book list while it is unfinished. Other screens stay free of hints.
 */
function render_setup_hint(): void {
	$screen = get_current_screen();
	if ( ! $screen || 'toplevel_page_publileaf' !== $screen->id || ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		return;
	}
	if ( null !== Storage\verified_directory() ) {
		// Once the storage works, a later failure is news again.
		if ( get_user_option( SETUP_HINT_OPTION ) ) {
			delete_user_option( get_current_user_id(), SETUP_HINT_OPTION );
		}
		return;
	}
	// The hint belongs to the list only, not to a book or a step of the assistant.
	if ( requested_book_id() || '' !== Assistant\requested_step() || get_user_option( SETUP_HINT_OPTION ) ) {
		return;
	}
	?>
	<div class="notice notice-warning" data-publileaf-hint="setup">
		<?php render_storage_blocked(); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="publileaf_hide_setup_hint">
			<?php wp_nonce_field( 'publileaf_hide_setup_hint' ); ?>
			<p><button type="submit" class="button-link"><?php esc_html_e( 'Hide this hint', 'publileaf' ); ?></button></p>
		</form>
	</div>
	<?php
}

/**
 * Remember that the current user does not want to see the hint again.
 */
function hide_setup_hint(): never {
	if ( ! current_user_can( Catalogue\EDIT_BOOKS ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_hide_setup_hint' );
	update_user_option( get_current_user_id(), SETUP_HINT_OPTION, '1' );
	wp_safe_redirect( library_url(), 303 );
	exit;
}

/**
 * Add a way to the setup next to the plugin on the Plugins screen.
 *
 * @param string[] $links Links of this plugin.
 * @return string[]
 */
function plugin_links( array $links ): array {
	if ( can_run_setup() ) {
		array_unshift( $links, '<a href="' . esc_url( setup_url() ) . '">' . esc_html__( 'Setup', 'publileaf' ) . '</a>' );
	}
	return $links;
}
