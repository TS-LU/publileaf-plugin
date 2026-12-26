<?php
/**
 * Operator-only repair of book downloads through WP-CLI.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Point WooCommerce book downloads at this host's private directory.
 *
 * Run it after a restore or a move changed the path of PUBLILEAF_PRIVATE_DIR,
 * once the new directory is verified and approved for downloads in WooCommerce.
 * Each file must match its recorded checksum. Download IDs and purchase
 * permissions stay unchanged.
 *
 * ## OPTIONS
 *
 * [--dry-run]
 * : Report what would change without saving anything.
 *
 * @param array $args    Positional arguments; the command takes none.
 * @param array $options Command options.
 */
function relink_downloads_command( array $args, array $options ): void {
	try {
		$results = relink_downloads( isset( $options['dry-run'] ) );
	} catch ( Import\Epub_Error $error ) {
		$results = array( 0 => $error->getMessage() );
	}

	$failed = array();
	foreach ( $results as $product => $result ) {
		$line = array(
			'product' => $product,
			'result'  => $result,
		);
		\WP_CLI::line( wp_json_encode( $line ) );
		if ( ! in_array( $result, array( 'current', 'outdated', 'relinked' ), true ) ) {
			$failed[ $result ] = $result;
		}
	}

	if ( $failed ) {
		/* translators: %s: Comma-separated machine-readable reason codes. */
		\WP_CLI::error( sprintf( __( 'Download paths could not be relinked (%s).', 'publileaf' ), implode( ', ', $failed ) ) );
	}
}

\WP_CLI::add_command( 'publileaf relink-downloads', __NAMESPACE__ . '\\relink_downloads_command' );

/**
 * Record by hand that a book product may sell its files.
 *
 * The update that keeps private book files private records the products of books that
 * still name a product or are listed. A product that was put on sale in the shop's own
 * editor, for a book that has left the catalogue since, is not among them, and its
 * buyers cannot download. Record such a product after you made sure that the book was
 * sold through it, and compare the format, checksum and date of the files that the
 * command shows with what was sold. approved_in_catalogue says whether PubliLeaf noted
 * the file at an approval of the catalogue entry; a withdrawn book has no such note. A product that changed since the update
 * or since it had been recorded (product_changed) is refused, and so is one that the
 * update did not see (made_after_update). For the products the update saw, changing their
 * author entry afterwards has no effect.
 *
 * ## OPTIONS
 *
 * [<product>]
 * : The ID of the WooCommerce product.
 *
 * [--list]
 * : Show every book product that may not sell, with its orders and what stands in the way.
 *
 * [--dry-run]
 * : Report what would be recorded without saving anything.
 *
 * [--made-after-update]
 * : Also record a product that the update did not see, such as one sold with an earlier
 * version that you went back to. Compare its files with what was sold first.
 *
 * @param array $args    The product ID.
 * @param array $options Command options.
 */
function record_sale_command( array $args, array $options ): void {
	if ( \WP_CLI\Utils\get_flag_value( $options, 'list', false ) ) {
		$rows = unrecorded_sales();
		foreach ( $rows as $row ) {
			\WP_CLI::line( wp_json_encode( $row ) );
		}
		if ( ! $rows ) {
			\WP_CLI::log( __( 'Every book product is recorded.', 'publileaf' ) );
		}
		return;
	}
	if ( ! isset( $args[0] ) ) {
		\WP_CLI::error( __( 'Give a product ID, or --list.', 'publileaf' ) );
	}
	try {
		$later  = (bool) \WP_CLI\Utils\get_flag_value( $options, 'made-after-update', false );
		$dry    = (bool) \WP_CLI\Utils\get_flag_value( $options, 'dry-run', false );
		$result = record_sale_by_hand( (int) $args[0], $dry, $later );
	} catch ( Import\Epub_Error $error ) {
		/* translators: %s: A machine-readable reason code. */
		\WP_CLI::error( sprintf( __( 'The sale could not be recorded (%s).', 'publileaf' ), $error->getMessage() ) );
	}
	if ( 'already_recorded' !== $result['result'] && in_array( false, array_column( $result['files'], 'approved_in_catalogue' ), true ) ) {
		\WP_CLI::warning( __( 'PubliLeaf has no note that all of these files were approved in the catalogue. Check in the orders that exactly these files were sold.', 'publileaf' ) );
	}
	\WP_CLI::line( wp_json_encode( $result ) );
}

\WP_CLI::add_command( 'publileaf record-sale', __NAMESPACE__ . '\\record_sale_command' );

/**
 * Make the media library copies of all covers the shop shows, right after the cover was
 * switched on. Run it as the user of the web server, which has to be able to change the files.
 */
function make_cover_copies_command(): void {
	if ( ! get_option( PRODUCT_COVER_OPTION ) ) {
		\WP_CLI::error( __( 'The cover in the shop is switched off.', 'publileaf' ) );
	}
	$result = make_cover_copies();
	if ( $result['missing'] ) {
		/* translators: %s: Comma-separated book IDs. */
		\WP_CLI::error( sprintf( __( 'No copy of the cover could be made for these books: %s', 'publileaf' ), implode( ', ', $result['missing'] ) ) );
	}
	/* translators: %d: Number of books. */
	\WP_CLI::success( sprintf( __( 'Books with their cover ready for the shop: %d', 'publileaf' ), $result['ready'] ) );
}

\WP_CLI::add_command( 'publileaf make-cover-copies', __NAMESPACE__ . '\\make_cover_copies_command' );
