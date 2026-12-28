<?php
/**
 * Articles of the new home page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every article shows once: each section excludes the articles claimed above.
 *
 * @phpstan-type Article array{id: int, url: string, title: string, date: string, day: string, thumb: int, mode: string, topic: string, kind: string, vip: bool, tags: list<string>}
 */
final class HS_New_Home_Posts {

	private const WEEKLY_VIEWS = 'post_views_count_7_day_total';

	private const NOT_STANDARD = array( 'polya-srazhenij', 'volnyj-rezhim', 'arena-hearthstone', 'novosti', 'bluepost', 'new-player-hearthstone', 'duels', 'klassicheskij-rezhim', 'priklyuchenie' );

	/**
	 * Articles already on the page.
	 *
	 * @var list<int>
	 */
	private static array $used = array();

	/**
	 * All sections in the order they claim articles.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	public static function sections(): array {
		self::$used = array();
		$guides     = array( 'gajdy-hearthstone', 'meta-game', 'top-decks-article' );
		// The rarest subject picks first: subscribers' articles alone would take the newest Wild guides away.
		$sections = array(
			'front'   => self::take( 6 ),
			'wild'    => self::take( 4, array( 'volnyj-rezhim' ), HS_New_Home_Labels::NEWS, self::newer( 75 ) ),
			'bg'      => self::take( 3, array( 'polya-srazhenij' ), HS_New_Home_Labels::NEWS, self::newer( 45 ) ),
			'vip'     => self::take( 3, array( 'vip' ), array(), self::newer( 45 ) ),
			'starter' => self::starter(),
			'std'     => self::take( 4, $guides, self::NOT_STANDARD, self::newer( 45 ) ),
			'news'    => self::take( 4, array_merge( HS_New_Home_Labels::NEWS, array( 'pot' ) ), array( 'top-decks-article' ), self::newer( 45 ) ),
			'picks'   => self::take(
				8, // Two batches leave popular guides for the recommendations below.
				array(),
				array( 'pot' ), // A Tavern Brawl is over in a week.
				self::newer( 30 ) + array(
					'orderby'    => array(
						'views' => 'DESC',
						'date'  => 'DESC',
						'ID'    => 'DESC',
					),
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the page is cached; the date range keeps the set small.
						'views' => array(
							'key'     => self::WEEKLY_VIEWS,
							'value'   => 0,
							'compare' => '>',
							'type'    => 'NUMERIC',
						),
					),
				)
			),
		);
		// The weekly carousel only renders complete groups of four. Release its unused tail.
		$remainder = count( $sections['picks'] ) % 4;
		if ( $remainder ) {
			array_splice( $sections['picks'], -$remainder );
			array_splice( self::$used, -$remainder );
		}
		$sections['missed'] = self::missed();
		$sections['pool']   = self::take( 24 );
		return $sections;
	}

	/**
	 * Latest released patch per format. A Battlegrounds hotfix does not age constructed guides.
	 *
	 * @return array<string, string>
	 */
	private static function patch_dates(): array {
		$dates = array();
		$today = current_datetime()->format( 'Y-m-d' );
		foreach ( class_exists( HS_Patch_Archive::class ) ? HS_Patch_Archive::catalog() : array() as $patch ) {
			if ( $patch['date'] > $today ) {
				continue;
			}
			foreach ( $patch['modes'] as $mode ) {
				$dates[ $mode ] = max( $dates[ $mode ] ?? '', $patch['date'] );
			}
		}
		return $dates;
	}

	/**
	 * Prefer current guides, alternating modes within each access level.
	 * The browser keeps this order when replacing articles already read.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function missed(): array {
		$items = self::take( 12, array(), array_merge( HS_New_Home_Labels::NEWS, array( 'pot' ) ), self::newer( 45 ) );
		$dates = self::patch_dates();
		$views = array();
		foreach ( $items as $index => $item ) {
			$mode                              = in_array( $item['mode'], array( 'std', 'wild' ), true ) ? 'hs' : $item['mode'];
			$items[ $index ]['previous_patch'] = $item['date'] < ( $dates[ $mode ] ?? '' );
			$views[ $item['id'] ]              = (int) get_post_meta( $item['id'], self::WEEKLY_VIEWS, true );
		}
		// Stable sorts keep the newest first for equal or missing counters.
		usort( $items, static fn( $a, $b ) => $views[ $b['id'] ] <=> $views[ $a['id'] ] );
		$counts = array();
		$ranks  = array();
		foreach ( $items as $item ) {
			$group                = $item['mode'] . (int) $item['vip'] . (int) $item['previous_patch'];
			$counts[ $group ]     = ( $counts[ $group ] ?? 0 ) + 1;
			$ranks[ $item['id'] ] = array( $item['previous_patch'], $item['vip'], $counts[ $group ] );
		}
		usort( $items, static fn( $a, $b ) => $ranks[ $a['id'] ] <=> $ranks[ $b['id'] ] );
		return $items;
	}

	/**
	 * Age limit of a section: it gets shorter rather than old.
	 *
	 * @param int $days Oldest article.
	 * @return array<string, mixed>
	 */
	private static function newer( int $days ): array {
		return array( 'date_query' => array( array( 'after' => $days . ' days ago' ) ) );
	}

	/**
	 * Paths for the random article: open guides of the last half-year.
	 *
	 * @return list<string>
	 */
	public static function random_paths(): array {
		$query = new WP_Query(
			self::query( 40, array( 'gajdy-hearthstone', 'polya-srazhenij' ), array( 'vip', 'novosti', 'bluepost' ) )
			+ self::newer( 180 ) + array(
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$paths = array();
		foreach ( $query->posts as $post ) {
			$paths[] = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
		}
		return array_values( array_filter( $paths ) );
	}

	/**
	 * Newest articles for the column beside other pages, without the ones editors keep off the home page.
	 *
	 * The mark is checked on the found articles: as a query condition it reads the fields of every article and
	 * takes a third of a second.
	 *
	 * @param int      $count How many.
	 * @param string[] $in    Any of these categories.
	 * @return list<array<string, mixed>>
	 */
	public static function newest( int $count, array $in = array() ): array {
		$args                 = self::query( $count + 4, $in, array() );
		$args['post__not_in'] = array(); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- nothing is excluded.
		unset( $args['meta_query'] );
		$query = new WP_Query( $args );
		update_post_thumbnail_cache( $query );
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post && count( $items ) < $count && '0' !== get_post_meta( $post->ID, '_hs_show_on_homepage', true ) ) {
				$items[] = self::article( $post );
			}
		}
		return $items;
	}

	/**
	 * First steps chosen by hand, topped up from the beginners' category.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function starter(): array {
		$chosen = self::take(
			3,
			array(),
			array(),
			array(
				'post_name__in' => HS_New_Home_Promo::STARTER,
				'orderby'       => 'post_name__in',
			)
		);
		return count( $chosen ) < 3 ? array_merge( $chosen, self::take( 3 - count( $chosen ), array( 'new-player-hearthstone' ) ) ) : $chosen;
	}

	/**
	 * Take the next articles and remember them.
	 *
	 * @param int                  $count   How many.
	 * @param string[]             $in      Any of these categories, children included.
	 * @param string[]             $not_in  None of these categories.
	 * @param array<string, mixed> $extra   Further query arguments.
	 * @return list<array<string, mixed>>
	 */
	private static function take( int $count, array $in = array(), array $not_in = array(), array $extra = array() ): array {
		$args = self::query( $count, $in, $not_in );
		if ( isset( $extra['meta_query'] ) ) {
			$extra['meta_query'] = array_merge( $args['meta_query'], $extra['meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- see sections().
		}
		$query = new WP_Query( array_merge( $args, $extra ) );
		update_post_thumbnail_cache( $query );
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[]      = self::article( $post );
				self::$used[] = $post->ID;
			}
		}
		return $items;
	}

	/**
	 * Published articles without the ones editors keep off the home page.
	 *
	 * @param int      $count  How many.
	 * @param string[] $in     Any of these categories.
	 * @param string[] $not_in None of these categories.
	 * @return array<string, mixed>
	 */
	private static function query( int $count, array $in, array $not_in ): array {
		$terms = array();
		$lists = array(
			'IN'     => $in,
			'NOT IN' => $not_in,
		);
		foreach ( $lists as $operator => $slugs ) {
			if ( $slugs ) {
				$terms[] = array(
					'taxonomy' => 'category',
					'field'    => 'slug',
					'terms'    => $slugs,
					'operator' => $operator,
				);
			}
		}
		return array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => $count,
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			'post__not_in'        => self::$used, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- at most seventy ids on a cached page.
			'tax_query'           => $terms, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the page is cached.
			'meta_query'          => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the page is cached.
				array(
					'relation' => 'OR',
					array(
						'key'     => '_hs_show_on_homepage',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_hs_show_on_homepage',
						'value'   => '0',
						'compare' => '!=',
					),
				),
			),
		);
	}

	/**
	 * What a card needs, unescaped.
	 *
	 * @param WP_Post $post Article.
	 * @return array<string, mixed>
	 */
	private static function article( WP_Post $post ): array {
		$terms = get_the_category( $post->ID );
		$slugs = array_values( wp_list_pluck( $terms, 'slug' ) );
		$title = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = (string) preg_replace( '/^\(обновлено\)\s*/iu', '', $title );
		return array(
			'id'    => $post->ID,
			'url'   => (string) get_permalink( $post ),
			'title' => $title,
			'date'  => (string) get_the_date( 'Y-m-d', $post ),
			'day'   => (string) get_the_date( 'j F', $post ),
			'thumb' => (int) get_post_thumbnail_id( $post ),
			'mode'  => HS_New_Home_Labels::mode( $slugs ),
			'topic' => HS_New_Home_Labels::topic( $slugs, $title ),
			'kind'  => HS_New_Home_Labels::kind( $slugs, $title ),
			'vip'   => in_array( 'vip', $slugs, true ),
			'tags'  => array_values( array_diff( $slugs, array( 'vip', 'gajdy-hearthstone' ) ) ),
		);
	}
}
