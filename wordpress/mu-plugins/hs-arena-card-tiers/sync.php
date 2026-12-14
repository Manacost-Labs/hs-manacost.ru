<?php
/**
 * Arena card tier list: background reading of the Data API view.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: reads the card statistics every hour and stores the compact list. Page views only
 * read the stored list; they never call the Data API. A failed, empty, short or older reading
 * keeps the last list.
 */
final class HS_Arena_Card_Tiers_Sync {

	public const HOOK   = 'hs_arena_card_tiers_sync';
	public const OPTION = 'hs_arena_card_tiers';

	private const LOCK_TTL = 300;
	private const LOCK     = 'hs_arena_card_tiers_sync_lock';
	/** The raw view is read once an hour: it need not stay cached longer than the client's minimum. */
	private const KEEP = 300;

	/**
	 * Stored list of this request: class pages read it several times (page, SEO, schema).
	 *
	 * @var array{cards: list<array<string, mixed>>, fetched_at: int, days: int, unknown: int, checked: int, error: string}|null
	 */
	private static $memo = null;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/** Book the hourly job; switched off together with the page. */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( HS_Arena_Card_Tiers_Page::disabled() ) {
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
	 * Stored list, best tier first.
	 *
	 * @return array{cards: list<array<string, mixed>>, fetched_at: int, days: int, unknown: int, checked: int, error: string}
	 */
	public static function stored(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		$stored     = get_option( self::OPTION );
		$stored     = is_array( $stored ) ? $stored : array();
		self::$memo = array(
			'cards'      => array_values( array_filter( array_map( array( HS_Arena_Card_Tiers_Data::class, 'stored' ), is_array( $stored['cards'] ?? null ) ? $stored['cards'] : array() ) ) ),
			'fetched_at' => (int) ( $stored['fetched_at'] ?? 0 ),
			'days'       => max( 0, min( 99, (int) ( $stored['days'] ?? 0 ) ) ),
			'unknown'    => max( 0, (int) ( $stored['unknown'] ?? 0 ) ),
			'checked'    => (int) ( $stored['checked'] ?? 0 ),
			'error'      => (string) ( $stored['error'] ?? '' ),
		);
		return self::$memo;
	}

	/** Forget the list read in this request (after a write, in tests and long CLI runs). */
	public static function forget(): void {
		self::$memo = null;
	}

	/**
	 * One pass: read the view, store it and drop cached pages when it changed.
	 *
	 * `unknown` counts the cards whose class is not known (no class in the view and none in
	 * multi-class.json): they stay off the class and neutral pages until the map is rebuilt.
	 *
	 * @return array{cards: int, unknown: int, changed: bool, error: string, skipped: string}
	 */
	public static function run(): array {
		$stats = array(
			'cards'   => 0,
			'unknown' => 0,
			'changed' => false,
			'error'   => '',
			'skipped' => '',
		);
		if ( HS_Arena_Card_Tiers_Page::disabled() ) {
			$stats['skipped'] = 'disabled';
			return $stats;
		}
		if ( ! self::lock() ) {
			$stats['skipped'] = 'locked';
			return $stats;
		}
		try {
			self::forget();
			$stored            = self::stored();
			$stored['checked'] = time();
			$fresh             = self::fetch( $stored['fetched_at'] );
			if ( is_string( $fresh ) ) {
				$stored['error'] = $fresh;
				$stats['error']  = $fresh;
			} else {
				$stats['changed']     = $fresh['cards'] !== $stored['cards'] || $fresh['fetched_at'] !== $stored['fetched_at'];
				$stored['cards']      = $fresh['cards'];
				$stored['fetched_at'] = $fresh['fetched_at'];
				$stored['days']       = $fresh['days'];
				$stored['unknown']    = $fresh['unknown'];
				$stored['error']      = '';
			}
			$stats['cards']   = count( $stored['cards'] );
			$stats['unknown'] = $stored['unknown'];
			update_option( self::OPTION, $stored, false );
			self::forget();
			if ( $stats['changed'] ) {
				HS_Arena_Card_Tiers_Page::purge();
			}
		} finally {
			self::unlock();
		}
		do_action( 'hs_arena_card_tiers_sync_result', $stats );
		return $stats;
	}

	/**
	 * Read and check the view.
	 *
	 * @param int $current Collection time of the stored list.
	 * @return array{cards: list<array<string, mixed>>, fetched_at: int, days: int, unknown: int}|string Cards, or a short error code.
	 */
	private static function fetch( int $current ) {
		if ( ! class_exists( 'Manacost_Koloda_API' ) ) {
			return 'client_missing';
		}
		$response = Manacost_Koloda_API::get( HS_Arena_Card_Tiers_Data::PATH, array(), self::KEEP );
		if ( is_wp_error( $response ) ) {
			return (string) $response->get_error_code();
		}
		$view = HS_Arena_Card_Tiers_Data::normalize( $response['data'] ?? null );
		if ( null === $view ) {
			return 'malformed';
		}
		if ( array() === $view['cards'] ) {
			return 'empty';
		}
		// A partial reading would silently drop cards from the class pages.
		if ( count( $view['cards'] ) < HS_Arena_Card_Tiers_Data::MIN_CARDS ) {
			return 'too_few';
		}
		// A cached or replayed older reading must not replace newer statistics.
		if ( $view['fetched_at'] > 0 && $view['fetched_at'] < $current ) {
			return 'older';
		}
		return $view;
	}

	/** Take the run lock; an abandoned lock expires. Redis makes it atomic on production. */
	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( self::LOCK, 1, 'hs_arena_card_tiers', self::LOCK_TTL );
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
			wp_cache_delete( self::LOCK, 'hs_arena_card_tiers' );
			return;
		}
		delete_transient( self::LOCK );
	}
}
