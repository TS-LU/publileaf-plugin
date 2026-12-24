<?php
/**
 * The history of a book and the list of deleted books.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * What happened, in words.
 *
 * @param string $event Event of a note.
 */
function history_event( string $event ): string {
	return match ( $event ) {
		'file'           => __( 'Book file chosen', 'publileaf' ),
		'requested'      => __( 'Saved for approval', 'publileaf' ),
		'returned'       => __( 'Sent back with a reason', 'publileaf' ),
		'approved'       => __( 'Book file approved', 'publileaf' ),
		'sale_off'       => __( 'Sale stopped', 'publileaf' ),
		'page_on'        => __( 'Book page put online', 'publileaf' ),
		'page_changed'   => __( 'Book page changed', 'publileaf' ),
		'page_off'       => __( 'Book page taken offline', 'publileaf' ),
		'cover_on'       => __( 'Cover put online', 'publileaf' ),
		'cover_changed'  => __( 'Cover changed', 'publileaf' ),
		'cover_off'      => __( 'Cover taken offline', 'publileaf' ),
		'sample_on'      => __( 'Reading sample put online', 'publileaf' ),
		'sample_changed' => __( 'Reading sample changed', 'publileaf' ),
		'sample_off'     => __( 'Reading sample taken offline', 'publileaf' ),
		'archived'       => __( 'Archived', 'publileaf' ),
		'restored'       => __( 'Brought back from the archive', 'publileaf' ),
		default          => $event,
	};
}

/**
 * Who did it. A deleted account has no name any more.
 *
 * @param int $user_id Account, or 0 for the server itself.
 */
function history_account( int $user_id ): string {
	if ( ! $user_id ) {
		return __( 'The website itself', 'publileaf' );
	}
	// WordPress asks the database again for every account that is gone.
	static $names = array();

	$names[ $user_id ] ??= (string) ( get_userdata( $user_id )->display_name ?? '' );
	return '' !== $names[ $user_id ] ? $names[ $user_id ] : __( 'Deleted account', 'publileaf' );
}

/**
 * Print a time in the format of the website.
 *
 * @param int $time Unix time.
 */
function render_history_time( int $time ): void {
	printf(
		'<time datetime="%s">%s</time>',
		esc_attr( gmdate( 'c', $time ) ),
		esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) )
	);
}

/**
 * Print the history at the end of a book screen.
 *
 * @param int $book_id Book.
 */
function render_book_history( int $book_id ): void {
	$entries = Catalogue\book_history( $book_id );
	?>
	<h2><?php esc_html_e( 'History', 'publileaf' ); ?></h2>
	<?php if ( ! $entries ) : ?>
		<p><?php esc_html_e( 'Nothing noted yet. Approvals, withdrawals and new files will appear here.', 'publileaf' ); ?></p>
		<?php
		return;
	endif;
	?>
	<details>
		<summary><?php esc_html_e( 'Show who did what and when', 'publileaf' ); ?></summary>
		<ul class="ul-disc">
			<?php foreach ( $entries as $entry ) : ?>
				<li><?php render_history_time( $entry['time'] ); ?> · <?php echo esc_html( history_event( $entry['event'] ) . ( '' !== $entry['note'] ? ' (' . $entry['note'] . ')' : '' ) . ' · ' . history_account( $entry['user'] ) ); ?></li>
			<?php endforeach; ?>
		</ul>
	</details>
	<?php
}

/**
 * Print the books deleted last, for whoever may edit every book.
 */
function render_deleted_books(): void {
	$entries = Catalogue\deleted_books();
	if ( ! $entries ) {
		return;
	}
	?>
	<details class="publileaf-title-only">
		<summary><?php esc_html_e( 'Deleted books', 'publileaf' ); ?></summary>
		<p><?php esc_html_e( 'Only the note is left. The books and their files are gone.', 'publileaf' ); ?></p>
		<ul class="ul-disc">
			<?php foreach ( $entries as $entry ) : ?>
				<li><?php render_history_time( $entry['time'] ); ?> · <?php echo esc_html( $entry['title'] . ' · ' . history_account( $entry['user'] ) ); ?></li>
			<?php endforeach; ?>
		</ul>
	</details>
	<?php
}
