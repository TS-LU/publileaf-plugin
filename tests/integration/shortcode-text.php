<?php
/**
 * A published book whose texts look like shortcodes, on one page with blocks and one with shortcodes.
 * Prints the two page numbers.
 *
 * Usage: wp --user=<administrator> eval-file tests/integration/shortcode-text.php <fixtures>
 *
 * @package PubliLeaf
 */

use PubliLeaf\Catalogue;
use PubliLeaf\Embeds;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}
$fixtures = rtrim( $args[0], '/' );
$text     = static fn( string $from ): string => "[publileaf_canary from=$from]";

// The catalogue offers its search form only from the second entry on.
$second = Catalogue\save_draft( 0, 'Second fixture for the search form' );
if ( ! Catalogue\approve_listing( $second, 'Second fixture for the search form', '', '' ) ) {
	WP_CLI::error( 'Could not prepare the second fixture.' );
}
$book = Catalogue\save_draft( 0, 'Fixture for text that looks like a shortcode' );
Import\with_edition_lock(
	$book,
	static function ( string $private ) use ( $book, $fixtures ): void {
		$temporary = tempnam( $private, 'publication-' );
		copy( "$fixtures/comic.cbz", $temporary );
		Import\store_edition( $book, $private, $temporary, hash_file( 'sha256', $temporary ), 'cbz' );
	}
);
$record = Import\edition( $book );
$digest = $record['digest'];
Import\generate_sample( $book, $digest, array( 1 ) );
Catalogue\approve_sample( $book, $digest, hash( 'sha256', Catalogue\sample_snapshot( Import\read_sample( $book, $record ) ) ) );
Catalogue\approve_cover( $book, $digest, 'Cover ' . $text( 'alt' ) );
$details = Catalogue\detail_fields(
	array(
		'series'     => $text( 'series' ),
		'categories' => $text( 'category' ),
		'retailers'  => array(
			array(
				'name' => $text( 'shop' ),
				'url'  => 'https://example.test/book',
			),
		),
	)
);
if ( ! $details || ! Catalogue\approve_listing( $book, $text( 'title' ), $text( 'author' ), $text( 'summary' ), $details ) ) {
	WP_CLI::error( 'Could not prepare the fixture.' );
}
$snippet = Embeds\create_snippet( 'Canary', array( 'type' => 'catalog' ) );
$active  = Embeds\snippet_record( $snippet );
if ( ! Embeds\update_snippet( $snippet, $active, array( 'active' => $active['draft'] ) ) ) {
	WP_CLI::error( 'Could not activate the template.' );
}

$pages = array(
	"[publileaf_other]\n<!-- wp:publileaf/catalog /-->\n<!-- wp:publileaf/book {\"bookId\":$book,\"view\":\"detail\"} /-->\n<!-- wp:publileaf/sample {\"bookId\":$book,\"view\":\"inline\"} /-->\n<!-- wp:publileaf/snippet {\"snippetId\":$snippet} /-->",
	"[publileaf_other]\n[publileaf_catalogue]\n[publileaf_book id=\"$book\" view=\"detail\"]\n[publileaf_sample book=\"$book\" view=\"inline\"]\n[publileaf_cover id=\"$book\"]\n[publileaf_snippet id=\"$snippet\"]",
);
$made  = array();
foreach ( $pages as $content ) {
	$made[] = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Synthetic canary page',
			'post_content' => wp_slash( $content ),
		)
	);
}
update_option( 'publileaf_test_canary_posts', array_merge( $made, array( $second, $book, $snippet ) ), false );
WP_CLI::line( implode( ' ', $made ) );
