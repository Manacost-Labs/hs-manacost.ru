<?php
/**
 * Arena class tier list: background reading of the Data API and the daily history.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: reads the class statistics every hour, stores the latest reading and keeps one
 * reading per day for the trend charts. HSReplay only publishes the last 24 hours, so the history
 * exists only here. Page views read the option; they never call the Data API. A failed or partial
 * reading keeps the stored data.
 */
final class HS_Arena_Class_Tiers_Sync {

	public const HOOK   = 'hs_arena_class_tiers_sync';
	public const OPTION = 'hs_arena_class_tiers';

	private const LOCK_TTL = 300;
	private const LOCK     = 'hs_arena_class_tiers_sync_lock';
	/** Each answer is read once an hour: it need not stay cached longer than the client's minimum. */
	private const KEEP = 300;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * Book the hourly job. It runs on every request, wp-admin included, so the booked job (the usual
	 * case, read from the autoloaded cron option) costs no query: the switch, an option that usually
	 * does not exist, is read only when the job is missing. A switched-off job removes itself on its
	 * next run.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) && ! HS_Arena_Class_Tiers_Page::disabled() ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Cron entry point. */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Stored data, every part checked again.
	 *
	 * @return array{classes: array<string, list<float>>, fetched_at: int, checked: int, error: string, history: array<string, array<string, list<float>>>, patches: list<array{version: string, at: int, url: string}>}
	 */
	public static function stored(): array {
		$stored  = get_option( self::OPTION );
		$stored  = is_array( $stored ) ? $stored : array();
		$fetched = (int) ( $stored['fetched_at'] ?? 0 );
		// A stored time from the future (restored option, older code) would refuse every new reading as
		// older: it counts as unknown, so the next reading is accepted and the data heal.
		return array(
			'classes'    => self::rows( $stored['classes'] ?? null ),
			'fetched_at' => $fetched > time() + HOUR_IN_SECONDS ? 0 : $fetched,
			'checked'    => (int) ( $stored['checked'] ?? 0 ),
			'error'      => (string) ( $stored['error'] ?? '' ),
			'history'    => self::history( $stored['history'] ?? null ),
			'patches'    => self::stored_patches( $stored['patches'] ?? null ),
		);
	}

	/**
	 * History with the reading of one day put in (the latest reading of a day wins) and old days dropped.
	 *
	 * @param array<string, array<string, list<float>>> $history    Stored history, oldest first.
	 * @param array<string, list<float>>                $classes    Reading.
	 * @param int                                       $fetched_at When the reading was collected.
	 * @return array<string, array<string, list<float>>>
	 */
	public static function record( array $history, array $classes, int $fetched_at ): array {
		$day = wp_date( 'Y-m-d', $fetched_at );
		if ( false === $day ) {
			return $history;
		}
		$history[ $day ] = $classes;
		ksort( $history );
		return array_slice( $history, -HS_Arena_Class_Tiers_Data::HISTORY_DAYS, null, true );
	}

	/**
	 * One pass: read the statistics, store them and drop cached pages when they changed.
	 *
	 * @return array{classes: int, days: int, changed: bool, error: string, skipped: string}
	 */
	public static function run(): array {
		$stats = array(
			'classes' => 0,
			'days'    => 0,
			'changed' => false,
			'error'   => '',
			'skipped' => '',
		);
		if ( HS_Arena_Class_Tiers_Page::disabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
			$stats['skipped'] = 'disabled';
			return $stats;
		}
		if ( ! self::lock() ) {
			$stats['skipped'] = 'locked';
			return $stats;
		}
		try {
			list( $stored, $stats['changed'], $stats['error'] ) = self::refresh( self::stored() );
			update_option( self::OPTION, $stored, false );
			$stats['classes'] = count( $stored['classes'] );
			$stats['days']    = count( $stored['history'] );
			if ( $stats['changed'] ) {
				HS_Arena_Class_Tiers_Page::purge();
			}
		} finally {
			self::unlock();
		}
		do_action( 'hs_arena_class_tiers_sync_result', $stats );
		return $stats;
	}

	/**
	 * Stored data after one reading, whether it changed, and the error code of the reading.
	 *
	 * @param array{classes: array<string, list<float>>, fetched_at: int, checked: int, error: string, history: array<string, array<string, list<float>>>, patches: list<array{version: string, at: int, url: string}>} $stored Stored data.
	 * @return array{0: array<string, mixed>, 1: bool, 2: string}
	 */
	private static function refresh( array $stored ): array {
		$stored['checked'] = time();
		$fresh             = self::fetch();
		if ( is_string( $fresh ) ) {
			$stored['error'] = $fresh;
			return array( $stored, false, $fresh );
		}
		// Only a newer reading counts: a future time would pin a bogus newest day in the history for good,
		// an older one would overwrite the day's later reading.
		if ( $fresh['fetched_at'] > time() + HOUR_IN_SECONDS ) {
			$stored['error'] = 'future';
			return array( $stored, false, 'future' );
		}
		if ( $fresh['fetched_at'] < $stored['fetched_at'] ) {
			$stored['error'] = 'older';
			return array( $stored, false, 'older' );
		}
		$stored['error'] = '';
		// The collection time identifies a reading: a changed list under the same time is not taken.
		$new_reading = $fresh['fetched_at'] > $stored['fetched_at'];
		if ( $new_reading ) {
			$stored['classes']    = $fresh['classes'];
			$stored['fetched_at'] = $fresh['fetched_at'];
			$stored['history']    = self::record( $stored['history'], $fresh['classes'], $fresh['fetched_at'] );
		}
		// Patches change rarely: they are read with a new reading, or until the first one is found.
		$patches     = $new_reading || array() === $stored['patches'] ? self::site_patches() : null;
		$new_patches = null !== $patches && $patches !== $stored['patches'];
		if ( $new_patches ) {
			$stored['patches'] = $patches;
		}
		return array( $stored, $new_reading || $new_patches, '' );
	}

	/**
	 * Read and check the class statistics.
	 *
	 * @return array{classes: array<string, list<float>>, fetched_at: int}|string Reading, or a short error code.
	 */
	private static function fetch() {
		if ( ! class_exists( 'Manacost_Koloda_API' ) ) {
			return 'client_missing';
		}
		$response = Manacost_Koloda_API::get(
			HS_Arena_Class_Tiers_Data::PATH,
			array(
				'source_id' => HS_Arena_Class_Tiers_Data::SOURCE,
				'limit'     => 20,
			),
			self::KEEP
		);
		if ( is_wp_error( $response ) ) {
			return (string) $response->get_error_code();
		}
		$reading = HS_Arena_Class_Tiers_Data::normalize( $response['data'] ?? null );
		if ( null === $reading ) {
			return 'malformed';
		}
		// A partial list is a provider glitch: it would move classes between tiers.
		return count( $reading['classes'] ) < HS_Arena_Class_Tiers_Data::MIN_CLASSES ? 'incomplete' : $reading;
	}

	/**
	 * Latest patches from the site's own «Обновление …» articles: version, release day and the article.
	 * Each version keeps its first article (the release); null keeps the stored patches.
	 *
	 * @return list<array{version: string, at: int, url: string}>|null Newest first.
	 */
	private static function site_patches(): ?array {
		$query   = new WP_Query(
			array(
				'post_type'           => 'post',
				'post_status'         => 'publish',
				'posts_per_page'      => 30,
				'orderby'             => 'date',
				'order'               => 'DESC',
				's'                   => 'Обновление',
				'search_columns'      => array( 'post_title' ),
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
				'suppress_filters'    => true,
			)
		);
		$patches = array();
		foreach ( $query->posts as $post ) {
			// Link-only posts stay out of the page; their own filter does not run in cron.
			if ( ! $post instanceof WP_Post || '0000-00-00 00:00:00' === $post->post_date_gmt || ( class_exists( 'HS_Link_Only_Posts' ) && HS_Link_Only_Posts::is_link_only( (int) $post->ID ) ) ) {
				continue;
			}
			$version = HS_Arena_Class_Tiers_Data::patch_version( $post->post_title );
			$at      = null === $version ? false : strtotime( $post->post_date_gmt . ' UTC' );
			if ( null === $version || false === $at || ( isset( $patches[ $version ] ) && $patches[ $version ]['at'] <= $at ) ) {
				continue;
			}
			$patches[ $version ] = array(
				'version' => $version,
				'at'      => $at,
				'url'     => (string) get_permalink( $post ),
			);
		}
		$patches = array_values( $patches );
		usort( $patches, static fn( array $a, array $b ): int => $b['at'] <=> $a['at'] );
		return array() === $patches ? null : array_slice( $patches, 0, 5 );
	}

	/**
	 * Checked class rows.
	 *
	 * @param mixed $rows Stored rows.
	 * @return array<string, list<float>>
	 */
	private static function rows( $rows ): array {
		$checked = array();
		foreach ( is_array( $rows ) ? $rows : array() as $key => $row ) {
			$row = isset( HS_Arena_Class_Tiers_Data::CLASSES[ $key ] ) ? HS_Arena_Class_Tiers_Data::stored_row( $row ) : null;
			if ( null !== $row ) {
				$checked[ (string) $key ] = $row;
			}
		}
		return $checked;
	}

	/**
	 * Checked history, oldest day first.
	 *
	 * @param mixed $history Stored history.
	 * @return array<string, array<string, list<float>>>
	 */
	private static function history( $history ): array {
		$checked = array();
		// Days after today are dropped: they would stay the newest days for good.
		$today = (string) wp_date( 'Y-m-d', time() + HOUR_IN_SECONDS );
		foreach ( is_array( $history ) ? $history : array() as $day => $rows ) {
			$rows = self::rows( $rows );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', (string) $day ) && (string) $day <= $today && array() !== $rows ) {
				$checked[ (string) $day ] = $rows;
			}
		}
		ksort( $checked );
		return $checked;
	}

	/**
	 * Checked patches.
	 *
	 * @param mixed $patches Stored patches.
	 * @return list<array{version: string, at: int, url: string}>
	 */
	private static function stored_patches( $patches ): array {
		$checked = array();
		foreach ( is_array( $patches ) ? $patches : array() as $patch ) {
			if ( is_array( $patch ) && is_string( $patch['version'] ?? null ) && is_int( $patch['at'] ?? null ) && is_string( $patch['url'] ?? null ) ) {
				$checked[] = array(
					'version' => $patch['version'],
					'at'      => $patch['at'],
					'url'     => $patch['url'],
				);
			}
		}
		return $checked;
	}

	/** Take the run lock; an abandoned lock expires. Redis makes it atomic on production. */
	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( self::LOCK, 1, 'hs_arena_class_tiers', self::LOCK_TTL );
		}
		if ( false !== get_transient( self::LOCK ) ) {
			return false;
		}
		set_transient( self::LOCK, 1, self::LOCK_TTL );
		return true;
	}

	/** Release the run lock. */
	private static function unlock(): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( self::LOCK, 'hs_arena_class_tiers' );
			return;
		}
		delete_transient( self::LOCK );
	}
}
