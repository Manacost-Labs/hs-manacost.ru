<?php
/**
 * Battlegrounds heroes: hourly import of every statistic slice.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: one request per slice to the Koloda Data API, validated before it replaces
 * the stored slice. A failed or partial slice keeps serving its previous statistics.
 */
final class HS_BG_Heroes_Sync {

	public const HOOK = 'hs_bg_heroes_sync';

	public const PATH = '/v1/battlegrounds/heroes/stats';

	private const BUDGET      = 40;
	private const LOCK        = 'hs_bg_heroes_sync_lock';
	private const LOCK_TTL    = 300;
	private const KEEP        = 300;
	private const RETRY_DELAY = 7 * MINUTE_IN_SECONDS;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * Book the hourly job. It runs on every request, wp-admin included, so the booked job (the
	 * usual case, read from the autoloaded cron option) costs no query: the switch, an option that
	 * usually does not exist, is read only when the job is missing. A switched-off job removes
	 * itself on its next run.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) && ! HS_BG_Heroes_Page::disabled() ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * A shared quota can be exhausted at the same minute every hour. Give overdue slices
	 * one separate chance after the cooldown, leaving the recurring event in place.
	 *
	 * @param bool $retry True only for the single recovery event.
	 */
	public static function cron( bool $retry = false ): void {
		$stats = self::run( $retry );
		if ( ! $retry && $stats['retry_after'] > 0 ) {
			$at   = time() + $stats['retry_after'];
			$next = wp_next_scheduled( self::HOOK );
			if ( false !== $next && $at + self::LOCK_TTL < $next && false === wp_next_scheduled( self::HOOK, array( true ) ) ) {
				wp_schedule_single_event( $at, self::HOOK, array( true ) );
			}
		}
		do_action( 'hs_bg_heroes_sync_result', $stats );
	}

	/** Check the switches and lock again when a deferred task actually runs. */
	private static function skip(): string {
		if ( HS_BG_Heroes_Page::disabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
			wp_clear_scheduled_hook( self::HOOK, array( true ) );
			return 'disabled';
		}
		if ( ! class_exists( 'Manacost_Koloda_API' ) ) {
			return 'disabled';
		}
		return false !== get_transient( self::LOCK ) ? 'locked' : '';
	}

	/**
	 * One bounded import pass over every slice.
	 *
	 * @param bool $retry Only revisit missing and overdue slices on the recovery pass.
	 * @return array{updated: int, unchanged: int, failed: int, skipped: string, write_failed: bool, retry_after: int}
	 */
	public static function run( bool $retry = false ): array {
		$stats = array(
			'updated'      => 0,
			'unchanged'    => 0,
			'failed'       => 0,
			'skipped'      => self::skip(),
			'write_failed' => false,
			'retry_after'  => 0,
		);
		if ( '' !== $stats['skipped'] ) {
			return $stats;
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );
		try {
			$started        = time();
			$snapshot       = HS_BG_Heroes_Data::snapshot();
			$saving_overdue = false;
			$limited        = null;
			foreach ( HS_BG_Heroes_Data::slices() as $slice ) {
				$key     = HS_BG_Heroes_Data::key( $slice['mmr'], $slice['period'] );
				$stored  = $snapshot['slices'][ $key ] ?? null;
				$overdue = ! empty( $stored['stale'] ) || (int) ( $stored['fetched'] ?? 0 ) < $started - DAY_IN_SECONDS;
				if ( $retry && ! $overdue ) {
					continue;
				}
				$parsed = $limited ?? self::fetch( $slice['mmr'], $slice['period'], $started );
				if ( is_wp_error( $parsed ) ) {
					++$stats['failed'];
					// A 429 applies to every remaining slice. Do not copy it into other per-query caches.
					if ( 'koloda_http_429' === $parsed->get_error_code() ) {
						$limited = $parsed;
					}
					if ( $overdue ) {
						$stats['retry_after'] = max( $stats['retry_after'], self::delay( $parsed ) );
					}
					continue;
				}
				if ( self::unchanged( $stored, $parsed ) ) {
					++$stats['unchanged'];
					continue;
				}
				if ( null === $parsed || $parsed['stale'] ) {
					++$stats['failed'];
					continue;
				}
				$saving_overdue = $saving_overdue || $overdue;
				$snapshot       = self::merge( $snapshot, $key, $parsed );
				++$stats['updated'];
			}
			if ( $stats['updated'] > 0 && ! self::publish( $snapshot ) ) {
				$stats['failed']      += $stats['updated'];
				$stats['updated']      = 0;
				$stats['write_failed'] = true;
				if ( $saving_overdue ) {
					$stats['retry_after'] = max( $stats['retry_after'], self::RETRY_DELAY );
				}
			}
			// A later shared limit also covers the slices that failed earlier in this pass.
			if ( null !== $limited && $stats['retry_after'] > 0 ) {
				$stats['retry_after'] = max( $stats['retry_after'], self::delay( $limited ) );
			}
		} finally {
			delete_transient( self::LOCK );
		}
		return $stats;
	}

	/**
	 * Invalidate both domains once, only after a confirmed write.
	 *
	 * @param array<string, mixed> $snapshot Updated snapshot.
	 */
	private static function publish( array $snapshot ): bool {
		$snapshot['updated'] = time();
		if ( ! HS_BG_Heroes_Data::save( self::prune( $snapshot ) ) ) {
			return false;
		}
		HS_BG_Heroes_Page::purge();
		return true;
	}

	/**
	 * Allow transient failures only. The shared client still controls every request.
	 *
	 * @param WP_Error $error Client error or exhausted pass budget.
	 */
	private static function delay( WP_Error $error ): int {
		$code = (string) $error->get_error_code();
		if ( ! in_array( $code, array( 'budget', 'koloda_unavailable', 'koloda_invalid_response', 'koloda_http_429' ), true ) && ! preg_match( '/^koloda_http_5\d{2}$/D', $code ) ) {
			return 0;
		}
		return max( self::RETRY_DELAY, (int) ( $error->get_error_data()['retry_after'] ?? 0 ) );
	}

	/**
	 * Read and validate one slice.
	 *
	 * @param string $mmr     Public MMR value.
	 * @param string $period  Public period value.
	 * @param int    $started Start time of this bounded import pass.
	 * @return array<string, mixed>|WP_Error|null
	 */
	private static function fetch( string $mmr, string $period, int $started ): array|WP_Error|null {
		if ( time() - $started >= self::BUDGET ) {
			return new WP_Error( 'budget' );
		}
		$request = array(
			'mmr'    => HS_BG_Heroes_Data::MMR[ $mmr ][0],
			'period' => HS_BG_Heroes_Data::PERIODS[ $period ][0],
		);
		// The provider's default page (300 rows) holds the whole pool of about 120 heroes; a cut list is rejected.
		$result = Manacost_Koloda_API::get( self::PATH, $request, self::KEEP );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! empty( $result['stale'] ) ) {
			return new WP_Error( (string) ( $result['error'] ?? 'koloda_unavailable' ) );
		}
		return HS_BG_Heroes_Data::parse( $result['data'] ?? null, $request );
	}

	/**
	 * Keep newer samples and avoid a write when the provider repeats the last good one.
	 * An explicitly fresh copy can clear an old provider warning at the same sample time.
	 *
	 * @param mixed                     $stored Stored slice.
	 * @param array<string, mixed>|null $parsed Validated slice.
	 */
	private static function unchanged( $stored, ?array $parsed ): bool {
		if ( ! is_array( $stored ) || null === $parsed ) {
			return false;
		}
		if ( $parsed['fetched'] < (int) ( $stored['fetched'] ?? 0 ) ) {
			return true;
		}
		return ! $parsed['stale'] && empty( $stored['stale'] )
			&& ( $stored['fetched'] ?? null ) === $parsed['fetched']
			&& ( $stored['level'] ?? null ) === $parsed['level']
			&& ( $stored['rows'] ?? null ) === $parsed['rows'];
	}

	/**
	 * Replace one slice and add its heroes and key minions to the shared dictionaries.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @param string               $key      Slice key.
	 * @param array<string, mixed> $parsed   Validated slice.
	 * @return array<string, mixed>
	 */
	private static function merge( array $snapshot, string $key, array $parsed ): array {
		// The newest import wins for names and texts of known heroes and minions.
		$snapshot['heroes']         = $parsed['heroes'] + $snapshot['heroes'];
		$snapshot['minions']        = $parsed['minions'] + $snapshot['minions'];
		$snapshot['slices'][ $key ] = array(
			'fetched' => $parsed['fetched'],
			'stored'  => time(),
			'level'   => $parsed['level'],
			'stale'   => $parsed['stale'],
			'rows'    => $parsed['rows'],
		);
		return $snapshot;
	}

	/**
	 * Drop slices the page no longer offers, and heroes and minions no slice refers to.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return array<string, mixed>
	 */
	private static function prune( array $snapshot ): array {
		$offered = array();
		foreach ( HS_BG_Heroes_Data::slices() as $slice ) {
			$offered[ HS_BG_Heroes_Data::key( $slice['mmr'], $slice['period'] ) ] = true;
		}
		$snapshot['slices'] = array_intersect_key( $snapshot['slices'], $offered );
		$heroes             = array();
		$minions            = array();
		foreach ( $snapshot['slices'] as $slice ) {
			foreach ( $slice['rows'] as $row ) {
				$heroes[ $row['dbf'] ] = true;
				foreach ( (array) ( $row['keys'] ?? array() ) as $minion ) {
					$minions[ (int) $minion ] = true;
				}
			}
		}
		$snapshot['heroes']  = array_intersect_key( $snapshot['heroes'], $heroes );
		$snapshot['minions'] = array_intersect_key( $snapshot['minions'], $minions );
		return $snapshot;
	}
}
