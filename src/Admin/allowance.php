<?php
/**
 * The setting for the storage of an account and what people see of it.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Add the limit under Settings, General.
 */
function register_account_limit_setting(): void {
	register_setting(
		'general',
		Storage\ACCOUNT_LIMIT_OPTION,
		array(
			'type'              => 'integer',
			'sanitize_callback' => 'PubliLeaf\\Storage\\normalize_account_limit',
			'default'           => Storage\DEFAULT_ACCOUNT_LIMIT,
		)
	);
	add_settings_field(
		Storage\ACCOUNT_LIMIT_OPTION,
		__( 'PubliLeaf storage per account', 'publileaf' ),
		static function (): void {
			printf(
				'<input type="number" id="%1$s" name="%1$s" value="%2$d" min="0" max="10000" step="1" class="small-text" aria-describedby="%1$s-help"> GB',
				esc_attr( Storage\ACCOUNT_LIMIT_OPTION ),
				(int) Storage\normalize_account_limit( get_option( Storage\ACCOUNT_LIMIT_OPTION, Storage\DEFAULT_ACCOUNT_LIMIT ) )
			);
			echo '<p class="description" id="' . esc_attr( Storage\ACCOUNT_LIMIT_OPTION ) . '-help">' . esc_html__( 'How much the book files of one account may take. 0 means no limit. Accounts that may edit every book have no limit.', 'publileaf' ) . '</p>';
		},
		'general',
		'default',
		array( 'label_for' => Storage\ACCOUNT_LIMIT_OPTION )
	);
}

/**
 * Tell an account how much it uses once four fifths of its limit are taken.
 */
function render_account_usage(): void {
	$limit = Storage\account_limit( get_current_user_id() );
	if ( ! $limit ) {
		return;
	}
	$used = Storage\account_usage( get_current_user_id() );
	if ( $used < 0.8 * $limit ) {
		return;
	}
	/* translators: 1: Size of the files. 2: Size that is allowed. */
	$text = sprintf( __( 'Your book files take %1$s of the %2$s you may use. To make room, delete a book you no longer need, or ask the person who manages this website for more.', 'publileaf' ), size_format( $used, 1 ), size_format( $limit, 1 ) );
	echo '<p class="publileaf-usage">' . esc_html( $text ) . '</p>';
}

/**
 * Warn on the Setup screen while the disk is nearly full.
 */
function render_disk_space(): void {
	$free = Storage\free_disk_space();
	if ( null === $free || $free >= GB_IN_BYTES ) {
		return;
	}
	/* translators: 1: Free space. 2: Space that is kept free. */
	$text = sprintf( __( 'Only %1$s are free on the disk. PubliLeaf takes no book file that would leave less than %2$s. Make room or ask your hosting provider for more space.', 'publileaf' ), size_format( $free, 1 ), size_format( Storage\disk_reserve() ) );
	render_setup_result( 'space', 'attention', $text );
}
