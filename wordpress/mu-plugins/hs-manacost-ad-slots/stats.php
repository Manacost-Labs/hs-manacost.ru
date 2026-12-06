<?php
/**
 * Advertising slots: daily view and click counters.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One row per creative per day keeps the table small; repeated events from the
 * same visitor within a short window are counted once.
 */
final class HS_Ad_Slots_Stats {

	public const ACTION        = 'hs_ad_view';
	public const DB_VERSION    = '1';
	public const VERSION_OPT   = 'hs_ad_slots_db_version';
	public const MAX_IDS       = 12;
	private const CACHE_GROUP  = 'hs_ad_slots';
	private const DEDUPE_VIEW  = 120;
	private const DEDUPE_CLICK = 60;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'early_view' ), 0 );
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'handle_view' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( self::class, 'handle_view' ) );
		add_action( 'admin_init', array( self::class, 'install' ) );
	}

	/** Answers the public counter before the rest of the admin bootstrap, like the view guard. */
	public static function early_view(): void {
		// Routing only: the action name decides whether this request is the counter.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( wp_doing_ajax() && self::ACTION === $action ) {
			self::handle_view();
		}
	}

	/** Statistics table name. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hs_ad_slot_stats';
	}

	/** Creates or upgrades the table once per schema version. */
	public static function install(): void {
		if ( self::DB_VERSION === get_option( self::VERSION_OPT ) ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		$sql   = "CREATE TABLE {$table} (
			creative_id INT UNSIGNED NOT NULL,
			day DATE NOT NULL,
			views INT UNSIGNED NOT NULL DEFAULT 0,
			clicks INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (creative_id,day)
		) {$wpdb->get_charset_collate()};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( self::VERSION_OPT, self::DB_VERSION, true );
	}

	/** Counts views sent by the public script for live creatives only. */
	public static function handle_view(): void {
		// Public counter on cached pages: no nonce; input is bounded to live creative ids and deduplicated.
		$raw     = $_POST['ids'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- Bounded and parsed as decimal ids below.
		$ids     = is_string( $raw ) && strlen( $raw ) <= self::MAX_IDS * 11 ? self::parse_ids( wp_unslash( $raw ) ) : array();
		$counted = 0;
		foreach ( $ids as $id ) {
			$slot     = array_search( $id, HS_Ad_Slots_Partners::BUILTIN_IDS, true );
			$creative = false === $slot ? HS_Ad_Slots_Model::find( $id ) : null;
			$live     = false !== $slot
				? HS_Ad_Slots_Partners::builtin_counter( $slot ) === $id
				: null !== $creative && ( HS_Ad_Slots_Model::live( $creative['slot'] )['id'] ?? 0 ) === $id;
			if ( $live && self::record( $id, 'view' ) ) {
				++$counted;
			}
		}
		wp_send_json_success( array( 'counted' => $counted ) );
	}

	/**
	 * Parses "1,2,3" into at most MAX_IDS unique positive ids.
	 *
	 * @param string $raw Comma-separated ids.
	 * @return list<int>
	 */
	public static function parse_ids( string $raw ): array {
		$ids = array();
		foreach ( explode( ',', $raw ) as $part ) {
			$part = trim( $part );
			$id   = ctype_digit( $part ) ? (int) $part : 0;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
			if ( count( $ids ) >= self::MAX_IDS ) {
				break;
			}
		}
		return $ids;
	}

	/**
	 * Adds one view or click unless the same visitor sent it moments ago.
	 *
	 * @param int    $id   Creative id.
	 * @param string $type view or click.
	 */
	public static function record( int $id, string $type ): bool {
		if ( $id < 1 || ! in_array( $type, array( 'view', 'click' ), true ) || ! self::table_ready() || self::is_bot() || current_user_can( HS_Ad_Slots_Model::CAP ) ) {
			return false;
		}
		$ttl = 'view' === $type ? self::DEDUPE_VIEW : self::DEDUPE_CLICK;
		if ( ! wp_cache_add( self::dedupe_key( $id, $type ), 1, self::CACHE_GROUP, $ttl ) ) {
			return false;
		}
		global $wpdb;
		$table  = self::table();
		$views  = 'view' === $type ? 1 : 0;
		$clicks = 'click' === $type ? 1 : 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter upsert on the plugin-owned table.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (creative_id, day, views, clicks) VALUES (%d, %s, %d, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views), clicks = clicks + VALUES(clicks)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is plugin-owned.
				$id,
				self::day( time() ),
				$views,
				$clicks
			)
		);
		return false !== $result;
	}

	/**
	 * Views and clicks per creative over the last N days, today included.
	 *
	 * @param array<int, int> $ids  Creative ids.
	 * @param int             $days Period length; 0 means all time.
	 * @return array<int, array{views: int, clicks: int}>
	 */
	public static function totals( array $ids, int $days ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = array(
				'views'  => 0,
				'clicks' => 0,
			);
		}
		if ( array() === $ids || ! self::table_ready() ) {
			return $out;
		}
		global $wpdb;
		$table = self::table();
		$in    = implode( ',', $ids );
		$since = $days > 0 ? self::day( time() - ( $days - 1 ) * DAY_IN_SECONDS ) : '1970-01-01';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin report on the plugin-owned table; ids are integers.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT creative_id, SUM(views) AS views, SUM(clicks) AS clicks FROM {$table} WHERE creative_id IN ({$in}) AND day >= %s GROUP BY creative_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integer list and plugin-owned table.
				$since
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['creative_id'] ] = array(
				'views'  => (int) $row['views'],
				'clicks' => (int) $row['clicks'],
			);
		}
		return $out;
	}

	/**
	 * Daily rows for one creative, newest first, with empty days filled in.
	 *
	 * @param int $id   Creative id.
	 * @param int $days Number of days.
	 * @return list<array{day: string, views: int, clicks: int}>
	 */
	public static function daily( int $id, int $days ): array {
		$found = array();
		if ( $id > 0 && self::table_ready() ) {
			global $wpdb;
			$table = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin report on the plugin-owned table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT day, views, clicks FROM {$table} WHERE creative_id = %d AND day >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned table.
					$id,
					self::day( time() - ( $days - 1 ) * DAY_IN_SECONDS )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$found[ (string) $row['day'] ] = array( (int) $row['views'], (int) $row['clicks'] );
			}
		}
		$out = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$day   = self::day( time() - $i * DAY_IN_SECONDS );
			$out[] = array(
				'day'    => $day,
				'views'  => $found[ $day ][0] ?? 0,
				'clicks' => $found[ $day ][1] ?? 0,
			);
		}
		return $out;
	}

	/**
	 * Click-through rate as a Russian percentage string.
	 *
	 * @param int $views  Views.
	 * @param int $clicks Clicks.
	 */
	public static function ctr( int $views, int $clicks ): string {
		if ( $views < 1 ) {
			return '—';
		}
		return number_format( $clicks * 100 / $views, 2, ',', ' ' ) . '%';
	}

	/**
	 * Calendar day in the site time zone.
	 *
	 * @param int $time Unix time.
	 */
	private static function day( int $time ): string {
		return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/** Whether the table exists in this schema version. */
	private static function table_ready(): bool {
		return self::DB_VERSION === get_option( self::VERSION_OPT );
	}

	/**
	 * Per-visitor key without storing the address or browser string.
	 *
	 * @param int    $id   Creative id.
	 * @param string $type view or click.
	 */
	private static function dedupe_key( int $id, string $type ): string {
		return $type . '_' . hash( 'sha256', $id . '|' . self::client_ip() . '|' . self::user_agent() . '|' . wp_salt( 'nonce' ) );
	}

	/** Crawlers and scripts never count as readers. */
	public static function is_bot(): bool {
		$ua = self::user_agent();
		return '' === $ua || 1 === preg_match( '/bot|crawl|spider|slurp|scrap|facebookexternalhit|preview|monitor|curl|wget|python|httpclient|java\//i', $ua );
	}

	/** Visitor address behind the regional proxies, resolved the same way as the admin-ajax guard. */
	private static function client_ip(): string {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $key ) {
			$value = isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
			$first = trim( explode( ',', $value )[0] );
			if ( false !== filter_var( $first, FILTER_VALIDATE_IP ) ) {
				return $first;
			}
		}
		return '';
	}

	/** Browser string of the request. */
	private static function user_agent(): string {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	}
}
