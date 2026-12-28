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

	/**
	 * The most reliable decks of the week, one per class, take turns by day.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function deck(): ?array {
		$best = array();
		foreach ( self::decks() as $deck ) {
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
	 * Decks readers copied most this week.
	 *
	 * @param int $skip Deck of the day, already on the page.
	 * @return list<array<string, mixed>>
	 */
	public static function popular( int $skip ): array {
		$decks = array_filter( self::decks(), static fn( array $deck ): bool => $deck['id'] !== $skip && $deck['copies'] > 0 );
		usort( $decks, static fn( array $a, array $b ): int => $b['copies'] <=> $a['copies'] );
		return array_slice( $decks, 0, 3 );
	}

	/**
	 * Largest changes of an archetype's share: the last day against the whole patch.
	 *
	 * @return list<array{name: string, url: string, image: string, change: float}>
	 */
	public static function meta(): array {
		if ( ! class_exists( 'HS_Archetypes_Data' ) || HS_Archetypes_Page::disabled() ) {
			return array();
		}
		$patch = array();
		foreach ( HS_Archetypes_Data::rows( 'standard', 'diamond', 'patch' ) as $row ) {
			$patch[ $row['slug'] ] = (float) $row['pop'];
		}
		$rows = array();
		foreach ( HS_Archetypes_Data::rows( 'standard', 'diamond', 'day' ) as $row ) {
			$change = isset( $patch[ $row['slug'] ] ) ? round( (float) $row['pop'] - $patch[ $row['slug'] ], 1 ) : 0.0;
			if ( 0.0 === $change || (int) $row['games'] < self::MIN_DAY_GAMES ) {
				continue;
			}
			$art    = HS_Archetypes_Assets::art( 'standard', (string) $row['slug'] );
			$rows[] = array(
				'name'   => (string) $row['name'],
				'url'    => HS_Archetypes_Page::detail_path( 'standard', (string) $row['slug'] ),
				'image'  => $art['webp'][128] ?? ( '' === (string) $row['class'] ? '' : HS_Archetypes_Render_Parts::crest_url( (string) $row['class'] ) ),
				'change' => $change,
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => abs( $b['change'] ) <=> abs( $a['change'] ) );
		return array_slice( $rows, 0, 3 );
	}

	/**
	 * Battlegrounds heroes with the best average place.
	 *
	 * @return list<array{name: string, image: string, place: string}>
	 */
	public static function heroes(): array {
		$slice = class_exists( 'HS_BG_Heroes_Data' ) && class_exists( 'HS_BG_Heroes_Render' ) && ! HS_BG_Heroes_Page::disabled()
			? HS_BG_Heroes_Data::slice( HS_BG_Heroes_Data::DEFAULT_MMR, HS_BG_Heroes_Data::DEFAULT_PERIOD )
			: null;
		$rows  = array();
		if ( null === $slice ) {
			return $rows;
		}
		foreach ( array_slice( HS_BG_Heroes_Data::sort( $slice['heroes'] ), 0, 3 ) as $hero ) {
			$rows[] = array(
				'name'  => (string) $hero['name'],
				'image' => HS_BG_Heroes_Render::art( (string) $hero['id'], 256 ),
				'place' => HS_BG_Heroes_Render::place( (float) $hero['avg'] ),
			);
		}
		return $rows;
	}

	/**
	 * Standard decks of the week that the public feed shows.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function decks(): array {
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
				'posts_per_page' => 300, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- ids only, a week of decks.
				'no_found_rows'  => true,
				'date_query'     => array( array( 'after' => '7 days ago' ) ),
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
				'copies'  => (int) get_post_meta( $id, '_deck_copies', true ),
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
