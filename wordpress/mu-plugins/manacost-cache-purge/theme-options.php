<?php
/**
 * Newspaper theme-option cache invalidation for Manacost Cache Purge.
 *
 * @package ManacostCachePurge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Invalidates public caches after Newspaper changes its consolidated option.
 */
trait Manacost_Cache_Purge_Theme_Options {
	/**
	 * Schedules a purge after theme customization or activation.
	 *
	 * @return void
	 */
	public static function purge_after_theme_change(): void {
		self::run_automatic_purge( 'theme' );
	}

	/**
	 * Purges after an advertising slot changes, starts or ends; a purge
	 * inside the throttle window is deferred instead of dropped.
	 *
	 * @return void
	 */
	public static function purge_after_ad_slots_change(): void {
		self::run_automatic_purge( 'ad_slots' );
	}

	/**
	 * Schedules cache invalidation when Newspaper public settings change.
	 *
	 * @param mixed  $old_value Previous consolidated theme settings.
	 * @param mixed  $new_value New consolidated theme settings.
	 * @param string $option    Updated option name.
	 * @return void
	 */
	public static function purge_after_newspaper_options_change( $old_value, $new_value, string $option = 'td_011' ): void {
		unset( $option );

		if ( $old_value === $new_value ) {
			return;
		}

		self::run_automatic_purge( 'newspaper_theme_options' );
	}

	/**
	 * Combine edits in one delayed job. A theme change upgrades that job to a full purge.
	 *
	 * @param string $source Latest change.
	 * @param mixed  $window Current throttle state, or the legacy scalar flag.
	 */
	private static function schedule_deferred_automatic_purge( string $source, $window ): void {
		$first = is_array( $window ) ? (string) ( $window['source'] ?? '' ) : '';
		$until = is_array( $window ) ? (int) ( $window['until'] ?? 0 ) : time() + self::AUTO_PURGE_THROTTLE_SECONDS;
		$full  = in_array( $source, array( 'theme', 'newspaper_theme_options', 'ad_slots' ), true );

		// Several hooks fire for one save. The first job can cover them until it starts.
		if ( ! $full && $first && Manacost_Background_Job::waiting( self::ASYNC_PURGE_HOOK, array( $first ), 'manacost-cache' ) ) {
			return;
		}
		if ( $full ) {
			set_transient( 'manacost_cache_deferred_assets', 1, 12 * HOUR_IN_SECONDS );
		}
		if ( ! self::queue_automatic_purge( 'deferred_change', max( 1, $until - time() + 1 ) ) ) {
			self::run_async_purge( 'deferred_change' );
		}
	}
}
