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
		self::run();
	}

	/** Follow-up entry point: resume deferred slices, details and card names. */
	public static function cron_more(): void {
		self::run( false );
	}

	/**
	 * One bounded import pass.
	 *
	 * @param bool $lists Whether to refresh the catalogue and slices too.
	 * @return Stats
	 */
	public static function run( bool $lists = true ): array {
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
			$cursor   = get_transient( 'hs_archetypes_next_slice' );
			$resume   = is_int( $cursor ) || is_numeric( $cursor );
			$changed  = ( $lists || $resume ) && self::import_lists( $snapshot, $stats, $started, $resume ? (int) $cursor : null );
			$before   = $snapshot['details'] ?? array();
			$purge    = self::import_details( $snapshot, $stats, $started );
			// Every attempted detail records its time, imported or not.
			$changed = $changed || ( $snapshot['details'] ?? array() ) !== $before;
			$left    = self::import_cards( $snapshot, $stats, $started );
			if ( $stats['cards'] > 0 ) {
				$purge = array_merge( $purge, self::all_paths( $snapshot ) );
			}
			if ( $changed ) {
				$snapshot            = self::prune( $snapshot );
				$snapshot['updated'] = time();
				HS_Archetypes_Data::save( $snapshot );
				$snapshot = HS_Archetypes_Data::snapshot();
			}
			// Every run: an unchanged map writes nothing, and a new deploy gets its map without new data.
			HS_Archetypes_Links::save( $snapshot );
			if ( $stats['updated'] > 0 ) {
				$purge = array_merge( $purge, self::all_paths( $snapshot ) );
			}
			if ( array() !== $purge ) {
				HS_Archetypes_Page::purge( array_values( array_unique( $purge ) ) );
			}
			$stats['backlog'] = false !== get_transient( 'hs_archetypes_next_slice' ) || null !== self::next_detail( $snapshot ) || $left;
			// Matchups and art: a step of their own after the core data is saved and purged, on their own clock.
			$assets            = HS_Archetypes_Assets::sync( $snapshot, time() + self::ASSET_BUDGET );
			$stats['art']      = $assets['downloaded'];
			$stats['art_left'] = $assets['left'];
			if ( array() !== $assets['paths'] ) {
				HS_Archetypes_Page::purge( array_values( array_diff( $assets['paths'], $purge ) ) );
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
	 * Extend lists truncated by the old three-build limit without replacing existing data.
	 *
	 * @param array<string, mixed> $stored Stored format from the same provider snapshot.
	 * @param array<string, mixed> $items Validated catalogue entries.
	 * @return 'updated'|'unchanged'
	 */
	private static function extend_builds( array &$stored, array $items ): string {
		$expanded = array();
		$changed  = false;
		foreach ( $items as $slug => $item ) {
			$old = $stored['items'][ $slug ]['decks'] ?? array();
			if ( ! empty( $item['decks'] ) && isset( $stored['items'][ $slug ] ) && ( ! $old || ( $stored['items'][ $slug ]['decks_period'] ?? '' ) !== $item['decks_period'] ) ) {
				self::copy_builds( $stored['items'][ $slug ], $item );
				$changed = true;
				continue;
			}
			if ( 3 !== count( $old ) || count( $item['decks'] ) <= 3 ) {
				continue;
			}
			if ( array_column( $old, 'code' ) === array_column( array_slice( $item['decks'], 0, 3 ), 'code' ) ) {
				$expanded[ $slug ] = $item;
			}
		}
		if ( ! $expanded ) {
			return $changed ? 'updated' : 'unchanged';
		}
		foreach ( HS_Archetypes_Links::link( $expanded ) as $slug => $item ) {
			$decks                             = $stored['items'][ $slug ]['decks'];
			$stored['items'][ $slug ]['decks'] = array_merge( $decks, array_slice( $item['decks'], 3 ) );
		}
		return 'updated';
	}

	/**
	 * Read a consistent catalogue. Large build lists need smaller first pages under the 2 MiB limit.
	 *
	 * @param string $format Public format.
	 * @param string $period Empty for the current catalogue.
	 * @return array<string, mixed>|null
	 */
	private static function catalogue( string $format, string $period ): ?array {
		$items  = array();
		$offset = 0;
		$extra  = '' === $period ? array() : array(
			'period'    => $period,
			'has_decks' => 'true',
		);
		do {
			$limit  = $offset < 40 ? 20 : self::PAGE;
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
			$stamp   = $page['fetched'];
			$items  += $page['items'];
			$offset += $limit;
			if ( $offset >= $page['total'] || ! $page['items'] ) {
				break;
			}
		} while ( $offset < self::MAX_PAGES * self::PAGE );
		return array(
			'items'   => $items,
			'fetched' => $stamp,
			'period'  => $page['patch'],
			'windows' => $body['meta']['available_periods'] ?? array(),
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
	 */
	private static function fill_builds( array &$items, string $format, array $current, array $stored ): void {
		$missing = array_filter( $items, static fn( array $row ): bool => empty( $row['decks'] ) );
		foreach ( array_slice( (array) $current['windows'], 0, 6 ) as $window ) {
			if ( ! $missing ) {
				return;
			}
			if ( ! is_string( $window ) || $window === $current['period'] || ! preg_match( '/^[a-z][a-z0-9_.]{0,63}$/D', $window ) ) {
				continue;
			}
			$other = self::catalogue( $format, $window );
			if ( null === $other ) {
				self::restore_builds( $items, $missing, $stored, $window );
				continue;
			}
			foreach ( $missing as $slug => $row ) {
				$source = $other['items'][ $slug ] ?? null;
				if ( ! empty( $source['decks'] ) && $row['en'] === $source['en'] ) {
					self::copy_builds( $items[ $slug ], $source );
					unset( $missing[ $slug ] );
				}
			}
		}
		self::restore_builds( $items, $missing, $stored );
	}

	/**
	 * Reuse a failed window before trying older ones, or any saved builds as a last resort.
	 *
	 * @param array<mixed> $items Current rows.
	 * @param array<mixed> $missing Rows without builds.
	 * @param array<mixed> $stored Previous snapshot.
	 * @param string       $window Failed period or empty for any.
	 */
	private static function restore_builds( array &$items, array &$missing, array $stored, string $window = '' ): void {
		foreach ( $missing as $slug => $row ) {
			$old = $stored['items'][ $slug ] ?? null;
			if ( ! empty( $old['decks'] ) && $row['en'] === $old['en'] ) {
				$old['decks_period'] ??= $stored['patch'];
				if ( '' === $window || $window === $old['decks_period'] ) {
					self::copy_builds( $items[ $slug ], $old );
					unset( $missing[ $slug ] );
				}
			}
		}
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
		$stored = $snapshot['formats'][ $format ] ?? null;
		self::fill_builds( $items, $format, $current, $stored ?? array() );
		if ( is_array( $stored ) && ( $stored['fetched'] ?? 0 ) === $fetched && ( $stored['patch'] ?? '' ) === $patch ) {
			return self::extend_builds( $snapshot['formats'][ $format ], $items );
		}
		if ( is_array( $stored ) && (int) ( $stored['fetched'] ?? 0 ) >= $fetched ) {
			return 'unchanged';
		}
		// Detail refreshes run less often than the catalogue.
		foreach ( $items as $slug => $item ) {
			if ( isset( $stored['items'][ $slug ]['weekly'] ) ) {
				$items[ $slug ]['weekly'] = $stored['items'][ $slug ]['weekly'];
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
		$snapshot['slices'][ $key ] = array(
			'fetched' => $parsed['fetched'],
			'period'  => $api_period,
			'rows'    => $parsed['rows'],
		);
		return 'updated';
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
				if ( time() - $checked < self::DETAIL_TTL ) {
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
	 * Import the history and analysis of one archetype. A failed part keeps its stored copy.
	 *
	 * @param string               $format Public format value.
	 * @param string               $slug   Archetype slug.
	 * @param array<string, mixed> $item   Archetype of the snapshot being imported.
	 */
	private static function import_detail( string $format, string $slug, array &$item ): bool {
		$stored = HS_Archetypes_Data::detail( $format, $slug );
		$query  = array(
			'archetype' => (string) $item['en'],
			'format'    => HS_Archetypes_Data::FORMATS[ $format ][0],
		);
		$ok     = false;
		$result = Manacost_Koloda_API::get( self::HISTORY_PATH, $query + array( 'limit' => '100' ), self::KEEP );
		if ( ! is_wp_error( $result ) && empty( $result['stale'] ) ) {
			$history = HS_Archetypes_Data::parse_history( $result['data'] ?? null, $query['format'], $query['archetype'] );
			if ( null !== $history ) {
				$stored['history'] = $history;
				$item['weekly']    = HS_Archetypes_Data::weekly_change( $history );
				$ok                = true;
			}
		}
		if ( 'standard' === $format ) {
			// Mulligan statistics and class matchups exist for Standard only; Wild answers 404.
			$result = Manacost_Koloda_API::get( self::ANALYSIS_PATH, $query, self::KEEP );
			if ( ! is_wp_error( $result ) && empty( $result['stale'] ) ) {
				$analysis = HS_Archetypes_Data::parse_analysis( $result['data'] ?? null );
				if ( null !== $analysis ) {
					$stored['analysis'] = $analysis;
					$ok                 = true;
				}
			} elseif ( is_wp_error( $result ) && 'koloda_http_404' === $result->get_error_code() ) {
				$stored['analysis'] = null;
				$ok                 = true;
			}
		}
		if ( $ok ) {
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
				foreach ( (array) $item['decks'] as $deck ) {
					foreach ( HS_Archetypes_Data::sideboard_ids( $deck['code'] ) as $extra ) {
						$queue[ $extra ] ??= 0;
					}
					foreach ( $deck['cards'] as $card ) {
						$queue[ (int) $card[0] ] = $queue[ (int) $card[0] ] ?? $item['games'];
					}
				}
				if ( 'standard' === $format && isset( $snapshot['details'][ $format . ':' . $slug ] ) ) {
					$analysis = HS_Archetypes_Data::detail( $format, (string) $slug )['analysis'];
					foreach ( (array) ( $analysis['cards'] ?? array() ) as $card ) {
						$queue[ (int) $card['dbf'] ] = $queue[ (int) $card['dbf'] ] ?? 0;
					}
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

	/**
	 * Paths of every page of the section.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return list<string>
	 */
	private static function all_paths( array $snapshot ): array {
		$paths = array();
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			$paths[] = HS_Archetypes_Page::list_path( $format );
			foreach ( array_keys( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) ) as $slug ) {
				$paths[] = HS_Archetypes_Page::detail_path( $format, (string) $slug );
			}
		}
		return $paths;
	}
}
