<?php
/**
 * Fixed-window counters for forms that anybody can send.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Reservations;

defined( 'ABSPATH' ) || exit;

const LIMITS_TABLE_OPTION = 'publileaf_limits_table';

/**
 * Name of the table with the counters.
 */
function limits_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'publileaf_limits';
}

/**
 * Create the table once, when the first feature that counts is switched on.
 */
function install_limits(): bool {
	return install_table(
		LIMITS_TABLE_OPTION,
		limits_table(),
		'name char(64) NOT NULL, hits int unsigned NOT NULL, ends bigint unsigned NOT NULL, PRIMARY KEY  (name), KEY ends (ends)'
	);
}

/**
 * Create one table if it is missing and note it, so that visitors' requests ask nothing.
 *
 * @param string $option  Option that says the table exists.
 * @param string $table   Table name.
 * @param string $columns Column definitions.
 */
function install_table( string $option, string $table, string $columns ): bool {
	global $wpdb;
	// Asked every time, because a restored website can have the option without the table.
	$charset = $wpdb->get_charset_collate();
	// Names and columns are constants of this plugin.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed text of this plugin.
	$wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i ( $columns ) $charset", $table ) );
	$there = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	// phpcs:enable
	if ( $there !== $table ) {
		return false;
	}
	update_option( $option, '1', true );
	return true;
}

/**
 * Count one attempt and say whether it is still within the limit.
 *
 * The counter is one statement of the database, so attempts that arrive together all count.
 *
 * @param string $what    What is counted, such as an address. Stored only as a keyed hash.
 * @param int    $most    Attempts allowed in one window.
 * @param int    $seconds Length of the window.
 */
function within_limit( string $what, int $most, int $seconds ): bool {
	global $wpdb;
	$table = limits_table();
	$name  = hash_hmac( 'sha256', $what, wp_salt( 'nonce' ) );
	$now   = time();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	$counted = $wpdb->query(
		$wpdb->prepare(
			'INSERT INTO %i (name, hits, ends) VALUES (%s, 1, %d)
			ON DUPLICATE KEY UPDATE hits = IF(ends <= %d, 1, hits + 1), ends = IF(ends <= %d, VALUES(ends), ends)',
			$table,
			$name,
			$now + $seconds,
			$now,
			$now
		)
	);
	$hits    = $wpdb->get_var( $wpdb->prepare( 'SELECT hits FROM %i WHERE name = %s', $table, $name ) );
	// phpcs:enable
	// Without a working counter nothing is let through.
	return false !== $counted && null !== $hits && (int) $hits <= $most;
}

/**
 * Remove counters whose window has ended.
 */
function purge_limits(): void {
	global $wpdb;
	if ( '1' === (string) get_option( LIMITS_TABLE_OPTION ) ) {
		$table = limits_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ends <= %d', $table, time() ) );
	}
}

/**
 * The visitor's address for counting. An IPv6 connection owns a whole /64 network.
 */
function visitor_address(): string {
	$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	/**
	 * The address of the visitor. A website behind a proxy that hides it returns it here. Take it
	 * only from a header that the proxy itself sets, because visitors can send any header.
	 *
	 * @param string $address Address of the connection.
	 */
	$address = (string) apply_filters( 'publileaf_visitor_address', $address );
	$packed  = filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $address ) : false;
	// An IPv4 address in IPv6 form keeps all of its bytes.
	return false !== $packed && ! str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ? bin2hex( substr( $packed, 0, 8 ) ) : $address;
}
