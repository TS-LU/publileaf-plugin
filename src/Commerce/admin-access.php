<?php
/**
 * Keep the PubliLeaf screens reachable while WooCommerce is active.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Commerce;

use PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce sends accounts without editorial rights from wp-admin to the shop account and hides
 * their toolbar. Book creators are such accounts, and their books are in wp-admin.
 * Hooked early, so that only this default is lifted and a block of another plugin stays.
 *
 * @param mixed $blocked What WooCommerce is about to do.
 */
function creator_admin_access( mixed $blocked ): mixed {
	return current_user_can( Catalogue\EDIT_BOOKS ) ? false : $blocked;
}
