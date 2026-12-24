<?php
/**
 * The advice on a second step at sign-in for accounts that may approve books.
 *
 * Usage: wp eval-file tests/integration/sign-in-advice.php
 * Needs the users that foundation.php creates.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Admin;
use PubliLeaf\Catalogue;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

function check_advice( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

$approvers = array_values( array_filter( array_map( 'intval', get_users( array( 'fields' => 'ID' ) ) ), static fn( int $id ): bool => user_can( $id, Catalogue\PUBLISH_BOOKS ) ) );
$creator   = get_user_by( 'login', 'reader_one' )->ID;
check_advice( $approvers && ! in_array( $creator, $approvers, true ), 'the site has accounts that approve and others that do not' );
check_advice( 'optional' === Admin\sign_in_check()[0], 'without a known plugin the second step is only recommended' );

// Stands in for the plugin Two Factor. Declared under a condition, so that PHP does not know it earlier.
if ( ! class_exists( 'Two_Factor_Core' ) ) {
	class Two_Factor_Core {
		public static array $using = array();
		public static function is_user_using_two_factor( $user = null ): bool {
			return in_array( (int) $user, self::$using, true );
		}
	}
}
Two_Factor_Core::$using = array_slice( $approvers, 1 );
list( $state, $text ) = Admin\sign_in_check();
check_advice( 'attention' === $state && str_contains( $text, get_userdata( $approvers[0] )->display_name ), 'an account without a second step is named' );
check_advice( ! str_contains( $text, get_userdata( $creator )->display_name ), 'an account that approves nothing is not named' );
Two_Factor_Core::$using = $approvers;
check_advice( 'ready' === Admin\sign_in_check()[0], 'nothing is left to do once all have one' );
Two_Factor_Core::$using = array();
add_filter( 'publileaf_has_second_step', '__return_true' );
check_advice( 'ready' === Admin\sign_in_check()[0], 'another sign-in plugin can answer' );
remove_all_filters( 'publileaf_has_second_step' );
Two_Factor_Core::$using = $approvers;
check_advice( 'ready' !== Admin\sign_in_check( 1 )[0], 'with more accounts than were looked at, nothing is promised' );
WP_CLI::success( 'Sign-in advice checks passed.' );
