<?php
/**
 * Sitemap of approved book pages.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Catalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Lists only approved entries; the private book type has no core sitemap.
 */
final class Book_Sitemap extends \WP_Sitemaps_Provider {

	/**
	 * Set the address parts of this sitemap.
	 */
	public function __construct() {
		$this->name        = 'books';
		$this->object_type = 'books';
	}

	/**
	 * Addresses on one sitemap page.
	 *
	 * @param int    $page_num       Page of the sitemap.
	 * @param string $object_subtype Unused.
	 */
	public function get_url_list( $page_num, $object_subtype = '' ): array {
		$urls = array();
		// Whole posts, so posts and metadata are cached in bulk for the addresses.
		foreach ( $this->approved_books( (int) $page_num, 'all' )->posts as $book ) {
			$url = book_page_url( $book->ID );
			if ( '' !== $url ) {
				$urls[] = array( 'loc' => $url );
			}
		}
		return $urls;
	}

	/**
	 * Number of sitemap pages.
	 *
	 * @param string $object_subtype Unused.
	 */
	public function get_max_num_pages( $object_subtype = '' ): int {
		return (int) $this->approved_books( 1, 'ids' )->max_num_pages;
	}

	/**
	 * Approved books.
	 *
	 * @param int    $page   Page number.
	 * @param string $fields "ids" or "all".
	 */
	private function approved_books( int $page, string $fields ): \WP_Query {
		return new \WP_Query(
			array(
				'post_type'              => BOOK_TYPE,
				'post_status'            => 'draft',
				// Approval is stored as metadata; the query is paged.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'               => PUBLIC_LISTING_META,
				'fields'                 => $fields,
				'posts_per_page'         => wp_sitemaps_get_max_urls( $this->object_type ),
				'paged'                  => max( 1, $page ),
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'update_post_term_cache' => false,
			)
		);
	}
}
