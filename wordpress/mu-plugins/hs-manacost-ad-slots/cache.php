<?php
/**
 * Advertising slots: page cache invalidation when a creative changes or its dates arrive.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Slots appear on every page, so a change purges the whole public cache through
 * the shared, throttled Manacost purge; scheduled starts and ends do the same.
 */
final class HS_Ad_Slots_Cache {

	public const HOOK = 'hs_ad_slots_boundary';

	/** Hook registration; cron runs on any request, so this is not admin-only. */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'purge' ) );
	}

	/**
	 * Purges now and schedules purges at the creative's start and end.
	 *
	 * @param array{starts: int, ends: int} $creative Saved creative.
	 */
	public static function refresh( array $creative ): void {
		self::purge();
		$now = time();
		foreach ( array( $creative['starts'], $creative['ends'] ) as $time ) {
			// A few seconds after the boundary, so the purged page renders the new state.
			$at = $time + 5;
			if ( $time > $now && false === wp_next_scheduled( self::HOOK, array( $at ) ) ) {
				wp_schedule_single_event( $at, self::HOOK, array( $at ) );
			}
		}
	}

	/** Full public cache purge; inside the shared throttle window it is deferred, not dropped. */
	public static function purge(): void {
		if ( class_exists( 'Manacost_Cache_Purge' ) ) {
			Manacost_Cache_Purge::purge_after_ad_slots_change();
		}
	}
}
