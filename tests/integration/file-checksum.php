<?php
/**
 * The remembered checksum of a book file must not outlive any change to the file. Run through WP-CLI.
 */

use PubliLeaf\Storage;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Use a disposable local WordPress site.' );
}
function check_checksum( bool $passed, string $what ): void {
	if ( ! $passed ) {
		WP_CLI::error( "Checksum: $what" );
	}
}

$file   = tempnam( sys_get_temp_dir(), 'publileaf-sum-' );
$key    = 'publileaf_sum_' . md5( $file );
$first  = 'the first content';
$second = 'the other content';
$digest = hash( 'sha256', $first );
try {
	file_put_contents( $file, $first );
	check_checksum( Storage\has_checksum( $file, $digest, true ), 'the right content is refused' );
	check_checksum( false === get_transient( $key ), 'a file changed just now is remembered' );
	sleep( 4 );
	check_checksum( ! Storage\has_checksum( $file, hash( 'sha256', $second ) ) && false === get_transient( $key ), 'other content is accepted or remembered' );
	check_checksum( Storage\has_checksum( $file, $digest, true ) && $digest === ( get_transient( $key )['digest'] ?? '' ), 'the checksum is not remembered' );

	// Only an answer from memory can agree to this.
	$known = get_transient( $key );
	$mark  = str_repeat( 'b', 64 );
	set_transient( $key, array( 'digest' => $mark ) + $known, 60 );
	check_checksum( Storage\has_checksum( $file, $mark, true ), 'the remembered checksum is not used' );
	// An approval has the file read, whatever is remembered, and corrects the memory.
	check_checksum( ! Storage\has_checksum( $file, $mark ) && false === get_transient( $key ), 'an approval trusts the memory' );
	set_transient( $key, $known, 60 );

	// The same length and the same modification time, as a careful intruder would leave them.
	$time = filemtime( $file );
	file_put_contents( $file, $second );
	touch( $file, $time );
	check_checksum( ! Storage\has_checksum( $file, $digest, true ), 'a changed file passes' );

	// Another file moved to its place.
	file_put_contents( "$file.new", $second );
	touch( "$file.new", $time );
	set_transient( $key, array( 'state' => Storage\file_state( $file ), 'digest' => $digest ), 60 );
	rename( "$file.new", $file );
	check_checksum( ! Storage\has_checksum( $file, $digest, true ), 'a replaced file passes' );

	unlink( $file );
	check_checksum( ! Storage\has_checksum( $file, $digest, true ), 'a missing file passes' );
} finally {
	delete_transient( $key );
	foreach ( array( $file, "$file.new" ) as $left ) {
		if ( is_file( $left ) ) {
			unlink( $left );
		}
	}
}
echo "PASS a remembered checksum ends with every change to the file\n";
