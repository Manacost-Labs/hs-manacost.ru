<?php
/**
 * Battlegrounds games: background import of new recorded matches.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/storage.php';

/**
 * WP-Cron job: reads the newest complete matches, parses each replay once and stores a compact record.
 *
 * Page views only read the stored feed; they never call the provider.
 */
final class HS_BG_Games_Sync {

	public const HOOK           = 'hs_bg_games_sync';
	public const OPTION         = 'hs_bg_games_feed';
	public const ARCHIVE_OPTION = 'hs_bg_games_hero_archive';
	public const SCHEDULE       = 'hs_bg_games_quarter_hour';

	public const MAX_GAMES        = 3000;
	public const ARCHIVE_PER_HERO = 3;
	private const ARCHIVE_HEROES  = 160;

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
			$candidates       = self::candidates( count( $feed['games'] ) < self::LIST_LIMIT * self::LIST_PAGES ? self::LIST_PAGES : 1 );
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
			HS_BG_Games_Share::cleanup( array_merge( $feed['games'], self::archived_games(), HS_BG_Games_Embed::all() ) );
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
			$record = HS_BG_Games_Storage::expand( $game );
			if ( isset( $record['details'] ) ) {
				$feed['games'][ $index ]['series_tries'] = $tries + 1;
				continue;
			}
			$feed['games'][ $index ]           = $record;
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
			foreach ( array_column( is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array(), 'id' ) as $id ) {
				$picks[ (string) $id ] = (string) $id;
			}
			$board = array_column( is_array( $game['final'] ?? null ) ? $game['final'] : array(), 'id' );
			foreach ( array_merge( $board, HS_BG_Games_Storage::bought_ids( $game ) ) as $id ) {
				$other[ (string) $id ] = (string) $id;
			}
		}
		return array_values( $picks + $other );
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
	 * Archived games per base hero id: preserved when matches roll out of the 3000-game window
	 * so hero landing pages keep examples with dates instead of flipping to noindex.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	public static function hero_archive(): array {
		$stored = get_option( self::ARCHIVE_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$clean = array();
		foreach ( $stored as $hero => $rows ) {
			$hero = (string) $hero;
			if ( ! HS_BG_Games_Replay::valid_id( $hero ) || ! is_array( $rows ) ) {
				continue;
			}
			$items = array();
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && HS_BG_Games_Summary::showable( $row ) ) {
					$row['archived'] = true;
					$items[]         = $row;
				}
			}
			if ( array() !== $items ) {
				$clean[ $hero ] = array_slice( $items, 0, self::ARCHIVE_PER_HERO );
			}
		}
		return $clean;
	}

	/**
	 * Flat list of all archived hero games.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function archived_games(): array {
		$all = array();
		foreach ( self::hero_archive() as $rows ) {
			foreach ( $rows as $row ) {
				$all[] = $row;
			}
		}
		return $all;
	}

	/**
	 * Find an archived hero game by its 8-character id prefix.
	 *
	 * @param string $slug Lowercase 8-character review id prefix.
	 * @return array<string, mixed>|null
	 */
	public static function archived_game( string $slug ): ?array {
		foreach ( self::archived_games() as $game ) {
			if ( str_starts_with( (string) ( $game['id'] ?? '' ), $slug ) ) {
				return $game;
			}
		}
		return null;
	}

	/**
	 * Live games for one base hero supplemented by archived examples (up to ARCHIVE_PER_HERO)
	 * when the rolling 3000-game window has fewer than ARCHIVE_PER_HERO matches for that hero.
	 *
	 * @param string                     $hero Base hero card id.
	 * @param list<array<string, mixed>> $live Live games in the rolling feed.
	 * @return list<array<string, mixed>>
	 */
	public static function games_for_hero( string $hero, array $live ): array {
		$matches = array_values(
			array_filter(
				$live,
				static fn( array $game ): bool => HS_BG_Games_Filters::hero_of( $game ) === $hero
			)
		);
		if ( count( $matches ) >= self::ARCHIVE_PER_HERO ) {
			return $matches;
		}
		return self::supplement_games( $matches, self::hero_archive()[ $hero ] ?? array() );
	}

	/**
	 * Fill a sparse hero list from the same archive snapshot used to select its landing.
	 *
	 * @param list<array<string, mixed>> $matches Live games of this hero.
	 * @param list<array<string, mixed>> $archive Archived games of this hero.
	 * @return list<array<string, mixed>>
	 */
	public static function supplement_games( array $matches, array $archive ): array {
		if ( count( $matches ) >= self::ARCHIVE_PER_HERO || array() === $archive ) {
			return $matches;
		}
		$seen = array_flip( array_map( 'strval', array_column( $matches, 'id' ) ) );
		foreach ( $archive as $row ) {
			$id = (string) ( $row['id'] ?? '' );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$row['archived'] = true;
			$matches[]       = $row;
			$seen[ $id ]     = true;
			if ( count( $matches ) >= self::ARCHIVE_PER_HERO ) {
				break;
			}
		}
		return $matches;
	}

	/**
	 * Keep the newest games, archive overflow per hero and forget failures of unlisted matches.
	 *
	 * @param array{games: list<array<string, mixed>>, failed: array<string, int>, updated: int} $feed   Feed with new records.
	 * @param array<string, bool>                                                                $listed Ids in the latest listing.
	 */
	private static function save( array &$feed, array $listed ): void {
		usort( $feed['games'], static fn( array $left, array $right ): int => (int) $right['played_at'] <=> (int) $left['played_at'] );
		// Keep the newest provider page intact. Reuse packed rows on subsequent checkpoints.
		$count = count( $feed['games'] );
		for ( $i = self::LIST_LIMIT; $i < $count; ++$i ) {
			if ( ! isset( $feed['games'][ $i ]['details'] ) ) {
				$feed['games'][ $i ] = HS_BG_Games_Storage::pack( $feed['games'][ $i ] );
			}
		}
		$kept     = array_slice( $feed['games'], 0, self::MAX_GAMES );
		$overflow = array_slice( $feed['games'], self::MAX_GAMES );
		if ( array() !== $overflow ) {
			self::archive_overflow( $overflow );
		}
		update_option(
			self::OPTION,
			array(
				'games'   => $kept,
				'failed'  => array_intersect_key( $feed['failed'], $listed ),
				'updated' => time(),
			),
			false
		);
	}

	/**
	 * Persist the newest pruned matches per base hero so hero pages stay populated.
	 *
	 * @param list<array<string, mixed>> $overflow Games pruned beyond MAX_GAMES.
	 */
	private static function archive_overflow( array $overflow ): void {
		$archive = self::hero_archive();
		foreach ( $overflow as $game ) {
			if ( ! HS_BG_Games_Summary::showable( $game ) ) {
				continue;
			}
			$hero = HS_BG_Games_Filters::hero_of( $game );
			if ( ! HS_BG_Games_Replay::valid_id( $hero ) ) {
				continue;
			}
			$game['archived'] = true;
			$bucket           = $archive[ $hero ] ?? array();
			$by_id            = array();
			foreach ( array_merge( array( $game ), $bucket ) as $item ) {
				$id = (string) ( $item['id'] ?? '' );
				if ( '' !== $id && ! isset( $by_id[ $id ] ) ) {
					$by_id[ $id ] = $item;
				}
			}
			$rows = array_values( $by_id );
			usort( $rows, static fn( array $left, array $right ): int => (int) ( $right['played_at'] ?? 0 ) <=> (int) ( $left['played_at'] ?? 0 ) );
			$archive[ $hero ] = array_slice( $rows, 0, self::ARCHIVE_PER_HERO );
		}
		if ( count( $archive ) > self::ARCHIVE_HEROES ) {
			uasort(
				$archive,
				static fn( array $left, array $right ): int => (int) ( $right[0]['played_at'] ?? 0 ) <=> (int) ( $left[0]['played_at'] ?? 0 )
			);
			$archive = array_slice( $archive, 0, self::ARCHIVE_HEROES, true );
		}
		update_option( self::ARCHIVE_OPTION, $archive, false );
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
