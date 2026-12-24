<?php
/**
 * Advice on a second step at sign-in. PubliLeaf has none of its own: signing in belongs to WordPress.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Whether an account signs in with a second step, or null where nothing tells.
 *
 * @param int $user_id Account.
 */
function has_second_step( int $user_id ): ?bool {
	$known = is_callable( array( 'Two_Factor_Core', 'is_user_using_two_factor' ) )
		? (bool) \Two_Factor_Core::is_user_using_two_factor( $user_id ) : null;
	/**
	 * Filters whether an account signs in with a second step, for sign-in plugins PubliLeaf does not know.
	 *
	 * @param bool|null $known   Null if PubliLeaf cannot tell.
	 * @param int       $user_id Account.
	 */
	$known = apply_filters( 'publileaf_has_second_step', $known, $user_id );
	return null === $known ? null : (bool) $known;
}

/**
 * Look at the accounts that may approve books.
 *
 * @param int $most Accounts to look at.
 * @return array{0:string,1:string} Check state and explanation.
 */
function sign_in_check( int $most = 100 ): array {
	$without = array();
	$users   = get_users(
		array(
			// Administrators have the right without it being stored with their role.
			'capability__in' => array( 'manage_options', Catalogue\PUBLISH_BOOKS ),
			'number'         => $most,
		)
	);
	// There may be more, and nothing is known about those.
	$unknown = count( $users ) >= $most;
	// Network administrators have every right on each site without being a member of it.
	foreach ( is_multisite() ? get_super_admins() : array() as $login ) {
		$user = get_user_by( 'login', $login );
		if ( $user && ! in_array( $user->ID, wp_list_pluck( $users, 'ID' ), true ) ) {
			$users[] = $user;
		}
	}
	foreach ( $users as $user ) {
		if ( ! user_can( $user, Catalogue\PUBLISH_BOOKS ) ) {
			continue;
		}
		$has = has_second_step( (int) $user->ID );
		if ( null === $has ) {
			$unknown = true;
		} elseif ( ! $has ) {
			$without[] = $user->display_name;
		}
	}
	if ( $without ) {
		$names = implode( ', ', array_slice( $without, 0, 10 ) ) . ( count( $without ) > 10 ? ' …' : '' );
		/* translators: %s: Names of accounts. */
		return array( 'attention', sprintf( __( 'These accounts may put books online and sign in with a password alone: %s. Turn on a second step for them in their profile.', 'publileaf' ), $names ) );
	}
	if ( $unknown ) {
		return array( 'optional', __( 'Accounts that may approve books can put them online. Protect them with a second step at sign-in, for example with the free plugin Two Factor. If you already use another plugin for this, there is nothing to do.', 'publileaf' ) );
	}
	return array( 'ready', __( 'All accounts that may approve books sign in with a second step.', 'publileaf' ) );
}
