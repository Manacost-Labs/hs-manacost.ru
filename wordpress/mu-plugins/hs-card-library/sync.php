<?php
/**
 * Card library: background import of the card catalogs and their statistics.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron import through Manacost_Koloda_API. Statistics are refreshed every few hours; the card
 * catalogs (about a hundred provider pages) are rebuilt once a day in bounded steps that continue
 * two minutes apart. A new catalog replaces the stored one only when it is complete and no smaller
 * than expected, so a provider failure keeps the previous library online.
 */
final class HS_Card_Library_Sync {

	public const HOOK          = 'hs_card_library_sync';
	public const CONTINUE_HOOK = 'hs_card_library_sync_continue';
	public const BUILD_OPTION  = 'hs_card_library_build';

	private const LOCK          = 'hs_card_library_sync_lock';
	private const LOCK_TTL      = 300;
	private const BUDGET        = 40;
	private const KEEP          = 300;
	private const STATS_EVERY   = 3 * HOUR_IN_SECONDS;
	private const CATALOG_EVERY = DAY_IN_SECONDS;
	private const BUILD_MAX_AGE = 2 * DAY_IN_SECONDS;
	private const STEP_DELAY    = 2 * MINUTE_IN_SECONDS;
	private const MAX_PAGES     = 120;

	/** Fewest constructed cards a complete catalog has (Wild holds more than six thousand). */
	private const MIN_CARDS = 1000;

	/** Fewest Standard cards a complete catalog has. */
	private const MIN_STANDARD = 300;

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
		foreach ( array( 'trinket', 'anomaly', 'quest', 'reward', 'darkmoon_prize' ) as $kind ) {
			$sources[] = array( $kind, '/api/v1/libraries/' . $kind, array(), $kind );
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
				$datasets[ $format . ':' . $rank ] = 'hsreplay_cards_' . ( 'wild' === $format ? 'wild_' : '' ) . $info[1] . '_7d';
			}
		}
		return $datasets;
	}

	/**
	 * One bounded import pass.
	 *
	 * @return array{stats: int, pages: int, failed: int, completed: bool, skipped: string}
	 */
	public static function run(): array {
		$result = array(
			'stats'     => 0,
			'pages'     => 0,
			'failed'    => 0,
			'completed' => false,
			'skipped'   => '',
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
		if ( false !== get_transient( self::LOCK ) ) {
			$result['skipped'] = 'locked';
			return $result;
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );
		$started = time();
		try {
			$build   = get_option( self::BUILD_OPTION, array() );
			$build   = is_array( $build ) ? $build : array();
			$changed = false;
			if ( time() - (int) ( $build['stats_checked'] ?? 0 ) >= self::STATS_EVERY ) {
				$counts                 = self::refresh_stats();
				$result['stats']        = $counts[0];
				$result['failed']      += $counts[1];
				$changed                = $counts[0] > 0;
				$build['stats_checked'] = time();
			}
			if ( self::catalog_due( $build ) ) {
				$step                = self::build_step( $build, $started );
				$build               = $step['build'];
				$result['pages']     = $step['pages'];
				$result['failed']   += $step['failed'];
				$result['completed'] = $step['completed'];
				$changed             = $changed || $step['completed'];
			}
			update_option( self::BUILD_OPTION, $build, false );
			if ( $changed ) {
				HS_Card_Library_Page::purge();
			}
			if ( isset( $build['job'] ) && false === wp_next_scheduled( self::CONTINUE_HOOK ) ) {
				wp_schedule_single_event( time() + self::STEP_DELAY, self::CONTINUE_HOOK );
			}
		} finally {
			delete_transient( self::LOCK );
		}
		do_action( 'hs_card_library_sync_result', $result );
		return $result;
	}

	/**
	 * Whether a catalog rebuild is running or due.
	 *
	 * @param array<string, mixed> $build Import state.
	 */
	private static function catalog_due( array $build ): bool {
		return isset( $build['job'] ) || time() - (int) ( $build['catalog_done'] ?? 0 ) >= self::CATALOG_EVERY;
	}

	/**
	 * Refresh every statistics slice; a failed or older slice keeps the stored one.
	 *
	 * @return array{0: int, 1: int} Updated and failed slices.
	 */
	private static function refresh_stats(): array {
		$updated = 0;
		$failed  = 0;
		$stored  = HS_Card_Library_Data::all_stats();
		foreach ( self::datasets() as $key => $dataset ) {
			list( $format, $rank ) = explode( ':', $key );
			$parsed                = self::fetch_parsed( '/datasets/' . $dataset, array(), static fn( $data ) => HS_Card_Library_Parse::deck_stats( $data, $format, $rank ) );
			if ( null === $parsed ) {
				++$failed;
				continue;
			}
			if ( $parsed['fetched'] <= (int) ( $stored[ $key ]['fetched'] ?? 0 ) ) {
				continue;
			}
			$stored[ $key ] = $parsed;
			++$updated;
		}
		if ( $updated > 0 ) {
			HS_Card_Library_Data::write( HS_Card_Library_Data::STATS_OPTION, $stored );
		}

		$bg      = get_option( HS_Card_Library_Data::BG_OPTION, array() );
		$bg      = is_array( $bg ) ? $bg : array();
		$sources = array(
			'minion'  => array( '/v1/bg/minions', array( HS_Card_Library_Parse_Bg::class, 'minion_stats' ) ),
			'trinket' => array( '/api/bg/trinkets', array( HS_Card_Library_Parse_Bg::class, 'trinket_stats' ) ),
		);
		$touched = false;
		foreach ( $sources as $kind => list( $path, $parser ) ) {
			$parsed = self::fetch_parsed( $path, array(), $parser );
			if ( null === $parsed ) {
				++$failed;
				continue;
			}
			if ( $parsed['fetched'] <= (int) ( $bg['stats'][ $kind ]['fetched'] ?? 0 ) ) {
				continue;
			}
			$bg['stats'][ $kind ] = $parsed;
			$touched              = true;
			++$updated;
		}
		if ( $touched ) {
			HS_Card_Library_Data::write( HS_Card_Library_Data::BG_OPTION, $bg );
		}
		return array( $updated, $failed );
	}

	/**
	 * Read one resource and parse it; stale client copies count as failures.
	 *
	 * @param string               $path   API path.
	 * @param array<string, mixed> $query  Query.
	 * @param callable             $parser Parser returning null for invalid data.
	 * @return mixed
	 */
	private static function fetch_parsed( string $path, array $query, callable $parser ) {
		$response = Manacost_Koloda_API::get( $path, $query, self::KEEP );
		if ( is_wp_error( $response ) || ! empty( $response['stale'] ) ) {
			return null;
		}
		return $parser( $response['data'] ?? null );
	}

	/**
	 * Continue the catalog rebuild within the time budget.
	 *
	 * @param array<string, mixed> $build   Import state.
	 * @param int                  $started Start of this pass.
	 * @return array{build: array<string, mixed>, pages: int, failed: int, completed: bool}
	 */
	private static function build_step( array $build, int $started ): array {
		$out = array(
			'pages'     => 0,
			'failed'    => 0,
			'completed' => false,
		);
		$job = isset( $build['job'] ) && is_array( $build['job'] ) ? $build['job'] : null;
		if ( null === $job || time() - (int) ( $job['started'] ?? 0 ) > self::BUILD_MAX_AGE ) {
			$job = array(
				'started' => time(),
				'source'  => 0,
				'page'    => 1,
				'cards'   => array(),
				'texts'   => array(),
				'bg'      => array(),
			);
		}
		$sources = self::sources();
		$total   = count( $sources );
		while ( $job['source'] < $total && time() - $started < self::BUDGET ) {
			list( $key, $path, $query, $kind ) = $sources[ $job['source'] ];
			$response                          = Manacost_Koloda_API::get(
				$path,
				$query + array(
					'per_page' => '100',
					'page'     => (string) $job['page'],
				),
				self::KEEP
			);
			if ( is_wp_error( $response ) || ! empty( $response['stale'] ) || ! is_array( $response['data']['data'] ?? null ) ) {
				++$out['failed'];
				break;
			}
			++$out['pages'];
			foreach ( $response['data']['data'] as $row ) {
				if ( 'constructed' === $key ) {
					$parsed = HS_Card_Library_Parse::constructed( $row );
					if ( null !== $parsed ) {
						$job['cards'][ $parsed['card']['dbf'] ] = $parsed['card'];
						$job['texts'][ $parsed['card']['dbf'] ] = array_filter( $parsed['texts'] );
					}
					continue;
				}
				$parsed = in_array( $kind, array( 'minion', 'spell' ), true ) ? HS_Card_Library_Parse_Bg::bg_card( $row, $kind ) : HS_Card_Library_Parse_Bg::bg_library( $row, $kind );
				if ( null !== $parsed && ! isset( $job['bg'][ $kind ][ $parsed['dbf'] ] ) ) {
					$job['bg'][ $kind ][ $parsed['dbf'] ] = $parsed;
				}
			}
			$pages = (int) ( $response['data']['pagination']['total_pages'] ?? 1 );
			if ( $job['page'] < min( $pages, self::MAX_PAGES ) ) {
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
		$out['completed']      = self::commit( $job );
		return array( 'build' => $build ) + $out;
	}

	/**
	 * Replace the stored catalogs with a complete rebuild that passes the size checks.
	 *
	 * @param array<string, mixed> $job Finished rebuild.
	 */
	private static function commit( array $job ): bool {
		$constructed = self::commit_constructed( $job );
		$bg          = self::commit_bg( $job );
		return $constructed || $bg;
	}

	/**
	 * Replace the constructed cards, their texts and the search index when the rebuild is big enough.
	 *
	 * @param array<string, mixed> $job Finished rebuild.
	 */
	private static function commit_constructed( array $job ): bool {
		$cards    = $job['cards'];
		$previous = count( HS_Card_Library_Data::cards() );
		$standard = count( array_filter( $cards, static fn( array $card ): bool => $card['std'] ) );
		if ( count( $cards ) < max( self::MIN_CARDS, (int) floor( $previous * 0.9 ) ) || $standard < self::MIN_STANDARD ) {
			return false;
		}
		ksort( $cards );
		HS_Card_Library_Data::write(
			HS_Card_Library_Data::CARDS_OPTION,
			array(
				'version' => 1,
				'fetched' => time(),
				'cards'   => $cards,
			)
		);
		$chunks = array_fill( 0, HS_Card_Library_Data::TEXT_CHUNKS, array() );
		$search = array();
		foreach ( array_filter( $job['texts'] ) as $dbf => $texts ) {
			$chunks[ $dbf % HS_Card_Library_Data::TEXT_CHUNKS ][ $dbf ] = $texts;
			if ( '' !== ( $texts['text'] ?? '' ) ) {
				$search[ $dbf ] = HS_Card_Library_Data::fold( (string) $texts['text'] );
			}
		}
		foreach ( $chunks as $index => $chunk ) {
			HS_Card_Library_Data::write( HS_Card_Library_Data::TEXT_OPTION . $index, $chunk );
		}
		HS_Card_Library_Data::write( HS_Card_Library_Data::SEARCH_OPTION, $search );
		return true;
	}

	/**
	 * Replace each Battlegrounds kind that came back whole; a kind that is empty or much smaller keeps its
	 * previous cards.
	 *
	 * @param array<string, mixed> $job Finished rebuild.
	 */
	private static function commit_bg( array $job ): bool {
		$bg      = get_option( HS_Card_Library_Data::BG_OPTION, array() );
		$bg      = is_array( $bg ) ? $bg : array();
		$stored  = is_array( $bg['cards'] ?? null ) ? $bg['cards'] : array();
		$changed = false;
		foreach ( HS_Card_Library_Data::BG_KINDS as $info ) {
			$fresh = $job['bg'][ $info[0] ] ?? array();
			$old   = is_array( $stored[ $info[0] ] ?? null ) ? count( $stored[ $info[0] ] ) : 0;
			if ( array() !== $fresh && count( $fresh ) >= (int) floor( $old * 0.8 ) ) {
				ksort( $fresh );
				$stored[ $info[0] ] = $fresh;
				$changed            = true;
			}
		}
		if ( $changed ) {
			$bg['cards']   = $stored;
			$bg['fetched'] = time();
			HS_Card_Library_Data::write( HS_Card_Library_Data::BG_OPTION, $bg );
		}
		return $changed;
	}
}
