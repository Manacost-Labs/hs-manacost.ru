<?php
/**
 * Public cache refresh after the owner changes advertising rates.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses the project purge pipeline; a follow-up run covers saves that hit its shared throttle.
 */
final class HS_Ad_Rates_Cache {

	public const RETRY_HOOK  = 'hs_ad_rates_purge_retry';
	private const PAGE       = 'reklama-na-sajte';
	private const RETRY_WAIT = 35;

	/** Hook registration; cron runs on any request, so this is not admin-only. */
	public static function register(): void {
		add_action( self::RETRY_HOOK, array( self::class, 'purge' ) );
	}

	/**
	 * Purges now and once more after the shared 30-second purge throttle,
	 * so a second save within that window still reaches the public page.
	 */
	public static function refresh(): void {
		self::purge();
		if ( false === wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + self::RETRY_WAIT, self::RETRY_HOOK );
		}
	}

	/** Purges public caches for the published advertiser page. */
	public static function purge(): void {
		if ( ! class_exists( 'Manacost_Cache_Purge' ) ) {
			return;
		}
		$page = get_page_by_path( self::PAGE );
		if ( $page instanceof WP_Post && 'publish' === $page->post_status ) {
			Manacost_Cache_Purge::purge_after_post_id_change( (int) $page->ID );
		}
	}
}
