<?php
/**
 * Administrator controls for public catalogue metadata.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;
use PubliLeaf\Storage;

defined( 'ABSPATH' ) || exit;

function render_public_listing( int $book_id ): void {
	if ( ! current_user_can( Catalogue\PUBLISH_BOOKS ) ) {
		return;
	}

	$listing  = Catalogue\public_listing( $book_id );
	$status   = \PubliLeaf\request_string( INPUT_GET, 'listing_status', 'sanitize_text_field' );
	$open     = Assistant\unpublished_details( $book_id );
	$earlier  = Assistant\earlier_details( $book_id );
	$outdated = Assistant\is_outdated_copy( $book_id );
	// A refused form comes back with what was typed into it.
	$typed  = in_array( $status, array( 'stale', 'busy', 'invalid_details', 'invalid_isbn', 'failed' ), true ) ? typed_entry( $book_id ) : array();
	$fields = $typed ? $typed : ( $open ? $open : (array) $listing );
	// A form that met a busy book was never compared, so it keeps the versions it was filled in on.
	$seen = 'busy' === $status ? $typed : array();
	?>
	<h2><?php esc_html_e( 'Public catalogue entry', 'publileaf' ); ?></h2>
	<?php if ( 'approved' === $status || 'withdrawn' === $status ) : ?>
		<div class="notice notice-success"><p><?php echo 'approved' === $status ? esc_html__( 'Catalogue entry approved.', 'publileaf' ) : esc_html__( 'Catalogue entry withdrawn.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'busy' === $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'This book is being saved right now. Your entries are still in the fields. Send the form again in a moment.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'invalid_isbn' === $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'This ISBN does not fit. Copy all 10 or 13 digits exactly as you got them, or leave the field empty.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'invalid_details' === $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'The entry was not saved. Check the ISBN, the volume number, the categories and the shop links.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'stale' === $status ) : ?>
		<div class="notice notice-error"><p><?php echo $typed ? esc_html__( 'This draft changed. Your entries are still in the fields. Compare them with the current ones and send the form again.', 'publileaf' ) : esc_html__( 'This draft changed. Review the current version and try again.', 'publileaf' ); ?></p></div>
	<?php elseif ( 'failed' === $status ) : ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'The entry could not be saved. Enter a public title and check that no text is too long: title and name up to 200 characters, the short text up to 1000.', 'publileaf' ); ?></p></div>
	<?php endif; ?>
	<?php if ( $listing ) : ?>
		<p><a href="<?php echo esc_url( Catalogue\book_page_url( $book_id ) ); ?>"><?php esc_html_e( 'Open book page', 'publileaf' ); ?></a></p>
		<p><?php esc_html_e( 'Shortcode for this book', 'publileaf' ); ?> <code><?php echo esc_html( '[publileaf_book id="' . $book_id . '"]' ); ?></code></p>
	<?php endif; ?>
	<p><?php esc_html_e( 'Only the fields below are used in the public catalogue entry.', 'publileaf' ); ?></p>
	<?php render_entry_notices( $listing, $open, $earlier, $outdated, (bool) $typed ); ?>
	<?php $file_warning = Catalogue\file_warning( $book_id ); ?>
	<?php if ( $file_warning ) : ?>
		<div class="notice notice-warning inline" data-publileaf-hint="file"><p><?php echo esc_html( $file_warning ); ?></p></div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="publileaf_save_listing">
		<input type="hidden" name="book_id" value="<?php echo esc_attr( (string) $book_id ); ?>">
		<?php wp_nonce_field( 'publileaf_save_listing_' . $book_id ); ?>
		<input type="hidden" name="listing_draft" value="<?php echo esc_attr( $seen['seen_draft'] ?? Assistant\details_version( $book_id ) ); ?>">
		<input type="hidden" name="listing_public" value="<?php echo esc_attr( $seen['seen_public'] ?? listing_version( $book_id ) ); ?>">
		<input type="hidden" name="listing_file" value="<?php echo esc_attr( $seen['seen_file'] ?? Catalogue\file_token( Import\edition( $book_id ) ) ); ?>">
		<p><label for="publileaf-listing-title"><?php esc_html_e( 'Public title', 'publileaf' ); ?></label></p>
		<p><input id="publileaf-listing-title" name="listing_title" maxlength="200" class="regular-text" value="<?php echo esc_attr( $fields['title'] ?? '' ); ?>"></p>
		<p><label for="publileaf-listing-author"><?php esc_html_e( 'Public author credit', 'publileaf' ); ?></label></p>
		<p><input id="publileaf-listing-author" name="listing_author" maxlength="200" class="regular-text" value="<?php echo esc_attr( $fields['author'] ?? '' ); ?>"></p>
		<p><label for="publileaf-listing-summary"><?php esc_html_e( 'Public summary', 'publileaf' ); ?></label></p>
		<p><textarea id="publileaf-listing-summary" name="listing_summary" maxlength="1000" class="large-text" rows="4"><?php echo esc_textarea( $fields['summary'] ?? '' ); ?></textarea></p>
		<?php render_book_details_fields( $book_id, $typed ? $typed : $listing, $typed ? null : ( $open['isbn'] ?? null ) ); ?>
		<button class="button button-primary" name="listing_operation" value="approve"><?php esc_html_e( 'Approve catalogue entry', 'publileaf' ); ?></button>
		<?php if ( $listing ) : ?>
			<button class="button" name="listing_operation" value="withdraw"><?php esc_html_e( 'Withdraw catalogue entry', 'publileaf' ); ?></button>
		<?php endif; ?>
	</form>
	<?php
}

/**
 * Say how the fields relate to the entries of the assistant and to what is public.
 *
 * @param array|null $listing  Public entry.
 * @param array      $open     Entries of the assistant that are not public yet.
 * @param array      $earlier  Entries of the assistant that may be older than the public ones.
 * @param bool       $outdated Whether the open entries may be older than a withdrawn one.
 * @param bool       $typed    Whether the fields hold what was typed into a refused form.
 */
function render_entry_notices( ?array $listing, array $open, array $earlier, bool $outdated, bool $typed ): void {
	$type    = 'info';
	$message = '';
	$lists   = array();
	if ( $typed && ( $open || $earlier ) ) {
		$lists[ __( 'In the assistant:', 'publileaf' ) ] = $open ? $open : $earlier;
		if ( $outdated ) {
			$type    = 'warning';
			$message = __( 'These entries come from the assistant and may be older than the entry that was withdrawn. Check them before approving.', 'publileaf' );
		} elseif ( $earlier ) {
			$type    = 'warning';
			$message = __( 'The entries in the assistant may be older than the public ones.', 'publileaf' );
		}
	} elseif ( $outdated && $open ) {
		$type    = 'warning';
		$message = __( 'These entries come from the assistant and may be older than the entry that was withdrawn. Check them before approving.', 'publileaf' );
	} elseif ( $open ) {
		$message = __( 'These fields hold changes from the assistant that are not public yet. Approving publishes them.', 'publileaf' );
	} elseif ( $earlier ) {
		$type      = 'warning';
		$message   = __( 'The assistant holds other entries for this book. They may be older than the public ones shown in the fields. Approving replaces them with what is in the fields.', 'publileaf' );
		$lists[''] = $earlier;
	}
	// Beside open changes and typed entries, what readers see now is easy to overlook.
	if ( $listing && ( $open || $typed ) ) {
		$lists[ __( 'Public now:', 'publileaf' ) ] = $listing;
	}
	if ( '' === $message && ! $lists ) {
		return;
	}
	$labels = array(
		'title'   => __( 'Title', 'publileaf' ),
		'author'  => __( 'Who is the book by?', 'publileaf' ),
		'summary' => __( 'What is it about?', 'publileaf' ),
	);
	?>
	<div class="notice notice-<?php echo esc_attr( $type ); ?> inline">
		<?php if ( $message ) : ?>
			<p><?php echo esc_html( $message ); ?></p>
		<?php endif; ?>
		<?php foreach ( $lists as $heading => $values ) : ?>
			<?php if ( $heading ) : ?>
				<p><?php echo esc_html( $heading ); ?></p>
			<?php endif; ?>
			<dl>
				<?php foreach ( $labels as $key => $label ) : ?>
					<dt><strong><?php echo esc_html( $label ); ?></strong></dt>
					<dd><?php echo esc_html( $values[ $key ] ?? '' ); ?></dd>
				<?php endforeach; ?>
				<?php // An emptied field is named where it takes a public ISBN off. ?>
				<?php if ( isset( $values['isbn'] ) && ( $values['isbn'] || ! empty( $listing['isbn'] ) ) && ! ( $typed && $values === $listing ) ) : ?>
					<dt><strong>ISBN</strong></dt>
					<dd><?php echo esc_html( $values['isbn'] ? $values['isbn'] : '–' ); ?></dd>
				<?php endif; ?>
				<?php if ( $typed && $values === $listing ) : ?>
					<?php foreach ( public_details( $values ) as $label => $value ) : ?>
						<dt><strong><?php echo esc_html( $label ); ?></strong></dt>
						<dd><?php echo esc_html( $value ); ?></dd>
					<?php endforeach; ?>
				<?php endif; ?>
			</dl>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * Fingerprint of the public entry, so that an old form does not overwrite what others changed since.
 *
 * @param int $book_id Draft the caller checked.
 */
function listing_version( int $book_id ): string {
	return hash( 'sha256', wp_json_encode( Catalogue\public_listing( $book_id ), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) );
}

/**
 * The optional details of a public entry as readable text, by label. Empty ones read as a dash.
 *
 * @param array $listing Public entry.
 */
function public_details( array $listing ): array {
	$shops = array_map(
		static fn( array $shop ): string => $shop['name'] . ' ' . $shop['url'],
		$listing['retailers'] ?? array()
	);

	return array_map(
		static fn( string $value ): string => '' === $value ? '–' : $value,
		array(
			'ISBN'                             => (string) ( $listing['isbn'] ?? '' ),
			__( 'Series', 'publileaf' )        => (string) ( $listing['series'] ?? '' ),
			__( 'Volume number', 'publileaf' ) => (string) ( $listing['volume'] ?? '' ),
			__( 'Language', 'publileaf' )      => (string) ( Catalogue\book_languages()[ $listing['language'] ?? '' ] ?? '' ),
			__( 'Categories, separated by commas', 'publileaf' ) => implode( ', ', $listing['categories'] ?? array() ),
			__( 'Shops that sell this book (name and web address)', 'publileaf' ) => implode( ', ', $shops ),
		)
	);
}

/**
 * Where a refused form is kept for the next page, separately for each account and book.
 *
 * @param int $book_id Book ID.
 */
function typed_entry_key( int $book_id ): string {
	return 'publileaf_typed_' . get_current_user_id() . '_' . $book_id;
}

/**
 * The entries of the last refused form, or an empty array.
 *
 * @param int $book_id Book ID.
 */
function typed_entry( int $book_id ): array {
	$typed = get_transient( typed_entry_key( $book_id ) );
	return is_array( $typed ) ? $typed : array();
}

/**
 * Keep what was typed into a refused form for a short while. It is only shown back in the fields.
 *
 * @param int $book_id Book ID.
 */
function keep_typed_entry( int $book_id ): void {
	// The caller checked the nonce. Every value is escaped where it is shown.
	$typed = array();
	foreach ( array_merge( array( 'title', 'author', 'summary' ), Catalogue\DETAIL_KEYS ) as $key ) {
		$value = \PubliLeaf\request_string( INPUT_POST, 'listing_' . $key, 'summary' === $key ? 'sanitize_textarea_field' : 'sanitize_text_field' );
		if ( is_string( $value ) ) {
			$typed[ $key ] = $value;
		}
	}
	if ( isset( $typed['categories'] ) ) {
		$typed['categories'] = array( $typed['categories'] );
	}
	$retailers = posted_retailers( true );
	if ( null !== $retailers ) {
		$typed['retailers'] = $retailers;
	}
	foreach ( array( 'draft', 'public', 'file' ) as $key ) {
		$value = \PubliLeaf\request_string( INPUT_POST, 'listing_' . $key, 'summary' === $key ? 'sanitize_textarea_field' : 'sanitize_text_field' );
		if ( is_string( $value ) ) {
			$typed[ 'seen_' . $key ] = $value;
		}
	}
	set_transient( typed_entry_key( $book_id ), $typed, 10 * MINUTE_IN_SECONDS );
}

/**
 * Sanitize a URL only after strict domain validation, without repairing invalid input.
 *
 * @param mixed $url Posted scalar URL.
 * @return string Clean URL, or a scheme-less marker that the form validator rejects.
 */
function sanitize_retailer_url( mixed $url ): string {
	$rows = is_string( $url ) ? Catalogue\retailer_fields(
		array(
			array(
				'name' => '',
				'url'  => $url,
			),
		)
	) : null;
	return null === $rows ? 'publileaf-invalid-url' : ( $rows[0]['url'] ?? '' );
}

/**
 * The shop rows of the posted form, or null for a form without them.
 *
 * @param bool $typed Preserve invalid addresses for display in a refused form.
 */
function posted_retailers( bool $typed = false ): ?array {
	$names = filter_input(
		INPUT_POST,
		'listing_retailer_name',
		FILTER_CALLBACK,
		array(
			'flags'   => FILTER_REQUIRE_ARRAY,
			'options' => 'sanitize_text_field',
		)
	);
	$urls  = filter_input(
		INPUT_POST,
		'listing_retailer_url',
		FILTER_CALLBACK,
		array(
			'flags'   => FILTER_REQUIRE_ARRAY,
			'options' => $typed ? 'wp_strip_all_tags' : __NAMESPACE__ . '\\sanitize_retailer_url',
		)
	);
	if ( ! is_array( $names ) || ! is_array( $urls ) ) {
		return null;
	}
	$retailers = array();
	foreach ( $urls as $row => $url ) {
		$retailers[] = array(
			'name' => $names[ $row ] ?? '',
			'url'  => $url,
		);
	}
	return $retailers;
}

/**
 * Approve or withdraw the entry of the posted form.
 *
 * @param int $book_id Draft whose form the caller checked.
 * @return string Value of listing_status.
 */
function change_public_listing( int $book_id ): string {
	$status = 'failed';
	switch ( \PubliLeaf\request_string( INPUT_POST, 'listing_operation', 'sanitize_text_field' ) ) {
		case 'approve':
			$title   = \PubliLeaf\request_string( INPUT_POST, 'listing_title', 'sanitize_text_field' );
			$author  = \PubliLeaf\request_string( INPUT_POST, 'listing_author', 'sanitize_text_field' );
			$summary = \PubliLeaf\request_string( INPUT_POST, 'listing_summary', 'sanitize_textarea_field' );
			$seen    = \PubliLeaf\request_string( INPUT_POST, 'listing_draft', 'sanitize_text_field' );
			$public  = \PubliLeaf\request_string( INPUT_POST, 'listing_public', 'sanitize_text_field' );
			$texts   = is_string( $title ) && is_string( $author ) && is_string( $summary ) ? Catalogue\listing_fields( $title, $author, $summary ) : null;
			$input   = array();
			foreach ( Catalogue\DETAIL_KEYS as $key ) {
				$input[ $key ] = \PubliLeaf\request_string( INPUT_POST, 'listing_' . $key, 'summary' === $key ? 'sanitize_textarea_field' : 'sanitize_text_field' );
			}
			// A form without the detail fields keeps the approved details.
			$sent      = array_filter( $input, 'is_string' );
			$retailers = posted_retailers();
			if ( null !== $retailers ) {
				$sent['retailers'] = $retailers;
			}
			$details = $sent ? Catalogue\detail_fields( $sent ) : null;
			$current = Catalogue\public_listing( $book_id ) ?? array();
			// A form sent twice finds all of its entries public and nothing newer in the assistant.
			$public_details = array_intersect_key( $current, array_flip( Catalogue\DETAIL_KEYS ) );
			$posted_details = (array) $details;
			ksort( $public_details );
			ksort( $posted_details );
			$resent = $texts && array_intersect_key( $current, $texts ) === $texts
				&& ( ! $sent || ( null !== $details && $public_details === $posted_details ) )
				&& ! Assistant\unpublished_details( $book_id );
			// The author or another publisher may have changed the entries since the form was shown.
			$changed = ( is_string( $seen ) && Assistant\details_version( $book_id ) !== $seen )
				|| ( is_string( $public ) && listing_version( $book_id ) !== $public );
			if ( ! $resent && $changed ) {
				$status = 'stale';
				break;
			}
			if ( $sent && null === $details ) {
				$status = null === Catalogue\read_isbn( $sent['isbn'] ?? '' ) ? 'invalid_isbn' : 'invalid_details';
			} elseif ( is_string( $title ) && is_string( $author ) && is_string( $summary )
				&& Catalogue\approve_listing( $book_id, $title, $author, $summary, $details, (string) \PubliLeaf\request_string( INPUT_POST, 'listing_file', 'sanitize_text_field' ) ) ) {
				Assistant\remember_details( $book_id );
				$status = 'approved';
			}
			break;
		case 'withdraw':
			if ( withdraw_public_listing( $book_id ) ) {
				$status = 'withdrawn';
			}
			break;
	}

	return $status;
}

/**
 * Take the public page back and keep it unticked in the assistant.
 *
 * @param int $book_id Draft the caller checked.
 */
function withdraw_public_listing( int $book_id ): bool {
	// Asked before: without a public entry nothing tells whether the copy was behind it.
	$older = (bool) Assistant\earlier_details( $book_id );
	if ( ! Catalogue\withdraw_listing( $book_id ) ) {
		return false;
	}
	Assistant\remember_declined( $book_id, 'page', $older );
	return true;
}

/**
 * Take the public cover or sample back and keep it unticked in the assistant, in one go.
 *
 * @param int    $book_id Draft the caller checked.
 * @param string $part    'cover' or 'sample'.
 * @throws Import\Epub_Error When it stays public.
 */
function withdraw_public_part( int $book_id, string $part ): void {
	with_book_lock(
		$book_id,
		static function () use ( $book_id, $part ): void {
			'cover' === $part ? Catalogue\withdraw_cover( $book_id ) : Catalogue\withdraw_sample( $book_id );
			Assistant\remember_declined( $book_id, $part );
		}
	);
}

/**
 * Run work on a book while the assistant cannot save or publish it.
 *
 * @param int      $book_id Draft the caller checked.
 * @param callable $work    Work to run; it may lock the same book again.
 * @throws Import\Epub_Error 'upload_busy' while something else is being saved.
 */
function with_book_lock( int $book_id, callable $work ): mixed {
	// Without private storage the assistant cannot save, so nothing can come between.
	if ( null === Storage\writable_directory() ) {
		return $work();
	}
	$started = false;
	try {
		return Import\with_edition_lock(
			$book_id,
			static function () use ( $work, &$started ) {
				$started = true;
				return $work();
			}
		);
	} catch ( Import\Epub_Error $error ) {
		// The same goes for a folder of this book that cannot be used.
		if ( $started || ! in_array( $error->getMessage(), array( 'storage_unavailable', 'storage_foreign' ), true ) ) {
			throw $error;
		}
		return $work();
	}
}

function save_public_listing(): never {
	$book_id = filter_input( INPUT_POST, 'book_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	if ( ! is_int( $book_id ) || ! current_user_can( Catalogue\PUBLISH_BOOKS ) || ! Catalogue\editable_draft( $book_id ) ) {
		deny_access();
	}
	check_admin_referer( 'publileaf_save_listing_' . $book_id );

	try {
		// The check of what the form saw and the writing belong together.
		$status = with_book_lock( $book_id, static fn(): string => change_public_listing( $book_id ) );
	} catch ( Import\Epub_Error $error ) {
		$status = 'upload_busy' === $error->getMessage() ? 'busy' : 'failed';
	}
	if ( 'approved' === $status || 'withdrawn' === $status ) {
		delete_transient( typed_entry_key( $book_id ) );
	} else {
		keep_typed_entry( $book_id );
	}

	wp_safe_redirect(
		library_url(
			array(
				'book'           => $book_id,
				'listing_status' => $status,
			)
		),
		303
	);
	exit;
}

/**
 * Optional fields of the public catalogue entry.
 *
 * @param int         $book_id Book ID.
 * @param array|null  $listing Approved listing.
 * @param string|null $isbn    ISBN from the assistant that is not public yet, shown in place of the approved one.
 */
function render_book_details_fields( int $book_id, ?array $listing, ?string $isbn = null ): void {
	$language  = $listing['language'] ?? '';
	$retailers = $listing['retailers'] ?? array();
	if ( null === $listing ) {
		// Offer the language of the imported file; nothing is public before approval.
		try {
			$language = substr( (string) ( \PubliLeaf\Import\edition( $book_id )['metadata']['language'] ?? '' ), 0, 2 );
		} catch ( \PubliLeaf\Import\Epub_Error ) {
			$language = '';
		}
	}
	?>
	<h3><?php esc_html_e( 'Book details (optional)', 'publileaf' ); ?></h3>
	<p><label for="publileaf-listing-isbn">ISBN</label></p>
	<p><input id="publileaf-listing-isbn" name="listing_isbn" maxlength="40" class="regular-text" value="<?php echo esc_attr( $isbn ?? $listing['isbn'] ?? '' ); ?>"></p>
	<p><label for="publileaf-listing-series"><?php esc_html_e( 'Series', 'publileaf' ); ?></label></p>
	<p><input id="publileaf-listing-series" name="listing_series" maxlength="200" class="regular-text" value="<?php echo esc_attr( $listing['series'] ?? '' ); ?>"></p>
	<p><label for="publileaf-listing-volume"><?php esc_html_e( 'Volume number', 'publileaf' ); ?></label></p>
	<p><input id="publileaf-listing-volume" name="listing_volume" type="number" min="1" max="9999" class="small-text" value="<?php echo esc_attr( (string) ( $listing['volume'] ?? '' ) ); ?>"></p>
	<p><label for="publileaf-listing-language"><?php esc_html_e( 'Language', 'publileaf' ); ?></label></p>
	<p><select id="publileaf-listing-language" name="listing_language">
		<option value=""><?php esc_html_e( 'Not specified', 'publileaf' ); ?></option>
		<?php foreach ( Catalogue\book_languages() as $code => $name ) : ?>
			<option value="<?php echo esc_attr( $code ); ?>"<?php selected( $language, $code ); ?>><?php echo esc_html( $name ); ?></option>
		<?php endforeach; ?>
	</select></p>
	<p><label for="publileaf-listing-categories"><?php esc_html_e( 'Categories, separated by commas', 'publileaf' ); ?></label></p>
	<p><input id="publileaf-listing-categories" name="listing_categories" maxlength="500" class="large-text" value="<?php echo esc_attr( implode( ', ', $listing['categories'] ?? array() ) ); ?>"></p>
	<fieldset>
		<legend><?php esc_html_e( 'Shops that sell this book (name and web address)', 'publileaf' ); ?></legend>
		<?php for ( $row = 0; $row < Catalogue\RETAILER_LIMIT; $row++ ) : ?>
			<p>
				<input name="listing_retailer_name[]" maxlength="80" class="regular-text" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: row number. */ __( 'Shop name %d', 'publileaf' ), $row + 1 ) ); ?>" value="<?php echo esc_attr( $retailers[ $row ]['name'] ?? '' ); ?>">
				<input name="listing_retailer_url[]" type="url" maxlength="500" class="regular-text code" placeholder="https://" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: row number. */ __( 'Web address %d', 'publileaf' ), $row + 1 ) ); ?>" value="<?php echo esc_attr( $retailers[ $row ]['url'] ?? '' ); ?>">
			</p>
		<?php endfor; ?>
	</fieldset>
	<?php
}
