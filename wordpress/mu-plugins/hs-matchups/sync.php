<?php
/**
 * Scheduled matrix snapshots.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** One bounded job, also callable with wp cron event run hs_matchups_sync. */
final class HS_Matchups_Sync {
	public const HOOK     = 'hs_matchups_sync';
	private const LOCK    = 'hs_matchups_sync_lock';
	private const SOURCES = array(
		'standard_legend'  => 'hsguru_matchups_legend',
		'standard_diamond' => 'hsguru_matchups_diamond_4to1',
		'wild_legend'      => 'hsguru_matchups_wild_legend',
	);

	/** Register the hourly job. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_action( 'hs_archetypes_sync_result', array( self::class, 'catalogue_updated' ) );
	}

	/**
	 * The catalogue controls which archetypes and names the matrix displays.
	 *
	 * @param array<string,mixed> $stats Catalogue import result.
	 */
	public static function catalogue_updated( array $stats ): void {
		if ( ! empty( $stats['updated'] ) ) {
			HS_Matchups_Page::purge();
		}
	}

	/** WP-Cron entry point. */
	public static function cron(): void {
		self::run();
	}

	/** Schedule once, after the catalogue job. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) && ! HS_Matchups_Page::disabled() ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * Independent refreshes so a failure in one format leaves the others usable.
	 *
	 * @return array<string,int> Aggregate counters.
	 */
	public static function run(): array {
		$stats = array(
			'updated'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
			'skipped'   => 0,
			'unmatched' => 0,
		);
		if ( HS_Matchups_Page::disabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
			$stats['skipped'] = 1;
		} elseif ( false !== get_transient( self::LOCK ) || ! class_exists( 'Manacost_Koloda_API' ) ) {
			$stats['skipped'] = 1;
		} else {
			set_transient( self::LOCK, time(), 5 * MINUTE_IN_SECONDS );
			try {
				foreach ( self::SOURCES as $key => $source ) {
					$result = self::refresh( $key, $source, $stats['unmatched'] );
					++$stats[ $result ];
				}
				if ( $stats['updated'] ) {
					HS_Matchups_Page::purge();
				}
			} finally {
				delete_transient( self::LOCK );
			}
		}
		do_action( 'hs_matchups_sync_result', $stats );
		return $stats;
	}

	/**
	 * Replace a complete matrix in a single non-autoloaded option.
	 *
	 * @param string $key       Format and rank.
	 * @param string $source    Dataset identifier.
	 * @param int    $unmatched Count of names missing from the catalogue across valid matrices.
	 */
	private static function refresh( string $key, string $source, int &$unmatched ): string {
		$result = Manacost_Koloda_API::get( '/datasets/' . $source, array(), 300 );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			return 'failed';
		}
		$next    = HS_Matchups_Data::parse( $result['data'] ?? null, $source );
		$option  = 'hs_matchups_' . $key;
		$current = get_option( $option, array() );
		if ( null === $next || $next['fetched'] < ( $current['fetched'] ?? 0 ) ) {
			return 'failed';
		}
		$format     = explode( '_', $key, 2 )[0];
		$unmatched += count( array_diff_key( $next['rows'], HS_Archetypes_Data::items( $format ) ) );
		if ( $next === $current ) {
			return 'unchanged';
		}
		return update_option( $option, $next, false ) ? 'updated' : 'failed';
	}
}
