<?php
/**
 * Arena legendary groups: background reading of the Data API dataset.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: reads the dataset every hour and stores the compact list. Page views only read
 * the stored list; they never call the Data API. A failed or empty reading keeps the last list.
 */
final class HS_Arena_Legendaries_Sync {

	public const HOOK   = 'hs_arena_legendaries_sync';
	public const OPTION = 'hs_arena_legendaries';

	private const LOCK_TTL = 300;
	private const LOCK     = 'hs_arena_legendaries_sync_lock';
	/** The raw dataset is read once an hour: it need not stay cached longer than the client's minimum. */
	private const KEEP = 300;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_filter( 'hs_card_tile_ids', array( self::class, 'tile_ids' ) );
	}

	/**
	 * Cards shown as tiles in the groups: the card library's art job stores their strips.
	 *
	 * @param mixed $ids Card ids so far.
	 * @return list<string>
	 */
	public static function tile_ids( $ids ): array {
		$ids = is_array( $ids ) ? array_values( $ids ) : array();
		if ( HS_Arena_Legendaries_Page::disabled() ) {
			return $ids;
		}
		foreach ( self::stored()['groups'] as $group ) {
			foreach ( $group['cards'] as $card ) {
				$ids[] = (string) $card['id'];
			}
		}
		return $ids;
	}

	/** Book the hourly job; switched off together with the page. */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( HS_Arena_Legendaries_Page::disabled() ) {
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
	 * Stored list, most picked first.
	 *
	 * @return array{groups: list<array<string, mixed>>, fetched_at: int, checked: int, error: string}
	 */
	public static function stored(): array {
		$stored = get_option( self::OPTION );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'groups'     => array_values( array_filter( array_map( array( HS_Arena_Legendaries_Data::class, 'stored' ), is_array( $stored['groups'] ?? null ) ? $stored['groups'] : array() ) ) ),
			'fetched_at' => (int) ( $stored['fetched_at'] ?? 0 ),
			'checked'    => (int) ( $stored['checked'] ?? 0 ),
			'error'      => (string) ( $stored['error'] ?? '' ),
		);
	}

	/**
	 * One pass: read the dataset, store it and drop cached pages when it changed.
	 *
	 * @return array{groups: int, changed: bool, error: string, skipped: string}
	 */
	public static function run(): array {
		$stats = array(
			'groups'  => 0,
			'changed' => false,
			'error'   => '',
			'skipped' => '',
		);
		if ( HS_Arena_Legendaries_Page::disabled() ) {
			$stats['skipped'] = 'disabled';
			return $stats;
		}
		if ( ! self::lock() ) {
			$stats['skipped'] = 'locked';
			return $stats;
		}
		try {
			$stored            = self::stored();
			$stored['checked'] = time();
			$fresh             = self::fetch();
			if ( is_string( $fresh ) ) {
				$stored['error'] = $fresh;
				$stats['error']  = $fresh;
			} else {
				$stats['changed']     = $fresh['groups'] !== $stored['groups'] || $fresh['fetched_at'] !== $stored['fetched_at'];
				$stored['groups']     = $fresh['groups'];
				$stored['fetched_at'] = $fresh['fetched_at'];
				$stored['error']      = '';
			}
			$stats['groups'] = count( $stored['groups'] );
			update_option( self::OPTION, $stored, false );
			if ( $stats['changed'] ) {
				HS_Arena_Legendaries_Page::purge();
				HS_Arena_Legendaries_Seo::notify();
			}
		} finally {
			self::unlock();
		}
		do_action( 'hs_arena_legendaries_sync_result', $stats );
		return $stats;
	}

	/**
	 * Read and check the dataset.
	 *
	 * @return array{groups: list<array<string, mixed>>, fetched_at: int}|string Groups, or a short error code.
	 */
	private static function fetch() {
		if ( ! class_exists( 'Manacost_Koloda_API' ) ) {
			return 'client_missing';
		}
		$response = Manacost_Koloda_API::get( HS_Arena_Legendaries_Data::PATH, array(), self::KEEP );
		if ( is_wp_error( $response ) ) {
			return (string) $response->get_error_code();
		}
		$dataset = HS_Arena_Legendaries_Data::normalize( $response['data'] ?? null );
		if ( null === $dataset ) {
			return 'malformed';
		}
		// An empty reading is a provider glitch, not an Arena without legendaries.
		return array() === $dataset['groups'] ? 'empty' : $dataset;
	}

	/** Take the run lock; an abandoned lock expires. Redis makes it atomic on production. */
	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( self::LOCK, 1, 'hs_arena_legendaries', self::LOCK_TTL );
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
			wp_cache_delete( self::LOCK, 'hs_arena_legendaries' );
			return;
		}
		delete_transient( self::LOCK );
	}
}
