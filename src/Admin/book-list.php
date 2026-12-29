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
	$show = \PubliLeaf\request_string( INPUT_GET, 'show', 'sanitize_text_field' );
	return in_array( $show, array( 'online', 'offline', 'archived' ), true ) ? $show : '';
}

/**
 * The words searched for, from the address.
 */
function requested_book_search(): string {
	// Searching has no side effects.
	$search = \PubliLeaf\request_string( INPUT_GET, 'find', 'sanitize_text_field' );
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
 * The button of a book that is not online, named after what it does next.
 *
 * @param array $item Book summary.
 * @return array{string, string} Label and address.
 */
function book_action( array $item ): array {
	// Checking and continuing need the steps of the assistant, which approve all parts.
	if ( $item['waiting'] ) {
		return $item['ready']
			? array( __( 'Check', 'publileaf' ), wizard_url( $item['id'], 'resume' ) )
			: array( __( 'Change', 'publileaf' ), book_url( $item['id'] ) );
	}
	// The unfinished book of somebody else opens at its details, not where it would be published.
	if ( $item['others'] ) {
		return array( __( 'Change', 'publileaf' ), wizard_url( $item['id'], 'details' ) );
	}
	$label = match ( $item['step'] ) {
		'upload'  => __( 'Choose file', 'publileaf' ),
		'details' => __( 'Check details', 'publileaf' ),
		'sample'  => __( 'Choose sample', 'publileaf' ),
		default   => current_user_can( Catalogue\PUBLISH_BOOKS ) ? __( 'Publish', 'publileaf' ) : __( 'Save for approval', 'publileaf' ),
	};
	return array( $label, wizard_url( $item['id'], 'resume' ) );
}

/**
 * The steps that are done, although an earlier one may still be due.
 *
 * A sample made in the one-page editor exists while the assistant still asks for the details.
 *
 * @param array $item Book summary.
 * @return string[] Step names.
 */
function done_steps( array $item ): array {
	$done = array_slice( Assistant\STEPS, 0, (int) array_search( $item['step'], Assistant\STEPS, true ) );
	if ( 'details' === $item['step'] && Assistant\read_state( $item['id'] )['sample'] ) {
		$done[] = 'sample';
	}
	return $done;
}

/**
 * Say what a book that is not online still needs.
 *
 * @param array $item Book summary.
 */
function missing_line( array $item ): string {
	// Waiting, somebody else's draft and the last step are told better by the hint.
	if ( $item['waiting'] || $item['others'] || 'publish' === $item['step'] ) {
		return $item['hint'];
	}
	$open = array_diff_key( Assistant\step_labels(), array_flip( done_steps( $item ) ) );
	/* translators: %s: Names of the steps that are still open, separated by commas. */
	return sprintf( __( 'Still missing: %s', 'publileaf' ), implode( ', ', $open ) );
}

/**
 * Print the four steps of an unfinished book. The line below says the same in words.
 *
 * @param array $item Book summary.
 */
function render_book_steps( array $item ): void {
	$done = done_steps( $item );
	?>
	<span class="publileaf-steps" aria-hidden="true">
		<?php foreach ( Assistant\step_labels() as $step => $label ) : ?>
			<span<?php echo in_array( $step, $done, true ) ? ' class="is-done"' : ( $step === $item['step'] ? ' class="is-current"' : '' ); ?>><?php echo esc_html( $label ); ?></span>
		<?php endforeach; ?>
	</span>
	<?php
}

/**
 * Print one book that is not online, or one that was put away.
 *
 * @param array $item    Book summary.
 * @param bool  $primary Whether this is the book to go on with.
 */
function render_book_row( array $item, bool $primary = false ): void {
	$archived             = metadata_exists( 'post', $item['id'], Catalogue\ARCHIVED_META );
	list( $action, $url ) = book_action( $item );
	$shop                 = \PubliLeaf\Commerce\shop_state( $item['id'] );
	// A book sold in the shop needs no page of its own, so no steps are asked for.
	$sold = $shop && $shop['live'] && ! $item['waiting'] && ! $archived;
	if ( $sold ) {
		list( $action, $url ) = array( __( 'Change', 'publileaf' ), book_url( $item['id'] ) );
		$primary              = false;
	}
	?>
	<li class="publileaf-row<?php echo $primary ? ' is-next' : ''; ?>">
		<?php render_book_cover( $item ); ?>
		<div class="publileaf-row-text">
			<h3><?php echo esc_html( $item['title'] ); ?></h3>
			<?php if ( $item['author'] ) : ?>
				<p class="description"><?php echo esc_html( $item['author'] ); ?></p>
			<?php endif; ?>
			<?php render_shop_line( $item['id'], $shop ); ?>
		</div>
		<?php if ( ! $sold ) : ?>
			<div class="publileaf-row-state">
				<?php render_book_steps( $item ); ?>
				<p><?php echo esc_html( missing_line( $item ) ); ?></p>
			</div>
		<?php endif; ?>
		<div class="publileaf-row-action">
			<?php if ( $archived ) : ?>
				<?php render_archive_button( $item['id'], $item['title'], true, __( 'Bring back', 'publileaf' ) ); ?>
			<?php else : ?>
				<a class="button<?php echo $primary ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $action ); ?><span class="screen-reader-text">: <?php echo esc_html( $item['title'] ); ?></span></a>
			<?php endif; ?>
		</div>
		<?php if ( ! $archived && ! Catalogue\book_is_public( $item['id'] ) ) : ?>
			<details class="publileaf-more">
				<summary><span aria-hidden="true">&#8943;</span><span class="screen-reader-text"><?php echo esc_html( __( 'More actions', 'publileaf' ) . ': ' . $item['title'] ); ?></span></summary>
				<div><?php render_archive_button( $item['id'], $item['title'], false, __( 'Archive', 'publileaf' ) ); ?></div>
			</details>
		<?php endif; ?>
	</li>
	<?php
}

/**
 * Print one online book.
 *
 * @param array $item Book summary.
 */
function render_book_card( array $item ): void {
	// An online book is only ready when changes wait for approval, which the assistant handles.
	$check = $item['ready'];
	$url   = $check ? wizard_url( $item['id'], 'resume' ) : book_url( $item['id'] );
	?>
	<li class="publileaf-card">
		<?php render_book_cover( $item ); ?>
		<div class="publileaf-row-text">
			<h3><?php echo esc_html( $item['title'] ); ?></h3>
			<?php if ( $item['author'] ) : ?>
				<p class="description"><?php echo esc_html( $item['author'] ); ?></p>
			<?php endif; ?>
			<p><?php echo esc_html( $item['hint'] ); ?></p>
			<?php render_shop_line( $item['id'], \PubliLeaf\Commerce\shop_state( $item['id'] ) ); ?>
		</div>
		<a class="button" href="<?php echo esc_url( $url ); ?>"><?php echo $check ? esc_html__( 'Check', 'publileaf' ) : esc_html__( 'Change', 'publileaf' ); ?><span class="screen-reader-text">: <?php echo esc_html( $item['title'] ); ?></span></a>
	</li>
	<?php
}

/**
 * Print the books that are not online as a list with their steps.
 *
 * @param array[] $items Book summaries.
 * @param bool    $lead  Whether to mark the book to go on with.
 */
function render_unfinished_books( array $items, bool $lead ): void {
	echo '<ul class="publileaf-list">';
	foreach ( $items as $item ) {
		// Own books and submitted ones only, so that nobody publishes a draft of somebody else in passing.
		$primary = $lead && ( $item['ready'] || ( ! $item['others'] && ! $item['waiting'] ) );
		render_book_row( $item, $primary );
		$lead = $lead && ! $primary;
	}
	echo '</ul>';
}

/**
 * Put the latest unfinished book of the current user on the first page, if newer drafts of others
 * pushed it off.
 *
 * @param array[] $items  Book summaries of the page.
 * @param string  $search Words from requested_book_search().
 * @return array[]
 */
function with_own_book( array $items, string $search ): array {
	$shown = array_column( $items, 'id' );
	foreach ( Catalogue\query_drafts( 1, 'offline', $search, true )->posts as $book ) {
		if ( in_array( $book->ID, $shown, true ) ) {
			break;
		}
		$item = Assistant\book_summary( $book );
		// A book that waits for someone else has nothing to continue with.
		if ( $item['ready'] || ! $item['waiting'] ) {
			array_unshift( $items, $item );
			break;
		}
	}
	return $items;
}

/**
 * Print the online books side by side.
 *
 * @param array[] $items Book summaries.
 */
function render_online_books( array $items ): void {
	echo '<ul class="publileaf-online">';
	array_map( __NAMESPACE__ . '\\render_book_card', $items );
	echo '</ul>';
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
 * Print the books with their counts, the search, the filter and the paging links.
 *
 * Without a filter the books that are not online come first and in full on the first page;
 * the paging then runs through the online books.
 *
 * @param int    $page   Page number.
 * @param string $show   Filter from requested_book_filter().
 * @param string $search Words from requested_book_search().
 */
function render_book_list( int $page, string $show, string $search = '' ): void {
	$online  = (int) Catalogue\query_drafts( 1, 'online', $search )->found_posts;
	$offline = (int) Catalogue\query_drafts( 1, 'offline', $search )->found_posts;
	$total   = $online + $offline;
	// An address beyond the online books, such as an old bookmark, starts over.
	if ( '' === $show && $page > max( 1, (int) ceil( $online / 20 ) ) ) {
		$page = 1;
	}
	$start = '' === $show && '' === $search && 1 === $page;

	// Books put away are still books: the welcome is only for someone without any.
	if ( ! $total && $start && ! Catalogue\query_drafts( 1, 'archived' )->posts ) {
		?>
		<div class="publileaf-empty">
			<h2><?php esc_html_e( 'Your first book is only a few steps away.', 'publileaf' ); ?></h2>
			<p><?php esc_html_e( 'You need the finished book file, for example an EPUB.', 'publileaf' ); ?></p>
		</div>
		<?php
		return;
	}

	$unfinished = array(
		'books' => array(),
		'pages' => 0,
	);
	$published  = $unfinished;
	$archived   = $unfinished;
	if ( 'archived' === $show ) {
		$archived = Assistant\book_list( $page, 'archived', $search );
	} elseif ( 'offline' === $show ) {
		$unfinished = Assistant\book_list( $page, 'offline', $search );
	} elseif ( 'online' === $show ) {
		$published = Assistant\book_list( $page, 'online', $search );
	} else {
		$published = Assistant\book_list( $page, 'online', $search );
		if ( 1 === $page ) {
			$unfinished          = Assistant\book_list( 1, 'offline', $search );
			$unfinished['books'] = with_own_book( $unfinished['books'], $search );
		}
	}
	$pages = 'archived' === $show ? $archived['pages'] : ( 'offline' === $show ? $unfinished['pages'] : $published['pages'] );

	if ( $start ) {
		render_waiting_notice();
	}

	if ( $total && '' === $search ) {
		/* translators: %d: Number of books. */
		$counts = array( sprintf( _n( '%d book', '%d books', $total, 'publileaf' ), $total ) );
		/* translators: %d: Number of books. */
		$counts[] = sprintf( _n( '%d online', '%d online', $online, 'publileaf' ), $online );
		/* translators: %d: Number of books. */
		$counts[] = sprintf( _n( '%d not online yet', '%d not online yet', $offline, 'publileaf' ), $offline );
		echo '<p class="publileaf-counts">' . esc_html( implode( ' · ', $counts ) ) . '</p>';
	}

	$filters = array(
		''         => array( __( 'All', 'publileaf' ), $total ),
		'offline'  => array( __( 'Not online yet', 'publileaf' ), $offline ),
		'online'   => array( __( 'Online', 'publileaf' ), $online ),
		'archived' => array( __( 'Archived', 'publileaf' ), null ),
	);
	$kept    = '' === $search ? array() : array( 'find' => rawurlencode( $search ) );
	?>
	<div class="publileaf-tools">
		<nav class="publileaf-filter" aria-label="<?php esc_attr_e( 'Filter books', 'publileaf' ); ?>">
			<?php foreach ( $filters as $value => list( $label, $count ) ) : ?>
				<a href="<?php echo esc_url( library_url( ( $value ? array( 'show' => $value ) : array() ) + $kept ) ); ?>"<?php echo $value === $show ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?><?php echo null === $count ? '' : ' <span>' . (int) $count . '</span>'; ?></a>
			<?php endforeach; ?>
		</nav>
		<form class="publileaf-search" role="search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="publileaf">
			<?php if ( $show ) : ?>
				<input type="hidden" name="show" value="<?php echo esc_attr( $show ); ?>">
			<?php endif; ?>
			<label for="publileaf-find" class="screen-reader-text"><?php esc_html_e( 'Title or author', 'publileaf' ); ?></label>
			<input type="search" id="publileaf-find" name="find" maxlength="100" placeholder="<?php esc_attr_e( 'Title or author', 'publileaf' ); ?>" value="<?php echo esc_attr( $search ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Search', 'publileaf' ); ?></button>
			<?php if ( '' !== $search ) : ?>
				<a href="<?php echo esc_url( library_url( $show ? array( 'show' => $show ) : array() ) ); ?>"><?php esc_html_e( 'Clear search', 'publileaf' ); ?></a>
			<?php endif; ?>
		</form>
	</div>
	<?php
	if ( ! $unfinished['books'] && ! $published['books'] && ! $archived['books'] ) {
		echo '<p>' . ( '' === $search ? esc_html__( 'No books here yet.', 'publileaf' ) : esc_html__( 'No books match your search.', 'publileaf' ) ) . '</p>';
	}
	if ( $unfinished['books'] ) {
		$to_do = array_filter( $unfinished['books'], static fn( array $item ): bool => $item['ready'] || ! $item['waiting'] );
		echo '<h2 class="publileaf-section">' . esc_html__( 'Not online yet', 'publileaf' );
		echo $to_do ? ' <span>' . esc_html__( 'Something is left to do here', 'publileaf' ) . '</span>' : '';
		echo '</h2>';
		render_unfinished_books( $unfinished['books'], 1 === $page );
		if ( '' === $show && $unfinished['pages'] > 1 ) {
			echo '<p><a href="' . esc_url( library_url( array( 'show' => 'offline' ) + $kept ) ) . '">' . esc_html__( 'Show all books that are not online yet', 'publileaf' ) . '</a></p>';
		}
	}
	if ( $published['books'] ) {
		echo '<h2 class="publileaf-section">' . esc_html__( 'Online', 'publileaf' ) . ' <span>' . esc_html__( 'This is what your readers see', 'publileaf' ) . '</span></h2>';
		render_online_books( $published['books'] );
	}
	if ( $archived['books'] ) {
		echo '<h2 class="screen-reader-text">' . esc_html__( 'Archived', 'publileaf' ) . '</h2>';
		echo '<ul class="publileaf-list">';
		foreach ( $archived['books'] as $item ) {
			render_book_row( $item );
		}
		echo '</ul>';
	}
	if ( $pages > 1 ) {
		$links = paginate_links(
			array(
				'base'      => library_url( ( $show ? array( 'show' => $show ) : array() ) + $kept ) . '%_%',
				'format'    => '&paged=%#%',
				'total'     => $pages,
				'current'   => $page,
				'type'      => 'list',
				'prev_text' => __( 'Previous page', 'publileaf' ),
				'next_text' => __( 'Next page', 'publileaf' ),
			)
		);
		printf( '<nav aria-label="%s">%s</nav>', esc_attr__( 'Pages of the book list', 'publileaf' ), wp_kses_post( $links ?? '' ) );
	}
}
