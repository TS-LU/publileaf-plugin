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

	theme_page( $book );
} )();
