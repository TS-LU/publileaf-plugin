<?php
/**
 * The library list: every book with its cover, state and next step.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

use PubliLeaf\Assistant;
use PubliLeaf\Catalogue;
use PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Load the styles of the book list on the library screen.
 */
function enqueue_library_styles(): void {
	wp_enqueue_style( 'publileaf-library', plugins_url( 'library.css', __FILE__ ), array(), \PubliLeaf\VERSION );
}

/**
 * Count a saved value as work on its book, so the library lists that book first.
 *
 * Covers the assistant's progress, the selected file and everything that is or was published.
 *
 * @param int|int[] $meta_id  Unused.
 * @param int       $book_id  Post the value belongs to.
 * @param string    $meta_key Saved or removed key.
 */
function touch_edited_book( $meta_id, $book_id, $meta_key ): void {
	$saved_work = array(
		Assistant\PROGRESS_META,
		Import\EDITION_META,
		Catalogue\PUBLIC_LISTING_META,
		Catalogue\PUBLIC_COVER_META,
		Catalogue\PUBLIC_SAMPLE_META,
		\PubliLeaf\Commerce\CURRENT_PRODUCT_META,
	);
	if ( in_array( $meta_key, $saved_work, true ) ) {
		Catalogue\mark_edited( (int) $book_id );
	}
}

/**
 * The list view chosen in the address: online, offline, archived or everything.
 */
function requested_book_filter(): string {
	// This view selector has no side effects.
	$show = filter_input( INPUT_GET, 'show' );
	return in_array( $show, array( 'online', 'offline', 'archived' ), true ) ? $show : '';
}

/**
 * The words searched for, from the address.
 */
function requested_book_search(): string {
	// Searching has no side effects.
	$search = filter_input( INPUT_GET, 'find' );
	$search = is_string( $search ) ? trim( sanitize_text_field( $search ) ) : '';
	return mb_substr( $search, 0, 100 );
}

/**
 * Print a cover: the picture on top of a placeholder that carries the title.
 *
 * @param array $item Book summary.
 */
function render_book_cover( array $item ): void {
	?>
	<span class="publileaf-cover-box" aria-hidden="true">
		<span><?php echo esc_html( $item['title'] ); ?></span>
		<?php if ( $item['cover'] ) : ?>
			<img src="<?php echo esc_url( $item['cover'] ); ?>" alt="" loading="lazy" decoding="async">
		<?php endif; ?>
	</span>
	<?php
}

/**
 * Print the card that leads back into the latest unfinished book.
 *
 * @param array $item Book summary.
 */
function render_resume_card( array $item ): void {
	$total    = count( Assistant\STEPS );
	$position = 1 + (int) array_search( $item['step'], Assistant\STEPS, true );
	?>
	<div class="publileaf-resume">
		<?php render_book_cover( $item ); ?>
		<div class="publileaf-row-text">
			<h2>
				<?php
				/* translators: %s: Book title. */
				printf( esc_html__( 'Continue: “%s”', 'publileaf' ), esc_html( $item['title'] ) );
				?>
			</h2>
			<p><?php echo esc_html( $item['next'] ); ?></p>
			<span class="publileaf-progress" aria-hidden="true">
				<?php for ( $number = 1; $number <= $total; $number++ ) : ?>
					<span<?php echo $number < $position ? ' class="is-done"' : ( $number === $position ? ' class="is-current"' : '' ); ?>></span>
				<?php endfor; ?>
			</span>
			<p class="description">
				<?php
				$name = Assistant\step_labels()[ $item['step'] ];
				/* translators: 1: Current step number, 2: Number of steps, 3: Name of the step. */
				printf( esc_html__( 'Step %1$d of %2$d · %3$s', 'publileaf' ), (int) $position, (int) $total, esc_html( $name ) );
				?>
			</p>
		</div>
		<a class="button button-primary button-hero" href="<?php echo esc_url( wizard_url( $item['id'], 'resume' ) ); ?>"><?php esc_html_e( 'Continue', 'publileaf' ); ?><span class="screen-reader-text">: <?php echo esc_html( $item['title'] ); ?></span></a>
	</div>
	<?php
}

/**
 * Print one row of the list.
 *
 * @param array $item Book summary.
 */
function render_book_row( array $item ): void {
	$finished = $item['ready'] || $item['online'] || $item['waiting'];
	$archived = metadata_exists( 'post', $item['id'], Catalogue\ARCHIVED_META );
	// The unfinished book of somebody else opens at its details, not where it would be published.
	$foreign = $item['others'] && ! $finished;
	if ( $item['ready'] ) {
		$action = __( 'Check', 'publileaf' );
	} else {
		$action = $finished || $foreign ? __( 'Change', 'publileaf' ) : __( 'Continue', 'publileaf' );
	}
	// Checking and continuing need the steps of the assistant, which approve all parts.
	$url = $finished && ! $item['ready'] ? book_url( $item['id'] ) : wizard_url( $item['id'], $foreign ? 'details' : 'resume' );
	?>
	<li class="publileaf-row">
		<?php render_book_cover( $item ); ?>
		<div class="publileaf-row-text">
			<h2><?php echo esc_html( $item['title'] ); ?></h2>
			<?php if ( $item['author'] ) : ?>
				<p class="description"><?php echo esc_html( $item['author'] ); ?></p>
			<?php endif; ?>
			<p>
				<span class="publileaf-state <?php echo $item['online'] ? 'is-online' : 'is-offline'; ?>"><?php echo $item['online'] ? esc_html__( 'Online', 'publileaf' ) : esc_html__( 'Not online yet', 'publileaf' ); ?></span>
				<span class="publileaf-hint"><?php echo esc_html( $item['hint'] ); ?></span>
			</p>
		</div>
		<div class="publileaf-row-actions">
			<?php if ( $archived ) : ?>
				<?php render_archive_button( $item['id'], $item['title'], true, __( 'Bring back', 'publileaf' ) ); ?>
			<?php else : ?>
				<a class="button" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $action ); ?><span class="screen-reader-text">: <?php echo esc_html( $item['title'] ); ?></span></a>
				<?php if ( ! Catalogue\book_is_public( $item['id'] ) ) : ?>
					<?php render_archive_button( $item['id'], $item['title'], false, __( 'Archive', 'publileaf' ) ); ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
	</li>
	<?php
}

/**
 * Say how many books wait for the current user's approval.
 */
function render_waiting_notice(): void {
	$count = Assistant\waiting_count();
	if ( ! $count ) {
		return;
	}
	/* translators: %d: Number of books. */
	$message = sprintf( _n( '%d book waits for your approval.', '%d books wait for your approval.', $count, 'publileaf' ), $count );
	echo '<p class="publileaf-waiting">' . esc_html( $message ) . '</p>';
}

/**
 * Print one page of books with the search, the filter and the paging links.
 *
 * @param int    $page   Page number.
 * @param string $show   Filter from requested_book_filter().
 * @param string $search Words from requested_book_search().
 */
function render_book_list( int $page, string $show, string $search = '' ): void {
	$list  = Assistant\book_list( $page, $show, $search );
	$items = $list['books'];
	$start = '' === $show && '' === $search && 1 === $page;

	// Books put away are still books: the welcome is only for someone without any.
	if ( ! $items && $start && ! Catalogue\query_drafts( 1, 'archived' )->posts ) {
		?>
		<div class="publileaf-empty">
			<h2><?php esc_html_e( 'Your first book is only a few steps away.', 'publileaf' ); ?></h2>
			<p><?php esc_html_e( 'You need the finished book file, for example an EPUB.', 'publileaf' ); ?></p>
		</div>
		<?php
		return;
	}

	if ( $start ) {
		render_waiting_notice();
		// Asked separately: the unfinished book may be older than a full page of online books.
		// Own books only, so that nobody publishes the draft of somebody else in passing.
		foreach ( Catalogue\query_drafts( 1, 'offline', '', true )->posts as $book ) {
			$item = Assistant\book_summary( $book );
			// A book that waits for someone else has nothing to continue with.
			if ( $item['ready'] || ! $item['waiting'] ) {
				render_resume_card( $item );
				break;
			}
		}
	}

	$filters = array(
		''         => __( 'All', 'publileaf' ),
		'online'   => __( 'Online', 'publileaf' ),
		'offline'  => __( 'Not online yet', 'publileaf' ),
		'archived' => __( 'Archived', 'publileaf' ),
	);
	$kept    = '' === $search ? array() : array( 'find' => rawurlencode( $search ) );
	?>
	<form class="publileaf-search" role="search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
		<input type="hidden" name="page" value="publileaf">
		<?php if ( $show ) : ?>
			<input type="hidden" name="show" value="<?php echo esc_attr( $show ); ?>">
		<?php endif; ?>
		<label for="publileaf-find"><?php esc_html_e( 'Title or author', 'publileaf' ); ?></label>
		<input type="search" id="publileaf-find" name="find" maxlength="100" value="<?php echo esc_attr( $search ); ?>">
		<button type="submit" class="button"><?php esc_html_e( 'Search', 'publileaf' ); ?></button>
		<?php if ( '' !== $search ) : ?>
			<a href="<?php echo esc_url( library_url( $show ? array( 'show' => $show ) : array() ) ); ?>"><?php esc_html_e( 'Clear search', 'publileaf' ); ?></a>
		<?php endif; ?>
	</form>
	<nav class="publileaf-filter" aria-label="<?php esc_attr_e( 'Filter books', 'publileaf' ); ?>">
		<?php foreach ( $filters as $value => $label ) : ?>
			<a href="<?php echo esc_url( library_url( ( $value ? array( 'show' => $value ) : array() ) + $kept ) ); ?>"<?php echo $value === $show ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<?php if ( ! $items ) : ?>
		<p><?php echo '' === $search ? esc_html__( 'No books here yet.', 'publileaf' ) : esc_html__( 'No books match your search.', 'publileaf' ); ?></p>
	<?php else : ?>
		<ul class="publileaf-list">
			<?php array_map( __NAMESPACE__ . '\\render_book_row', $items ); ?>
		</ul>
	<?php endif; ?>
	<?php
	if ( $list['pages'] > 1 ) {
		$links = paginate_links(
			array(
				'base'      => library_url( ( $show ? array( 'show' => $show ) : array() ) + $kept ) . '%_%',
				'format'    => '&paged=%#%',
				'total'     => $list['pages'],
				'current'   => $page,
				'type'      => 'list',
				'prev_text' => __( 'Previous page', 'publileaf' ),
				'next_text' => __( 'Next page', 'publileaf' ),
			)
		);
		printf( '<nav aria-label="%s">%s</nav>', esc_attr__( 'Draft pages', 'publileaf' ), wp_kses_post( $links ?? '' ) );
	}
}
