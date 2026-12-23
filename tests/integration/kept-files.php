<?php
/**
 * Only working files of stopped requests are removed: editions and a running request's file stay.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Import;

if ( ! defined( 'PUBLILEAF_INTEGRATION_TEST' ) || ! PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Use a disposable local WordPress site.' );
}

$book      = (int) get_option( 'publileaf_test_draft' );
$directory = Import\edition_directory( $book, true );
$digest    = str_repeat( 'a', 64 );

$abandoned = array( 'publication-Ab12Cd', 'sample-Ab12Cd', 'cover-Ab12Cd', 'approved-sample-Ab12Cd', 'watermarked-Ab12Cd', 'marked-image-Ab12Cd', 'pages-Ab12Cd' );
$kept      = array( "$digest.epub", "$digest.sample.json", "$digest.cover.jpg", '.lock' );
$running   = 'publication-Ef34Gh';
foreach ( array_merge( $abandoned, $kept ) as $name ) {
	if ( ! touch( "$directory/$name", time() - 2 * DAY_IN_SECONDS ) ) {
		WP_CLI::error( 'Could not seed the files.' );
	}
}
touch( "$directory/$running" );

Import\with_edition_lock( $book, static fn() => null );
clearstatcache();

foreach ( $abandoned as $name ) {
	if ( file_exists( "$directory/$name" ) ) {
		WP_CLI::error( "Abandoned working file stayed: $name" );
	}
}
foreach ( array_merge( $kept, array( $running ) ) as $name ) {
	if ( ! file_exists( "$directory/$name" ) ) {
		WP_CLI::error( "Removed a file that must stay: $name" );
	}
}
foreach ( array_merge( array_diff( $kept, array( '.lock' ) ), array( $running ) ) as $name ) {
	unlink( "$directory/$name" );
}
WP_CLI::log( 'PASS editions and the file of a running request stay when left-behind files are removed' );
