<?php
/**
 * Battlegrounds timewarp: hourly import of every statistic slice.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: one request per slice to the Koloda Data API, validated before it replaces
 * the stored slice. A failed or partial slice keeps serving its previous statistics.
 */
final class HS_BG_Timewarp_Sync {

	public const HOOK = 'hs_bg_timewarp_sync';

	public const PATH = '/v1/battlegrounds/timewarped';

	private const BUDGET   = 40;
	private const LOCK     = 'hs_bg_timewarp_sync_lock';
	private const LOCK_TTL = 300;
	private const KEEP     = 300;
	// The provider's largest page; the pool has about 200 cards, and a cut list is rejected.
	private const LIMIT = 500;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/** Book the hourly job; switched off together with the page. */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( HS_BG_Timewarp_Page::disabled() ) {
			if ( false !== $next ) {
				wp_clear_scheduled_hook( self::HOOK );
			}
			return;
		}
		if ( false === $next ) {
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
		if ( HS_BG_Timewarp_Page::disabled() || ! class_exists( 'Manacost_Koloda_API' ) ) {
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
			$snapshot = HS_BG_Timewarp_Data::snapshot();
			foreach ( HS_BG_Timewarp_Data::slices() as $slice ) {
				if ( time() - $started > self::BUDGET ) {
					break;
				}
				$key    = HS_BG_Timewarp_Data::key( $slice['mmr'], $slice['period'] );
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
				HS_BG_Timewarp_Data::save( self::prune( $snapshot ) );
				HS_BG_Timewarp_Page::purge();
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
			'mmr'    => HS_BG_Timewarp_Data::MMR[ $mmr ][0],
			'period' => HS_BG_Timewarp_Data::PERIODS[ $period ][0],
		);
		$result  = Manacost_Koloda_API::get( self::PATH, $request + array( 'limit' => self::LIMIT ), self::KEEP );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			// Stale client copies are not newer than what the snapshot already holds.
			return null;
		}
		return HS_BG_Timewarp_Data::parse( $result['data'] ?? null, $request );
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
	 * Replace one slice and add its cards to the shared dictionary.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @param string               $key      Slice key.
	 * @param array<string, mixed> $parsed   Validated slice.
	 * @return array<string, mixed>
	 */
	private static function merge( array $snapshot, string $key, array $parsed ): array {
		// The newest import wins for names and types of known cards.
		$snapshot['cards']          = $parsed['cards'] + $snapshot['cards'];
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
	 * Drop slices the page no longer offers and cards no slice refers to.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 * @return array<string, mixed>
	 */
	private static function prune( array $snapshot ): array {
		$offered = array();
		foreach ( HS_BG_Timewarp_Data::slices() as $slice ) {
			$offered[ HS_BG_Timewarp_Data::key( $slice['mmr'], $slice['period'] ) ] = true;
		}
		$snapshot['slices'] = array_intersect_key( $snapshot['slices'], $offered );
		$used               = array();
		foreach ( $snapshot['slices'] as $slice ) {
			foreach ( $slice['rows'] as $row ) {
				$used[ $row['dbf'] ] = true;
			}
		}
		$snapshot['cards'] = array_intersect_key( $snapshot['cards'], $used );
		return $snapshot;
	}
}
