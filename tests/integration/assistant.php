<?php
/**
 * The assistant interface on a disposable site with private storage.
 *
 * Usage: wp eval-file tests/integration/assistant.php <reflowable.epub>
 * Needs the users that foundation.php creates.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

function check_assistant( bool $condition, string $test ): void {
	if ( ! $condition ) {
		WP_CLI::error( $test );
	}
	WP_CLI::log( 'PASS ' . $test );
}

/**
 * The reason a call was refused, or an empty string.
 */
function refusal( callable $call ): string {
	try {
		$call();
	} catch ( Import\Epub_Error $error ) {
		return $error->getMessage();
	}
	return '';
}

function act_as( int $user_id ): void {
	wp_set_current_user( 0 );
	wp_set_current_user( $user_id );
}

check_assistant( function_exists( 'PubliLeaf\\Assistant\\book_state' ), 'the assistant interface is available' );

$fixture = (string) $args[0];
$author  = get_user_by( 'login', 'reader_one' )->ID;
$other   = get_user_by( 'login', 'reader_two' )->ID;
$details = array(
	'title'   => 'Interface fixture',
	'author'  => 'Fictional author',
	'summary' => '',
);

act_as( $author );
$book = Catalogue\save_draft( 0, 'Interface fixture' );
check_assistant( 'upload' === Assistant\book_state( $book )['step'], 'a book without a file starts with the upload' );
Import\with_edition_lock(
	$book,
	static function ( string $directory ) use ( $book, $fixture ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( $fixture, $temporary );
		Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);

$save  = static function ( string $operation, ?string $revision = null, array $input = array() ) use ( $book ): string {
	$read       = Assistant\read_state( $book );
	// The forms of the publish step carry the fingerprint of everything they show.
	$revision ??= in_array( $operation, array( 'request', 'publish' ), true ) ? ( $read['shown'] ?? $read['revision'] ) : $read['revision'];
	return refusal( static fn() => Assistant\save_step( $book, $operation, $revision, $input ) );
};
$state = static fn(): array => Assistant\book_state( $book );

$first_revision = $state()['revision'];
check_assistant( 'details' === $state()['step'], 'a new file leads to the book details' );
check_assistant( 'invalid_details' === $save( 'details', null, array( 'title' => '  ' ) ), 'details without a title are refused' );
check_assistant( array( 'upload', 'details', 'sample', 'publish' ) === Assistant\STEPS, 'the assistant has four steps' );
check_assistant( 'stale' === $save( 'request' ), 'steps cannot be skipped' );
check_assistant( '' === $save( 'details', null, $details ) && 'sample' === $state()['step'], 'saved details lead to the sample' );
check_assistant( '' === $save( 'details', $first_revision, $details ), 'sending the same details again succeeds' );
check_assistant( 'stale' === $save( 'details', $first_revision, array( 'title' => 'Changed' ) + $details ), 'an outdated form changes nothing' );
check_assistant( '' === $save( 'skip' ) && 'publish' === $state()['step'], 'a skipped sample leads to publishing' );
$list_html = static function (): string {
	ob_start();
	PubliLeaf\Admin\render_book_list( 1, '' );
	return ob_get_clean();
};
$summary   = static fn(): array => Assistant\book_summary( get_post( $book ) );
// A sample made in the one-page editor is not called missing while the details are due.
$editor = Catalogue\save_draft( 0, 'Editor fixture' );
Import\with_edition_lock(
	$editor,
	static function ( string $directory ) use ( $editor, $fixture ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( $fixture, $temporary );
		Import\store_edition( $editor, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);
Import\generate_sample( $editor, Assistant\read_state( $editor )['digest'], array( 1 ) );
/* translators: %s: Names of the steps that are still open, separated by commas. */
$still_open = sprintf( __( 'Still missing: %s', 'publileaf' ), __( 'Details', 'publileaf' ) . ', ' . __( 'Publish', 'publileaf' ) );
check_assistant( str_contains( $list_html(), esc_html( $still_open ) ), 'a sample made in the editor is not called missing' );
wp_delete_post( $editor, true );
// The button of this book, named after what it does next.
$offers = static fn( string $label ): bool => str_contains( $list_html(), '>' . esc_html( $label ) . '<span class="screen-reader-text">: ' . esc_html( $details['title'] ) . '</span></a>' );
check_assistant(
	$summary()['ready'] && '' !== $summary()['next'] && str_contains( $list_html(), esc_html( $summary()['hint'] ) )
		&& $offers( __( 'Save for approval', 'publileaf' ) ),
	'a book that only needs publishing says so and offers to save it for approval'
);
$boss = get_user_by( 'login', 'admin_test' )->ID;
act_as( $boss );
check_assistant(
	! $offers( __( 'Save for approval', 'publileaf' ) ) && ! $offers( __( 'Publish', 'publileaf' ) ) && str_contains( $list_html(), '>' . esc_html( $details['title'] ) . '</h3>' ),
	'somebody else is shown the draft in the list, but is not offered to go on with it'
);
/* translators: %s: Name of the account that owns the draft. */
$not_submitted = sprintf( __( 'Draft by %s, not submitted for approval', 'publileaf' ), get_user_by( 'id', $author )->display_name );
$change_link   = '/publileaf_step=details[^"]*">' . preg_quote( esc_html__( 'Change', 'publileaf' ) . '<span class="screen-reader-text">: ' . esc_html( $details['title'] ), '/' ) . '/';
check_assistant(
	$not_submitted === $summary()['hint'] && ! $summary()['ready'] && str_contains( $list_html(), esc_html( $not_submitted ) )
		&& 1 === preg_match( $change_link, $list_html() ),
	'the draft of somebody else says whose it is and opens at its details, not where it would be published'
);
ob_start();
PubliLeaf\Admin\render_delete_confirmation( get_post( $book ), '' );
/* translators: %s: Book title. */
check_assistant( str_contains( ob_get_clean(), esc_html( sprintf( __( 'Delete “%s”?', 'publileaf' ), $details['title'] ) ) ), 'the question before deleting names the book as the list does' );
act_as( $author );
check_assistant( '' === $save( 'request' ) && $state()['progress']['requested'] === $state()['revision'], 'a book can be saved for approval' );
$notice = sprintf( _n( '%d book waits for your approval.', '%d books wait for your approval.', 1, 'publileaf' ), 1 );
check_assistant( 0 === Assistant\waiting_count() && ! $summary()['ready'] && ! $offers( __( 'Save for approval', 'publileaf' ) ), 'the author sees a waiting book without anything left to do' );
act_as( $boss );
check_assistant( 1 === Assistant\waiting_count() && $summary()['ready'] && str_contains( $list_html(), esc_html( $notice ) ), 'an administrator sees how many books wait for approval' );
/* translators: %s: Name of the account that saved the book for approval. */
$submitted = sprintf( __( 'Submitted by %s, waiting for your approval', 'publileaf' ), get_user_by( 'id', $author )->display_name );
check_assistant( $submitted === $summary()['hint'] && str_contains( $list_html(), esc_html( $submitted ) ) && $offers( __( 'Check', 'publileaf' ) ), 'a submitted book says who submitted it and stays in the list' );
get_user_by( 'id', $author )->add_cap( Catalogue\PUBLISH_BOOKS );
act_as( $author );
check_assistant(
	! $summary()['waiting'] && $summary()['ready'] && 0 === Assistant\waiting_count() && __( 'Waiting for approval', 'publileaf' ) !== $summary()['hint'],
	'an author who may publish by now is not told to wait for their own book'
);
get_user_by( 'id', $author )->remove_cap( Catalogue\PUBLISH_BOOKS );
act_as( $author );
check_assistant( '' === $save( 'details', null, array( 'title' => 'Changed after asking' ) + $details ), 'details can change after asking for approval' );
act_as( $boss );
check_assistant( 0 === Assistant\waiting_count(), 'a changed book no longer waits for approval' );
act_as( $author );
check_assistant( '' === $save( 'details', null, $details ) && '' === $save( 'request' ), 'the author asks again' );
$all = array(
	'page'   => true,
	'cover'  => true,
	'sample' => true,
);
check_assistant( 'forbidden' === $save( 'publish', null, $all ) && null === Catalogue\public_listing( $book ), 'publishing is refused without the publish permission' );
check_assistant( 'forbidden' === $save( 'unknown' ), 'unknown operations are refused' );

$revision = $state()['revision'];
act_as( $other );
check_assistant( null === Assistant\book_state( $book ) && 'forbidden' === $save( 'skip', $revision ), 'another creator can neither read nor save the book' );

act_as( 0 );
( new WP_User( $author ) )->add_cap( 'publileaf_publish_books' );
act_as( $author );
$visible = static fn(): array => array(
	'page'   => null !== Catalogue\public_listing( $book ),
	'cover'  => null !== Catalogue\public_cover( $book ),
	'sample' => (bool) Catalogue\approved_sample( $book ),
);
check_assistant( 'stale' === $save( 'publish', str_repeat( '0', 64 ), $all ) && ! array_filter( $visible() ), 'an outdated form publishes nothing' );
check_assistant(
	'' === $save( 'publish', null, $all ) && array(
		'page'   => true,
		'cover'  => true,
		'sample' => false,
	) === $visible() && 'Interface fixture' === Catalogue\public_listing( $book )['title'],
	'one request publishes the page and the cover, and skips a sample that does not exist'
);
check_assistant(
	0 === Assistant\waiting_count() && ! isset( $state()['progress']['requested'] )
		&& __( 'No reading sample', 'publileaf' ) === $summary()['hint'] && '' === $summary()['next'],
	'publishing ends the waiting and the list says what is visible'
);
check_assistant(
	/* translators: %s: Book title. */
	sprintf( __( 'Cover of “%s”', 'publileaf' ), 'Interface fixture' ) === Catalogue\public_cover( $book )['alt'],
	'the cover gets a text alternative from the title'
);

$digest = $state()['digest'];
$before = $state()['shown'] ?? $state()['revision'];
Import\generate_sample( $book, $digest, array( 1 ) );
ob_start();
Assistant\render_sample_reading( $book, 'reflowable', Import\read_sample( $book, Import\edition( $book ) ) );
check_assistant( str_contains( ob_get_clean(), '<p>SAMPLE_SECTION_03' ), 'the sample is shown to the author with its formatting' );
check_assistant( 'publish' === $state()['step'] && 'stale' === $save( 'publish', $before, $all ) && ! $visible()['sample'], 'a form from before a sample change publishes nothing' );
check_assistant( '' === $save( 'publish', null, $all ) && array_filter( $visible() ) === $all, 'one request publishes page, cover and sample' );
/* translators: %d: Number of sections. */
check_assistant( sprintf( _n( 'Reading sample: %d section', 'Reading sample: %d sections', 1, 'publileaf' ), 1 ) === $summary()['hint'], 'an online book says how much of it can be read' );
check_assistant(
	'' === $save( 'publish', null, array( 'cover' => false ) + $all ) && array(
		'page'   => true,
		'cover'  => false,
		'sample' => true,
	) === $visible(),
	'a removed tick takes back exactly that part'
);
check_assistant(
	'' === $save( 'publish', null, array( 'page' => false ) ) && array(
		'page'   => false,
		'cover'  => false,
		'sample' => true,
	) === $visible(),
	'parts that the form does not mention stay as they are'
);

Catalogue\approve_cover( $book, $digest, 'Own words' );
check_assistant( '' === $save( 'publish', null, $all ) && 'Own words' === Catalogue\public_cover( $book )['alt'], 'publishing again keeps a text alternative written earlier' );
check_assistant( '' === $save( 'publish', null, array( 'alt' => 'New words' ) + $all ) && 'New words' === Catalogue\public_cover( $book )['alt'], 'a new text alternative replaces the old one' );
check_assistant( '' === $save( 'publish', null, array_fill_keys( array_keys( $all ), false ) ) && ! array_filter( $visible() ), 'all ticks removed takes the book offline' );

$ticks = static fn(): array => Assistant\publish_choices( $book, $state() );
check_assistant(
	array(
		'page'   => false,
		'cover'  => false,
		'sample' => false,
	) === $ticks(),
	'removed ticks stay removed'
);
Import\generate_sample( $book, $digest, array( 2 ) );
check_assistant(
	array(
		'page'   => false,
		'cover'  => false,
		'sample' => true,
	) === $ticks(),
	'a new sample is offered again'
);
check_assistant( '' === $save( 'publish', null, $all ) && array_filter( $ticks() ) === $all, 'ticks follow what is public' );

$shown = static fn(): string => $state()['shown'] ?? $state()['revision'];
$save( 'publish', null, array( 'sample' => false ) + $all );
$form = $shown();
check_assistant(
	'' === $save( 'publish', $form, $all ) && '' === $save( 'publish', $form, $all ) && array_filter( $visible() ) === $all,
	'sending the same publish form again succeeds'
);
$tab = $shown();
$save( 'publish', null, array( 'sample' => false ) + $all );
check_assistant(
	'stale' === $save( 'publish', $tab, array( 'alt' => 'Typed in an older tab' ) + $all ) && ! $visible()['sample'],
	'an older tab cannot bring back a part that was removed since'
);
$writes = 0;
$count  = static function ( $check, $id, $key ) use ( &$writes ) {
	$writes += '_publileaf_public_cover' === $key ? 1 : 0;
	return $check;
};
add_filter( 'update_post_metadata', $count, 10, 3 );
$save( 'publish', null, $all );
remove_filter( 'update_post_metadata', $count, 10 );
check_assistant( 0 === $writes && $visible()['cover'], 'an unchanged cover is not prepared again' );
$long = str_repeat( 'a', 499 ) . "\r\n" . str_repeat( 'b', 500 );
check_assistant(
	null !== Catalogue\listing_fields( 'T', '', $long ) && null === Catalogue\listing_fields( 'T', '', $long . 'c' ),
	'a line break counts once, as the text field counts it'
);

$plain = Catalogue\save_draft( 0, 'No cover fixture' );
Import\with_edition_lock(
	$plain,
	static function ( string $directory ) use ( $plain, $fixture ): void {
		$temporary = tempnam( $directory, 'publication-' );
		copy( dirname( $fixture ) . '/no-cover.epub', $temporary );
		Import\store_edition( $plain, $directory, $temporary, hash_file( 'sha256', $temporary ), 'epub' );
	}
);
Assistant\save_step( $plain, 'details', Assistant\read_state( $plain )['revision'], $details );
Assistant\save_step( $plain, 'skip', Assistant\read_state( $plain )['revision'] );
check_assistant( array( 'page' => true ) === Assistant\publish_choices( $plain, Assistant\read_state( $plain ) ), 'only parts that exist are offered, ticked' );
check_assistant( '' === refusal( static fn() => Assistant\save_step( $plain, 'publish', Assistant\read_state( $plain )['shown'], $all ) ) && null !== Catalogue\public_listing( $plain ), 'a book without a cover picture is published without one' );
Catalogue\withdraw_listing( $plain );
wp_delete_post( $plain, true );

$store = static function ( int $id, string $name ) use ( $fixture ): void {
	Import\with_edition_lock(
		$id,
		static function ( string $directory ) use ( $id, $fixture, $name ): void {
			$temporary = tempnam( $directory, 'publication-' );
			copy( dirname( $fixture ) . '/' . $name, $temporary );
			Import\store_edition( $id, $directory, $temporary, hash_file( 'sha256', $temporary ), pathinfo( $name, PATHINFO_EXTENSION ) );
		}
	);
};
$step  = static fn( int $id, string $operation, array $input = array() ): string => refusal(
	static function () use ( $id, $operation, $input ): void {
		$read     = Assistant\read_state( $id );
		$revision = in_array( $operation, array( 'request', 'publish' ), true ) ? ( $read['shown'] ?? $read['revision'] ) : $read['revision'];
		Assistant\save_step( $id, $operation, $revision, $input );
	}
);
$parts = static fn( int $id ): array => array( null !== Catalogue\public_listing( $id ), null !== Catalogue\public_cover( $id ), (bool) Catalogue\approved_sample( $id ) );

$large = Catalogue\save_draft( 0, 'Large cover fixture' );
$store( $large, 'large-cover.epub' );
$step( $large, 'details', $details );
Import\generate_sample( $large, Assistant\read_state( $large )['digest'], array( 1 ) );
check_assistant( array( 'page' => true, 'sample' => true ) === Assistant\publish_choices( $large, Assistant\read_state( $large ) ), 'a cover picture that cannot be prepared is not offered' );
check_assistant( 'invalid_image' === $step( $large, 'publish', $all ) && array( false, false, false ) === $parts( $large ), 'nothing is published when one part cannot be' );
check_assistant( '' === $step( $large, 'publish', array( 'page' => true, 'sample' => true ) ) && array( true, false, true ) === $parts( $large ), 'the rest is published without that cover' );
check_assistant(
	'invalid_image' === $step( $large, 'publish', array( 'page' => false, 'cover' => true ) ) && array( false, false, true ) === $parts( $large ),
	'a removed part is taken back even when another cannot be published'
);
Catalogue\withdraw_sample( $large );
wp_delete_post( $large, true );

Catalogue\approve_cover( $book, Assistant\read_state( $book )['digest'], 'Picture that stays' );
$kept = Catalogue\public_cover( $book )['revision'];
$store( $book, 'large-cover.epub' );
$step( $book, 'details', $details );
$step( $book, 'skip' );
check_assistant(
	true === ( Assistant\publish_choices( $book, Assistant\read_state( $book ) )['cover'] ?? null )
		&& '' === $step( $book, 'publish', $all ) && $kept === ( Catalogue\public_cover( $book )['revision'] ?? '' ),
	'a replacement file without a usable cover keeps the picture that is online'
);

// Two accounts that publish at the same moment do not cross: the book stays locked from the
// check to the last part, so another request cannot start in between.
$twin = Catalogue\save_draft( 0, 'Twice fixture' );
$store( $twin, 'reflowable.epub' );
$step( $twin, 'details', $details );
Import\generate_sample( $twin, Assistant\read_state( $twin )['digest'], array( 1 ) );
$lock  = Import\edition_directory( $twin ) . '/.lock';
$free  = array();
$probe = static function ( $meta_id, int $post_id, string $key ) use ( $twin, $lock, &$free ): void {
	$public = array( Catalogue\PUBLIC_LISTING_META, Catalogue\PUBLIC_COVER_META, Catalogue\PUBLIC_SAMPLE_META );
	if ( $post_id === $twin && in_array( $key, $public, true ) ) {
		// A handle of its own, as another request has one.
		$handle = fopen( $lock, 'c' );
		$free[] = flock( $handle, LOCK_EX | LOCK_NB );
		fclose( $handle );
	}
};
add_action( 'added_post_meta', $probe, 10, 3 );
$published = $step( $twin, 'publish', $all );
remove_action( 'added_post_meta', $probe, 10 );
check_assistant( '' === $published && array( true, true, true ) === $parts( $twin ), 'all parts are published' );
check_assistant( array( false, false, false ) === $free, 'nobody else can publish while a publication runs' );
wp_delete_post( $twin, true );

$comic = Catalogue\save_draft( 0, 'Comic fixture' );
$store( $comic, 'comic.cbz' );
$step( $comic, 'details', $details );
$step( $comic, 'skip' );
// A book of pictures speaks of pages, as its cards do, not of sections.
$screen = array(
	'base'    => home_url( '/' ),
	'done'    => home_url( '/' ),
	'editor'  => '',
	'book'    => $comic,
	'title'   => 'Comic fixture',
	'state'   => Assistant\read_state( $comic ),
	'step'    => 'sample',
	'reached' => 2,
	'notice'  => '',
);
ob_start();
Assistant\render_sample_step( $screen );
$markup = (string) ob_get_clean();
check_assistant(
	str_contains( $markup, esc_html__( 'Tap the pages that everyone may read for free. The rest stays private.', 'publileaf' ) )
		&& str_contains( $markup, '<strong>' . esc_html( sprintf( __( 'Page %d', 'publileaf' ), 1 ) ) . '</strong>' )
		/* translators: %d: Number of pages in the book. */
		&& sprintf( __( 'Choose one or more pages from the %d pages, including the whole book.', 'publileaf' ), count( $screen['state']['edition']['metadata']['spine'] ) ) === Assistant\problem_message( 'invalid_selection', $screen ),
	'a book of pictures speaks of pages where its sample is chosen'
);
$_GET['epub_status'] = 'sample_limit';
ob_start();
PubliLeaf\Admin\render_edition( $comic );
$markup = (string) ob_get_clean();
unset( $_GET['epub_status'] );
check_assistant(
	str_contains( $markup, esc_html__( 'This sample exceeds the server resource budget. Choose fewer sections or pages.', 'publileaf' ) ),
	'the editor names pages when the pictures of a sample are too large'
);
Catalogue\approve_cover( $comic, Assistant\read_state( $comic )['digest'], 'Second page', 2 );
check_assistant(
	function_exists( 'PubliLeaf\\Assistant\\publish_preview_url' )
		&& str_contains( Assistant\publish_preview_url( $comic, Assistant\read_state( $comic ) ), 'cover_page=2' ),
	'the preview shows the page that will be published'
);
Catalogue\withdraw_cover( $comic );
wp_delete_post( $comic, true );
act_as( 0 );
( new WP_User( $author ) )->remove_cap( 'publileaf_publish_books' );

// The one-page editor saves public details while an author waits for approval.
act_as( $author );
$asked = Catalogue\save_draft( 0, 'Asked fixture' );
$store( $asked, 'no-cover.epub' );
$step( $asked, 'details', array( 'summary' => 'What the author wrote' ) + $details );
$step( $asked, 'skip' );
$correct = static function ( string $summary ) use ( $asked, $details, $boss ): void {
	act_as( $boss );
	Catalogue\approve_listing( $asked, $details['title'], $details['author'], $summary );
	Assistant\remember_details( $asked );
};
$correct( 'Corrected before anybody asked' );
check_assistant( ! Assistant\is_waiting( Assistant\read_state( $asked ) ), 'correcting details asks for nothing' );
act_as( $author );
$step( $asked, 'request' );
$correct( 'Corrected by the publisher' );
check_assistant(
	Assistant\is_waiting( Assistant\read_state( $asked ) )
		&& 'Corrected by the publisher' === Assistant\read_state( $asked )['progress']['details']['summary'],
	'a request for approval stays when the details are corrected in the one-page editor'
);

// Before this change the one-page editor left the assistant's copy as it was, so that copy
// may be older than the public entry. Only what was saved since counts as newer.
act_as( $boss );
$entry = static fn( string $summary ): array => array( 'summary' => $summary ) + $details;
$copy  = static function ( array $saved, array $extra = array() ) use ( $asked ): void {
	$progress = array( 'details' => $saved ) + $extra + Assistant\progress( $asked );
	if ( ! $extra ) {
		unset( $progress['unpublished'] );
	}
	unset( $progress['requested'] );
	update_post_meta( $asked, Assistant\PROGRESS_META, wp_slash( $progress ) );
};
$copy( $entry( 'Older words' ) );
check_assistant( array() === Assistant\unpublished_details( $asked ), 'a copy from before an update is not offered as newer than the public entry' );
$progress              = Assistant\progress( $asked );
$progress['requested'] = Assistant\read_state( $asked )['revision'];
update_post_meta( $asked, Assistant\PROGRESS_META, wp_slash( $progress ) );
ob_start();
PubliLeaf\Admin\render_public_listing( $asked );
$form = ob_get_clean();
check_assistant(
	Assistant\is_waiting( Assistant\read_state( $asked ) ) && array() === Assistant\unpublished_details( $asked )
		&& str_contains( $form, '>Corrected by the publisher</textarea>' ) && str_contains( $form, 'Older words' ),
	'an old request does not replace the public text, which is shown beside the other entry'
);
act_as( $author );
$step( $asked, 'details', $entry( 'Written after publishing' ) );
act_as( $boss );
check_assistant( 'Written after publishing' === ( Assistant\unpublished_details( $asked )['summary'] ?? '' ), 'what the author saved since is offered' );
Catalogue\approve_listing( $asked, $details['title'], $details['author'], "Two\nlines" );
$copy( $entry( "Two\r\nlines" ), array( 'unpublished' => true ) );
check_assistant( array() === Assistant\unpublished_details( $asked ), 'another kind of line break is no change' );

// What is public is shown beside open changes, so nobody publishes them by overlooking them.
$editor = static function () use ( $asked ): string {
	ob_start();
	PubliLeaf\Admin\render_public_listing( $asked );
	return html_entity_decode( ob_get_clean() );
};
act_as( $author );
$step( $asked, 'details', $entry( 'Half finished' ) );
act_as( $boss );
$form = $editor();
check_assistant(
	str_contains( $form, '>Half finished</textarea>' ) && str_contains( $form, __( 'Public now:', 'publileaf' ) ) && str_contains( $form, '<dd>Two' ),
	'open changes are shown beside what is public now'
);

// A copy from before an update stays marked after the page is withdrawn.
$outdated = __( 'These entries come from the assistant and may be older than the entry that was withdrawn. Check them before approving.', 'publileaf' );
Catalogue\approve_listing( $asked, $details['title'], $details['author'], 'Public words' );
$copy( $entry( 'Older words' ) );
PubliLeaf\Admin\withdraw_public_listing( $asked );
$form = $editor();
check_assistant(
	null === Catalogue\public_listing( $asked ) && str_contains( $form, '>Older words</textarea>' ) && str_contains( $form, $outdated ),
	'a copy from before an update is still marked after the page is withdrawn'
);
act_as( $author );
$step( $asked, 'details', $entry( 'Written anew' ) );
act_as( $boss );
check_assistant( ! str_contains( $editor(), $outdated ), 'what the author saves then is no longer marked' );
Catalogue\approve_listing( $asked, $details['title'], $details['author'], 'Written anew' );
PubliLeaf\Admin\withdraw_public_listing( $asked );
check_assistant( ! str_contains( $editor(), $outdated ), 'withdrawing a current entry marks nothing' );
Catalogue\approve_listing( $asked, $details['title'], $details['author'], "Two\nlines" );

// Taking the page back in the assistant leaves the same mark.
Catalogue\approve_listing( $asked, $details['title'], $details['author'], 'Public words' );
$copy( $entry( 'Older words' ) );
$step( $asked, 'publish', array( 'page' => false ) );
check_assistant(
	null === Catalogue\public_listing( $asked ) && str_contains( $editor(), $outdated ),
	'the mark stays after the page is withdrawn in the assistant'
);
Catalogue\approve_listing( $asked, $details['title'], $details['author'], "Two\nlines" );

// A replaced file is named where the entry is confirmed again.
$replaced = static function () use ( $asked, $editor ): array {
	$screen = array(
		'base'    => admin_url( 'admin.php?page=publileaf' ),
		'done'    => '',
		'editor'  => '',
		'book'    => $asked,
		'title'   => '',
		'state'   => Assistant\read_state( $asked ),
		'step'    => 'publish',
		'reached' => 3,
		'notice'  => '',
	);
	ob_start();
	Assistant\render_publish_step( $screen );
	$step  = html_entity_decode( (string) ob_get_clean() );
	$notes = array();
	foreach ( array( $editor(), $step ) as $markup ) {
		preg_match( '/data-publileaf-hint="file"[^>]*>(?:<p>|<strong>)([^<]+)/', $markup, $note );
		$notes[] = $note[1] ?? '';
	}
	return $notes;
};
$both = static fn( string $note ): array => array( $note, $note );
check_assistant( $both( '' ) === $replaced(), 'an unchanged file raises no note' );
$before = Import\edition( $asked );
$store( $asked, basename( $fixture ) );
check_assistant( $both( __( 'The book file has changed since the last approval. Check it before you confirm.', 'publileaf' ) ) === $replaced(), 'a replaced file is named where the entry is confirmed again' );
Catalogue\approve_listing( $asked, $details['title'], $details['author'], "Two\nlines" );
check_assistant( $both( '' ) === $replaced(), 'the note ends with the next approval' );
// An entry approved before the files were noted.
delete_post_meta( $asked, Catalogue\REVIEWED_FILES_META );
check_assistant( $both( __( 'PubliLeaf has no note of which book file was there at the last approval. Check the file before you confirm.', 'publileaf' ) ) === $replaced(), 'an approval without a note of the file says so' );
Import\save_edition( $asked, $before );
Catalogue\approve_listing( $asked, $details['title'], $details['author'], "Two\nlines" );

// A refused form keeps saying that the entries may be older.
$notices = static function ( ?array $listing, array $open, array $earlier, bool $marked ): string {
	ob_start();
	PubliLeaf\Admin\render_entry_notices( $listing, $open, $earlier, $marked, true );
	return html_entity_decode( ob_get_clean() );
};
$older = $notices( $entry( 'Public words' ), array(), $entry( 'Older words' ), false );
check_assistant(
	str_contains( $older, 'notice-warning' ) && str_contains( $older, __( 'The entries in the assistant may be older than the public ones.', 'publileaf' ) )
		&& str_contains( $notices( null, $entry( 'Older words' ), array(), true ), $outdated ),
	'typed entries do not hide the warning about older ones'
);

// A book folder that cannot be locked does not stop the one-page editor; the assistant
// cannot save there either.
$lock = Import\edition_directory( $asked, true ) . '/.lock';
if ( file_exists( $lock ) ) {
	unlink( $lock );
}
symlink( '/dev/null', $lock );
check_assistant( 'ran' === PubliLeaf\Admin\with_book_lock( $asked, static fn(): string => 'ran' ), 'the editor works although the book cannot be locked' );
unlink( $lock );

// Without the source file nothing new appears, but taking back still works.
unlink( Import\edition_directory( $asked ) . '/' . Assistant\read_state( $asked )['digest'] . '.epub' );
check_assistant( '' === $step( $asked, 'publish', array( 'page' => false ) ) && array( false, false, false ) === $parts( $asked ), 'a part is taken back without the source file' );
Catalogue\approve_listing( $asked, ...array_values( Assistant\read_state( $asked )['progress']['details'] ) );
check_assistant(
	'publish_failed' === $step( $asked, 'publish', array( 'page' => false, 'cover' => true ) ) && array( false, false, false ) === $parts( $asked ),
	'a removed tick takes effect even when publishing fails for the missing file'
);
wp_delete_post( $asked, true );

// A description of which nothing is left after cleaning counts as none.
act_as( 0 );
( new WP_User( $author ) )->add_cap( 'publileaf_publish_books' );
act_as( $author );
$tagged = Catalogue\save_draft( 0, 'Tagged description fixture' );
$store( $tagged, basename( $fixture ) );
$step( $tagged, 'details', $details );
Import\generate_sample( $tagged, Assistant\read_state( $tagged )['digest'], array( 1 ) );
$default = sprintf( /* translators: %s: Book title. */ __( 'Cover of “%s”', 'publileaf' ), $details['title'] );
check_assistant(
	'' === $step( $tagged, 'publish', array( 'alt' => '<cover>' ) + $all ) && array( true, true, true ) === $parts( $tagged )
		&& Catalogue\public_cover( $tagged )['alt'] === $default,
	'a cover description made of markup only falls back to the title'
);
unlink( Import\edition_directory( $tagged ) . '/' . Assistant\read_state( $tagged )['digest'] . '.epub' );
check_assistant(
	'' === $step( $tagged, 'publish', array( 'page' => false, 'cover' => true, 'sample' => true ) ) && array( false, true, true ) === $parts( $tagged ),
	'taking the page back succeeds while what stays needs no file'
);
Catalogue\withdraw_cover( $tagged );
Catalogue\withdraw_sample( $tagged );
wp_delete_post( $tagged, true );
act_as( 0 );
( new WP_User( $author ) )->remove_cap( 'publileaf_publish_books' );

act_as( 0 );
( new WP_User( $author ) )->add_cap( 'publileaf_publish_books' );
act_as( $author );
$older = Catalogue\save_draft( 0, 'Earlier sample fixture' );
$store( $older, basename( $fixture ) );
$step( $older, 'details', $details );
Import\generate_sample( $older, Assistant\read_state( $older )['digest'], array( 1 ) );
$step( $older, 'publish', $all );
$store( $older, 'no-cover.epub' );
$step( $older, 'details', $details );
$step( $older, 'skip' );
unlink( Import\edition_directory( $older ) . '/' . Assistant\read_state( $older )['digest'] . '.epub' );
check_assistant(
	'' === $step( $older, 'publish', array( 'page' => false, 'sample' => true ) ) && array( false, true, true ) === $parts( $older ),
	'a sample of an earlier file that stays online needs no file either'
);
Catalogue\withdraw_cover( $older );
Catalogue\withdraw_sample( $older );
wp_delete_post( $older, true );
act_as( 0 );
( new WP_User( $author ) )->remove_cap( 'publileaf_publish_books' );

// A finished book opens in the view this account used last, the assistant at first.
act_as( $boss );
$row      = static function ( array $item ): string {
	ob_start();
	$item['online'] ? PubliLeaf\Admin\render_book_card( $item ) : PubliLeaf\Admin\render_book_row( $item );
	return html_entity_decode( ob_get_clean() );
};
$shelved  = Catalogue\save_draft( 0, 'View fixture' );
$finished = array( 'online' => true ) + Assistant\book_summary( get_post( $shelved ) );
$begun    = array( 'online' => false, 'waiting' => false, 'ready' => false ) + $finished;
$assisted = 'publileaf_step=resume';
$single   = 'page=publileaf&book=' . $shelved . '"';
check_assistant( str_contains( $row( $finished ), $assisted ), 'a finished book opens in the assistant at first' );
update_user_option( $boss, PubliLeaf\Admin\VIEW_OPTION, 'advanced' );
check_assistant(
	str_contains( $row( $finished ), $single ) && ! str_contains( $row( $finished ), $assisted ),
	'and in the one-page editor for who used that last'
);
check_assistant( str_contains( $row( $begun ), $assisted ), 'continuing an unfinished book stays in the assistant' );
check_assistant(
	str_contains( $row( array( 'ready' => true ) + $finished ), $assisted ),
	'checking a book opens the assistant, which approves all parts'
);
act_as( $author );
check_assistant( str_contains( $row( $finished ), $assisted ), 'the choice of one account does not move another' );
delete_user_option( $boss, PubliLeaf\Admin\VIEW_OPTION );
wp_delete_post( $shelved, true );

$suggest = static fn( array $sizes ): array => Import\suggested_positions( 'reflowable', count( $sizes ), $sizes );
check_assistant(
	array( 2 ) === $suggest( array( 1 => 0, 2 => 900, 3 => 900, 4 => 900, 5 => 900, 6 => 900 ) ),
	'a title page without text is not suggested'
);
check_assistant(
	array( 1, 2 ) === $suggest( array( 1 => 35, 2 => 900, 3 => 900, 4 => 900, 5 => 900, 6 => 900 ) ),
	'a title page of a few words does not stand for a chapter'
);
check_assistant(
	array( 3 ) === $suggest( array( 1 => 0, 2 => 5000, 3 => 400, 4 => 400 ) )
		&& array( 1 ) === $suggest( array( 1 => 35, 2 => 5000 ) ),
	'a chapter that is too long for a sample is passed over'
);
check_assistant(
	array() === $suggest( array( 1 => 0, 2 => 900 ) ),
	'a book whose only text is longer than a sample has nothing to suggest'
);
check_assistant(
	array( 1, 2, 3, 5 ) === $suggest( array( 1 => 35, 2 => 60, 3 => 150, 4 => 120 ) + array_fill( 5, 6, 3000 ) ),
	'a few short pages come along, and the chapter after them is still suggested'
);
check_assistant(
	array( 1, 2, 3 ) === $suggest( array_fill( 1, 20, 50 ) ),
	'a book of very short sections is offered like a book of pictures'
);
check_assistant(
	array( 2, 3 ) === $suggest( array( 1 => 0, 2 => 40, 3 => 3000 ) + array_fill( 4, 20, 25000 ) + array( 24 => 4000 ) ),
	'long chapters are never passed over to reach the end of the book'
);
check_assistant(
	array( 1, 2, 3, 4, 5 ) === Import\suggested_positions( 'reflowable', 9, array( 1 => 20, 2 => 400 ) + array_fill( 3, 6, 0 ) + array( 9 => 700 ), range( 3, 8 ) ),
	'a picture book with an imprint and an afterword suggests its picture pages'
);
check_assistant(
	array( 1, 2, 3 ) === Import\suggested_positions( 'fixed-layout', 6, array() )
		&& array( 1, 2 ) === Import\suggested_positions( 'comic-archive', 4, array() )
		&& array( 1 ) === Import\suggested_positions( 'page-document', 2, array() )
		&& array( 1, 2, 3 ) === $suggest( array_fill( 1, 6, 0 ) ),
	'a short book of pictures suggests more than its title page, never more than half'
);

// A book whose first section is a title page: marked, passed over, and the suggestion can be saved.
( new WP_User( $author ) )->add_cap( 'publileaf_publish_books' );
act_as( $author );
$titled = Catalogue\save_draft( 0, 'Title page fixture' );
$store( $titled, 'title-page.epub' );
$step( $titled, 'details', $details );
$screen_of = static function ( int $id, string $name ): array {
	return array(
		'base'    => admin_url( 'admin.php?page=publileaf-new' ),
		'done'    => admin_url( 'admin.php?page=publileaf' ),
		'editor'  => '',
		'book'    => $id,
		'title'   => 'Title page fixture',
		'state'   => Assistant\read_state( $id ),
		'step'    => $name,
		'reached' => 2,
		'notice'  => '',
	);
};
ob_start();
Assistant\render_sample_step( $screen_of( $titled, 'sample' ) );
$html = html_entity_decode( ob_get_clean() );
preg_match_all( '/value="(\d+)"[^>]*data-suggested/', $html, $ticked );
$cards = explode( '<li>', $html );
check_assistant(
	str_contains( $cards[1], __( 'No text', 'publileaf' ) ) && ! str_contains( $cards[2], __( 'No text', 'publileaf' ) ),
	'a section without text says so on its card'
);
check_assistant(
	array( '2' ) === $ticked[1]
		&& '' === refusal( static fn() => Import\generate_sample( $titled, Assistant\read_state( $titled )['digest'], array_map( 'intval', $ticked[1] ) ) ),
	'the suggestion for a book with a title page can be saved'
);
$plain = __( 'The sample shows your text without your own design, such as fonts and colours. Whoever buys the book gets your file unchanged.', 'publileaf' );
check_assistant( str_contains( $html, $plain ), 'the sample step of a text book says what happens to its design' );
Catalogue\withdraw_sample( $titled );
ob_start();
PubliLeaf\Admin\render_sample( $titled, Import\edition( $titled ), array(), false );
check_assistant( str_contains( ob_get_clean(), 'id="publileaf-units" name="units" maxlength="50000" class="regular-text" aria-describedby="publileaf-units-help" value="2"' ), 'the one-page editor suggests the same sections' );
check_assistant(
	array( 5, 6, 7 ) === Import\suggested_positions( 'reflowable', 20, array_fill( 1, 20, 0 ), range( 5, 12 ) ),
	'a book of pictures without any text suggests pages that show one'
);
$store( $titled, 'no-cover.epub' );
ob_start();
Assistant\render_details_step( $screen_of( $titled, 'details' ) );
$html = html_entity_decode( ob_get_clean() );
check_assistant(
	str_contains( $html, __( 'Your file has no cover picture.', 'publileaf' ) )
		&& str_contains( $html, __( 'To add one, give the book a cover picture in your writing program, export it again and upload the new file one step back.', 'publileaf' ) ),
	'a book without a cover picture says what to do'
);
$advice = Assistant\pdf_advice();
check_assistant( ! str_contains( $html, $advice ), 'an EPUB gets no advice about PDF files' );
$pdf_screen                               = $screen_of( $titled, 'details' );
$pdf_screen['state']['edition']['format'] = 'pdf';
ob_start();
Assistant\render_details_step( $pdf_screen );
check_assistant( str_contains( html_entity_decode( ob_get_clean() ), $advice ), 'a PDF gets the advice to use the manuscript' );

// Browser metadata is decoded before its individual fields are sanitized, including less-than signs.
$pdf_book = Catalogue\save_draft( 0, 'Browser PDF title fixture' );
$pdf_host = WP_CONTENT_DIR . '/mu-plugins/publileaf-test-pdf-title.php';
$expires  = time() + HOUR_IN_SECONDS;
$token    = WP_Session_Tokens::get_instance( $author )->create( $expires );
$cookies  = $_COOKIE;
try {
	if ( file_exists( $pdf_host ) || ! copy( __DIR__ . '/pdf-title-upload.php', $pdf_host ) ) {
		throw new RuntimeException( 'Could not install the temporary PDF title receiver.' );
	}
	$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $author, $expires, 'logged_in', $token );
	$boundary = 'publileaf-test-' . bin2hex( random_bytes( 12 ) );
	$fields   = array(
		'action'                   => 'publileaf_test_pdf_title',
		'book_id'                  => (string) $pdf_book,
		'_wpnonce'                 => wp_create_nonce( 'publileaf_test_pdf_title_' . $pdf_book ),
		Import\Browser_Pdf::INFO_FIELD => wp_json_encode( array( 'pages' => 6, 'title' => 'Tom <3 Book', 'author' => 'Fictional PDF author' ) ),
	);
	$body = '';
	foreach ( $fields as $name => $value ) {
		$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
	}
	$image = imagecreatetruecolor( 320, 480 );
	ob_start();
	imagejpeg( $image );
	$jpeg = ob_get_clean();
	imagedestroy( $image );
	foreach ( array( 'epub' => array( 'book.pdf', 'application/pdf', file_get_contents( dirname( $fixture ) . '/book.pdf' ) ), Import\Browser_Pdf::PAGE_FIELD . '[1]' => array( 'cover.jpg', 'image/jpeg', $jpeg ) ) as $name => $file ) {
		$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"{$file[0]}\"\r\nContent-Type: {$file[1]}\r\n\r\n{$file[2]}\r\n";
	}
	$response = wp_remote_post(
		admin_url( 'admin-post.php' ),
		array(
			'timeout' => 25,
			'headers' => array(
				'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
				'Cookie'       => AUTH_COOKIE . '=' . wp_generate_auth_cookie( $author, $expires, 'auth', $token ) . '; ' . LOGGED_IN_COOKIE . '=' . $_COOKIE[ LOGGED_IN_COOKIE ],
			),
			'body' => $body . "--$boundary--\r\n",
		)
	);
	$result = json_decode( wp_remote_retrieve_body( $response ), true );
	check_assistant(
		200 === wp_remote_retrieve_response_code( $response ) && ( $result['success'] ?? false )
			&& 'Tom <3 Book' === html_entity_decode( $result['data']['title'] ?? '', ENT_QUOTES, 'UTF-8' ),
		'a browser PDF upload preserves the title Tom <3 Book after field sanitization'
	);
} finally {
	$_COOKIE = $cookies;
	WP_Session_Tokens::get_instance( $author )->destroy( $token );
	if ( is_file( $pdf_host ) ) {
		unlink( $pdf_host );
	}
	wp_delete_post( $pdf_book, true );
}

$store( $titled, 'picture-book.epub' );
$step( $titled, 'details', $details );
ob_start();
Assistant\render_sample_step( $screen_of( $titled, 'sample' ) );
$html = html_entity_decode( ob_get_clean() );
preg_match_all( '/value="(\d+)"[^>]*data-suggested/', $html, $ticked );
check_assistant(
	! str_contains( $html, __( 'Most of your text is in sections longer than a reading sample may be. Split your book into shorter chapters and upload it again.', 'publileaf' ) ),
	'a picture book is not told to split its chapters'
);
check_assistant(
	array( '2', '3', '4' ) === $ticked[1]
		&& '' === refusal( static fn() => Import\generate_sample( $titled, Assistant\read_state( $titled )['digest'], array_map( 'intval', $ticked[1] ) ) ),
	'a picture book with a few words suggests picture pages that can be saved'
);
Catalogue\withdraw_sample( $titled );
$store( $titled, 'long-chapters.epub' );
$step( $titled, 'details', $details );
ob_start();
Assistant\render_sample_step( $screen_of( $titled, 'sample' ) );
check_assistant(
	! str_contains( html_entity_decode( ob_get_clean() ), __( 'Most of your text is in sections longer than a reading sample may be. Split your book into shorter chapters and upload it again.', 'publileaf' ) ),
	'long chapters can be selected without a message requiring the book to be split'
);
$store( $titled, 'small-pictures.epub' );
check_assistant(
	array() === Import\section_outline( $titled, Import\edition( $titled ) )['pictured'],
	'pictures too small for a sample are not suggested'
);
$store( $titled, 'comic.cbz' );
$step( $titled, 'details', $details );
ob_start();
Assistant\render_sample_step( $screen_of( $titled, 'sample' ) );
check_assistant( ! str_contains( html_entity_decode( ob_get_clean() ), $plain ), 'pictures of pages keep their design' );
wp_delete_post( $titled, true );

// Before choosing the sample, every page and section can be looked at, by the author only.
$seen = Catalogue\save_draft( 0, 'Preview fixture' );
$look = static function ( string $name ) use ( $seen, $store, $step, $details, $screen_of ): array {
	$store( $seen, $name );
	$step( $seen, 'details', $details );
	ob_start();
	Assistant\render_sample_step( $screen_of( $seen, 'sample' ) );
	$record = Import\edition( $seen );
	return array( html_entity_decode( (string) ob_get_clean() ), $record, count( $record['metadata']['spine'] ), Import\edition_directory( $seen ) . '/' . $record['digest'] . '.' . Import\edition_format( $record ) );
};
list( $html, $record, $count, $source ) = $look( 'reflowable.epub' );
$outline = Import\section_outline( $seen, $record );
check_assistant(
	$count === substr_count( $html, 'data-peek="frame"' ) && str_contains( $html, 'action=publileaf_page_preview' )
		&& $count === count( array_filter( $outline['excerpts'] ) ) && str_contains( $html, 'class="pla-excerpt"' ),
	'every section of text shows its first words and opens a preview'
);
$words = array();
for ( $position = 1; $position <= $count; $position++ ) {
	$words[] = Import\Epub_Inspector::preview( $source, $position )['text'] ?? '';
}
check_assistant( count( array_filter( $words ) ) === $count, 'every section can be previewed, also beyond what a sample may hold' );
list( $html, $record, $count, $source ) = $look( 'fixed-layout.epub' );
$pages = Import\section_outline( $seen, $record )['pages'];
check_assistant(
	$count === substr_count( $html, 'data-peek="image"' ) && $count === count( $pages )
		&& str_starts_with( Import\Epub_Inspector::picture( $source, $pages[ $count ][0], $pages[ $count ][1] ), "\xFF\xD8" ),
	'every page of a fixed layout has a picture'
);
list( $html, $record, $count, $source ) = $look( 'picture-book.epub' );
$outline = Import\section_outline( $seen, $record );
$first   = $outline['pictured'][0] ?? 0;
check_assistant(
	$first && str_contains( $html, 'thumbnail=1' )
		&& str_starts_with( Import\Epub_Inspector::picture( $source, $outline['pages'][ $first ][0], $outline['pages'][ $first ][1] ), "\xFF\xD8" ),
	'a section without text shows its picture'
);
list( $html, , $count ) = $look( 'comic.cbz' );
check_assistant( $count === substr_count( $html, 'data-peek="image"' ) && str_contains( $html, 'action=publileaf_preview_cover' ), 'every comic page has a picture' );
wp_delete_post( $seen, true );

// Going on without a sample is only offered while there is none, also from a page shown earlier.
$online = Catalogue\save_draft( 0, 'Online sample fixture' );
$store( $online, 'reflowable.epub' );
$step( $online, 'details', $details );
$step( $online, 'skip' );
$earlier = Assistant\read_state( $online )['revision'];
Import\generate_sample( $online, Assistant\read_state( $online )['digest'], array( 1 ) );
check_assistant(
	'stale' === refusal( static fn() => Assistant\save_step( $online, 'skip', $earlier, array() ) ),
	'an old page cannot go on without a sample once there is one'
);
$state = Assistant\read_state( $online );
Catalogue\approve_sample( $online, $state['digest'], hash( 'sha256', Catalogue\sample_snapshot( $state['sample'] ) ) );
$store( $online, 'no-cover.epub' );
$step( $online, 'details', $details );
ob_start();
Assistant\render_sample_step( $screen_of( $online, 'sample' ) );
$html = html_entity_decode( ob_get_clean() );
check_assistant(
	1 === preg_match( '/value="skip"[^>]*>' . preg_quote( __( 'Keep the sample that is online', 'publileaf' ), '/' ) . '</', $html )
		&& ! str_contains( $html, '>' . __( 'Continue without a sample', 'publileaf' ) . '<' ),
	'with a sample online the button says that it stays'
);
wp_delete_post( $online, true );
act_as( 0 );
( new WP_User( $author ) )->remove_cap( 'publileaf_publish_books' );
act_as( $author );
check_assistant(
	! str_contains( (string) file_get_contents( dirname( ( new ReflectionFunction( 'PubliLeaf\Assistant\render' ) )->getFileName() ) . '/assistant.css' ), '-reverse' ),
	'buttons keep one order for the eye and the keyboard'
);

check_assistant(
	array( 'publileaf_chosen' => '2,4' ) === Assistant\kept_ticks( 'sample_limit', array( '2', 'x', '4' ) )
		&& array() === Assistant\kept_ticks( 'stale', array( '2' ) )
		&& array() === Assistant\kept_ticks( 'edition_changed', array( '2' ) )
		&& array() === Assistant\kept_ticks( 'sample_limit', range( 1, 101 ) ),
	'refused ticks come back only for the same file and only in a short address'
);

// A file that cannot be counted is not read again on every view.
$counted = Catalogue\save_draft( 0, 'Uncounted fixture' );
$broken  = str_repeat( 'a', 64 );
$record  = array(
	'digest'   => $broken,
	'format'   => 'epub',
	'metadata' => array( 'profile' => 'reflowable' ),
);
delete_transient( 'publileaf_outline_' . $broken );
check_assistant(
	array() === Import\section_outline( $counted, $record )['names'] && false === get_transient( 'publileaf_outline_' . $broken ),
	'a missing file is looked for again'
);
$stored = Import\edition_directory( $counted, true ) . '/' . $broken . '.epub';
file_put_contents( $stored, 'not a book' );
check_assistant(
	array() === Import\section_outline( $counted, $record )['sizes'] && array() === get_transient( 'publileaf_outline_' . $broken ),
	'a file that cannot be counted is not read on every view'
);
unlink( $stored );
delete_transient( 'publileaf_outline_' . $broken );
wp_delete_post( $counted, true );

check_assistant(
	'Prologue' === Assistant\section_label( 'reflowable', 2, array( 'title' => 'Prologue' ) )
		/* translators: %d: Position in reading order. */
		&& sprintf( __( 'Page %d', 'publileaf' ), 2 ) === Assistant\section_label( 'comic-archive', 2, array( 'title' => 'Prologue' ) ),
	'a text section is named after its heading, a page after its number'
);

// A form rendered before an update must still be accepted after it.
$saved = array(
	'details'         => array(
		'title'   => 'T',
		'author'  => '',
		'summary' => '',
	),
	'details_edition' => 'd',
);
check_assistant(
	hash( 'sha256', '["d",{"title":"T","author":"","summary":""},"d",null,[]]' ) === Assistant\revision( $saved, 'd', array() )
		&& '_publileaf_wizard' === Assistant\PROGRESS_META,
	'saved progress keeps its place and fingerprint'
);

$files = Assistant\accepted_files();
check_assistant(
	array( 'epub', 'cbz' ) === array_slice( $files['extensions'], 0, 2 )
		&& in_array( 'pdf', $files['extensions'], true )
		&& min( Import\Book_Archive::MAX_ARCHIVE_BYTES, wp_max_upload_size() ) === $files['max_bytes'],
	'Accepted files should include EPUB, CBZ and PDF'
);

// An account of its own, so the list holds exactly these books.
act_as( 0 );
$lister = wp_insert_user(
	array(
		'user_login' => 'lister_test',
		'user_pass'  => 'only-a-disposable-test',
		'user_email' => 'lister_test@example.invalid',
		'role'       => 'publileaf_creator',
	)
);
act_as( $lister );
$older = Catalogue\save_draft( 0, 'Older list fixture' );
$newer = Catalogue\save_draft( 0, 'Newer list fixture' );
global $wpdb;
foreach ( array( $older => '2020-01-01 00:00:00', $newer => '2021-01-01 00:00:00' ) as $id => $time ) {
	$wpdb->update( $wpdb->posts, array( 'post_modified' => $time, 'post_modified_gmt' => $time ), array( 'ID' => $id ) );
	clean_post_cache( $id );
}
$list = Assistant\book_list();
check_assistant( array( $newer, $older ) === array_column( $list['books'], 'id' ) && 1 === $list['pages'], 'the book list holds only own books, latest work first' );
$entry = $list['books'][0];
check_assistant(
	'Newer list fixture' === $entry['title'] && false === $entry['online'] && 'upload' === $entry['step'] && '' !== $entry['hint'] && '' === $entry['cover']
		&& '' !== $entry['next'] && ! $entry['ready'],
	'a listed book says where it stands'
);
check_assistant(
	array() === Assistant\book_list( 1, 'online' )['books'] && 2 === count( Assistant\book_list( 1, 'offline' )['books'] ),
	'the list can be narrowed to online or offline books'
);
act_as( get_user_by( 'login', 'subscriber_test' )->ID );
check_assistant(
	array(
		'books' => array(),
		'pages' => 0,
	) === Assistant\book_list(),
	'an account without access gets an empty list'
);

act_as( $lister );
wp_delete_post( $older, true );
wp_delete_post( $newer, true );
act_as( $author );
wp_delete_post( $book, true );

// The finished screen speaks to authors: no shortcode there. Administrators keep a way to it.
act_as( 0 );
( new WP_User( $author ) )->add_cap( 'publileaf_publish_books' );
act_as( $author );
$shown = Catalogue\save_draft( 0, 'Finished fixture' );
$store( $shown, 'comic.cbz' );
$step( $shown, 'details', $details );
$step( $shown, 'skip' );
$step( $shown, 'publish', $all );
$editor_url = admin_url( 'admin.php?page=publileaf&book=' . $shown );
$finished   = static function () use ( $shown, $editor_url ): string {
	ob_start();
	Assistant\render_done(
		array(
			'book'   => $shown,
			'state'  => Assistant\read_state( $shown ),
			'title'  => 'Finished fixture',
			'done'   => admin_url( 'admin.php?page=publileaf' ),
			'editor' => $editor_url,
		)
	);
	return html_entity_decode( ob_get_clean() );
};
$html       = $finished();
check_assistant( str_contains( $html, __( 'Your book is online', 'publileaf' ) ) && ! str_contains( $html, '[publileaf_book' ), 'the finished screen shows an author no shortcode' );
act_as( $boss );
ob_start();
PubliLeaf\Admin\render_public_listing( $shown );
$entry_form = html_entity_decode( ob_get_clean() );
check_assistant(
	! str_contains( $finished(), '[publileaf_book' ) && str_contains( $finished(), 'source_book=' . $shown ) && str_contains( $entry_form, '[publileaf_book id="' . $shown . '"]' ),
	'an administrator reaches the page templates from there and the shortcode in the one-page editor'
);

// Freeing more than half of a book is allowed, with a word about it.
act_as( $author );
$many = Catalogue\save_draft( 0, 'Generous fixture' );
$store( $many, 'comic.cbz' );
$step( $many, 'details', $details );
$sample_screen = static function ( int $id ): string {
	ob_start();
	Assistant\render_sample_step(
		array(
			'base'    => admin_url( 'admin.php?page=publileaf-new' ),
			'done'    => admin_url( 'admin.php?page=publileaf' ),
			'editor'  => '',
			'book'    => $id,
			'title'   => 'Generous fixture',
			'state'   => Assistant\read_state( $id ),
			'step'    => 'sample',
			'reached' => 2,
			'notice'  => '',
		)
	);
	return html_entity_decode( ob_get_clean() );
};
$hint          = '>' . __( 'That is more than half of your book. You can still continue.', 'publileaf' ) . '<';
Import\generate_sample( $many, Assistant\read_state( $many )['digest'], array( 1, 2, 3 ) );
check_assistant( ! str_contains( $sample_screen( $many ), $hint ), 'half of a book passes without a word' );
Import\generate_sample( $many, Assistant\read_state( $many )['digest'], array( 1, 2, 3, 4 ) );
$html = $sample_screen( $many );
check_assistant( str_contains( $html, $hint ) && str_contains( $html, 'name="publileaf_sections[]"' ), 'more than half is pointed out, and can still be saved' );
check_assistant( str_contains( $html, 'data-busy="' . __( 'Please wait …', 'publileaf' ) . '"' ), 'a step form says what to show while it is sent' );
check_assistant( str_contains( $html, 'data-message="' . esc_attr__( 'That is more than half of your book. You can still continue.', 'publileaf' ) . '"' ), 'the half-warning carries the right message' );
$store( $many, basename( $fixture ) );
$step( $many, 'details', $details );
check_assistant( ! str_contains( $sample_screen( $many ), 'pla-share-hint' ), 'a text book is limited by its text instead' );
act_as( 0 );
wp_delete_post( $many, true );
wp_delete_post( $shown, true );
( new WP_User( $author ) )->remove_cap( 'publileaf_publish_books' );

// Whoever manages nothing but books lands on them after signing in.
$signs_in = static fn( int $user, string $asked = '' ): string => (string) apply_filters( 'login_redirect', '' === $asked ? admin_url() : $asked, $asked, get_user_by( 'id', $user ) );
$library  = admin_url( 'admin.php?page=publileaf' );
$clerk    = wp_insert_user(
	array(
		'user_login' => 'clerk_test',
		'user_pass'  => 'only-a-disposable-test',
		'user_email' => 'clerk_test@example.invalid',
		'role'       => 'publileaf_creator',
	)
);
check_assistant(
	$library === $signs_in( $clerk ) && $library === $signs_in( $clerk, admin_url() ) && $library === $signs_in( $clerk, 'wp-admin/' ),
	'an account with nothing but books signs in to its books'
);
( new WP_User( $clerk ) )->add_cap( 'publileaf_publish_books' );
check_assistant( $library === $signs_in( $clerk ), 'the right to publish books changes nothing about that' );
check_assistant( admin_url( 'profile.php' ) === $signs_in( $clerk, admin_url( 'profile.php' ) ), 'a page that was asked for wins' );
check_assistant(
	admin_url() === $signs_in( get_user_by( 'login', 'admin_test' )->ID ) && admin_url() === $signs_in( get_user_by( 'login', 'subscriber_test' )->ID )
		&& admin_url() === apply_filters( 'login_redirect', admin_url(), '', new WP_Error( 'incorrect_password' ) ),
	'others land where they did before'
);
$welcome = static fn(): string => home_url( '/welcome/' );
add_filter( 'login_redirect', $welcome, 5 );
check_assistant( home_url( '/welcome/' ) === $signs_in( $clerk ), 'a page another plugin chose stays' );
remove_filter( 'login_redirect', $welcome, 5 );
// A right that exists only while it is asked for, as for a network administrator.
$granted = static fn( array $has ): array => array( 'edit_posts' => true ) + $has;
add_filter( 'user_has_cap', $granted );
check_assistant( admin_url() === $signs_in( $clerk ), 'a right that is granted on the spot counts as well' );
remove_filter( 'user_has_cap', $granted );
( new WP_User( $clerk ) )->add_cap( 'edit_posts' );
check_assistant( admin_url() === $signs_in( $clerk ), 'an account that manages something else keeps the usual page' );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $clerk );

// The ISBN is entered with the other details and, like them, is public only after approval.
check_assistant(
	'9783161484100' === Catalogue\normalize_isbn( "ISBN-13: 978\u{2013}3\u{00A0}16-148410-0" )
		&& '316148410X' === Catalogue\normalize_isbn( 'isbn 3-16-148410-x' )
		&& null === Catalogue\normalize_isbn( '978-3-16-148410-1' ) && null === Catalogue\normalize_isbn( 'ISBN' ),
	'an ISBN is read as it is usually copied, and a mistyped one is not'
);
$entered   = static fn( int $id ): ?string => Assistant\progress( $id )['details']['isbn'] ?? null;
$listed    = static fn( int $id, string $key ): mixed => Catalogue\public_listing( $id )[ $key ] ?? null;
$editor_of = static function ( int $id ): string {
	ob_start();
	PubliLeaf\Admin\render_public_listing( $id );
	return html_entity_decode( (string) ob_get_clean() );
};
$details_of = static function ( int $id, string $notice ): string {
	$screen = array(
		'base'    => home_url( '/' ),
		'done'    => home_url( '/' ),
		'editor'  => '',
		'book'    => $id,
		'title'   => 'ISBN fixture',
		'state'   => Assistant\read_state( $id ),
		'step'    => 'details',
		'reached' => 1,
		'notice'  => $notice,
	);
	ob_start();
	Assistant\render_details_step( $screen );
	return html_entity_decode( (string) ob_get_clean() );
};
$page = array( 'page' => true );

act_as( $author );
$numbered = Catalogue\save_draft( 0, 'ISBN fixture' );
$store( $numbered, 'no-cover.epub' );
check_assistant(
	'invalid_isbn' === $step( $numbered, 'details', array( 'isbn' => '978-3-16-148410-1' ) + $details ) && ! isset( Assistant\progress( $numbered )['details'] ),
	'a mistyped ISBN is refused and nothing is saved'
);
check_assistant(
	'' === $step( $numbered, 'details', array( 'isbn' => ' ISBN 978-3-16-148410-0 ' ) + $details ) && '9783161484100' === $entered( $numbered )
		&& null === Catalogue\public_listing( $numbered ),
	'an author without the publish permission enters the ISBN, which is not public by that'
);
$step( $numbered, 'skip' );
$step( $numbered, 'request' );
act_as( $boss );
check_assistant( 1 === preg_match( '/name="listing_isbn"[^>]*value="9783161484100"/', $editor_of( $numbered ) ), 'the one-page editor offers the ISBN that waits for approval' );
$shown = Assistant\read_state( $numbered )['shown'];
check_assistant(
	'' === refusal( static fn() => Assistant\save_step( $numbered, 'publish', $shown, $page ) ) && '9783161484100' === $listed( $numbered, 'isbn' )
		&& '' === refusal( static fn() => Assistant\save_step( $numbered, 'publish', $shown, $page ) ) && array() === Assistant\unpublished_details( $numbered ),
	'approving in the assistant publishes the ISBN, also when the form is sent twice'
);

Catalogue\approve_listing( $numbered, $details['title'], $details['author'], '', array( 'isbn' => '9783161484100', 'series' => 'Garden books' ) );
Assistant\remember_details( $numbered );
$step( $numbered, 'details', array( 'isbn' => '3-16-148410-X' ) + $details );
$step( $numbered, 'publish', $page );
check_assistant( '316148410X' === $listed( $numbered, 'isbn' ) && 'Garden books' === $listed( $numbered, 'series' ), 'a changed ISBN replaces the old one and the other details stay' );
$step( $numbered, 'details', array( 'isbn' => '' ) + $details );
$step( $numbered, 'publish', $page );
check_assistant(
	null === $listed( $numbered, 'isbn' ) && 'Garden books' === $listed( $numbered, 'series' ) && array() === Assistant\unpublished_details( $numbered ),
	'an emptied field takes the ISBN off the page'
);
Catalogue\approve_listing( $numbered, $details['title'], $details['author'], '', array( 'isbn' => '9783161484100' ) );
Assistant\remember_details( $numbered );
$step( $numbered, 'details', $details );
$step( $numbered, 'publish', $page );
check_assistant( '9783161484100' === $listed( $numbered, 'isbn' ), 'a form without the field keeps the ISBN' );
$step( $numbered, 'details', array( 'isbn' => '9783161484100' ) + $details );
Catalogue\approve_listing( $numbered, $details['title'], $details['author'], '', array() );
Assistant\remember_details( $numbered );
check_assistant(
	'' === $entered( $numbered ) && array() === Assistant\unpublished_details( $numbered ),
	'an ISBN removed in the one-page editor does not come back from the assistant'
);

Catalogue\approve_listing( $numbered, $details['title'], $details['author'], '', array( 'isbn' => '9783161484100' ) );
Assistant\remember_details( $numbered );
check_assistant( 1 === preg_match( '/name="publileaf_isbn"[^>]*value="9783161484100"/', $details_of( $numbered, '' ) ), 'the details step shows the ISBN' );
Assistant\keep_typed_details(
	$numbered,
	array(
		'title'   => 'Typed title',
		'author'  => 'Typed name',
		'summary' => 'Typed words',
		'isbn'    => '12345',
	)
);
$form = $details_of( $numbered, 'invalid_isbn' );
check_assistant(
	str_contains( $form, 'value="Typed title"' ) && str_contains( $form, 'value="12345"' ) && str_contains( $form, '>Typed words</textarea>' )
		&& ! str_contains( $details_of( $numbered, '' ), 'Typed title' ),
	'a refused step comes back with what was typed, and only then'
);

// A mistyped ISBN does not hide that the entries were changed meanwhile.
$old = Assistant\read_state( $numbered )['revision'];
$step( $numbered, 'details', array( 'title' => 'Changed elsewhere' ) + $details );
check_assistant(
	'stale' === refusal( static fn() => Assistant\save_step( $numbered, 'details', $old, array( 'isbn' => '12345' ) + $details ) )
		&& 'Changed elsewhere' === Assistant\progress( $numbered )['details']['title'],
	'an old form with a mistyped ISBN is refused as old'
);
// A draft saved before the field existed learns the ISBN from the next approval in the one-page editor.
$progress = Assistant\progress( $numbered );
unset( $progress['details']['isbn'] );
update_post_meta( $numbered, Assistant\PROGRESS_META, wp_slash( $progress ) );
$old  = Assistant\read_state( $numbered )['revision'];
$kept = $progress['details'];
Catalogue\approve_listing( $numbered, $kept['title'], $kept['author'], $kept['summary'], array( 'isbn' => '9783161484100' ) );
Assistant\remember_details( $numbered );
check_assistant(
	'9783161484100' === $entered( $numbered )
		&& 'stale' === refusal( static fn() => Assistant\save_step( $numbered, 'details', $old, array( 'isbn' => '' ) + $details ) ),
	'a form from before an approval in the editor cannot take the ISBN off again'
);
ob_start();
PubliLeaf\Admin\render_entry_notices( Catalogue\public_listing( $numbered ), array( 'isbn' => '' ) + $details, array(), false, true );
check_assistant(
	1 === preg_match( '/<dt><strong>ISBN<\/strong><\/dt>\s*<dd>–<\/dd>/u', html_entity_decode( (string) ob_get_clean() ) ),
	'the editor shows that the assistant took the ISBN off'
);
check_assistant(
	'9783161484100' === Catalogue\normalize_isbn( 'ISBN 13: 978-3-16-148410-0' )
		&& '9783161484100' === Catalogue\normalize_isbn( 'ISBN13: 9783161484100' )
		&& '316148410X' === Catalogue\normalize_isbn( 'ISBN 10: 3-16-148410-X' )
		&& '9783161484100' === Catalogue\normalize_isbn( "ISBN\u{2011}13: 978\u{00AD}3161\u{200B}484100\u{200E}" ),
	'an ISBN copied from a web page or a PDF is read'
);
check_assistant(
	'' === $step( $numbered, 'details', array( 'isbn' => "\u{00A0}\u{200B}" ) + $details ) && '' === $entered( $numbered ),
	'a field that only looks empty is empty'
);
$step( $numbered, 'details', array( 'isbn' => '316148410X' ) + $details );
$step( $numbered, 'details', array( 'summary' => 'Without the field' ) + $details );
check_assistant( '316148410X' === $entered( $numbered ), 'a form without the field keeps an ISBN that is not public yet' );
Catalogue\withdraw_listing( $numbered );
wp_delete_post( $numbered, true );

// Where the draft has no ISBN of its own the form shows the public one, so it is old once that changes.
act_as( $author );
$fresh = Catalogue\save_draft( 0, 'ISBN seen fixture' );
$store( $fresh, 'no-cover.epub' );
$seen = Assistant\read_state( $fresh )['revision'];
act_as( $boss );
Catalogue\approve_listing( $fresh, $details['title'], $details['author'], '', array( 'isbn' => '9783161484100' ) );
Assistant\remember_details( $fresh );
check_assistant(
	'stale' === refusal(
		static fn() => Assistant\save_step(
			$fresh,
			'details',
			$seen,
			array(
				'isbn'      => '',
				'isbn_seen' => '',
			) + $details
		)
	) && ! isset( Assistant\progress( $fresh )['details'] ),
	'a form that showed no ISBN cannot take off one added meanwhile'
);
Catalogue\approve_listing( $fresh, $details['title'], $details['author'], '', array() );
$kept = array(
	'isbn'      => '9783161484100',
	'isbn_seen' => '9783161484100',
) + $details;
check_assistant(
	'stale' === refusal( static fn() => Assistant\save_step( $fresh, 'details', $seen, $kept ) ),
	'a form that showed an ISBN cannot bring it back after it was removed'
);
$typed = array(
	'isbn'      => '316148410X',
	'isbn_seen' => '',
) + $details;
check_assistant(
	'' === refusal( static fn() => Assistant\save_step( $fresh, 'details', $seen, $typed ) )
		&& '' === refusal( static fn() => Assistant\save_step( $fresh, 'details', $seen, $typed ) )
		&& '316148410X' === $entered( $fresh ),
	'a current form is saved, also when it is sent twice'
);
check_assistant(
	1 === preg_match( '/name="publileaf_isbn_seen" value="316148410X"/', $details_of( $fresh, '' ) ),
	'the form names the ISBN it shows'
);
wp_delete_post( $fresh, true );

// Only an empty field means that there is no ISBN.
check_assistant(
	'' === Catalogue\read_isbn( " \u{00A0}\u{200B}" ) && '9783161484100' === Catalogue\read_isbn( 'ISBN-13: 978-3-16-148410-0' )
		&& null === Catalogue\read_isbn( '<x>' ) && null === Catalogue\read_isbn( "\xC3\x28" )
		&& null === Catalogue\read_isbn( str_repeat( ' ', 200 ) . '9783161484100' )
		&& null === Catalogue\detail_fields( array( 'isbn' => '<x>' ) ),
	'an entry that cannot be read is refused and not taken as no ISBN'
);
act_as( $author );
$removal = Catalogue\save_draft( 0, 'ISBN removal fixture' );
$store( $removal, 'no-cover.epub' );
$step( $removal, 'details', array( 'isbn' => '9783161484100' ) + $details );
check_assistant(
	'invalid_isbn' === $step( $removal, 'details', array( 'isbn' => '<x>' ) + $details ) && '9783161484100' === $entered( $removal ),
	'such an entry leaves the saved ISBN as it is'
);
$step( $removal, 'skip' );
act_as( $boss );
$step( $removal, 'publish', $page );
$preview_of = static function ( int $id ): string {
	$screen = array(
		'base'    => home_url( '/' ),
		'done'    => home_url( '/' ),
		'editor'  => '',
		'book'    => $id,
		'title'   => 'ISBN removal fixture',
		'state'   => Assistant\read_state( $id ),
		'step'    => 'publish',
		'reached' => 3,
		'notice'  => '',
	);
	ob_start();
	Assistant\render_publish_step( $screen );
	return html_entity_decode( (string) ob_get_clean() );
};
Assistant\keep_typed_details( $removal, array( 'summary' => str_repeat( 'ä', 6000 ) ) );
check_assistant( 5000 === mb_strlen( Assistant\typed_details( $removal )['summary'] ?? '' ), 'a refused entry is kept cut to a bounded length' );
$notice = sprintf( __( 'Your changes take the ISBN %s off the book page.', 'publileaf' ), '9783161484100' );
$before = $preview_of( $removal );
$step( $removal, 'details', array( 'isbn' => '' ) + $details );
check_assistant(
	'9783161484100' === $listed( $removal, 'isbn' ) && ! str_contains( $before, $notice ) && str_contains( $preview_of( $removal ), $notice ),
	'the publish step says that the public ISBN is taken off'
);
delete_transient( Assistant\typed_details_key( $removal ) );
Catalogue\withdraw_listing( $removal );
wp_delete_post( $removal, true );


// Emails about approval, and sending a book back with a reason.
$mails   = array();
$collect = static function ( $sent, array $mail ) use ( &$mails ): bool {
	$mails[] = $mail;
	return true;
};
add_filter( 'pre_wp_mail', $collect, 10, 2 );
$admin = get_user_by( 'login', 'admin_test' )->ID;
act_as( $author );
$returned = Catalogue\save_draft( 0, 'Returned fixture' );
$store( $returned, 'no-cover.epub' );
$answer = static function ( string $operation, array $input = array(), ?string $revision = null ) use ( $returned ): string {
	$read       = Assistant\read_state( $returned );
	$revision ??= in_array( $operation, array( 'request', 'publish', 'return' ), true ) ? $read['shown'] : $read['revision'];
	$event      = '';
	$refused    = refusal(
		static function () use ( $returned, $operation, $input, $revision, &$event ): void {
			$event = Assistant\save_step( $returned, $operation, $revision, $input );
		}
	);
	Assistant\send_mails( $returned, $event, 'https://books.example.invalid/step' );
	return '' !== $refused ? $refused : $event;
};
$screen_for = static function ( string $notice = '' ) use ( $returned ): string {
	ob_start();
	Assistant\render_publish_step(
		array(
			'base'    => home_url( '/' ),
			'done'    => home_url( '/' ),
			'editor'  => '',
			'book'    => $returned,
			'title'   => 'Returned fixture',
			'state'   => Assistant\read_state( $returned ),
			'step'    => 'publish',
			'reached' => 3,
			'notice'  => $notice,
		)
	);
	return html_entity_decode( (string) ob_get_clean() );
};
$answer( 'details', array( 'title' => 'Tom & Söhne' ) + $details );
$answer( 'skip' );
check_assistant( array() === $mails && 'forbidden' === $answer( 'return', array( 'reason' => 'x' ) ), 'an author cannot send a book back, and earlier steps send no email' );

check_assistant( 'requested' === $answer( 'request' ), 'saving for approval is reported' );
$to = array_column( $mails, 'to' );
check_assistant(
	in_array( 'admin_test@example.invalid', $to, true )
		&& ! array_intersect( array( 'reader_one@example.invalid', 'reader_two@example.invalid', 'subscriber_test@example.invalid' ), $to )
		&& str_contains( $mails[0]['subject'], '„Tom & Söhne“ wartet auf deine Freigabe' )
		&& str_contains( $mails[0]['message'], 'https://books.example.invalid/step' ),
	'everybody who can approve gets an email of their own, and nobody else'
);
$mails = array();
check_assistant( '' === $answer( 'request' ) && array() === $mails, 'saving the same version again sends no second email' );
$answer( 'details', array( 'title' => 'Tom & Söhne 2' ) + $details );
check_assistant( 'requested' === $answer( 'request' ) && array() === $mails, 'a quick correction does not write to everybody again' );

act_as( $admin );
check_assistant( str_contains( $screen_for(), 'name="publileaf_reason"' ), 'whoever approves can send the book back' );
check_assistant(
	'missing_reason' === $answer( 'return', array( 'reason' => "  \n" ) )
		&& 'stale' === $answer( 'return', array( 'reason' => 'x' ), str_repeat( '0', 64 ) ),
	'sending back needs a reason and the current version'
);
$seen = Assistant\read_state( $returned )['shown'];
update_user_option( $author, 'publileaf_interface_language', 'lb_LU' );
check_assistant( 'returned' === $answer( 'return', array( 'reason' => "Bitte <b>Titel</b> kürzen\nund neu speichern" ), $seen ), 'a waiting book is sent back' );
check_assistant(
	1 === count( $mails ) && 'reader_one@example.invalid' === $mails[0]['to'] && str_contains( $mails[0]['subject'], 'gouf un dech zréckginn' )
		&& str_contains( $mails[0]['message'], "Bitte Titel kürzen\nund neu speichern" ) && 'Meine Bücher' === __( 'My books', 'publileaf' ),
	'the author gets the reason, in their own language'
);
delete_user_option( $author, 'publileaf_interface_language' );
check_assistant( '' === $answer( 'return', array( 'reason' => "Bitte Titel kürzen\nund neu speichern" ), $seen ) && 1 === count( $mails ), 'sending the same answer twice is one answer' );
check_assistant( ! str_contains( $screen_for(), 'name="publileaf_reason"' ) && 'stale' === $answer( 'return', array( 'reason' => 'other' ) ), 'a book that no longer waits cannot be sent back' );
Assistant\keep_typed_details( $returned, array( 'reason' => 'Mein langer Text' ) );
check_assistant(
	str_contains( $screen_for( 'stale' ), '<textarea readonly rows="4">Mein langer Text</textarea>' ) && ! str_contains( $screen_for(), 'Mein langer Text' ),
	'a reason written while the book changed can still be copied'
);
delete_transient( Assistant\typed_details_key( $returned ) );
check_assistant( null === Catalogue\public_listing( $returned ) && ! Assistant\is_waiting( Assistant\read_state( $returned ) ), 'sending back publishes nothing' );

act_as( $author );
$html = $screen_for();
check_assistant(
	str_contains( $html, 'Bitte Titel kürzen<br />' ) && str_contains( $html, 'value="request"' )
		&& __( 'Sent back to you: open the book to read why', 'publileaf' ) === Assistant\book_summary( get_post( $returned ) )['hint'],
	'the author sees the reason with the book and in the list'
);
$mails = array();
check_assistant( 'requested' === $answer( 'request' ) && $mails && ! str_contains( $screen_for(), 'Bitte Titel kürzen' ), 'asking again after an answer writes again and takes the reason away' );

$mails = array();
act_as( $admin );
check_assistant( 'approved' === $answer( 'publish', array( 'page' => true ) ), 'publishing a waiting book is reported' );
check_assistant(
	1 === count( $mails ) && 'reader_one@example.invalid' === $mails[0]['to'] && str_contains( $mails[0]['message'], Catalogue\book_page_url( $returned ) ),
	'the author gets the address of the book page'
);
check_assistant( '' === $answer( 'publish', array( 'page' => true ) ) && 1 === count( $mails ), 'saving a public book again writes to nobody' );
add_filter( 'publileaf_approval_mail', '__return_false' );
act_as( $author );
$answer( 'details', array( 'title' => 'Quiet' ) + $details );
check_assistant( 'requested' === $answer( 'request' ) && 1 === count( $mails ), 'a website can switch the emails off' );
remove_filter( 'publileaf_approval_mail', '__return_false' );

// Stored text can hold HTML characters, and one author cannot fill the mailboxes.
$mails = array();
$hour  = 'publileaf_asks_' . $author . '_' . gmdate( 'YmdH' );
wp_update_user( array( 'ID' => $author, 'display_name' => 'Tom &amp; Co' ) );
$answer( 'details', array( 'title' => 'Limit' ) + $details );
delete_transient( 'publileaf_asked_' . $returned );
delete_transient( $hour );
check_assistant( 'requested' === $answer( 'request' ) && $mails && str_contains( $mails[0]['message'], 'Tom & Co hat das Buch' ), 'an email shows names as plain text' );
$mails = array();
$answer( 'details', array( 'title' => 'Limit 2' ) + $details );
delete_transient( 'publileaf_asked_' . $returned );
set_transient( $hour, Assistant\MOST_REQUESTS, HOUR_IN_SECONDS );
check_assistant( 'requested' === $answer( 'request' ) && array() === $mails, 'an author who asks very often is saved but not written about' );
delete_transient( $hour );
remove_filter( 'pre_wp_mail', $collect );
act_as( $admin );
Catalogue\withdraw_listing( $returned );
wp_delete_post( $returned, true );
