<?php
/**
 * Battlegrounds games: background import of new recorded matches.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: reads the newest complete matches, parses each replay once and stores a compact record.
 *
 * Page views only read the stored feed; they never call the provider.
 */
final class HS_BG_Games_Sync {

	public const HOOK     = 'hs_bg_games_sync';
	public const OPTION   = 'hs_bg_games_feed';
	public const SCHEDULE = 'hs_bg_games_quarter_hour';

	public const MAX_GAMES = 240;

	private const LIST_LIMIT    = 100;
	private const LIST_PAGES    = 3;
	private const PER_RUN       = 6;
	private const BACKFILL      = 8;
	private const NAME_LOOKUPS  = 10;
	private const CATALOG_PAGES = 8;
	private const MAX_ATTEMPTS  = 3;
	private const BUDGET        = 40;
	private const MAX_REPLAY    = 12582912;
	private const LOCK_TTL      = 300;
	private const LOCK          = 'hs_bg_games_sync_lock';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes keeps the feed fresh with three matches per run.
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * Quarter-hour interval.
	 *
	 * @param mixed $schedules Registered schedules.
	 * @return mixed
	 */
	public static function schedules( $schedules ) {
		if ( is_array( $schedules ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => 'Every 15 minutes (Battlegrounds games)',
			);
		}
		return $schedules;
	}

	/** Book the recurring job; switched off together with the page. */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( HS_BG_Games_Page::disabled() ) {
			if ( false !== $next ) {
				wp_clear_scheduled_hook( self::HOOK );
			}
			return;
		}
		if ( false === $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/** Cron entry point. */
	public static function cron(): void {
		self::run( self::PER_RUN, self::CATALOG_PAGES );
	}

	/**
	 * One bounded import pass.
	 *
	 * @param int $games Matches to import at most.
	 * @param int $pages Catalog pages to refresh at most.
	 * @return array{added: int, failed: int, backfilled: int, named: int, catalog: int, skipped: string}
	 */
	public static function run( int $games, int $pages ): array {
		$stats = array(
			'added'      => 0,
			'failed'     => 0,
			'backfilled' => 0,
			'named'      => 0,
			'catalog'    => 0,
			'skipped'    => '',
		);
		if ( HS_BG_Games_Page::disabled() ) {
			$stats['skipped'] = 'disabled';
			return $stats;
		}
		if ( ! self::lock() ) {
			$stats['skipped'] = 'locked';
			return $stats;
		}
		try {
			$started          = time();
			$stats['catalog'] = HS_BG_Games_Catalog::refresh( $pages );
			$feed             = self::feed();
			$known            = array_flip( array_column( $feed['games'], 'id' ) );
			$candidates       = self::candidates( count( $feed['games'] ) < self::MAX_GAMES ? self::LIST_PAGES : 1 );
			$listed           = array_fill_keys( $candidates, true );
			foreach ( $candidates as $id ) {
				if ( isset( $known[ $id ] ) || ( $feed['failed'][ $id ] ?? 0 ) >= self::MAX_ATTEMPTS ) {
					continue;
				}
				if ( $stats['added'] + $stats['failed'] >= $games || time() - $started > self::BUDGET ) {
					break;
				}
				// Count the attempt before the work: a fatal error cannot make one match retry forever.
				$feed['failed'][ $id ] = ( $feed['failed'][ $id ] ?? 0 ) + 1;
				self::save( $feed, $listed );
				$game = self::import( $id );
				if ( false === $game ) {
					// No real final board in the archive: never try this match again.
					$feed['failed'][ $id ] = self::MAX_ATTEMPTS;
					self::save( $feed, $listed );
					++$stats['failed'];
					continue;
				}
				if ( null === $game ) {
					++$stats['failed'];
					continue;
				}
				$feed['games'][] = $game;
				unset( $feed['failed'][ $id ] );
				self::save( $feed, $listed );
				++$stats['added'];
			}
			$stats['backfilled'] = self::backfill( $feed, $listed, $started );
			$stats['named']      = time() - $started > self::BUDGET ? 0 : HS_BG_Games_Catalog::resolve( self::card_ids( $feed['games'] ), self::NAME_LOOKUPS );
			if ( $stats['added'] + $stats['backfilled'] > 0 ) {
				HS_BG_Games_Page::purge();
			}
			if ( $stats['added'] > 0 ) {
				// The tier list links to final boards and shows the count for each hero.
				if ( class_exists( 'HS_BG_Heroes_Page' ) && ! HS_BG_Heroes_Page::disabled() ) {
					HS_BG_Heroes_Page::purge();
				}
				HS_BG_Games_Sitemap::notify( self::feed()['games'] );
			}
			// Pictures of games no longer kept, and art downloaded a month ago.
			HS_BG_Games_Share::cleanup( array_merge( $feed['games'], HS_BG_Games_Embed::all() ) );
		} finally {
			self::unlock();
		}
		do_action( 'hs_bg_games_sync_result', $stats );
		return $stats;
	}

	/**
	 * Add per-turn series to games stored before the charts existed; only the match JSON is read again.
	 *
	 * @param array{games: list<array<string, mixed>>, failed: array<string, int>, updated: int} $feed    Feed.
	 * @param array<string, bool>                                                                $listed  Ids in the latest listing.
	 * @param int                                                                                $started Run start time.
	 */
	private static function backfill( array &$feed, array $listed, int $started ): int {
		$asked  = 0;
		$filled = 0;
		foreach ( $feed['games'] as $index => $game ) {
			$version = is_array( $game['series'] ?? null ) ? (int) ( $game['series']['v'] ?? 1 ) : 0;
			$tries   = (int) ( $game['series_tries'] ?? 0 );
			if ( $version >= HS_BG_Games_Summary::SERIES_VERSION || $tries >= self::MAX_ATTEMPTS || ! is_int( $game['turns'] ?? null ) || $asked >= self::BACKFILL || time() - $started > self::BUDGET ) {
				continue;
			}
			$match = Manacost_Koloda_API::get( '/v1/battlegrounds/matches/' . (string) $game['id'], array(), 300 );
			++$asked;
			// A failed read is retried by the next runs, three times at most; the game keeps rendering meanwhile.
			if ( is_wp_error( $match ) || ! is_array( $match['data']['data'] ?? null ) ) {
				$feed['games'][ $index ]['series_tries'] = $tries + 1;
				continue;
			}
			$feed['games'][ $index ]['series'] = HS_BG_Games_Summary::series_of( $match['data']['data'] + array( 'turns' => $game['turns'] ) );
			unset( $feed['games'][ $index ]['series_tries'] );
			++$filled;
		}
		if ( $asked > 0 ) {
			self::save( $feed, $listed );
		}
		return $filled;
	}

	/**
	 * Card ids shown by the games: chronomal picks first, then boards and purchases.
	 *
	 * @param array<int, array<string, mixed>> $games Stored games.
	 * @return array<int, string>
	 */
	private static function card_ids( array $games ): array {
		$picks = array();
		$other = array();
		foreach ( $games as $game ) {
			$picks = array_merge( $picks, array_column( is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array(), 'id' ) );
			$other = array_merge( $other, array_column( is_array( $game['final'] ?? null ) ? $game['final'] : array(), 'id' ), self::bought_ids( $game ) );
		}
		return array_values( array_unique( array_map( 'strval', array_merge( $picks, $other ) ) ) );
	}

	/**
	 * Card ids bought over a game.
	 *
	 * @param array<string, mixed> $game Stored game.
	 * @return array<int, mixed>
	 */
	private static function bought_ids( array $game ): array {
		$ids = array();
		foreach ( is_array( $game['tiers'] ?? null ) ? $game['tiers'] : array() as $tier ) {
			foreach ( array( 'minions', 'spells' ) as $kind ) {
				$ids = array_merge( $ids, array_column( is_array( $tier[ $kind ] ?? null ) ? $tier[ $kind ] : array(), 0 ) );
			}
		}
		return $ids;
	}

	/**
	 * Stored feed: newest first.
	 *
	 * @return array{games: list<array<string, mixed>>, failed: array<string, int>, updated: int}
	 */
	public static function feed(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$games  = is_array( $stored['games'] ?? null ) ? array_filter( $stored['games'], 'is_array' ) : array();
		return array(
			'games'   => array_values( array_filter( $games, array( HS_BG_Games_Summary::class, 'showable' ) ) ),
			'failed'  => is_array( $stored['failed'] ?? null ) ? $stored['failed'] : array(),
			'updated' => (int) ( $stored['updated'] ?? 0 ),
		);
	}

	/**
	 * Newest complete matches that have a replay and post-match data; older pages fill an unfull feed.
	 *
	 * @param int $pages List pages of LIST_LIMIT matches to read.
	 * @return list<string>
	 */
	private static function candidates( int $pages ): array {
		$ids = array();
		for ( $page = 0; $page < $pages; $page++ ) {
			$result = Manacost_Koloda_API::get(
				'/v1/battlegrounds/matches',
				array(
					'complete' => 'true',
					'limit'    => self::LIST_LIMIT,
					'offset'   => $page * self::LIST_LIMIT,
				)
			);
			$rows   = is_wp_error( $result ) || ! is_array( $result['data']['data'] ?? null ) ? array() : $result['data']['data'];
			foreach ( $rows as $row ) {
				$id = is_array( $row ) && is_string( $row['review_id'] ?? null ) ? $row['review_id'] : '';
				if ( 1 === preg_match( HS_BG_Games_Summary::UUID_PATTERN, $id ) && ! empty( $row['has_replay'] ) && ! empty( $row['has_post_match'] ) ) {
					$ids[] = $id;
				}
			}
			// A short or failed page is the end of the archive for this run.
			if ( count( $rows ) < self::LIST_LIMIT ) {
				break;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Match JSON plus its parsed replay as one record; the temporary archive is always removed.
	 *
	 * @param string $id Validated review id.
	 * @return array<string, mixed>|false|null Record, false for a match without a real final board, null on failure.
	 */
	private static function import( string $id ) {
		// A match is read once; do not keep its large post-match payload for a day.
		$match = Manacost_Koloda_API::get( '/v1/battlegrounds/matches/' . $id, array(), 300 );
		if ( is_wp_error( $match ) || ! is_array( $match['data']['data'] ?? null ) ) {
			return null;
		}
		$probe = HS_BG_Games_Summary::build( $match['data']['data'], array() );
		if ( null !== $probe && ! HS_BG_Games_Summary::showable( $probe ) ) {
			return false;
		}
		$file = Manacost_Koloda_API::download( '/v1/battlegrounds/matches/' . $id . '/replay', self::MAX_REPLAY );
		if ( is_wp_error( $file ) ) {
			return null;
		}
		// A fatal error while parsing still removes the archive.
		register_shutdown_function( 'wp_delete_file', $file );
		try {
			$replay = HS_BG_Games_Replay::parse( $file );
		} finally {
			wp_delete_file( $file );
		}
		return is_wp_error( $replay ) ? null : HS_BG_Games_Summary::build( $match['data']['data'], $replay );
	}

	/**
	 * Keep the newest games and forget failures of matches the provider no longer lists.
	 *
	 * @param array{games: list<array<string, mixed>>, failed: array<string, int>, updated: int} $feed   Feed with new records.
	 * @param array<string, bool>                                                                $listed Ids in the latest listing.
	 */
	private static function save( array $feed, array $listed ): void {
		usort( $feed['games'], static fn( array $left, array $right ): int => (int) $right['played_at'] <=> (int) $left['played_at'] );
		update_option(
			self::OPTION,
			array(
				'games'   => array_slice( $feed['games'], 0, self::MAX_GAMES ),
				'failed'  => array_intersect_key( $feed['failed'], $listed ),
				'updated' => time(),
			),
			false
		);
	}

	/** Single runner across cron and CLI. */
	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( self::LOCK, 1, 'hs_bg_games', self::LOCK_TTL );
		}
		if ( false !== get_transient( self::LOCK ) ) {
			return false;
		}
		set_transient( self::LOCK, 1, self::LOCK_TTL );
		return true;
	}

	/** Release the runner lock. */
	private static function unlock(): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( self::LOCK, 'hs_bg_games' );
			return;
		}
		delete_transient( self::LOCK );
	}
}
