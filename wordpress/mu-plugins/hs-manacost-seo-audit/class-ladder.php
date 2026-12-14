<?php
/**
 * A time-boxed, composition-checked ladder selection for the deck feed.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A later editorial provider takes precedence over this short pilot. */
final class HS_Manacost_SEO_Ladder {

	private const REVIEWED = 1797115200; // 2026-12-12 22:40 UTC.
	private const PATCH    = '37.2.2';

	/** Only load stored patch sources on the unfiltered feed during the review window. */
	public static function register(): void {
		$now = time();
		if ( ! self::active( $now ) || has_filter( 'hs_decks_current_patch' ) || has_filter( 'hs_decks_editorial_picks' )
			|| ! class_exists( 'HS_Arena_Class_Tiers_Sync' ) || ! class_exists( 'HS_BG_Games_Sync' ) || ! class_exists( 'HS_BG_Games_Meta' ) ) {
			return;
		}

		try {
			$news = HS_Arena_Class_Tiers_Sync::stored();
			$feed = HS_BG_Games_Sync::feed();
			if ( '' !== $news['error'] || max( $news['checked'], $feed['updated'] ) > $now ) {
				return;
			}
			$patch = self::patch(
				$news['patches'][0]['version'] ?? '',
				HS_BG_Games_Meta::patch( $feed['games'] ),
				min( $news['checked'], $feed['updated'] ),
				(int) ( $feed['games'][0]['played_at'] ?? 0 ),
				$now
			);
		} catch ( Throwable $error ) {
			do_action( 'hs_decks_picks_unavailable', get_class( $error ) );
			return;
		}
		$rows = self::reviewed( $patch, $now );
		if ( array() !== $rows ) {
			add_filter( 'hs_decks_current_patch', static fn(): string => $patch );
			add_filter( 'hs_decks_editorial_picks', static fn(): array => $rows );
		}
	}

	/**
	 * Require agreement between release coverage and observed game versions.
	 *
	 * @param string $release Latest release article version.
	 * @param string $observed Version observed in a match.
	 * @param int    $checked Older of the two refresh times.
	 * @param int    $played  Time of the newest game, independent of sync attempts.
	 * @param int    $now     UTC timestamp.
	 */
	public static function patch( string $release, string $observed, int $checked, int $played, int $now ): string {
		return $release === $observed && max( $checked, $played ) <= $now && min( $checked, $played ) > $now - 6 * HOUR_IN_SECONDS ? $release : '';
	}

	/**
	 * Never renew a review on render.
	 *
	 * @param int $now UTC timestamp.
	 */
	private static function active( int $now ): bool {
		return self::REVIEWED <= $now && $now < self::REVIEWED + 3 * DAY_IN_SECONDS;
	}

	/**
	 * Live Standard meta picks built from recent published Standard decks when no manual editorial filter overrides.
	 *
	 * Groups by distinct deck_archetype (up to 5). Only reports archetype winrate when aggregate sample across
	 * the archetype is >= 100 games; smaller samples are explicitly labeled as a single player's result or
	 * editorial fallback without fabricated meta ratings.
	 *
	 * @param string $patch Current patch string (may be empty if patch sources are stale).
	 * @return list<array<string, mixed>>
	 */
	public static function live_standard_picks( string $patch ): array {
		if ( ! function_exists( 'get_posts' ) || ! function_exists( 'get_post_meta' ) || ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( 'deck_mode' ) ) {
			return array();
		}
		$cache_key = 'hs_decks_live_std_picks_v1_' . md5( $patch );
		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return array_values( array_filter( $cached, 'is_array' ) );
			}
		}

		$posts = get_posts(
			array(
				'post_type'      => 'hs_deck',
				'post_status'    => 'publish',
				'posts_per_page' => 60,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'date_query'     => array(
					array(
						'after'     => '14 days ago',
						'inclusive' => true,
					),
				),
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- bounded 14-day Standard deck query cached in a transient.
					array(
						'taxonomy' => 'deck_mode',
						'field'    => 'slug',
						'terms'    => 'standart',
					),
				),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- excludes hidden/archived decks; result cached in transient.
					'relation' => 'AND',
					array(
						'relation' => 'OR',
						array(
							'key'     => '_hide_from_feed',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_hide_from_feed',
							'value'   => '1',
							'compare' => '!=',
						),
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => '_hs_deck_archived',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_hs_deck_archived',
							'value'   => '1',
							'compare' => '!=',
						),
					),
				),
			)
		);

		$by_arch = self::group_standard_decks( $posts );
		if ( array() === $by_arch ) {
			return array();
		}

		uasort(
			$by_arch,
			static function ( array $left, array $right ): int {
				$by_games = $right['total_games'] <=> $left['total_games'];
				return 0 !== $by_games ? $by_games : $right['latest_ts'] <=> $left['latest_ts'];
			}
		);

		$now  = time();
		$rows = array();
		foreach ( array_slice( $by_arch, 0, 5 ) as $group ) {
			$rows[] = self::format_live_pick( $group, $patch, $now );
		}

		if ( function_exists( 'set_transient' ) ) {
			set_transient( $cache_key, $rows, 15 * MINUTE_IN_SECONDS );
		}
		return $rows;
	}

	/**
	 * Groups recent published Standard decks by archetype slug.
	 *
	 * @param array<int, mixed> $posts Queried deck posts.
	 * @return array<string, array<string, mixed>>
	 */
	private static function group_standard_decks( array $posts ): array {
		$by_arch      = array();
		$placeholders = array( 'chernovik', 'bez-arhetipa', 'other', 'draft' );
		foreach ( $posts as $deck ) {
			if ( ! $deck instanceof WP_Post ) {
				continue;
			}
			$slug = self::deck_archetype_slug( $deck, $placeholders );
			if ( '' === $slug ) {
				continue;
			}
			self::accumulate_archetype_deck( $by_arch, $slug, $deck );
		}
		return $by_arch;
	}

	/**
	 * Returns a non-placeholder archetype slug when the deck also has a non-empty deck code.
	 *
	 * @param WP_Post            $deck         Deck post.
	 * @param array<int, string> $placeholders Excluded placeholder slugs.
	 */
	private static function deck_archetype_slug( WP_Post $deck, array $placeholders ): string {
		if ( '' === trim( (string) get_post_meta( $deck->ID, '_deck_code', true ) ) ) {
			return '';
		}
		$terms = get_the_terms( $deck, 'deck_archetype' );
		if ( ! is_array( $terms ) || ! isset( $terms[0]->slug ) ) {
			return '';
		}
		$slug = (string) $terms[0]->slug;
		return '' !== $slug && ! in_array( $slug, $placeholders, true ) ? $slug : '';
	}

	/**
	 * Adds one deck post into its archetype accumulator bucket.
	 *
	 * @param array<string, array<string, mixed>> $by_arch Accumulator map.
	 * @param string                              $slug    Archetype slug.
	 * @param WP_Post                             $deck    Deck post.
	 */
	private static function accumulate_archetype_deck( array &$by_arch, string $slug, WP_Post $deck ): void {
		$games  = (int) get_post_meta( $deck->ID, '_hs_deck_sort_games', true );
		$wr     = (float) get_post_meta( $deck->ID, '_hs_deck_sort_winrate', true );
		$ts     = (int) get_post_time( 'U', true, $deck );
		$player = trim( (string) get_post_meta( $deck->ID, '_deck_streamer', true ) );
		if ( in_array( strtolower( $player ), array( 'unknown', 'неизвестно', 'n/a' ), true ) ) {
			$player = '';
		}
		if ( ! isset( $by_arch[ $slug ] ) ) {
			$by_arch[ $slug ] = array(
				'deck'        => $deck,
				'best_games'  => $games,
				'best_wr'     => $wr,
				'best_player' => $player,
				'total_games' => 0,
				'weighted_wr' => 0.0,
				'lists'       => 0,
				'latest_ts'   => $ts,
			);
		}
		++$by_arch[ $slug ]['lists'];
		$by_arch[ $slug ]['latest_ts'] = max( $by_arch[ $slug ]['latest_ts'], $ts );
		if ( $games > 0 && $wr > 0 ) {
			$by_arch[ $slug ]['total_games'] += $games;
			$by_arch[ $slug ]['weighted_wr'] += $wr * $games;
		}
		if ( $games > $by_arch[ $slug ]['best_games'] ) {
			$by_arch[ $slug ]['deck']        = $deck;
			$by_arch[ $slug ]['best_games']  = $games;
			$by_arch[ $slug ]['best_wr']     = $wr;
			$by_arch[ $slug ]['best_player'] = $player;
		}
	}

	/**
	 * Formats one grouped archetype into a pick row for HS_Manacost_SEO_Feed::picks().
	 *
	 * @param array<string, mixed> $group Archetype bucket.
	 * @param string               $patch Current patch.
	 * @param int                  $now   Current UTC timestamp.
	 * @return array<string, mixed>
	 */
	private static function format_live_pick( array $group, string $patch, int $now ): array {
		$deck        = $group['deck'];
		$total_games = (int) $group['total_games'];
		$is_meta     = $total_games >= 100 && (int) $group['lists'] >= 2;
		$wr          = $is_meta ? round( (float) $group['weighted_wr'] / max( 1, $total_games ), 1 ) : 0.0;
		$source_url  = (string) get_post_meta( $deck->ID, '_deck_source_url', true );
		$rank        = preg_match( '/legend/i', $source_url ) ? 'Легенда' : 'Ладдер';
		$best_player = (string) $group['best_player'];
		$player      = $is_meta ? '' : ( '' !== $best_player ? $best_player : 'одного игрока' );
		$why         = 'Свежий список из ладдера: данные по архетипу ещё накапливаются.';
		if ( $is_meta ) {
			$why = sprintf( 'Архетип в мете: %d свежих списков за 14 дней.', (int) $group['lists'] );
		} elseif ( '' !== $best_player ) {
			$why = sprintf( 'Свежий список игрока %s: отдельная выборка одного игрока.', $best_player );
		}
		return array(
			'deck_id'           => (int) $deck->ID,
			'patch'             => $patch,
			'format'            => 'standart',
			'author'            => $is_meta ? 'Срез ладдера' : 'Выбор редакции',
			'reviewed_at'       => max( 1, (int) $group['latest_ts'] ),
			'expires_at'        => $now + 12 * HOUR_IN_SECONDS,
			'why'               => $why,
			'rank'              => $rank,
			'period'            => 'за 14 дней',
			'archetype_winrate' => $wr,
			'archetype_games'   => $is_meta ? $total_games : 0,
			'single_player'     => $player,
		);
	}

	/**
	 * Public deck IDs with digests of the reviewed compositions. No win-rate claims.
	 *
	 * @param string $patch Confirmed patch.
	 * @param int    $now   UTC timestamp.
	 * @return list<array<string,mixed>>
	 */
	public static function reviewed( string $patch, int $now ): array {
		if ( self::PATCH !== $patch || ! self::active( $now ) ) {
			return array();
		}

		$common = array(
			'patch'       => $patch,
			'format'      => 'standart',
			'author'      => 'Подборка ИИ',
			'reviewed_at' => self::REVIEWED,
			'expires_at'  => self::REVIEWED + 3 * DAY_IN_SECONDS,
		);
		return array(
			$common + array(
				'deck_id'     => 327235,
				'code_sha256' => '6fbb7d1275a74ebf58b340005669df412dfe47f96a8d9966ca2fbbfc096ae1f8',
				'why'         => 'Быстрый старт: 14 карт за одну ману.',
			),
			$common + array(
				'deck_id'     => 327229,
				'code_sha256' => '88befbf8debed1b5373390932727f37e5b3ea11b94ede9d78cac2ada23593f35',
				'why'         => 'Контроль стола: две «Снежные бури» против натиска.',
			),
			$common + array(
				'deck_id'     => 327258,
				'code_sha256' => 'e1f0d5072f19eb654790876502f2319ba13bc1cafc7a619dd135761618c6a441',
				'why'         => 'Долгая игра: задание «Достичь равновесия» и Н’Зот.',
			),
		);
	}
}
