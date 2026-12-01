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

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'posts_where', array( self::class, 'where' ), 10, 2 );
	}

	/**
	 * Newest published posts for the top block.
	 *
	 * @return WP_Post[]
	 */
	public static function latest(): array {
		return self::posts(
			array(
				'posts_per_page' => HS_Site_Feed_Model::TOP,
				'no_found_rows'  => true,
			)
		)->posts;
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
		return self::posts(
			array(
				'posts_per_page' => $count,
				'no_found_rows'  => true,
				'tax_query'      => array( self::tax( $ids ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- three indexed rows for the sidebar.
			)
		)->posts;
	}

	/**
	 * One page of the feed for a parsed request.
	 *
	 * @param array{tip: string, klass: string, page: int} $request Parsed request.
	 * @return array{posts: WP_Post[], pages: int}
	 */
	public static function feed( array $request ): array {
		$after_top = '' === $request['tip'];
		$args      = array(
			'posts_per_page' => HS_Site_Feed_Model::PER_PAGE,
			'offset'         => HS_Site_Feed_Model::offset( $request['page'], $after_top ),
		);
		$taxonomy  = array();
		$groups    = array(
			'polya'  => 'bg',
			'arena'  => 'arena',
			'volnyj' => 'wild',
			'vip'    => 'vip',
		);
		$types     = array(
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
		if ( $taxonomy ) {
			$args['tax_query'] = $taxonomy; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one page of an indexed listing.
		}
		$query = self::posts( $args );
		return array(
			'posts' => $query->posts,
			'pages' => HS_Site_Feed_Model::page_count( (int) $query->found_posts, $after_top ),
		);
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
		return new WP_Query(
			$args + array(
				'post_type'           => 'post',
				'post_status'         => 'publish',
				'ignore_sticky_posts' => true,
				'orderby'             => 'date',
				'order'               => 'DESC',
			)
		);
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
