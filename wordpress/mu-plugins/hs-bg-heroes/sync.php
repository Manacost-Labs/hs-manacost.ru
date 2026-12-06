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

	private const BUDGET   = 40;
	private const LOCK     = 'hs_bg_heroes_sync_lock';
	private const LOCK_TTL = 300;
	private const KEEP     = 300;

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

	/** Cron entry point. */
	public static function cron(): void {
		self::run();
	}

	/**
	 * One bounded import pass over every slice.
	 *
	 * @return array{updated: int, unchanged: int, failed: int, skipped: string}
	 */
	public static function run(): array {
		$stats = array(
			'updated'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
			'skipped'   => '',
		);
		if ( HS_BG_Heroes_Page::disabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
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
			$snapshot = HS_BG_Heroes_Data::snapshot();
			foreach ( HS_BG_Heroes_Data::slices() as $slice ) {
				if ( time() - $started > self::BUDGET ) {
					break;
				}
				$key    = HS_BG_Heroes_Data::key( $slice['mmr'], $slice['period'] );
				$parsed = self::fetch( $slice['mmr'], $slice['period'] );
				if ( null === $parsed ) {
					++$stats['failed'];
					continue;
				}
				$stored = $snapshot['slices'][ $key ] ?? null;
				if ( self::same( $stored, $parsed ) || self::older( $stored, $parsed ) ) {
					// The provider has not refreshed this slice, or fell back to an older copy: no write and no cache purge.
					++$stats['unchanged'];
					continue;
				}
				$snapshot = self::merge( $snapshot, $key, $parsed );
				++$stats['updated'];
			}
			if ( $stats['updated'] > 0 ) {
				$snapshot['updated'] = time();
				HS_BG_Heroes_Data::save( self::prune( $snapshot ) );
				HS_BG_Heroes_Page::purge();
			}
		} finally {
			delete_transient( self::LOCK );
		}
		return $stats;
	}

	/**
	 * Read and validate one slice.
	 *
	 * @param string $mmr    Public MMR value.
	 * @param string $period Public period value.
	 * @return array<string, mixed>|null
	 */
	private static function fetch( string $mmr, string $period ): ?array {
		$request = array(
			'mmr'    => HS_BG_Heroes_Data::MMR[ $mmr ][0],
			'period' => HS_BG_Heroes_Data::PERIODS[ $period ][0],
		);
		// The provider's default page (300 rows) holds the whole pool of about 120 heroes; a cut list is rejected.
		$result = Manacost_Koloda_API::get( self::PATH, $request, self::KEEP );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			// Stale client copies are not newer than what the snapshot already holds.
			return null;
		}
		return HS_BG_Heroes_Data::parse( $result['data'] ?? null, $request );
	}

	/**
	 * Whether a validated slice predates the stored one (a provider fallback copy, say).
	 *
	 * @param mixed                $stored Stored slice.
	 * @param array<string, mixed> $parsed Validated slice.
	 */
	private static function older( $stored, array $parsed ): bool {
		return is_array( $stored ) && $parsed['fetched'] < (int) ( $stored['fetched'] ?? 0 );
	}

	/**
	 * Whether a validated slice equals the stored one.
	 *
	 * @param mixed                $stored Stored slice.
	 * @param array<string, mixed> $parsed Validated slice.
	 */
	private static function same( $stored, array $parsed ): bool {
		return is_array( $stored )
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
