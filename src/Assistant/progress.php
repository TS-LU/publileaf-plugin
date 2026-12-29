<?php
/**
 * The rules of the book assistant: how far a book is and what may be saved next.
 *
 * Screens call these functions. save_step() and book_state() check the permission and the book
 * themselves. The other readers trust the caller to have checked that the current user may
 * edit the book, for example with Catalogue\editable_draft().
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Assistant;

use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

const PROGRESS_META = '_publileaf_wizard';
const STEPS         = array( 'upload', 'details', 'sample', 'publish' );

/**
 * The step each save operation belongs to.
 */
const OPERATIONS = array(
	'details' => 'details',
	'skip'    => 'sample',
	'request' => 'publish',
	'return'  => 'publish',
	'publish' => 'publish',
);

/**
 * What only somebody who may publish can do.
 */
const REVIEWS = array( 'publish', 'return' );

/**
 * The saved choices of a book. Callers have checked access to the book.
 *
 * @param int $book_id Draft.
 */
function progress( int $book_id ): array {
	$progress = get_post_meta( $book_id, PROGRESS_META, true );
	return is_array( $progress ) ? $progress : array();
}

/**
 * Fingerprint of the saved content of a book: its file, details and reading sample.
 *
 * @param array  $progress Saved choices.
 * @param string $digest   Edition fingerprint.
 * @param array  $sample   Private reading sample.
 */
function revision( array $progress, string $digest, array $sample ): string {
	return hash( 'sha256', wp_json_encode( array( $digest, $progress['details'] ?? null, $progress['details_edition'] ?? null, $progress['skip_edition'] ?? null, $sample ), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) );
}

/**
 * The ISBN the details step shows: the one entered there, otherwise the public one.
 *
 * @param int   $book_id  Draft the caller checked.
 * @param array $progress Saved choices.
 */
function shown_isbn( int $book_id, array $progress ): string {
	return $progress['details']['isbn'] ?? Catalogue\public_listing( $book_id )['isbn'] ?? '';
}

/**
 * Fingerprint of the publish step: the content together with what is public and what was
 * declined. A form shown before somebody published or withdrew a part no longer matches,
 * and neither does one shown for a file of another type.
 *
 * @param int    $book_id  Draft.
 * @param string $revision Fingerprint of the content, see revision().
 * @param array  $progress Saved choices.
 */
function shown_revision( int $book_id, string $revision, array $progress ): string {
	$public = array_map(
		static fn( string $key ): mixed => get_post_meta( $book_id, $key, true ),
		array( Catalogue\PUBLIC_LISTING_META, Catalogue\PUBLIC_COVER_META, Catalogue\PUBLIC_SAMPLE_META )
	);
	$shown  = array( $revision, $public, $progress['declined'] ?? null, Import\edition( $book_id )['format'] ?? null );
	$mark   = cover_mark( $book_id );
	if ( '' !== $mark ) {
		$shown[] = $mark;
	}
	return hash( 'sha256', wp_json_encode( $shown, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) );
}

/**
 * Fingerprint of a cover that came from the browser, or an empty string. See Browser_Pdf.
 *
 * @param int $book_id Draft.
 */
function cover_mark( int $book_id ): string {
	$edition = Import\edition( $book_id );
	return $edition && 'pdf' === Import\edition_format( $edition ) ? Import\Browser_Pdf::cover_mark( $book_id, $edition['digest'] ) : '';
}

/**
 * The first step that still needs work.
 *
 * @param array  $progress Saved choices.
 * @param string $digest   Edition fingerprint, or empty without a file.
 * @param array  $sample   Private reading sample.
 */
function resume_step( array $progress, string $digest, array $sample ): string {
	if ( '' === $digest ) {
		return 'upload';
	}
	if ( ( $progress['details_edition'] ?? null ) !== $digest ) {
		return 'details';
	}
	if ( ! $sample && ( $progress['skip_edition'] ?? null ) !== $digest ) {
		return 'sample';
	}
	return 'publish';
}

/**
 * Everything a screen needs to know about one book.
 *
 * @param int $book_id Draft.
 * @return array{edition: array, digest: string, sample: array, progress: array, revision: string, shown: string, step: string}|null
 *         Null when the current user may not edit the book.
 */
function book_state( int $book_id ): ?array {
	if ( ! Catalogue\editable_draft( $book_id ) ) {
		return null;
	}
	return read_state( $book_id );
}

/**
 * The state without the access check, for callers that made it.
 *
 * @param int $book_id Draft.
 */
function read_state( int $book_id ): array {
	wp_raise_memory_limit( 'admin' );
	$edition  = Import\edition( $book_id );
	$digest   = $edition['digest'] ?? '';
	$sample   = $digest ? Import\read_sample( $book_id, $edition ) : array();
	$progress = progress( $book_id );

	$revision = revision( $progress, $digest, $sample );

	return array(
		'edition'  => $edition,
		'digest'   => $digest,
		'sample'   => $sample,
		'progress' => $progress,
		'revision' => $revision,
		'shown'    => shown_revision( $book_id, $revision, $progress ),
		'mark'     => cover_mark( $book_id ),
		'step'     => resume_step( $progress, $digest, $sample ),
	);
}

/**
 * Save one step of the assistant.
 *
 * The revision is the one the person saw: 'shown' for the publish step, 'revision' before it.
 * A repeated save of the same choice succeeds.
 *
 * @param int    $book_id   Draft.
 * @param string $operation One of the keys of OPERATIONS.
 * @param string $revision  Revision shown with the form.
 * @param array  $input     For 'details': title, author, summary and isbn as entered, and isbn_seen,
 *                          the ISBN the form showed.
 *                          For 'publish': page, cover and sample as booleans, where true shows
 *                          a part, false takes it back and a missing part stays as it is.
 *                          alt describes the cover.
 *                          For 'return': reason, what the author should change.
 * @return string What the author or the approvers should hear about: 'requested', 'approved',
 *                'returned', or an empty string.
 * @throws Import\Epub_Error 'forbidden', 'stale', 'invalid_details', 'invalid_isbn', 'missing_reason',
 *                           'publish_failed', 'save_failed', a storage reason or a reason of an approval.
 */
function save_step( int $book_id, string $operation, string $revision, array $input = array() ): string {
	if ( ! isset( OPERATIONS[ $operation ] ) || ! Catalogue\editable_draft( $book_id )
		|| ( in_array( $operation, REVIEWS, true ) && ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) ) {
		throw new Import\Epub_Error( 'forbidden' );
	}
	$reason = is_string( $input['reason'] ?? null ) ? mb_substr( trim( sanitize_textarea_field( $input['reason'] ) ), 0, 1000 ) : '';

	$details  = null;
	$bad_isbn = false;
	if ( 'details' === $operation ) {
		$text    = static fn( string $key ): string => is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
		$details = Catalogue\listing_fields( $text( 'title' ), $text( 'author' ), $text( 'summary' ) );
		// A form without the field says nothing about the ISBN. An empty field means there is none.
		if ( null !== $details && is_string( $input['isbn'] ?? null ) ) {
			$details['isbn'] = Catalogue\read_isbn( $input['isbn'] );
			// Refused below like any other entry, so an old form is still told that it is old.
			if ( null === $details['isbn'] ) {
				$details  = null;
				$bad_isbn = true;
			}
		}
	}

	// One lock from the check to the last published part, so two accounts that publish the same
	// book cannot cross: the second is told that it is busy or that the draft changed.
	return Import\with_edition_lock(
		$book_id,
		static function ( string $directory ) use ( $book_id, $operation, $revision, $details, $bad_isbn, $input, $reason ): string {
			$state    = read_state( $book_id );
			$progress = $state['progress'];
			$digest   = $state['digest'];
			// A form without the field says nothing about the ISBN.
			if ( null !== $details && ! isset( $details['isbn'] ) && isset( $progress['details']['isbn'] ) ) {
				$details['isbn'] = $progress['details']['isbn'];
			}
			// The forms of the publish step also answer to what is public.
			$current = 'publish' === OPERATIONS[ $operation ] ? $state['shown'] : $state['revision'];
			$old     = $revision !== $current;
			// The fingerprint does not cover a public ISBN the details step shows for want of an own one.
			if ( 'details' === $operation && is_string( $input['isbn_seen'] ?? null ) ) {
				$old = $old || shown_isbn( $book_id, $progress ) !== $input['isbn_seen'];
			}
			if ( $old && already_saved( $book_id, $operation, $state, $details, $input ) ) {
				return '';
			}
			if ( $old
				|| array_search( OPERATIONS[ $operation ], STEPS, true ) > array_search( $state['step'], STEPS, true ) ) {
				throw new Import\Epub_Error( 'stale' );
			}
			$waiting = is_waiting( $state );
			if ( 'return' === $operation ) {
				if ( ! $waiting ) {
					// The same answer sent twice is one answer.
					if ( '' !== $reason && ( $progress['returned']['reason'] ?? null ) === $reason ) {
						return '';
					}
					throw new Import\Epub_Error( 'stale' );
				}
				if ( '' === $reason ) {
					throw new Import\Epub_Error( 'missing_reason' );
				}
				unset( $progress['requested'] );
				$progress['returned'] = array( 'reason' => $reason );
				store_progress( $book_id, $progress );
				Catalogue\note_history( $book_id, 'returned' );
				return 'returned';
			}
			if ( 'publish' === $operation ) {
				$source  = $directory . '/' . $digest . '.' . Import\edition_format( $state['edition'] );
				$missing = is_link( $source ) || ! is_file( $source ) || hash_file( 'sha256', $source ) !== $digest;
				store_progress( $book_id, with_declined( $progress, $state, $input ) );
				publish_reviewed( $book_id, $state, $missing, $input );
				return $waiting && null !== Catalogue\public_listing( $book_id ) ? 'approved' : '';
			}
			if ( 'details' === $operation ) {
				if ( $bad_isbn ) {
					throw new Import\Epub_Error( 'invalid_isbn' );
				}
				if ( null === $details ) {
					throw new Import\Epub_Error( 'invalid_details' );
				}
				$progress['details']         = $details;
				$progress['details_edition'] = $digest;
				$progress['unpublished']     = true;
				unset( $progress['outdated'] );
			} elseif ( 'skip' === $operation ) {
				// With a sample there is nothing to note: the step is done, and the content is unchanged.
				if ( $state['sample'] ) {
					return '';
				}
				$progress['skip_edition'] = $digest;
			} else {
				$progress['requested'] = $state['revision'];
				unset( $progress['returned'] );
			}
			store_progress( $book_id, $progress );
			if ( 'request' !== $operation || $waiting ) {
				return '';
			}
			Catalogue\note_history( $book_id, 'requested' );
			return 'requested';
		}
	);
}

/**
 * Publish what a reviewer ticked and note that the book has been seen. The caller holds the lock.
 *
 * @param int   $book_id  Draft.
 * @param array $reviewed State the ticks answer to.
 * @param bool  $missing  Whether the stored file is missing or damaged.
 * @param array $input    Ticks by part, and the text of the cover picture.
 * @throws Import\Epub_Error 'publish_failed' and the reasons of the single approvals.
 */
function publish_reviewed( int $book_id, array $reviewed, bool $missing, array $input ): void {
	// Only showing something needs the file. Taking a part back happens without it.
	$older = (bool) earlier_details( $book_id );
	try {
		publish_parts( $book_id, $reviewed, $missing ? array_filter( $input, static fn( mixed $choice ): bool => false === $choice ) : $input );
	} finally {
		// Without the public page nothing else says that the entries may be behind it.
		if ( $older && null === Catalogue\public_listing( $book_id ) ) {
			store_progress( $book_id, array( 'outdated' => true ) + progress( $book_id ) );
		}
	}
	if ( $missing && ! is_public_as_asked( $book_id, read_state( $book_id ), $input ) ) {
		throw new Import\Epub_Error( 'publish_failed' );
	}
	// Whoever may publish has seen the book now, so it no longer waits. A public page
	// holds the entries of the assistant again.
	$seen = array_fill_keys( array( 'requested', 'returned' ), true ) + ( null === Catalogue\public_listing( $book_id ) ? array() : array( 'outdated' => true ) );
	store_progress( $book_id, array_diff_key( progress( $book_id ), $seen ) );
}

/**
 * Save the choices of a book.
 *
 * @param int   $book_id  Draft.
 * @param array $progress Saved choices.
 * @throws Import\Epub_Error 'save_failed'.
 */
function store_progress( int $book_id, array $progress ): void {
	if ( ! update_post_meta( $book_id, PROGRESS_META, wp_slash( $progress ) ) && progress( $book_id ) !== $progress ) {
		throw new Import\Epub_Error( 'save_failed' );
	}
}

/**
 * The parts a person can show, each with whether it starts ticked.
 *
 * A part starts ticked while it is public, and otherwise until it was unticked for what it holds now.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $state   State from read_state().
 * @return bool[] Keys 'page', 'cover' and 'sample'. A part without content is left out.
 */
function publish_choices( int $book_id, array $state ): array {
	$declined = $state['progress']['declined'] ?? array();
	$starts   = static fn( string $part, bool $is_public ): bool => $is_public
		|| part_version( $part, $state ) !== ( $declined[ $part ] ?? null );
	$choices  = array( 'page' => $starts( 'page', null !== Catalogue\public_listing( $book_id ) ) );

	if ( '' !== cover_source( $book_id, $state ) ) {
		$choices['cover'] = $starts( 'cover', (bool) Catalogue\public_cover( $book_id ) );
	}
	$sample = (bool) Catalogue\approved_sample( $book_id );
	if ( $sample || $state['sample'] ) {
		$choices['sample'] = $starts( 'sample', $sample );
	}
	return $choices;
}

/**
 * Which picture the cover tick is about: 'file' for the one in the current file, 'online' for
 * an earlier one that stays because the current file offers none, or '' when there is none.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $state   State from read_state().
 */
function cover_source( int $book_id, array $state ): string {
	$public = Catalogue\public_cover( $book_id );
	if ( $public && $public['digest'] === $state['digest'] && is_kept_cover( $public, $state ) ) {
		return 'online';
	}
	if ( ( $public && $public['digest'] === $state['digest'] )
		|| ( Catalogue\has_cover_picture( $book_id, $state['edition'] ) && '' === cover_problem( $book_id, $state ) ) ) {
		return 'file';
	}
	return $public ? 'online' : '';
}

/**
 * Why the cover picture of the current file cannot be prepared, or an empty string.
 *
 * @param int   $book_id Draft the caller checked.
 * @param array $state   State from read_state().
 */
function cover_problem( int $book_id, array $state ): string {
	// Preparing a picture is expensive and one screen asks several times.
	static $known = array();

	$key = $book_id . ':' . $state['digest'];
	if ( ! isset( $known[ $key ] ) ) {
		try {
			Catalogue\cover_candidate( $book_id, $state['digest'], 1, true );
			$known[ $key ] = '';
		} catch ( Import\Epub_Error $error ) {
			$known[ $key ] = $error->getMessage();
		}
	}
	return $known[ $key ];
}

/**
 * Names of the parts of a book that anyone can open.
 *
 * @param int $book_id Draft the caller checked.
 * @return string[]
 */
function online_parts( int $book_id ): array {
	$parts = array(
		null !== Catalogue\public_listing( $book_id ) ? __( 'Book page', 'publileaf' ) : '',
		Catalogue\public_cover( $book_id ) ? __( 'Cover', 'publileaf' ) : '',
		Catalogue\approved_sample( $book_id ) ? __( 'Reading sample', 'publileaf' ) : '',
	);
	return array_values( array_filter( $parts ) );
}

/**
 * Keep a part that was withdrawn elsewhere unticked, like one unticked in the assistant.
 *
 * @param int    $book_id  Draft the caller checked.
 * @param string $part     'page', 'cover' or 'sample'.
 * @param bool   $outdated Whether the entries of the assistant may be older than what was withdrawn.
 */
function remember_declined( int $book_id, string $part, bool $outdated = false ): void {
	$state = read_state( $book_id );
	// Taking offline gets here without the lock after waiting in vain: keep what was saved meanwhile.
	wp_cache_delete( $book_id, 'post_meta' );
	$progress = with_declined( progress( $book_id ), $state, array( $part => false ) );
	if ( $outdated ) {
		$progress['outdated'] = true;
	}
	// The part is withdrawn whether or not this note can be kept.
	update_post_meta( $book_id, PROGRESS_META, wp_slash( $progress ) );
}

/**
 * Details entered in the assistant that readers do not see yet, or an empty array.
 *
 * @param int $book_id Draft the caller checked.
 */
function unpublished_details( int $book_id ): array {
	return is_earlier_copy( $book_id ) ? array() : differing_details( $book_id );
}

/**
 * Details of the assistant that differ from the public ones and may be older than them, or an empty array.
 *
 * @param int $book_id Draft the caller checked.
 */
function earlier_details( int $book_id ): array {
	return is_earlier_copy( $book_id ) ? differing_details( $book_id ) : array();
}

/**
 * Whether the assistant's copy is from before an update. The one-page editor did not keep
 * it in step with the public entry then, so neither is known to be newer.
 *
 * @param int $book_id Draft the caller checked.
 */
function is_earlier_copy( int $book_id ): bool {
	return empty( progress( $book_id )['unpublished'] ) && null !== Catalogue\public_listing( $book_id );
}

/**
 * Whether the page was withdrawn while the assistant held entries that may be older than it.
 *
 * @param int $book_id Draft the caller checked.
 */
function is_outdated_copy( int $book_id ): bool {
	return ! empty( progress( $book_id )['outdated'] ) && null === Catalogue\public_listing( $book_id );
}

/**
 * The details entered in the assistant, or an empty array if all of them are public.
 *
 * @param int $book_id Draft the caller checked.
 */
function differing_details( int $book_id ): array {
	// Older copies may hold two characters for a line break.
	$details = str_replace( "\r\n", "\n", progress( $book_id )['details'] ?? array() );
	// A public entry without an ISBN matches an empty field.
	$public = (array) Catalogue\public_listing( $book_id ) + array( 'isbn' => '' );
	return array_diff_assoc( $details, $public ) ? $details : array();
}

/**
 * Fingerprint of the entered details, so the one-page editor notices that they changed.
 *
 * @param int $book_id Draft the caller checked.
 */
function details_version( int $book_id ): string {
	return hash( 'sha256', wp_json_encode( progress( $book_id )['details'] ?? null, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) );
}

/**
 * Take over public details saved elsewhere, so the assistant does not bring back older ones.
 *
 * @param int $book_id Draft the caller checked.
 */
function remember_details( int $book_id ): void {
	$progress = progress( $book_id );
	$listing  = Catalogue\public_listing( $book_id );
	if ( isset( $progress['details'] ) && $listing ) {
		// The ISBN is taken over also by a draft from before its field, so older forms become old.
		$state               = read_state( $book_id );
		$progress['details'] = array_intersect_key( $listing + array( 'isbn' => '' ), $progress['details'] + array( 'isbn' => '' ) );
		unset( $progress['outdated'] );
		if ( is_waiting( $state ) ) {
			$progress['requested'] = revision( $progress, $state['digest'], $state['sample'] );
		}
		update_post_meta( $book_id, PROGRESS_META, wp_slash( $progress ) );
	}
}

/**
 * The name of a draft, as the assistant and the list of books show it.
 *
 * @param \WP_Post $book Draft the caller checked.
 */
function draft_name( \WP_Post $book ): string {
	return progress( $book->ID )['details']['title'] ?? $book->post_title;
}

/**
 * Give the book the same name in the assistant after it was renamed in the one-page editor.
 *
 * @param int    $book_id Draft the caller checked.
 * @param string $title   New name of the draft.
 */
function rename_details( int $book_id, string $title ): void {
	$progress = progress( $book_id );
	if ( ! isset( $progress['details'] ) ) {
		return;
	}
	$name = Catalogue\listing_fields( $title, $progress['details']['author'], $progress['details']['summary'] );
	if ( null === $name || $name['title'] === $progress['details']['title'] ) {
		return;
	}
	$state = read_state( $book_id );
	// Entries from before an update may be older than the public ones. A new name does not make them newer.
	if ( ! earlier_details( $book_id ) ) {
		$progress['unpublished'] = true;
	}
	$progress['details']['title'] = $name['title'];
	// A book that waits for approval keeps waiting under its new name.
	if ( is_waiting( $state ) ) {
		$progress['requested'] = revision( $progress, $state['digest'], $state['sample'] );
	}
	update_post_meta( $book_id, PROGRESS_META, wp_slash( $progress ) );
}

/**
 * Fingerprint of what a part holds now.
 *
 * @param string $part  'page', 'cover' or 'sample'.
 * @param array  $state State from read_state().
 */
function part_version( string $part, array $state ): string {
	return match ( $part ) {
		'cover'  => $state['digest'],
		'sample' => $state['sample'] ? hash( 'sha256', Catalogue\sample_snapshot( $state['sample'] ) ) : '',
		// The page always holds the details the person sees on the same screen.
		default  => 'page',
	};
}

/**
 * Remember which parts were unticked, so they are not ticked again on the next visit.
 *
 * @param array $progress Saved choices.
 * @param array $state    State the person confirmed.
 * @param array $input    Choices, see save_step().
 */
function with_declined( array $progress, array $state, array $input ): array {
	foreach ( array( 'page', 'cover', 'sample' ) as $part ) {
		if ( ! isset( $input[ $part ] ) ) {
			continue;
		}
		if ( $input[ $part ] ) {
			unset( $progress['declined'][ $part ] );
		} else {
			$progress['declined'][ $part ] = part_version( $part, $state );
		}
	}
	return $progress;
}

/**
 * Show or take back each part of a book that the form mentions.
 *
 * What is taken back goes first, so it is gone even when something else cannot be published.
 * The page is published last, so it appears together with its cover and sample.
 *
 * @param int   $book_id Draft.
 * @param array $state   State the person confirmed, from read_state().
 * @param array $input   Choices, see save_step().
 * @throws Import\Epub_Error 'publish_failed' or a reason of an approval.
 */
function publish_parts( int $book_id, array $state, array $input ): void {
	$choice = static fn( string $part ): ?bool => isset( $input[ $part ] ) ? (bool) $input[ $part ] : null;

	if ( false === $choice( 'page' ) && ! Catalogue\withdraw_listing( $book_id ) ) {
		throw new Import\Epub_Error( 'publish_failed' );
	}
	if ( false === $choice( 'cover' ) ) {
		Catalogue\withdraw_cover( $book_id );
	}
	if ( false === $choice( 'sample' ) ) {
		Catalogue\withdraw_sample( $book_id );
	}

	// A picture may turn out to be unusable, so this is known before anything appears.
	$cover = $choice( 'cover' ) ? cover_to_approve( $book_id, $state, $input['alt'] ?? null ) : null;

	// The cover may still run out of time while it is prepared again, so it goes before the sample.
	if ( $cover ) {
		Catalogue\approve_cover( $book_id, $state['digest'], $cover['alt'], $cover['page'], $state['mark'] );
	}
	if ( $choice( 'sample' ) && $state['sample'] ) {
		Catalogue\approve_sample( $book_id, $state['digest'], hash( 'sha256', Catalogue\sample_snapshot( $state['sample'] ) ) );
	}
	if ( $choice( 'page' ) && ! approve_entry( $book_id, $state['progress']['details'] ) ) {
		throw new Import\Epub_Error( 'publish_failed' );
	}
}

/**
 * Publish the details entered in the assistant. Its ISBN replaces the approved one, an empty
 * field removes it, and the details only the one-page editor knows stay as they are.
 *
 * @param int   $book_id Draft.
 * @param array $entry   Entered title, author, summary and, if the form asked for it, isbn.
 */
function approve_entry( int $book_id, array $entry ): bool {
	$details = null;
	if ( isset( $entry['isbn'] ) ) {
		$approved = array_intersect_key( Catalogue\public_listing( $book_id ) ?? array(), array_flip( Catalogue\DETAIL_KEYS ) );
		unset( $approved['isbn'] );
		$details = array_filter( array( 'isbn' => $entry['isbn'] ), 'strlen' ) + $approved;
	}
	return Catalogue\approve_listing( $book_id, $entry['title'], $entry['author'], $entry['summary'], $details );
}

/**
 * What has to be approved for a ticked cover, keeping a page and a description chosen earlier.
 *
 * @param int   $book_id Draft.
 * @param array $state   State the person confirmed.
 * @param mixed $alt     Description as entered, or nothing.
 * @return array{alt: string, page: int}|null Null when the picture online stays as it is.
 * @throws Import\Epub_Error The reason the cover of the file cannot be prepared.
 */
function cover_to_approve( int $book_id, array $state, mixed $alt ): ?array {
	$public  = Catalogue\public_cover( $book_id );
	$current = $public && $public['digest'] === $state['digest'] ? $public : array();
	$alt     = is_string( $alt ) ? mb_substr( sanitize_text_field( $alt ), 0, 200 ) : '';
	if ( '' === $alt ) {
		/* translators: %s: Book title. */
		$alt = $current['alt'] ?? mb_substr( sprintf( __( 'Cover of “%s”', 'publileaf' ), $state['progress']['details']['title'] ), 0, 200 );
	}
	if ( $current && is_kept_cover( $current, $state ) ) {
		return null;
	}
	if ( $current ) {
		return $alt === $current['alt'] && ! is_replaced_cover( $current, $state ) ? null : array(
			'alt'  => $alt,
			'page' => $current['page'] ?? 1,
		);
	}
	if ( ! Catalogue\has_cover_picture( $book_id, $state['edition'] ) ) {
		return null;
	}
	$problem = cover_problem( $book_id, $state );
	if ( '' === $problem ) {
		return array(
			'alt'  => $alt,
			'page' => 1,
		);
	}
	// Running out of time says nothing about the file, so it must not pass as "the old picture stays".
	if ( $public && 'pdf_time_limit' !== $problem ) {
		return null;
	}
	throw new Import\Epub_Error( esc_html( $problem ) );
}

/**
 * Whether the online cover comes from a page that cannot be prepared any more: it was approved
 * while the server had PDF tools, and the browser only supplies the first page.
 *
 * @param array $cover Public cover record of the current file.
 * @param array $state State from read_state().
 */
function is_kept_cover( array $cover, array $state ): bool {
	return ( $cover['page'] ?? 1 ) > 1 && 'pdf' === Import\edition_format( $state['edition'] ) && ! Import\Pdf_Process::available();
}

/**
 * Whether the browser has supplied another picture since the cover of this file was approved.
 *
 * @param array $cover Public cover record of the current file.
 * @param array $state State from read_state().
 */
function is_replaced_cover( array $cover, array $state ): bool {
	return '' !== $state['mark'] && $cover['revision'] !== $state['mark'] && ! is_kept_cover( $cover, $state );
}

/**
 * Whether what is public already is what a publish form asks for.
 *
 * @param int   $book_id Draft.
 * @param array $state   State from read_state().
 * @param array $input   Choices, see save_step().
 */
function is_public_as_asked( int $book_id, array $state, array $input ): bool {
	$details = $state['progress']['details'] ?? null;
	$listing = Catalogue\public_listing( $book_id );
	$cover   = Catalogue\public_cover( $book_id );
	$sample  = get_post_meta( $book_id, Catalogue\PUBLIC_SAMPLE_META, true );
	$alt     = is_string( $input['alt'] ?? null ) ? sanitize_text_field( $input['alt'] ) : '';
	$public  = array(
		'page'   => null !== $listing,
		'cover'  => null !== $cover,
		'sample' => (bool) $sample,
	);
	$current = array(
		'page'   => $listing && $details && array_intersect_key( $listing + array( 'isbn' => '' ), $details ) === $details,
		'cover'  => $cover && ( 'online' === cover_source( $book_id, $state )
			|| ( $cover['digest'] === $state['digest'] && ( '' === $alt || $cover['alt'] === $alt ) && ! is_replaced_cover( $cover, $state ) ) ),
		// Without a sample of the current file, a tick keeps the one online.
		'sample' => $state['sample'] ? is_array( $sample )
			&& ( $sample['revision'] ?? '' ) === hash( 'sha256', Catalogue\sample_snapshot( $state['sample'] ) )
			&& ( $sample['edition'] ?? '' ) === $state['digest'] : (bool) $sample,
	);
	foreach ( $public as $part => $is_public ) {
		if ( isset( $input[ $part ] ) && ( $input[ $part ] ? ! $current[ $part ] : $is_public ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Whether a resent save asks for the state that is already there.
 *
 * @param int        $book_id   Draft.
 * @param string     $operation Save operation.
 * @param array      $state     State from read_state().
 * @param array|null $details   Validated details of a 'details' save.
 * @param array      $input     Choices of a 'publish' save.
 */
function already_saved( int $book_id, string $operation, array $state, ?array $details, array $input ): bool {
	$progress = $state['progress'];
	$digest   = $state['digest'];
	return match ( $operation ) {
		// Once there is a sample, an earlier page must not pass as "without one".
		'skip'    => '' !== $digest && ! $state['sample'] && ( $progress['skip_edition'] ?? null ) === $digest,
		'details' => '' !== $digest && ( $progress['details_edition'] ?? null ) === $digest
			&& ( $progress['details'] ?? null ) === $details,
		'publish' => is_public_as_asked( $book_id, $state, $input ),
		default   => false,
	};
}
