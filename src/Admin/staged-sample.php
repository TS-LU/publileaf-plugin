<?php
/**
 * Authenticated, book-bound requests for resumable CBZ sample generation.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Connect a CBZ selection form to the staged generator.
 *
 * @param int $book_id Editable draft.
 */
function sample_stage_attributes( int $book_id ): void {
	wp_enqueue_script( 'publileaf-staged-sample', plugins_url( 'staged-sample.js', __FILE__ ), array(), \PubliLeaf\VERSION, true );
	printf(
		' data-publileaf-sample-stage="%s" data-sample-nonce="%s" data-sample-progress="%s" data-sample-failed="%s"',
		esc_url( admin_url( 'admin-ajax.php' ) ),
		esc_attr( wp_create_nonce( 'publileaf_generate_sample_stage_' . $book_id ) ),
		/* translators: 1: Pages generated, 2: Total selected pages. */
		esc_attr__( '%1$d of %2$d pages generated', 'publileaf' ),
		esc_attr__( 'The sample could not be updated. Review the current private sample and try again.', 'publileaf' )
	);
}

/**
 * Process one stage. Nonce, capability and object checks precede storage access.
 */
function generate_sample_stage(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	$nonce   = \PubliLeaf\request_string( INPUT_POST, '_wpnonce', 'sanitize_text_field' );
	if ( ! is_int( $book_id ) || ! current_user_can( Catalogue\EDIT_BOOKS ) || ! Catalogue\editable_draft( $book_id )
		|| ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'publileaf_generate_sample_stage_' . $book_id ) ) {
		wp_send_json_error(
			array(
				'code'    => 'forbidden',
				'message' => __( 'This page or draft is unavailable.', 'publileaf' ),
			),
			403
		);
	}
	$edition   = \PubliLeaf\request_string( INPUT_POST, 'edition', 'sanitize_text_field' );
	$selection = \PubliLeaf\request_string( INPUT_POST, 'positions', 'sanitize_text_field' );
	try {
		$count = count( Import\edition( $book_id )['metadata']['spine'] ?? array() );
		$stage = Import\generate_sample_stage( $book_id, $edition ?? '', Import\parse_positions( $selection ?? '', $count ) );
		wp_send_json_success( $stage );
	} catch ( Import\Epub_Error $error ) {
		wp_send_json_error(
			array(
				'code'    => $error->getMessage(),
				'message' => import_error_message( $error->getMessage() ),
			),
			400
		);
	}
}
