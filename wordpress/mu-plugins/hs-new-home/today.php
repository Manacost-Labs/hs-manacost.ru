<?php
/**
 * Numbers of «Сегодня в Hearthstone» and «Популярные сборки».
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Reads the snapshots of the meta, heroes and deck feed modules; a missing module leaves its block out. */
final class HS_New_Home_Today {

	/** A deck of the day needs this many games and this win rate. */
	private const MIN_GAMES   = 40;
	private const MIN_WINRATE = 52.0;

	/** So many decks take turns, each of its own class. */
	private const TURNS = 5;

	/** Archetypes with a smaller sample per day jump around. */
	private const MIN_DAY_GAMES = 200;

	/** Older numbers carry their date, much older ones are not news and leave the page. */
	private const FRESH    = 36 * HOUR_IN_SECONDS;
	private const OUTDATED = 7 * DAY_IN_SECONDS;

	/**
	 * The most reliable decks of the week, one per class, take turns by day.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function deck(): ?array {
		$best = array();
		foreach ( self::decks( 7 ) as $deck ) {
			$key = '' === $deck['class'] ? $deck['title'] : $deck['class'];
			if ( $deck['games'] >= self::MIN_GAMES && $deck['winrate'] >= self::MIN_WINRATE && ( ! isset( $best[ $key ] ) || self::proven( $deck ) > self::proven( $best[ $key ] ) ) ) {
				$best[ $key ] = $deck;
			}
		}
		if ( ! $best ) {
			return null;
		}
		usort( $best, static fn( array $a, array $b ): int => self::proven( $b ) <=> self::proven( $a ) );
		$now = current_datetime();
		return $best[ intdiv( $now->getTimestamp() + $now->getOffset(), DAY_IN_SECONDS ) % min( self::TURNS, count( $best ) ) ];
	}

	/**
	 * Win rate the games prove: the lower end of the 95% Wilson interval. 63% over 47 games is worth less than 60% over 740.
	 *
	 * @param array<string, mixed> $deck Deck with games.
	 */
	private static function proven( array $deck ): float {
		$rate  = $deck['winrate'] / 100;
		$games = $deck['games'];
		$z     = 1.96;
		return ( $rate + $z * $z / ( 2 * $games ) - $z * sqrt( $rate * ( 1 - $rate ) / $games + $z * $z / ( 4 * $games * $games ) ) ) / ( 1 + $z * $z / $games );
	}

	/**
	 * Decks of the last month readers copied most in seven days, each name once.
	 *
	 * @param array<string, mixed>|null $day Deck of the day, already on the page.
	 * @return list<array<string, mixed>>
	 */
	public static function popular( ?array $day ): array {
		$log    = array( 'Unified_HS_Deck_Copy_Events', 'counts_by_post' );
		$counts = is_callable( $log ) ? (array) call_user_func( $log, current_datetime()->modify( '-6 days' )->format( 'Y-m-d' ), '' ) : array();
		arsort( $counts );
		$taken = null === $day ? array() : array( $day['title'] => true );
		$best  = array();
		foreach ( $counts ? self::decks( 30, array_keys( $counts ) ) : array() as $deck ) {
			if ( ! isset( $taken[ $deck['title'] ] ) && count( $best ) < 3 ) {
				$taken[ $deck['title'] ] = true;
				$best[]                  = $deck;
			}
		}
		return $best;
	}

	/**
	 * Largest changes of an archetype's share: the last day against the whole patch.
	 *
	 * @return array{at: int, rows: list<array{name: string, url: string, image: string, change: float}>} Rows and the date they need, 0 for fresh ones.
	 */
	public static function meta(): array {
		$slice = class_exists( 'HS_Archetypes_Data' ) && ! HS_Archetypes_Page::disabled() ? HS_Archetypes_Data::slice( 'standard', 'diamond', 'day' ) : null;
		$age   = time() - (int) ( $slice['fetched'] ?? 0 );
		$rows  = array();
		if ( $age > self::OUTDATED ) {
			return array(
				'at'   => 0,
				'rows' => $rows,
			);
		}
		$patch = array();
		foreach ( HS_Archetypes_Data::rows( 'standard', 'diamond', 'patch' ) as $row ) {
			$patch[ $row['slug'] ] = (float) $row['pop'];
		}
		foreach ( HS_Archetypes_Data::rows( 'standard', 'diamond', 'day' ) as $row ) {
			$change = isset( $patch[ $row['slug'] ] ) ? round( (float) $row['pop'] - $patch[ $row['slug'] ], 1 ) : 0.0;
			if ( 0.0 === $change || (int) $row['games'] < self::MIN_DAY_GAMES ) {
				continue;
			}
			$art    = HS_Archetypes_Assets::art( 'standard', (string) $row['slug'] );
			$rows[] = array(
				'name'   => (string) $row['name'],
				'url'    => HS_Archetypes_Page::detail_path( 'standard', (string) $row['slug'] ),
				'image'  => $art['webp'][128] ?? self::class_art( (string) $row['class'] ),
				'change' => $change,
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => abs( $b['change'] ) <=> abs( $a['change'] ) );
		return array(
			'at'   => $age > self::FRESH ? (int) $slice['fetched'] : 0,
			'rows' => array_slice( $rows, 0, 3 ),
		);
	}

	/**
	 * Battlegrounds heroes with the best average place.
	 *
	 * @return array{at: int, rows: list<array{name: string, image: string, place: string}>} Rows and the date they need, 0 for fresh ones.
	 */
	public static function heroes(): array {
		$slice = class_exists( 'HS_BG_Heroes_Data' ) && class_exists( 'HS_BG_Heroes_Render' ) && ! HS_BG_Heroes_Page::disabled()
			? HS_BG_Heroes_Data::slice( HS_BG_Heroes_Data::DEFAULT_MMR, HS_BG_Heroes_Data::DEFAULT_PERIOD )
			: null;
		$age   = time() - (int) ( $slice['fetched'] ?? 0 );
		$rows  = array();
		foreach ( $age > self::OUTDATED ? array() : array_slice( HS_BG_Heroes_Data::sort( $slice['heroes'] ), 0, 3 ) as $hero ) {
			$rows[] = array(
				'name'  => (string) $hero['name'],
				'image' => HS_BG_Heroes_Render::art( (string) $hero['id'], 256 ),
				'place' => HS_BG_Heroes_Render::place( (float) $hero['avg'] ),
			);
		}
		return array(
			// The week of games moves slower than a day of them.
			'at'   => $rows && ( $slice['stale'] || $age > 2 * self::FRESH ) ? (int) $slice['fetched'] : 0,
			'rows' => $rows,
		);
	}

	/**
	 * Hero of a class: stands in for an archetype without card art.
	 *
	 * @param string $class_key Class key or ''.
	 */
	public static function class_art( string $class_key ): string {
		return '' === $class_key ? '' : HS_Archetypes_Render_Parts::category_base() . 'art/class-' . $class_key . '.webp';
	}

	/**
	 * Card art of a deck's archetype, as its card in the feed shows it, or the hero of its class.
	 *
	 * @param array<string, mixed> $deck Deck.
	 */
	public static function deck_art( array $deck ): string {
		$terms = get_the_terms( $deck['id'], 'deck_archetype' );
		$terms = is_array( $terms ) ? $terms : array();
		$page  = apply_filters(
			'hs_decks_archetype_page',
			null,
			array(
				'format'   => 'standard',
				'terms'    => wp_list_pluck( $terms, 'term_id' ),
				'names'    => array_merge( wp_list_pluck( $terms, 'name' ), array( $deck['title'] ) ),
				'class'    => $deck['class'],
				'identity' => (string) apply_filters( 'hs_morph_deck_identity', '', $deck['id'], 'standard' ),
			)
		);
		return is_array( $page ) && '' !== (string) ( $page['art'] ?? '' ) ? (string) $page['art'] : self::class_art( $deck['class'] );
	}

	/**
	 * Recent Standard decks that the public feed shows.
	 *
	 * @param int   $days Oldest deck.
	 * @param int[] $only Only these decks, in this order.
	 * @return list<array<string, mixed>>
	 */
	private static function decks( int $days, array $only = array() ): array {
		$visible = array( 'Unified_HS_Deck_Visibility', 'feed_ids' );
		if ( ! is_callable( $visible ) || ! class_exists( 'HS_Archetypes_Render_Parts' ) ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => 'hs_deck',
				'post_status'    => 'publish',
				'has_password'   => false,
				'fields'         => 'ids',
				'post__in'       => $only,
				'orderby'        => $only ? 'post__in' : 'date',
				'posts_per_page' => 300, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- ids only, a month of decks at most.
				'no_found_rows'  => true,
				'date_query'     => array( array( 'after' => $days . ' days ago' ) ),
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the page is cached.
					array(
						'taxonomy' => 'deck_mode',
						'field'    => 'slug',
						'terms'    => 'standart',
					),
				),
			)
		);
		$ids = (array) call_user_func( $visible, $ids );
		update_object_term_cache( $ids, 'hs_deck' );
		$decks = array();
		foreach ( $ids as $id ) {
			$code = (string) get_post_meta( $id, '_deck_code', true );
			if ( 1 !== preg_match( '~^[A-Za-z0-9+/=]{20,}$~', $code ) ) {
				continue;
			}
			$terms   = get_the_terms( $id, 'deck_class' );
			$class   = is_array( $terms ) && $terms ? self::class_key( $terms[0]->name ) : '';
			$decks[] = array(
				'id'      => (int) $id,
				'title'   => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'url'     => (string) get_permalink( $id ),
				'code'    => $code,
				'class'   => $class,
				'dust'    => (int) get_post_meta( $id, '_dust_cost', true ),
				'games'   => (int) get_post_meta( $id, '_hs_deck_sort_games', true ),
				'winrate' => (float) get_post_meta( $id, '_hs_deck_sort_winrate', true ),
			);
		}
		return $decks;
	}

	/**
	 * Class key by the Russian name of a deck's class.
	 *
	 * @param string $name Term name.
	 */
	private static function class_key( string $name ): string {
		return (string) array_search( mb_strtolower( $name ), array_map( 'mb_strtolower', HS_Archetypes_Values::CLASSES ), true );
	}
}
