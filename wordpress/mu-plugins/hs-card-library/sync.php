<?php
/**
 * Card library: background import of the card catalogs and their statistics.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/supplement.php';

/**
 * WP-Cron import through Manacost_Koloda_API. Statistics are refreshed every few hours, one dataset
 * at a time; the card catalogs (paginated provider data) are rebuilt once a day in bounded
 * steps that continue two minutes apart and write straight into chunks (HS_Card_Library_Build). A
 * new catalog replaces the stored one only when it is complete and no smaller than expected, so a
 * provider or database failure keeps the previous library online and is reported in the result.
 */
final class HS_Card_Library_Sync {

	public const HOOK          = 'hs_card_library_sync';
	public const CONTINUE_HOOK = 'hs_card_library_sync_continue';
	public const BUILD_OPTION  = 'hs_card_library_build';

	private const RELATED       = 'hscl_related_queue';
	private const LOCK          = 'hs_card_library_sync_lock';
	private const LOCK_TTL      = 300;
	private const BUDGET        = 40;
	private const KEEP          = 300;
	private const STATS_EVERY   = 3 * HOUR_IN_SECONDS;
	private const CATALOG_EVERY = DAY_IN_SECONDS;
	private const BUILD_MAX_AGE = 2 * DAY_IN_SECONDS;
	private const STEP_DELAY    = 2 * MINUTE_IN_SECONDS;
	private const MAX_PAGES     = 240;

	/** Replaced options stay this long, so requests that read the previous manifest still find them. */
	private const RETIRE_DELAY = 5 * MINUTE_IN_SECONDS;

	/** Fewest constructed cards a complete catalog has (Wild holds more than six thousand). */
	private const MIN_CARDS = 1000;

	/** Fewest Standard cards a complete catalog has. */
	private const MIN_STANDARD = 300;

	/**
	 * Detail responses contain localized tokens missing from the list endpoint. Queue only
	 * viewed cards. Keep stale data while a refresh is pending or the API is unavailable.
	 *
	 * @param string $id Constructed card ID from the local catalog.
	 * @return array<string, array<string, string>>
	 */
	public static function related( string $id ): array {
		if ( ! preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) ) {
			return array();
		}
		$cached = get_transient( 'hscl_tokens_' . $id );
		if ( ( $cached['next'] ?? 0 ) < time() ) {
			$queue = get_transient( self::RELATED );
			$queue = is_array( $queue ) ? $queue : array();
			if ( ! isset( $queue[ $id ] ) && count( $queue ) < 120 ) {
				$queue[ $id ] = true;
				set_transient( self::RELATED, $queue, DAY_IN_SECONDS );
			}
			HS_Card_Library_Art::wake();
		}
		return $cached['cards'] ?? array();
	}

	/** One detail request per scheduled art pass. Rendering never waits for it. */
	public static function refresh_related(): void {
		$queue = get_transient( self::RELATED );
		if ( ! is_array( $queue ) || ! $queue || HS_Card_Library_Page::disabled() || ! class_exists( 'Manacost_Koloda_API' ) ) {
			return;
		}
		$id = (string) array_key_first( $queue );
		unset( $queue[ $id ] );
		set_transient( self::RELATED, $queue, DAY_IN_SECONDS );
		if ( $queue ) {
			HS_Card_Library_Art::wake();
		}
		if ( ! preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) ) {
			return;
		}
		$key      = 'hscl_tokens_' . $id;
		$previous = get_transient( $key );
		$response = Manacost_Koloda_API::get( '/api/v1/constructed-cards/' . $id, array( 'include' => 'wiki' ), self::KEEP );
		$row      = is_array( $response ) && empty( $response['stale'] ) ? ( $response['data']['data'] ?? null ) : null;
		$cards    = is_array( $row ) && ( $row['card_id'] ?? null ) === $id ? HS_Card_Library_Parse::tokens( $row ) : array();
		$stored   = array(
			'next'  => time() + ( $cards ? 7 * DAY_IN_SECONDS : 6 * HOUR_IN_SECONDS ),
			'cards' => $cards ? $cards : ( $previous['cards'] ?? array() ),
		);
		set_transient( $key, $stored, 30 * DAY_IN_SECONDS );
		if ( $cards && ( $previous['cards'] ?? array() ) !== $cards && function_exists( 'rocket_clean_files' ) ) {
			$card = HS_Card_Library_Snapshot::card_by_id( $id );
			if ( null !== $card ) {
				$path = HS_Card_Library_Page::card_path( $card );
				$urls = array( home_url( $path ) );
				if ( 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
					$urls[] = 'https://hs-manacost.com' . $path;
				}
				rocket_clean_files( $urls );
			}
		}
	}

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_action( self::CONTINUE_HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * Book the hourly job; the switch is read only when the job is missing.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) && ! HS_Card_Library_Page::disabled() ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Cron entry point. */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Every catalog source of the daily rebuild: key, path, fixed query, kind.
	 *
	 * @return list<array{0: string, 1: string, 2: array<string, string>, 3: string}>
	 */
	public static function sources(): array {
		$sources = array(
			array(
				'constructed',
				'/api/v1/constructed-cards',
				array(
					'format'      => 'wild',
					'collectible' => '1',
				),
				'',
			),
			array(
				'minion-pool',
				'/api/v1/cards',
				array(
					'card_type' => 'minion',
					'in_pool'   => '1',
					'variant'   => 'base',
				),
				'minion',
			),
			array(
				'minion-archive',
				'/api/v1/cards',
				array(
					'card_type' => 'minion',
					'in_pool'   => '0',
					'variant'   => 'base',
				),
				'minion',
			),
			array(
				'spell-pool',
				'/api/v1/cards',
				array(
					'card_type' => 'spell',
					'in_pool'   => '1',
					'variant'   => 'base',
				),
				'spell',
			),
			array(
				'spell-archive',
				'/api/v1/cards',
				array(
					'card_type' => 'spell',
					'in_pool'   => '0',
					'variant'   => 'base',
				),
				'spell',
			),
		);
		foreach ( array( 'trinket', 'anomaly', 'quest', 'reward', 'darkmoon_prize', 'timewarped' ) as $kind ) {
			$sources[] = array( $kind, 'timewarped' === $kind ? '/api/v1/timewarped-cards' : '/api/v1/libraries/' . $kind, array(), $kind );
		}
		if ( ! defined( 'HS_CARD_LIBRARY_DISABLE_SUPPLEMENT' ) || ! HS_CARD_LIBRARY_DISABLE_SUPPLEMENT ) {
			foreach ( array( 'standard', 'wild' ) as $mode ) {
				$sources[] = array( 'supplement', '', array(), $mode );
			}
		}
		return $sources;
	}

	/**
	 * Card statistics datasets: slice key => dataset name.
	 *
	 * @return array<string, string>
	 */
	public static function datasets(): array {
		$datasets = array();
		foreach ( array_keys( HS_Card_Library_Data::FORMATS ) as $format ) {
			foreach ( HS_Card_Library_Data::RANKS as $rank => $info ) {
				foreach ( array_keys( HS_Card_Library_Snapshot::WINDOWS ) as $period ) {
					$key              = HS_Card_Library_Snapshot::window_key( $format, $rank, (string) $period );
					$datasets[ $key ] = 'hsreplay_cards_' . ( 'wild' === $format ? 'wild_' : '' ) . $info[1] . '_' . ( 'patch' === $period ? 'patch' : $period . 'd' );
				}
			}
		}
		return $datasets;
	}

	/**
	 * One bounded import pass.
	 *
	 * @return array{stats: int, pages: int, failed: int, completed: bool, skipped: string, errors: list<string>, memory: int}
	 */
	public static function run(): array {
		$result = array(
			'stats'     => 0,
			'pages'     => 0,
			'failed'    => 0,
			'completed' => false,
			'skipped'   => '',
			'errors'    => array(),
			'memory'    => 0,
		);
		if ( HS_Card_Library_Page::disabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
			wp_clear_scheduled_hook( self::CONTINUE_HOOK );
			$result['skipped'] = 'disabled';
			return $result;
		}
		if ( ! class_exists( 'Manacost_Koloda_API' ) ) {
			$result['skipped'] = 'unavailable';
			return $result;
		}
		$token = HS_Card_Library_Store::lock( self::LOCK, self::LOCK_TTL );
		if ( '' === $token ) {
			$result['skipped'] = 'locked';
			return $result;
		}
		HS_Card_Library_Store::take_errors();
		try {
			$result = self::pass( $result, time() );
		} finally {
			HS_Card_Library_Store::unlock( self::LOCK, $token );
		}
		$result['errors'] = array_merge( $result['errors'], HS_Card_Library_Store::take_errors() );
		$result['memory'] = memory_get_peak_usage();
		if ( array() !== $result['errors'] ) {
			error_log( 'hs-card-library import: ' . implode( '; ', $result['errors'] ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- import failures must reach the server log, not only the result hook.
		}
		do_action( 'hs_card_library_sync_result', $result );
		return $result;
	}

	/**
	 * Statistics refresh and one step of the catalog rebuild, under the lock.
	 *
	 * @param array{stats: int, pages: int, failed: int, completed: bool, skipped: string, errors: list<string>, memory: int} $result  Result so far.
	 * @param int                                                                                                             $started Start of this pass.
	 * @return array{stats: int, pages: int, failed: int, completed: bool, skipped: string, errors: list<string>, memory: int}
	 */
	private static function pass( array $result, int $started ): array {
		$build   = get_option( self::BUILD_OPTION, array() );
		$build   = is_array( $build ) ? $build : array();
		$retired = array();
		$changed = self::drop_retired( $build );
		$pending = (array) ( $build['stats_pending'] ?? array() );
		if ( $pending || time() - (int) ( $build['stats_checked'] ?? 0 ) >= self::STATS_EVERY ) {
			list( $result['stats'], $result['errors'], $retired, $build['stats_pending'] ) = self::refresh_stats( $started, $pending );
			if ( ! $pending ) {
				$build['stats_checked'] = time();
			}
			$result['failed'] = count( $result['errors'] );
			$changed          = $changed || $result['stats'] > 0;
		}
		if ( self::catalog_due( $build ) ) {
			$step                = self::build_step( $build, $started );
			$build               = $step['build'];
			$result['pages']     = $step['pages'];
			$result['failed']   += $step['failed'];
			$result['completed'] = $step['completed'];
			$result['errors']    = array_merge( $result['errors'], $step['errors'] );
			$retired             = array_merge( $retired, $step['retired'] );
			$changed             = $changed || $step['completed'];
		}
		if ( array() !== $retired ) {
			$build['retired'][] = array(
				'at'    => time(),
				'names' => $retired,
			);
		}
		if ( $result['completed'] ) {
			$keep = HS_Card_Library_Build::live();
			foreach ( $build['retired'] ?? array() as $entry ) {
				$keep = array_merge( $keep, $entry['names'] );
			}
			HS_Card_Library_Build::sweep( $keep );
		}
		HS_Card_Library_Store::put( self::BUILD_OPTION, $build );
		HS_Card_Library_Snapshot::forget();
		if ( $changed ) {
			HS_Card_Library_Page::purge();
		}
		if ( isset( $build['job'] ) && false === wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + self::STEP_DELAY, self::CONTINUE_HOOK );
		}
		return $result;
	}

	/**
	 * Remove options retired by an earlier pass once no request can still be reading them.
	 *
	 * @param array<string, mixed> $build Import state, updated in place.
	 * @return bool Whether anything was removed (the pages are purged again then).
	 */
	private static function drop_retired( array &$build ): bool {
		$kept    = array();
		$dropped = false;
		foreach ( is_array( $build['retired'] ?? null ) ? $build['retired'] : array() as $entry ) {
			if ( ! is_array( $entry ) || ! is_array( $entry['names'] ?? null ) ) {
				continue;
			}
			if ( time() - (int) ( $entry['at'] ?? 0 ) < self::RETIRE_DELAY ) {
				$kept[] = $entry;
				continue;
			}
			HS_Card_Library_Store::drop( array_map( 'strval', $entry['names'] ) );
			$dropped = true;
		}
		$build['retired'] = $kept;
		return $dropped;
	}

	/**
	 * Whether a catalog rebuild is running or due.
	 *
	 * @param array<string, mixed> $build Import state.
	 */
	private static function catalog_due( array $build ): bool {
		return 2 !== ( $build['media_ready'] ?? 0 ) || isset( $build['job'] ) || time() - (int) ( $build['catalog_done'] ?? 0 ) >= self::CATALOG_EVERY;
	}

	/**
	 * Refresh the constructed datasets once per full statistics interval.
	 * A failed or older dataset keeps the stored slice.
	 *
	 * @param int   $started Start time.
	 * @param array $pending Pending sources.
	 * @param array $deferred Deferred sources.
	 * @phpstan-param array<mixed> $pending
	 * @phpstan-param list<string> $deferred
	 * @phpstan-param-out list<string> $deferred
	 * @return array{0: int, 1: list<string>, 2: list<string>} Updated, reasons, retired parts.
	 */
	private static function refresh_datasets( int $started, array $pending, array &$deferred ): array {
		$updated  = 0;
		$errors   = array();
		$manifest = get_option( HS_Card_Library_Snapshot::STATS_OPTION, array() );
		$manifest = is_array( $manifest ) ? $manifest : array();
		$previous = $manifest;
		foreach ( self::datasets() as $key => $dataset ) {
			if ( $pending && ! in_array( $key, $pending, true ) ) {
				continue;
			}
			if ( time() - $started >= self::BUDGET ) {
				$deferred[] = $key;
				continue;
			}
			list( $format, $rank, $period ) = explode( ':', $key ) + array( 2 => '7' );
			list( $parsed, $error )         = self::fetch_parsed( '/datasets/' . $dataset, static fn( $data ) => HS_Card_Library_Parse::deck_stats( $data, $format, $rank, $period ) );
			if ( null === $parsed ) {
				$errors[] = 'statistics ' . $key . ': ' . $error;
				continue;
			}
			if ( $parsed['fetched'] <= (int) ( $manifest[ $key ]['fetched'] ?? 0 ) ) {
				continue;
			}
			$gen = HS_Card_Library_Store::slice( $key, $parsed['rows'] );
			if ( '' !== $gen ) {
				$manifest[ $key ] = array(
					'fetched' => $parsed['fetched'],
					'count'   => count( $parsed['rows'] ),
					'gen'     => $gen,
				);
				++$updated;
			}
			unset( $parsed );
			self::release();
		}
		list( $retired, $updated ) = HS_Card_Library_Store::swap_stats( $previous, $manifest, $updated );
		return array( $updated, $errors, $retired );
	}

	/**
	 * Resume only the BG kinds that missed the deadline. Replaying the large datasets
	 * on each continuation could exhaust every pass before the catalog makes progress.
	 *
	 * @param int          $started Start of this pass.
	 * @param array<mixed> $pending Skipped BG kinds, empty for a full refresh.
	 * @return array{0: int, 1: list<string>, 2: list<string>, 3: list<string>} Updated, reasons, retired parts, pending kinds.
	 */
	private static function refresh_stats( int $started, array $pending ): array {
		$deferred                           = array();
		list( $updated, $errors, $retired ) = self::refresh_datasets( $started, $pending, $deferred );

		$bg      = get_option( HS_Card_Library_Snapshot::BG_STATS_OPTION, array() );
		$bg      = is_array( $bg ) ? $bg : array();
		$sources = array(
			'minion'  => array( '/v1/battlegrounds/minions/stats', array( HS_Card_Library_Parse_Bg::class, 'minion_stats' ), HS_Card_Library_Parse_Bg::TIMEWARP_QUERY + array( 'limit' => '500' ) ),
			'trinket' => array( '/api/bg/trinkets', array( HS_Card_Library_Parse_Bg::class, 'trinket_stats' ), array() ),
		);
		if ( class_exists( 'HS_BG_Timewarp_Data' ) ) {
			$sources['timewarped'] = array( '/v1/battlegrounds/timewarped', array( HS_Card_Library_Parse_Bg::class, 'timewarped_stats' ), HS_Card_Library_Parse_Bg::TIMEWARP_QUERY );
		}
		$touched = false;
		foreach ( $sources as $kind => list( $path, $parser, $query ) ) {
			if ( $pending && ! in_array( $kind, $pending, true ) ) {
				continue;
			}
			if ( time() - $started >= self::BUDGET ) {
				$deferred[] = $kind;
				$errors[]   = 'statistics ' . $kind . ': time budget exhausted';
				continue;
			}
			list( $parsed, $error ) = self::fetch_parsed( $path, $parser, $query );
			if ( null === $parsed ) {
				$errors[] = 'statistics ' . $kind . ': ' . $error;
				continue;
			}
			if ( $parsed['fetched'] <= (int) ( $bg[ $kind ]['fetched'] ?? 0 ) ) {
				continue;
			}
			$bg[ $kind ] = $parsed;
			$touched     = true;
			++$updated;
		}
		if ( $touched && ! HS_Card_Library_Store::put( HS_Card_Library_Snapshot::BG_STATS_OPTION, $bg ) ) {
			--$updated;
		}
		return array( $updated, $errors, $retired, $deferred );
	}

	/**
	 * Drop the request's in-memory copies of fetched pages and chunks (the persistent cache and the
	 * database keep them), so a pass holds one provider page or dataset at a time.
	 */
	private static function release(): void {
		HS_Card_Library_Store::release();
		HS_Card_Library_Snapshot::forget();
	}

	/**
	 * Read one resource and parse it; stale client copies count as failures. The decoded payload
	 * is released before the next resource is read.
	 *
	 * @param string                $path   API path.
	 * @param callable              $parser Parser returning null for invalid data.
	 * @param array<string, string> $query  Provider parameters.
	 * @return array{0: mixed, 1: string} Parsed value or null, and the failure reason.
	 */
	private static function fetch_parsed( string $path, callable $parser, array $query = array() ): array {
		$response = Manacost_Koloda_API::get( $path, $query, self::KEEP );
		if ( is_wp_error( $response ) ) {
			return array( null, (string) $response->get_error_code() );
		}
		if ( ! empty( $response['stale'] ) ) {
			return array( null, 'stale: ' . (string) ( $response['error'] ?? '' ) );
		}
		$data = $response['data'] ?? null;
		unset( $response );
		$parsed = $parser( $data );
		return array( $parsed, null === $parsed ? 'invalid data' : '' );
	}

	/**
	 * Resume only a recent import in the current media format.
	 *
	 * @param array<string, mixed> $build Stored import.
	 * @return array<string, mixed>
	 */
	private static function resume( array $build ): array {
		$job = isset( $build['job'] ) && is_array( $build['job'] ) && isset( $build['job']['id'] ) ? $build['job'] : null;
		if ( null !== $job && ( 2 !== ( $job['wiki'] ?? 0 ) || time() - (int) $job['started'] > self::BUILD_MAX_AGE ) ) {
			HS_Card_Library_Build::abandon( $job );
			$job = null;
		}
		$job         = $job ?? HS_Card_Library_Build::start();
		$job['wiki'] = 2;
		return $job;
	}

	/**
	 * Continue the catalog rebuild within the time budget; each page goes straight into chunks.
	 *
	 * @param array<string, mixed> $build   Import state.
	 * @param int                  $started Start of this pass.
	 * @return array{build: array<string, mixed>, pages: int, failed: int, completed: bool, errors: list<string>, retired: list<string>}
	 */
	private static function build_step( array $build, int $started ): array {
		$out     = array(
			'pages'     => 0,
			'failed'    => 0,
			'completed' => false,
			'errors'    => array(),
			'retired'   => array(),
		);
		$job     = self::resume( $build );
		$sources = self::sources();
		$total   = count( $sources );
		while ( $job['source'] < $total && time() - $started < self::BUDGET ) {
			list( $key, $path, $query, $kind ) = $sources[ $job['source'] ];
			$wiki                              = in_array( $path, array( '/api/v1/constructed-cards', '/api/v1/cards' ), true );
			$query['per_page']                 = $wiki ? '50' : '100';
			$query['page']                     = (string) $job['page'];
			if ( $wiki ) {
				$query['include'] = 'wiki';
			}
			$response = 'supplement' === $key ? HS_Card_Library_Supplement::fetch( $kind, $job['page'] ) : Manacost_Koloda_API::get( $path, $query, self::KEEP );
			if ( is_wp_error( $response ) || ! empty( $response['stale'] ) || ! is_array( $response['data']['data'] ?? null ) ) {
				++$out['failed'];
				$out['errors'][] = 'catalog ' . $key . ' page ' . $job['page'] . ': ' . ( is_wp_error( $response ) ? $response->get_error_code() : 'stale or invalid' );
				break;
			}
			++$out['pages'];
			$pages = (int) ( $response['data']['pagination']['total_pages'] ?? 1 );
			if ( $pages < 1 || $pages > self::MAX_PAGES ) {
				++$out['failed'];
				$out['errors'][] = 'Unexpected catalog page count for ' . $key;
				break;
			}
			$rows = $response['data']['data'];
			$job  = 'supplement' === $key ? HS_Card_Library_Supplement::append( $job, $rows, $kind ) : self::add_page( $job, $key, $kind, $rows );
			unset( $response, $rows );
			self::release();
			if ( ! empty( $job['failed'] ) ) {
				// A chunk could not be written: drop the rebuild, keep the published library.
				HS_Card_Library_Build::abandon( $job );
				unset( $build['job'] );
				++$out['failed'];
				return array( 'build' => $build ) + $out;
			}
			if ( $job['page'] < $pages ) {
				++$job['page'];
				continue;
			}
			++$job['source'];
			$job['page'] = 1;
		}
		if ( $job['source'] < $total ) {
			$build['job'] = $job;
			return array( 'build' => $build ) + $out;
		}
		unset( $build['job'] );
		$build['catalog_done'] = time();
		$constructed           = HS_Card_Library_Build::commit_cards( $job, self::MIN_CARDS, self::MIN_STANDARD );
		$bg                    = HS_Card_Library_Build::commit_bg( $job );
		$out['completed']      = $constructed[0] || $bg[0];
		$build['media_ready']  = $constructed[0] && $bg[0] ? 2 : 0;
		$out['retired']        = array_merge( $constructed[1], $bg[1] );
		HS_Card_Library_Supplement::report( $constructed[0], $job );
		return array( 'build' => $build ) + $out;
	}

	/**
	 * Parse one provider page and add it to the rebuild.
	 *
	 * @param array<string, mixed> $job  Rebuild state.
	 * @param string               $key  Source key.
	 * @param string               $kind Battlegrounds kind, or '' for constructed cards.
	 * @param array<mixed>         $rows Provider rows.
	 * @return array<string, mixed>
	 */
	private static function add_page( array $job, string $key, string $kind, array $rows ): array {
		$stats = array();
		if ( 'timewarped' === $kind ) {
			$stats = HS_Card_Library_Snapshot::bg_stats( $kind )['rows'] ?? array();
			if ( class_exists( 'HS_BG_Timewarp_Data' ) ) {
				// Keep the library's IDs first. The saved dictionary also covers missing weekly rows.
				$stats += array_filter( HS_BG_Timewarp_Data::snapshot()['cards'], static fn( $card ): bool => 'minion' === ( $card['type'] ?? null ) );
			}
		}
		$parsed = array();
		foreach ( $rows as $row ) {
			if ( 'constructed' === $key ) {
				$parsed[] = HS_Card_Library_Parse::constructed( $row );
			} elseif ( 'timewarped' === $kind ) {
				$parsed[] = HS_Card_Library_Parse_Bg::timewarped( $row, $stats );
			} else {
				$parsed[] = in_array( $kind, array( 'minion', 'spell' ), true ) ? HS_Card_Library_Parse_Bg::bg_card( $row, $kind ) : HS_Card_Library_Parse_Bg::bg_library( $row, $kind );
			}
		}
		$parsed = array_values( array_filter( $parsed ) );
		return 'constructed' === $key ? HS_Card_Library_Build::add_cards( $job, $parsed ) : HS_Card_Library_Build::add_bg( $job, $kind, $parsed );
	}
}
