<?php
/**
 * Database queries of the site feed.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the WP_Query calls behind the top block, the feed and the VIP box.
 */
final class HS_Site_Feed_Query {

	/** Query var that carries a type filter to the posts_where callback. */
	private const TYPE_VAR = 'hs_site_feed_type';

	/**
	 * Term taxonomy ids per category group, resolved once per request.
	 *
	 * @var array<string, int[]>
	 */
	private static array $ids = array();

	/**
	 * Categories of the «Все рубрики» list, resolved once per request.
	 *
	 * @var array<string, array{id: int, name: string, parent: string, count: int}>|null
	 */
	private static ?array $rubrics = null;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'posts_where', array( self::class, 'where' ), 10, 2 );
	}

	/**
	 * Bounded title search keeps the patch history available when other news fills the feed.
	 *
	 * @return WP_Post[]
	 */
	public static function updates(): array {
		return self::only_posts(
			get_posts(
				array(
					'category_name'    => 'novosti',
					'posts_per_page'   => 25,
					'has_password'     => false,
					's'                => 'Обновление',
					'search_columns'   => array( 'post_title' ),
					'suppress_filters' => false,
				)
			)
		);
	}

	/**
	 * Newest published posts for the top block.
	 *
	 * @return WP_Post[]
	 */
	public static function latest(): array {
		return self::only_posts(
			self::posts(
				array(
					'posts_per_page' => HS_Site_Feed_Model::TOP,
					'no_found_rows'  => true,
				)
			)->posts
		);
	}

	/**
	 * Newest VIP posts for the sidebar box.
	 *
	 * @param int $count Posts to return.
	 * @return WP_Post[]
	 */
	public static function vip( int $count ): array {
		$ids = self::ids( HS_Site_Feed_Model::GROUPS['vip'] );
		if ( ! $ids ) {
			return array();
		}
		return self::only_posts(
			self::posts(
				array(
					'posts_per_page' => $count,
					'no_found_rows'  => true,
					'tax_query'      => array( self::tax( $ids ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- three indexed rows for the sidebar.
				)
			)->posts
		);
	}

	/**
	 * One page of the feed for a parsed request, without the posts of the top block.
	 *
	 * @param array{tip: string, klass: string, rubrika: string, page: int} $request Parsed request.
	 * @param int[]                                                         $pinned Ids shown in the top block.
	 * @return array{posts: WP_Post[], pages: int}
	 */
	public static function feed( array $request, array $pinned ): array {
		$pinned = array_values( array_filter( $pinned, static fn( int $id ): bool => $id > 0 ) );
		if ( $request['page'] > HS_Site_Feed_Model::MAX_PAGE ) {
			return array(
				'posts' => array(),
				'pages' => HS_Site_Feed_Model::MAX_PAGE,
			);
		}
		$args     = array(
			'posts_per_page' => HS_Site_Feed_Model::PER_PAGE,
			'offset'         => HS_Site_Feed_Model::offset( $request['page'] ),
			'post__not_in'   => $pinned,
		);
		$taxonomy = array();
		$groups   = array(
			'polya'  => 'bg',
			'arena'  => 'arena',
			'volnyj' => 'wild',
			'vip'    => 'vip',
		);
		$types    = array(
			'novosti'   => 'news',
			'gaidy'     => 'guide',
			'meta'      => 'meta',
			'kolody'    => 'decks',
			'potasovka' => 'brawl',
		);
		if ( isset( $groups[ $request['tip'] ] ) ) {
			$taxonomy[] = self::tax( self::ids( HS_Site_Feed_Model::GROUPS[ $groups[ $request['tip'] ] ] ) );
		} elseif ( isset( $types[ $request['tip'] ] ) ) {
			$args[ self::TYPE_VAR ] = $types[ $request['tip'] ];
		}
		if ( '' !== $request['klass'] ) {
			$taxonomy[] = self::tax( self::ids( array( HS_Site_Feed_Model::CLASSES[ $request['klass'] ][0] ) ) );
		}
		$rubric = '' !== $request['rubrika'] ? ( self::rubrics()[ $request['rubrika'] ] ?? null ) : null;
		if ( null !== $rubric ) {
			$taxonomy[] = array(
				'taxonomy'         => 'category',
				'field'            => 'term_id',
				'terms'            => array( $rubric['id'] ),
				'include_children' => true,
			);
		}
		if ( $taxonomy ) {
			$args['tax_query'] = $taxonomy; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one page of an indexed listing.
		}
		// Filter pages skip the page cache; keep their result until any post or term changes.
		$key    = 'feed-' . md5( (string) wp_json_encode( array( $request, $pinned ) ) ) . '-' . wp_cache_get_last_changed( 'posts' ) . '-' . wp_cache_get_last_changed( 'terms' );
		$cached = wp_cache_get( $key, 'hs_site_feed' );
		if ( is_array( $cached ) && isset( $cached['ids'], $cached['found'] ) && is_array( $cached['ids'] ) ) {
			$ids   = array_map( 'intval', $cached['ids'] );
			$found = (int) $cached['found'];
		} else {
			$query = self::posts( $args + array( 'fields' => 'ids' ) );
			$ids   = array_values( array_filter( $query->posts, 'is_int' ) );
			$found = (int) $query->found_posts;
			wp_cache_set(
				$key,
				array(
					'ids'   => $ids,
					'found' => $found,
				),
				'hs_site_feed',
				10 * MINUTE_IN_SECONDS
			);
		}
		return array(
			'posts' => self::by_ids( $ids ),
			'pages' => HS_Site_Feed_Model::page_count( $found ),
		);
	}

	/**
	 * Posts by id in the given order (posts() primes terms, meta and thumbnails).
	 *
	 * @param int[] $ids Post ids.
	 * @return WP_Post[]
	 */
	private static function by_ids( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		$query = self::posts(
			array(
				'post__in'       => $ids,
				'orderby'        => 'post__in',
				'posts_per_page' => count( $ids ),
				'no_found_rows'  => true,
			)
		);
		return self::only_posts( $query->posts );
	}

	/**
	 * Non-empty categories by slug for the «Все рубрики» list, sorted by name.
	 *
	 * @return array<string, array{id: int, name: string, parent: string, count: int}>
	 */
	public static function rubrics(): array {
		if ( null !== self::$rubrics ) {
			return self::$rubrics;
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => true,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		$terms = is_array( $terms ) ? $terms : array();
		$slugs = array();
		foreach ( $terms as $term ) {
			$slugs[ $term->term_id ] = $term->slug;
		}
		$list = array();
		foreach ( $terms as $term ) {
			$list[ $term->slug ] = array(
				'id'     => (int) $term->term_id,
				'name'   => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'parent' => $slugs[ $term->parent ] ?? '',
				'count'  => (int) $term->count,
			);
		}
		self::$rubrics = $list;
		return $list;
	}

	/**
	 * Class keys that have at least one guide, for the crest row.
	 *
	 * @return string[]
	 */
	public static function classes_with_guides(): array {
		$keys = array();
		foreach ( HS_Site_Feed_Model::CLASSES as $key => $class ) {
			$term = get_term_by( 'slug', $class[0], 'category' );
			if ( $term instanceof WP_Term && $term->count > 0 ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * Add the type condition of a feed query; other queries pass through.
	 *
	 * @param string   $where SQL WHERE clause.
	 * @param WP_Query $query Current query.
	 */
	public static function where( string $where, WP_Query $query ): string {
		$type = $query->get( self::TYPE_VAR );
		if ( ! is_string( $type ) || '' === $type ) {
			return $where;
		}
		global $wpdb;
		$brawl = self::exists( 'brawl' );
		$meta  = $wpdb->prepare(
			"( {$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_title LIKE %s OR ",
			'%' . $wpdb->esc_like( 'мета-отчет' ) . '%',
			'%' . $wpdb->esc_like( 'мета-отчёт' ) . '%',
			'%' . $wpdb->esc_like( 'vicious syndicate' ) . '%'
		) . self::exists( 'meta' ) . ' )';
		$decks = self::exists( 'decks' );
		$news  = self::exists( 'news' );
		$rules = array(
			'brawl' => $brawl,
			'meta'  => "NOT {$brawl} AND {$meta}",
			'decks' => "NOT {$brawl} AND NOT {$meta} AND {$decks}",
			'news'  => "NOT {$brawl} AND NOT {$meta} AND NOT {$decks} AND {$news}",
			'guide' => "NOT {$brawl} AND NOT {$meta} AND NOT {$decks} AND NOT {$news}",
		);
		return isset( $rules[ $type ] ) ? $where . ' AND ( ' . $rules[ $type ] . ' )' : $where;
	}

	/**
	 * Run a published-posts query with shared defaults.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 */
	private static function posts( array $args ): WP_Query {
		$query = new WP_Query(
			$args + array(
				'post_type'           => 'post',
				'post_status'         => 'publish',
				'ignore_sticky_posts' => true,
				'orderby'             => 'date',
				'order'               => 'DESC',
			)
		);
		if ( ! isset( $args['fields'] ) ) {
			update_post_thumbnail_cache( $query );
		}
		return $query;
	}

	/**
	 * Post objects of a query result (queries here never ask for ids only).
	 *
	 * @param array<int, int|WP_Post> $posts Query result.
	 * @return WP_Post[]
	 */
	private static function only_posts( array $posts ): array {
		return array_values( array_filter( $posts, static fn( $post ): bool => $post instanceof WP_Post ) );
	}

	/**
	 * Tax query clause for term taxonomy ids; no ids match nothing.
	 *
	 * @param int[] $ids Term taxonomy ids.
	 * @return array<string, mixed>
	 */
	private static function tax( array $ids ): array {
		return array(
			'taxonomy'         => 'category',
			'field'            => 'term_taxonomy_id',
			'terms'            => $ids ? $ids : array( 0 ),
			'include_children' => false,
		);
	}

	/**
	 * SQL EXISTS test for a category group, built from integer ids only.
	 *
	 * @param string $group Group key from HS_Site_Feed_Model::GROUPS.
	 */
	private static function exists( string $group ): string {
		global $wpdb;
		$ids = self::ids( HS_Site_Feed_Model::GROUPS[ $group ] );
		if ( ! $ids ) {
			return '( 1 = 0 )';
		}
		return "EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} hs_tr WHERE hs_tr.object_id = {$wpdb->posts}.ID AND hs_tr.term_taxonomy_id IN ( " . implode( ',', $ids ) . ' ) )';
	}

	/**
	 * Term taxonomy ids of category slugs (missing slugs are skipped).
	 *
	 * @param string[] $slugs Category slugs.
	 * @return int[]
	 */
	private static function ids( array $slugs ): array {
		$key = implode( ',', $slugs );
		if ( ! isset( self::$ids[ $key ] ) ) {
			$ids               = get_terms(
				array(
					'taxonomy'   => 'category',
					'slug'       => $slugs,
					'hide_empty' => false,
					'fields'     => 'tt_ids',
				)
			);
			self::$ids[ $key ] = is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
		}
		return self::$ids[ $key ];
	}
}
