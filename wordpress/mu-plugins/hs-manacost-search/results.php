<?php
/**
 * The /?s= results page uses the same ranking as the live suggestions (articles only).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Replaces WordPress' LIKE search of the main search query with the ranked article IDs.
 */
final class HS_Search_Results {

	private const LIMIT = 300;

	/**
	 * The query being rewritten, so posts_search only touches it.
	 *
	 * @var WP_Query|null
	 */
	private static ?WP_Query $query = null;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'pre_get_posts', array( self::class, 'rank' ) );
		add_filter( 'posts_search', array( self::class, 'drop_like_search' ), 10, 2 );
	}

	/**
	 * Feeds ranked IDs into the main search query; leaves it alone when the index has nothing.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function rank( WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() || $query->is_feed() || ! HS_Search_Index::ready() ) {
			return;
		}
		$result = HS_Search_Engine::search( (string) $query->get( 's' ), 'post', self::LIMIT );
		$ids    = array_map(
			static function ( array $hit ): int {
				return (int) $hit['object_id'];
			},
			$result['items']
		);
		if ( array() === $ids ) {
			return;
		}
		self::$query = $query;
		$query->set( 'post_type', 'post' );
		$query->set( 'post__in', $ids );
		$query->set( 'orderby', 'post__in' );
		$query->set( 'ignore_sticky_posts', true );
	}

	/**
	 * The ranked IDs already encode the match; WordPress' own LIKE clause would only drop corrected results.
	 *
	 * @param string   $search SQL search clause.
	 * @param WP_Query $query  Query.
	 */
	public static function drop_like_search( string $search, WP_Query $query ): string {
		return null !== self::$query && $query === self::$query ? '' : $search;
	}
}
