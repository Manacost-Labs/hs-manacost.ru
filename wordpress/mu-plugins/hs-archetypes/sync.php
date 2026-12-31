<?php
/**
 * Archetypes: hourly import of the catalogue, the rank and period slices, archetype details and card names.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job. Every response is validated before it replaces stored data; a failed, empty or older
 * response keeps the previous data. Details and card names are fetched in bounded batches: while some are
 * missing or old, a follow-up run is booked a few minutes later. Matchups and signature art come after the
 * core data, with their own time budget, so they neither take time from it nor starve when it is long.
 *
 * @phpstan-type Stats array{updated: int, unchanged: int, failed: int, details: int, cards: int, backlog: bool, art: int, art_left: bool, elapsed: int, skipped: string}
 */
final class HS_Archetypes_Sync {

	public const HOOK      = 'hs_archetypes_sync';
	public const MORE_HOOK = 'hs_archetypes_sync_more';

	public const CATALOG_PATH  = '/v1/hsguru/archetypes';
	public const META_PATH     = '/v1/hsguru/meta';
	public const HISTORY_PATH  = '/v1/hsguru/archetypes/history';
	public const ANALYSIS_PATH = '/v1/hsguru/archetypes/analysis';
	public const CARD_PATH     = '/api/v1/constructed-cards/by-dbf/';

	private const BUDGET       = 40;
	private const ASSET_BUDGET = 20; // Matchups and art, counted from the end of the core import.
	private const LOCK         = 'hs_archetypes_sync_lock';
	private const LOCK_TTL     = 300;
	private const KEEP         = 300;
	private const PAGE         = 100;
	private const MAX_PAGES    = 6;
	private const MONTHLY_MAX  = 1500;
	private const DETAIL_TTL   = 20 * HOUR_IN_SECONDS;
	private const DETAIL_BATCH = 40;
	private const CARD_BATCH   = 150;
	private const MORE_DELAY   = 180;
	private const MISSES       = 'hs_archetypes_card_misses';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_action( self::MORE_HOOK, array( self::class, 'cron_more' ) );
	}

	/**
	 * Book the hourly job; the switch is read only when the job is missing.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) && ! HS_Archetypes_Page::disabled() ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Hourly entry point. */
	public static function cron(): void {
		self::run( true, true );
	}

	/** Follow-up entry point: resume deferred slices, details and card names. */
	public static function cron_more(): void {
		self::run( false );
	}

	/**
	 * One bounded import pass.
	 *
	 * @param bool $lists Whether to refresh the catalogue and slices too.
	 * @param bool $morph Refresh the public dictionary on the hourly hook only.
	 * @return Stats
	 */
	public static function run( bool $lists = true, bool $morph = false ): array {
		$stats = array(
			'updated'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
			'details'   => 0,
			'cards'     => 0,
			'backlog'   => false,
			'art'       => 0,
			'art_left'  => false,
			'elapsed'   => 0,
			'skipped'   => '',
		);
		if ( HS_Archetypes_Page::disabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
			wp_clear_scheduled_hook( self::MORE_HOOK );
			$stats['skipped'] = 'disabled';
			return $stats;
		}
		if ( ! class_exists( 'Manacost_Koloda_API' ) ) {
			$stats['skipped'] = 'disabled';
			return $stats;
		}
		if ( false !== get_transient( self::LOCK ) ) {
			$stats['skipped'] = 'locked';
			return $stats;
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );
		try {
			$started  = time();
			$snapshot = HS_Archetypes_Data::snapshot();
			$previous = HS_Archetypes_Page::paths();
			$cursor   = get_transient( 'hs_archetypes_next_slice' );
			$resume   = is_int( $cursor ) || is_numeric( $cursor );
			$changed  = ( $lists || $resume ) && self::import_lists( $snapshot, $stats, $started, $resume ? (int) $cursor : null );
			if ( $lists ) {
				$latest = self::report_watermark();
				if ( $latest > ( $snapshot['reports_since'] ?? 0 ) ) {
					$snapshot['reports_since'] = $latest;
					$snapshot['reports_seen']  = time();
					$changed                   = true;
				}
			}
			$before = $snapshot['details'] ?? array();
			$purge  = self::import_details( $snapshot, $stats, $started );
			// Every attempted detail records its time, imported or not.
			$changed = $changed || ( $snapshot['details'] ?? array() ) !== $before;
			$left    = self::import_cards( $snapshot, $stats, $started );
			if ( $changed ) {
				$snapshot            = self::prune( $snapshot );
				$snapshot['updated'] = time();
				HS_Archetypes_Data::save( $snapshot );
				$snapshot = HS_Archetypes_Data::snapshot();
			}
			// Every run: an unchanged map writes nothing, and a new deploy gets its map without new data.
			HS_Archetypes_Links::save( $snapshot );
			if ( $stats['updated'] > 0 || $stats['cards'] > 0 ) {
				// Include pages removed since the last snapshot so stale HTML cannot survive a 404.
				$purge = array_merge( $purge, $previous, HS_Archetypes_Page::paths() );
			}
			$stats['backlog'] = false !== get_transient( 'hs_archetypes_next_slice' ) || null !== self::next_detail( $snapshot ) || $left;
			// Publish matchups and art before clearing HTML, so a cache miss sees the whole update.
			$assets            = HS_Archetypes_Assets::sync( $snapshot, time() + self::ASSET_BUDGET );
			$stats['art']      = $assets['downloaded'];
			$stats['art_left'] = $assets['left'];
			if ( array() !== $assets['paths'] ) {
				HS_Archetypes_Data::mark_updated( $assets['paths'] );
				$purge = array_merge( $purge, $assets['paths'] );
			}
			$purge = array_merge( $purge, self::refresh_names( $morph ) );
			if ( $purge ) {
				$purge[] = HS_Archetypes_Seo::SITEMAP_PATH;
				HS_Archetypes_Page::purge( array_values( array_unique( $purge ) ) );
			}
			$stats['elapsed'] = time() - $started;
			if ( ( $stats['backlog'] || $stats['art_left'] ) && false === wp_next_scheduled( self::MORE_HOOK ) ) {
				wp_schedule_single_event( time() + self::MORE_DELAY, self::MORE_HOOK );
			}
		} finally {
			delete_transient( self::LOCK );
		}
		do_action( 'hs_archetypes_sync_result', $stats );
		return $stats;
	}

	/**
	 * Invalidate cached deck cards and public pages only after publishing both files.
	 *
	 * @param bool $hourly Whether the hourly hook started this pass.
	 * @return list<string>
	 */
	private static function refresh_names( bool $hourly ): array {
		if ( ! $hourly || ! class_exists( HS_Archetypes_Morph::class ) || ! is_readable( __DIR__ . '/morph-sync.php' ) ) {
			return array();
		}
		require_once __DIR__ . '/morph-sync.php';
		if ( ! HS_Archetypes_Morph_Sync::refresh() ) {
			return array();
		}
		do_action( 'hs_archetypes_lookup_updated' );
		return array_merge(
			HS_Archetypes_Page::paths(),
			array( '/', '/meta/', '/meta/wild/', '/matchups/', '/matchups/wild/', '/vs-radar/', '/leaderboards/', '/streamers/', '/fun-decks/', '/hearthstone-top-decks/' )
		);
	}

	/**
	 * Catalogue of both formats and, within half the budget, the rank and period slices.
	 *
	 * @param array<string, mixed> $snapshot Snapshot, updated in place.
	 * @param array<string, mixed> $stats    Counters, updated in place.
	 * @phpstan-param Stats $stats
	 * @phpstan-param-out Stats $stats
	 * @param int                  $started  Start of the run.
	 * @param int|null             $cursor First pending slice, null for a new pass.
	 * @return bool Whether anything changed.
	 */
	private static function import_lists( array &$snapshot, array &$stats, int $started, ?int $cursor = null ): bool {
		$changed = false;
		if ( null === $cursor ) {
			foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
				$result = self::import_format( $snapshot, $format );
				++$stats[ $result ];
				$changed = $changed || 'updated' === $result;
			}
		}
		foreach ( HS_Archetypes_Data::slices() as $index => $slice ) {
			if ( $index < ( $cursor ?? 0 ) ) {
				continue;
			}
			if ( time() - $started > self::BUDGET / 2 ) {
				set_transient( 'hs_archetypes_next_slice', $index, DAY_IN_SECONDS );
				return $changed;
			}
			$result = self::import_slice( $snapshot, $slice['format'], $slice['rank'], $slice['period'] );
			++$stats[ $result ];
			$changed = $changed || 'updated' === $result;
		}
		if ( null !== $cursor ) {
			delete_transient( 'hs_archetypes_next_slice' );
		}
		return $changed;
	}

	/**
	 * A batch of archetype details, never-imported first.
	 *
	 * @param array<string, mixed> $snapshot Snapshot, updated in place.
	 * @param array<string, mixed> $stats    Counters, updated in place.
	 * @phpstan-param Stats $stats
	 * @phpstan-param-out Stats $stats
	 * @param int                  $started  Start of the run.
	 * @return string[] Paths of the refreshed pages.
	 */
	private static function import_details( array &$snapshot, array &$stats, int $started ): array {
		$purge = array();
		while ( time() - $started <= self::BUDGET && $stats['details'] < self::DETAIL_BATCH ) {
			$next = self::next_detail( $snapshot );
			if ( null === $next ) {
				break;
			}
			$snapshot['details'][ $next[0] . ':' . $next[1] ] = time();
			if ( self::import_detail( $next[0], $next[1], $snapshot['formats'][ $next[0] ]['items'][ $next[1] ] ) ) {
				++$stats['details'];
				$purge[] = HS_Archetypes_Page::list_path( $next[0] );
				$purge[] = HS_Archetypes_Page::detail_path( $next[0], $next[1] );
			} else {
				++$stats['failed'];
			}
		}
		return $purge;
	}

	/**
	 * A batch of missing card names. Cards the library does not answer are skipped for a day, so they never
	 * keep the follow-up job busy.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @param array<string, mixed> $stats    Counters, updated in place.
	 * @phpstan-param Stats $stats
	 * @phpstan-param-out Stats $stats
	 * @param int                  $started  Start of the run.
	 * @return bool Whether cards are left for a follow-up run.
	 */
	private static function import_cards( array $snapshot, array &$stats, int $started ): bool {
		$misses = get_transient( self::MISSES );
		$misses = is_array( $misses ) ? $misses : array();
		$wanted = self::missing_cards( $snapshot, true );
		$cards  = HS_Archetypes_Data::cards();
		// Russian names of the site dictionary first: no request, and English-only names get replaced.
		$named = HS_Archetypes_Names::russian_names( $cards, $wanted );
		$named = HS_Archetypes_Names::refresh_costs( $named, $wanted );
		if ( $named !== $cards ) {
			foreach ( $named as $dbf => $card ) {
				$stats['cards'] += ( $cards[ $dbf ] ?? null ) !== $card ? 1 : 0;
			}
			$cards = $named;
		}
		$missing = array_values( array_diff( $wanted, array_keys( $cards ), array_keys( $misses ) ) );
		$tried   = 0;
		foreach ( $missing as $dbf ) {
			if ( time() - $started > self::BUDGET || $tried >= self::CARD_BATCH ) {
				break;
			}
			++$tried;
			$card = self::import_card( $dbf );
			if ( null === $card ) {
				$misses[ $dbf ] = time();
				set_transient( self::MISSES, $misses, DAY_IN_SECONDS );
				++$stats['failed'];
				continue;
			}
			$cards[ $dbf ] = $card;
			++$stats['cards'];
		}
		if ( $stats['cards'] > 0 ) {
			HS_Archetypes_Data::save_cards( $cards );
		}
		return count( $missing ) > $tried;
	}

	/**
	 * Recheck legacy builds before the equal-time shortcut. Extend truncated lists only
	 * where the surviving prefix matches, preserving local links and statistics.
	 *
	 * @param array<string, mixed> $stored Stored format from the same provider snapshot.
	 * @param array<string, mixed> $items Validated catalogue entries.
	 * @param string               $format Expected game format.
	 * @param array<mixed>         $rejected Invalid builds reported by the provider, grouped by slug.
	 * @return 'updated'|'unchanged'
	 */
	private static function extend_builds( array &$stored, array $items, string $format, array $rejected ): string {
		$expanded = array();
		$changed  = false;
		foreach ( $items as $slug => $item ) {
			if ( ( $stored['items'][ $slug ]['en'] ?? '' ) !== $item['en'] ) {
				continue;
			}
			$before = $stored['items'][ $slug ]['decks'] ?? array();
			$old    = self::saved_builds( $before, $item, $format, $rejected[ $slug ] ?? array() );
			$hero   = HS_Archetypes_Data::build_class( HS_Archetypes_Data::class_of( $item['en'] ), $old );
			if ( $old !== $before || $stored['items'][ $slug ]['class'] !== $hero ) {
				$stored['items'][ $slug ]['decks'] = $old;
				$stored['items'][ $slug ]['class'] = $hero;
				$changed                           = true;
			}
			if ( ! $item['decks'] ) {
				continue;
			}
			if ( ! $old || ( $stored['items'][ $slug ]['decks_period'] ?? '' ) !== $item['decks_period'] ) {
				self::copy_builds( $stored['items'][ $slug ], $item );
				$changed = true;
				continue;
			}
			if ( array_column( $old, 'code' ) !== array_column( array_slice( $item['decks'], 0, count( $old ) ), 'code' ) ) {
				continue;
			}
			if ( 3 === count( $old ) && count( $item['decks'] ) > 3 ) {
				$expanded[ $slug ] = $item;
			}
		}
		if ( ! $expanded ) {
			return $changed ? 'updated' : 'unchanged';
		}
		foreach ( HS_Archetypes_Links::link( $expanded ) as $slug => $item ) {
			$decks                             = $stored['items'][ $slug ]['decks'];
			$stored['items'][ $slug ]['decks'] = array_merge( $decks, array_slice( $item['decks'], 3 ) );
			$stored['items'][ $slug ]['class'] = $item['class'];
		}
		return 'updated';
	}

	/**
	 * A partial monthly scan must not retire builds from the previous complete one.
	 *
	 * @param array<string,mixed> $body   Provider page after shape validation.
	 * @param int                 $total  Row count from the first page.
	 * @param int                 $offset Requested offset.
	 * @param int                 $limit  Requested page size.
	 */
	private static function complete_monthly_page( array $body, int $total, int $offset, int $limit ): bool {
		return $total <= self::MONTHLY_MAX
			&& HS_Archetypes_Data::count( $body['meta']['count'] ?? null ) === $total
			&& count( $body['data'] ) === min( $limit, $total - $offset );
	}

	/**
	 * Read a consistent catalogue. Large build lists need smaller first pages under the 2 MiB limit.
	 *
	 * @param string $format Public format.
	 * @param string $period Empty for the current catalogue.
	 * @return array<string, mixed>|null
	 */
	public static function catalogue( string $format, string $period ): ?array {
		$items    = array();
		$rejected = array();
		$offset   = 0;
		$monthly  = 'past_30_days' === $period;
		$maximum  = $monthly ? self::MONTHLY_MAX : 40 + self::MAX_PAGES * self::PAGE;
		$extra    = '' === $period ? array() : array(
			'period'    => $period,
			'has_decks' => 'true',
		);
		do {
			$limit  = $offset < 40 ? 20 : min( self::PAGE, $maximum - $offset );
			$query  = array(
				'format' => HS_Archetypes_Data::FORMATS[ $format ][0],
				'limit'  => (string) $limit,
				'offset' => (string) $offset,
				'order'  => 'desc',
				'sort'   => 'games',
			);
			$result = Manacost_Koloda_API::get( self::CATALOG_PATH, $query + $extra, self::KEEP );
			if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
				return null;
			}
			$body     = $result['data'] ?? null;
			$page     = HS_Archetypes_Data::parse_catalog( $body, $format );
			$key      = $body['criteria']['period'] ?? null;
			$expected = $expected ?? ( '' === $period ? $key : $period );
			if ( null === $page || $key !== $expected || ( isset( $stamp ) && $stamp !== $page['fetched'] ) ) {
				return null;
			}
			$total ??= $page['total'];
			if ( $monthly && ! self::complete_monthly_page( $body, $total, $offset, $limit ) ) {
				return null;
			}
			$stamp     = $page['fetched'];
			$rejected += array_diff_key( $page['rejected'], $items );
			$items    += $page['items'];
			$offset   += $limit;
			if ( $offset >= $page['total'] || ! $page['items'] ) {
				break;
			}
		} while ( $offset < $maximum );
		return array(
			'items'    => $items,
			'rejected' => $rejected,
			'fetched'  => $stamp,
			'period'   => $page['patch'],
			'windows'  => $body['meta']['available_periods'] ?? array(),
		);
	}

	/**
	 * Copy only builds, preserving current statistics.
	 *
	 * @param array<string, mixed> $item Current statistics.
	 * @param array<string, mixed> $source Validated builds.
	 */
	private static function copy_builds( array &$item, array $source ): void {
		$item['decks']        = $source['decks'];
		$item['class']        = HS_Archetypes_Data::build_class( HS_Archetypes_Data::class_of( $item['en'] ), $source['decks'] );
		$item['ndeck']        = $source['ndeck'];
		$item['decks_period'] = $source['decks_period'];
	}

	/**
	 * Follow the provider's window order, retaining the last known builds on a failed refresh.
	 *
	 * @param array<mixed> $items Current rows.
	 * @param string       $format Requested format.
	 * @param array<mixed> $current Catalogue metadata.
	 * @param array<mixed> $stored Previous snapshot.
	 * @return array<mixed> Rejected codes for this pass only. Never persist them in the index.
	 */
	private static function fill_builds( array &$items, string $format, array $current, array $stored ): array {
		$rejected = $current['rejected'] ?? array();
		$missing  = array_filter( $items, static fn( array $row ): bool => empty( $row['decks'] ) );
		foreach ( array_slice( (array) $current['windows'], 0, 6 ) as $window ) {
			if ( ! $missing ) {
				break;
			}
			if ( ! is_string( $window ) || $window === $current['period'] || ! preg_match( '/^[a-z][a-z0-9_.]{0,63}$/D', $window ) ) {
				continue;
			}
			$other = self::catalogue( $format, $window );
			if ( null === $other ) {
				self::restore_builds( $items, $missing, $stored, $format, $rejected, $window );
				continue;
			}
			foreach ( $missing as $slug => $row ) {
				$source = $other['items'][ $slug ] ?? null;
				if ( ! is_array( $source ) || $row['en'] !== $source['en'] ) {
					continue;
				}
				$blocked = ( $rejected[ $slug ] ?? array() ) + ( $other['rejected'][ $slug ] ?? array() );
				if ( $blocked ) {
					$rejected[ $slug ] = $blocked;
					$source['decks']   = array_values( array_filter( $source['decks'], static fn( array $deck ): bool => ! isset( $blocked[ $deck['code'] ] ) ) );
				}
				if ( $source['decks'] ) {
					self::copy_builds( $items[ $slug ], $source );
					unset( $missing[ $slug ] );
				}
			}
		}
		self::restore_builds( $items, $missing, $stored, $format, $rejected );
		return $rejected;
	}

	/**
	 * Do not recover explicitly rejected codes. Revalidate unconfirmed saved builds
	 * even when a legacy snapshot and the latest catalogue have the same timestamp.
	 *
	 * @param array<mixed> $decks Saved builds, possibly including site links.
	 * @param array<mixed> $item Current validated archetype.
	 * @param string       $format Expected game format.
	 * @param array<mixed> $rejected Codes rejected for this archetype.
	 * @return list<array<mixed>>
	 */
	private static function saved_builds( array $decks, array $item, string $format, array $rejected ): array {
		$builds    = array();
		$confirmed = array_column( $item['decks'], null, 'code' );
		$hero      = HS_Archetypes_Data::class_of( $item['en'] );
		foreach ( $decks as $deck ) {
			$code = $deck['code'] ?? '';
			if ( ! is_string( $code ) || isset( $rejected[ $code ] ) ) {
				continue;
			}
			if ( isset( $confirmed[ $code ] ) ) {
				if ( isset( $confirmed[ $code ]['class'] ) ) {
					$deck['class'] = $confirmed[ $code ]['class'];
				} elseif ( '' !== $hero ) {
					unset( $deck['class'] );
				}
				$builds[] = $deck;
				continue;
			}
			$source = array(
				'deck_code' => $code,
				'games'     => $deck['games'] ?? 0,
				'win_rate'  => $deck['wr'] ?? null,
				'class'     => $deck['class'] ?? null,
			);
			$valid  = HS_Archetypes_Data::deck( $source, $format, $hero );
			if ( null !== $valid ) {
				$builds[] = array_replace( $deck, $valid );
			}
		}
		return $builds;
	}

	/**
	 * Reuse a failed window before trying older ones, or any saved builds as a last resort.
	 *
	 * @param array<mixed> $items Current rows.
	 * @param array<mixed> $missing Rows without builds.
	 * @param array<mixed> $stored Previous snapshot.
	 * @param string       $format Expected game format.
	 * @param array<mixed> $rejected Codes excluded from recovery by slug.
	 * @param string       $window Failed period or empty for any.
	 */
	private static function restore_builds( array &$items, array &$missing, array $stored, string $format, array $rejected, string $window = '' ): void {
		foreach ( $missing as $slug => $row ) {
			$old = $stored['items'][ $slug ] ?? null;
			if ( empty( $old['decks'] ) || $row['en'] !== $old['en'] ) {
				continue;
			}
			$old['decks_period'] ??= $stored['patch'];
			if ( '' !== $window && $window !== $old['decks_period'] ) {
				continue;
			}
			$builds = self::saved_builds( $old['decks'], $row, $format, $rejected[ $slug ] ?? array() );
			if ( $builds ) {
				$old['decks'] = $builds;
				self::copy_builds( $items[ $slug ], $old );
				unset( $missing[ $slug ] );
			}
		}
	}

	/**
	 * Drop builds whose cards are another archetype for certain (hs-morph), but never all builds of an archetype.
	 *
	 * @param array<mixed> $items Current rows.
	 * @param string       $format Expected game format.
	 * @param array<mixed> $rejected Codes excluded by slug.
	 * @return array<mixed> Excluded codes with the new ones.
	 */
	private static function reject_builds( array &$items, string $format, array $rejected ): array {
		foreach ( (array) apply_filters( 'hs_archetypes_rejected_builds', array(), $items, $format ) as $slug => $codes ) {
			$left = array_values( array_filter( $items[ $slug ]['decks'] ?? array(), static fn( array $deck ): bool => ! isset( $codes[ $deck['code'] ] ) ) );
			if ( $left ) {
				$items[ $slug ]['decks'] = $left;
				$rejected[ $slug ]       = ( $rejected[ $slug ] ?? array() ) + $codes;
			}
		}
		return $rejected;
	}

	/**
	 * Import every page of a format's catalogue; replace the stored format only when all pages are valid.
	 *
	 * @param array<string, mixed> $snapshot Snapshot, updated in place.
	 * @param string               $format   Public format value.
	 * @return 'updated'|'unchanged'|'failed'
	 */
	private static function import_format( array &$snapshot, string $format ): string {
		$current = self::catalogue( $format, '' );
		if ( null === $current ) {
			return 'failed';
		}
		$items   = $current['items'];
		$fetched = $current['fetched'];
		$patch   = $current['period'];
		$items   = array_filter( $items, static fn( array $item ): bool => $item['games'] >= HS_Archetypes_Data::MIN_GAMES );
		if ( array() === $items ) {
			return 'failed';
		}
		$stored   = $snapshot['formats'][ $format ] ?? null;
		$rejected = self::fill_builds( $items, $format, $current, $stored ?? array() );
		$rejected = self::reject_builds( $items, $format, $rejected );
		if ( is_array( $stored ) && ( $stored['fetched'] ?? 0 ) === $fetched && ( $stored['patch'] ?? '' ) === $patch ) {
			return self::extend_builds( $snapshot['formats'][ $format ], $items, $format, $rejected );
		}
		if ( is_array( $stored ) && (int) ( $stored['fetched'] ?? 0 ) >= $fetched ) {
			return 'unchanged';
		}
		// Detail refreshes run less often than the catalogue.
		foreach ( $items as $slug => $item ) {
			if ( isset( $stored['items'][ $slug ]['weekly'] ) ) {
				$items[ $slug ]['weekly'] = $stored['items'][ $slug ]['weekly'];
			}
			if ( HS_Archetypes_Data::indexable( $item ) && isset( $stored['items'][ $slug ] ) && ! HS_Archetypes_Data::indexable( $stored['items'][ $slug ] ) ) {
				// Newly public guides join the prioritised detail queue immediately.
				unset( $snapshot['details'][ $format . ':' . $slug ] );
			}
		}
		$snapshot['formats'][ $format ] = array(
			'fetched' => $fetched,
			'stored'  => time(),
			'patch'   => $patch,
			'items'   => HS_Archetypes_Links::link( HS_Archetypes_Links::translate( $items ) ),
		);
		return 'updated';
	}

	/**
	 * Import one rank and period slice of the meta table.
	 *
	 * @param array<string, mixed> $snapshot Snapshot, updated in place.
	 * @param string               $format   Public format value.
	 * @param string               $rank     Public rank value.
	 * @param string               $period   Public period value.
	 * @return 'updated'|'unchanged'|'failed'
	 */
	private static function import_slice( array &$snapshot, string $format, string $rank, string $period ): string {
		$api_period = HS_Archetypes_Data::PERIODS[ $period ][0];
		if ( '' === $api_period ) {
			$api_period = (string) ( $snapshot['formats'][ $format ]['patch'] ?? '' );
		}
		if ( '' === $api_period ) {
			return 'failed';
		}
		$api_rank = HS_Archetypes_Data::RANKS[ $rank ][0];
		$result   = Manacost_Koloda_API::get(
			self::META_PATH,
			array(
				'format'    => HS_Archetypes_Data::FORMATS[ $format ][0],
				'min_games' => (string) HS_Archetypes_Data::MIN_GAMES,
				'period'    => $api_period,
				'rank'      => $api_rank,
			),
			self::KEEP
		);
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			return 'failed';
		}
		$parsed = HS_Archetypes_Data::parse_slice( $result['data'] ?? null, $format, $api_rank );
		if ( null === $parsed || array() === $parsed['rows'] || $parsed['period'] !== $api_period ) {
			return 'failed';
		}
		$key    = HS_Archetypes_Data::key( $format, $rank, $period );
		$stored = $snapshot['slices'][ $key ] ?? null;
		if ( is_array( $stored ) && (int) ( $stored['fetched'] ?? 0 ) >= $parsed['fetched'] && ( $stored['period'] ?? '' ) === $api_period ) {
			return 'unchanged';
		}
		if ( isset( $snapshot['formats'][ $format ] ) ) {
			self::rank_updates( $snapshot['formats'][ $format ], $stored['rows'] ?? array(), $parsed['rows'], 'all' === $rank && 'patch' === $period );
		}
		$snapshot['slices'][ $key ] = array(
			'fetched' => $parsed['fetched'],
			'period'  => $api_period,
			'rows'    => $parsed['rows'],
		);
		return 'updated';
	}

	/**
	 * The rank table changes only for the guides that gained, lost or changed a row.
	 *
	 * @param array<mixed> $meta     Current format.
	 * @param array<mixed> $old      Previous rows.
	 * @param array<mixed> $incoming Incoming rows.
	 * @param bool         $listing  Whether these rows are also on the main listing.
	 */
	private static function rank_updates( array &$meta, array $old, array $incoming, bool $listing ): void {
		$now = time();
		foreach ( array_keys( $meta['items'] ) as $slug ) {
			if ( ( $old[ $slug ] ?? null ) !== ( $incoming[ $slug ] ?? null ) ) {
				$meta['items'][ $slug ]['modified'] = $now;
				if ( $listing ) {
					$meta['modified'] = $now;
				}
			}
		}
	}

	/**
	 * The most popular archetype whose detail is missing or old.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return array{0: string, 1: string}|null Format and slug.
	 */
	private static function next_detail( array $snapshot ): ?array {
		$best = null;
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
				$checked = (int) ( $snapshot['details'][ $format . ':' . $slug ] ?? 0 );
				if ( time() - $checked < self::DETAIL_TTL && $checked >= ( $snapshot['reports_seen'] ?? 0 ) ) {
					continue;
				}
				// Never imported first, then the most played.
				$score = ( 0 === $checked ? 1e12 : 0 ) + (int) $item['games'];
				if ( null === $best || $score > $best[2] ) {
					$best = array( $format, (string) $slug, $score );
				}
			}
		}
		return null === $best ? null : array( $best[0], $best[1] );
	}

	/**
	 * Search the public feed only when every statistics window lacked builds. The query also
	 * matches partial titles, so recheck every candidate before selecting the newest one.
	 *
	 * @param array<string, mixed> $item   Catalogue archetype.
	 * @param array<mixed>|null    $stored Previously validated example.
	 * @return array<mixed>|null
	 */
	private static function example( array $item, ?array $stored ): ?array {
		if ( ! empty( $item['decks'] ) || ! HS_Archetypes_Data::indexable( $item ) ) {
			return null;
		}
		if ( ( $stored['added'] ?? 0 ) < time() - HS_Archetypes_Data::EXAMPLE_TTL ) {
			$stored = null;
		}
		$query  = array(
			'format_name' => 'Standard',
			'q'           => rawurlencode( $item['en'] ),
			'limit'       => '10',
		);
		$result = Manacost_Koloda_API::get( '/v1/constructed/decks', $query, self::KEEP );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) || ! empty( $result['data']['meta']['stale'] ) || ! is_array( $result['data']['data'] ?? null ) ) {
			return $stored;
		}
		foreach ( array_slice( $result['data']['data'], 0, 10 ) as $row ) {
			$deck = is_array( $row ) ? HS_Archetypes_Data::example( $row, $item ) : null;
			if ( null !== $deck && ( $stored['added'] ?? 0 ) < $deck['added'] ) {
				$stored = $deck;
			}
		}
		return $stored;
	}

	/**
	 * Only compare dates of two samples with the same verified identity.
	 * Older imports did not record the identity and could contain unrelated results.
	 *
	 * @param array<mixed>      $query Provider request.
	 * @param string            $name English archetype name before encoding.
	 * @param array<mixed>|null $stored Saved analysis.
	 */
	private static function import_analysis( array $query, string $name, ?array &$stored ): bool {
		$result = Manacost_Koloda_API::get( self::ANALYSIS_PATH, $query, self::KEEP );
		if ( is_wp_error( $result ) ) {
			if ( 'koloda_http_404' !== $result->get_error_code() ) {
				return false;
			}
			$stored = null;
			return true;
		}
		$body = $result['data'] ?? null;
		// The API's last dated sample may be marked meta.stale. Ignore client
		// fallbacks and compare the actual sample dates for an identified response.
		if ( ! empty( $result['stale'] )
			|| ( $body['data']['format'] ?? '' ) !== $query['format'] || ( $body['data']['archetype'] ?? '' ) !== $name ) {
			return false;
		}
		$analysis = HS_Archetypes_Data::parse_analysis( $body );
		$same     = ( $stored['archetype'] ?? '' ) === $name && ( $stored['format'] ?? '' ) === $query['format'];
		$previous = $stored['updated'] ?? 0;
		if ( null === $analysis || ( $same && HS_Archetypes_Data::valid_analysis_time( $previous ) && $analysis['updated'] < $previous ) ) {
			return false;
		}
		$stored = $analysis;
		return true;
	}

	/** Import time from the public index, including manually supplied inactive slices. */
	private static function report_watermark(): int {
		$result = Manacost_Koloda_API::get( '/v1/hsguru/mulligan/coverage', array(), self::KEEP );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			return 0;
		}
		$latest = 0;
		foreach ( (array) ( $result['data']['data']['coverage'] ?? array() ) as $row ) {
			$latest = max( $latest, HS_Archetypes_Data::report_time( $row, 'newest_success_at' ) );
		}
		return min( time(), $latest );
	}

	/**
	 * Refresh the newest dated snapshot for each rank and starting position.
	 *
	 * @param array<mixed> $stored Last successful samples, independent of matchup dates.
	 * @param array<mixed> $item Catalogue entry.
	 * @param string       $format Catalogue format or Tavern Brawl.
	 * @param string       $name Exact provider archetype.
	 */
	private static function import_reports( array &$stored, array $item, string $format, string $name ): bool {
		$query = array(
			'format'    => $format,
			'archetype' => rawurlencode( $name ),
		);
		$index = Manacost_Koloda_API::get( '/v1/hsguru/mulligan/slices', $query, self::KEEP );
		if ( is_wp_error( $index ) || ! empty( $index['stale'] ) ) {
			return false;
		}
		$selected = array();
		foreach ( (array) ( $index['data']['data'] ?? array() ) as $slice ) {
			$time = HS_Archetypes_Data::report_time( $slice, 'last_success_at' );
			if ( ! is_array( $slice ) || $time < time() - 14 * DAY_IN_SECONDS || ! self::matches_report( $slice, $format, $name ) ) {
				continue;
			}
			$key = $format . ':' . $slice['rank'] . ':' . $slice['coin'];
			if ( $time > ( $selected[ $key ][0] ?? 0 ) ) {
				$selected[ $key ] = array( $time, $slice );
			}
		}
		$changed = false;
		foreach ( $selected as $key => list( , $slice ) ) {
			if ( ( $stored[ $key ]['id'] ?? null ) === $slice['latest_snapshot_id'] ) {
				continue;
			}
			$params = $query + array_intersect_key( $slice, array_flip( array( 'rank', 'period', 'coin' ) ) );
			$result = Manacost_Koloda_API::get( '/v1/hsguru/mulligan', $params, self::KEEP );
			if ( is_wp_error( $result ) || ! empty( $result['stale'] ) || ! is_array( $result['data'] ?? null ) ) {
				continue;
			}
			$report = HS_Archetypes_Data::report( $result['data'], $slice, $item['decks'] ?? array() );
			if ( $report && $report['updated'] >= ( $stored[ $key ]['updated'] ?? 0 ) ) {
				$stored[ $key ] = $report;
				$changed        = true;
			}
		}
		return $changed;
	}

	/**
	 * Limit remote queries to supported ranks and player positions.
	 *
	 * @param array<mixed> $slice Index row.
	 * @param string       $format Requested format.
	 * @param string       $name Requested archetype.
	 */
	private static function matches_report( array $slice, string $format, string $name ): bool {
		return ( $slice['format'] ?? null ) === $format && ( $slice['archetype'] ?? null ) === $name
			&& 'any' === ( $slice['opponent_class'] ?? null )
			&& is_int( $slice['latest_snapshot_id'] ?? null ) && $slice['latest_snapshot_id'] > 0
			&& in_array( $slice['rank'] ?? null, array( 'all', 'diamond_to_legend' ), true )
			&& in_array( $slice['coin'] ?? null, array( 'any_player', 'going_first', 'on_coin' ), true )
			&& is_string( $slice['period'] ?? null ) && preg_match( '/^[a-z0-9_.]{1,60}$/D', $slice['period'] );
	}

	/**
	 * Import the history and analysis of one archetype. A failed part keeps its stored copy.
	 *
	 * @param string               $format Public format value.
	 * @param string               $slug   Archetype slug.
	 * @param array<string, mixed> $item   Archetype of the snapshot being imported.
	 */
	private static function import_detail( string $format, string $slug, array &$item ): bool {
		$stored = HS_Archetypes_Data::detail( $format, $slug );
		$before = $stored;
		$query  = array(
			'archetype' => rawurlencode( $item['en'] ),
			'format'    => HS_Archetypes_Data::FORMATS[ $format ][0],
		);
		$ok     = false;
		$result = Manacost_Koloda_API::get( self::HISTORY_PATH, $query + array( 'limit' => '100' ), self::KEEP );
		if ( ! is_wp_error( $result ) && empty( $result['stale'] ) ) {
			$history = HS_Archetypes_Data::parse_history( $result['data'] ?? null, $query['format'], $item['en'] );
			if ( null !== $history ) {
				$stored['history'] = $history;
				$item['weekly']    = HS_Archetypes_Data::weekly_change( $history );
				$ok                = true;
			}
		}
		if ( 'standard' === $format ) {
			// Mulligan statistics and class matchups exist for Standard only; Wild answers 404.
			$ok      = self::import_analysis( $query, $item['en'], $stored['analysis'] ) || $ok;
			$example = self::example( $item, $stored['example'] );
			if ( $stored['example'] !== $example ) {
				$stored['example'] = $example;
				$ok                = true;
			}
		}
		$ok    = self::import_reports( $stored['mulligans'], $item, $format, $item['en'] ) || $ok;
		$brawl = 'standard' === $format ? 'STD ' . $item['en'] : $item['en'];
		$ok    = self::import_reports( $stored['mulligans'], $item, 'brawl', $brawl ) || $ok;
		if ( $ok && ( $stored !== $before || ! $stored['fetched'] ) ) {
			if ( $stored !== $before ) {
				$item['modified'] = time();
			}
			$stored['fetched'] = time();
			update_option( HS_Archetypes_Data::detail_option( $format, $slug ), $stored, false );
		}
		return $ok;
	}

	/**
	 * Cards of the shown decks and mulligan tables still missing from the dictionary, most popular archetypes first.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @param bool                 $all      Also the cards already known.
	 * @return list<int>
	 */
	private static function missing_cards( array $snapshot, bool $all = false ): array {
		$known = HS_Archetypes_Data::cards();
		$queue = array();
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			$items = (array) ( $snapshot['formats'][ $format ]['items'] ?? array() );
			uasort( $items, static fn( array $a, array $b ): int => $b['games'] <=> $a['games'] );
			foreach ( $items as $slug => $item ) {
				$detail = 'standard' === $format && isset( $snapshot['details'][ $format . ':' . $slug ] ) ? HS_Archetypes_Data::detail( $format, (string) $slug ) : null;
				foreach ( HS_Archetypes_Data::builds( $item, $detail ) as $deck ) {
					foreach ( HS_Archetypes_Data::sideboard_ids( $deck['code'] ) as $extra ) {
						$queue[ $extra ] ??= 0;
					}
					foreach ( $deck['cards'] as $card ) {
						$queue[ (int) $card[0] ] = $queue[ (int) $card[0] ] ?? $item['games'];
					}
				}
				foreach ( (array) ( $detail['analysis']['cards'] ?? array() ) as $card ) {
					$queue[ (int) $card['dbf'] ] = $queue[ (int) $card['dbf'] ] ?? 0;
				}
			}
		}
		$queue = $all ? $queue : array_diff_key( $queue, $known );
		arsort( $queue );
		return array_keys( $queue );
	}

	/**
	 * Read one card of the card library.
	 *
	 * @param int $dbf Card dbf id.
	 * @return array{0: string, 1: string, 2: int|null, 3: string}|null
	 */
	private static function import_card( int $dbf ): ?array {
		$result = Manacost_Koloda_API::get( self::CARD_PATH . $dbf, array(), self::KEEP );
		return is_wp_error( $result ) ? null : HS_Archetypes_Data::parse_card( $result['data'] ?? null, $dbf );
	}

	/**
	 * Drop details of archetypes that left both catalogues.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return array<string, mixed>
	 */
	private static function prune( array $snapshot ): array {
		foreach ( array_keys( (array) $snapshot['details'] ) as $key ) {
			list( $format, $slug ) = array_pad( explode( ':', (string) $key, 2 ), 2, '' );
			if ( ! isset( $snapshot['formats'][ $format ]['items'][ $slug ] ) && isset( $snapshot['formats'][ $format ] ) ) {
				unset( $snapshot['details'][ $key ] );
				delete_option( HS_Archetypes_Data::detail_option( $format, $slug ) );
			}
		}
		return $snapshot;
	}
}
