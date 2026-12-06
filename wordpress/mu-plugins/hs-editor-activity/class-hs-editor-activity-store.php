<?php
/**
 * Storage, wall-clock rate-guarded ping ingestion and reporting queries for editor activity.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists daily active wp-admin seconds in bounded user meta and aggregates work/article stats.
 */
final class HS_Editor_Activity_Store {

	public const META_DAYS      = '_hs_editor_activity_days';
	public const META_LAST_PING = '_hs_editor_activity_last_ping';

	public const MAX_PING_SECONDS  = 120;
	public const MAX_DAILY_SECONDS = 57600;
	public const RETENTION_DAYS    = 90;

	/**
	 * Allowed report periods in days.
	 *
	 * @var list<int>
	 */
	public const ALLOWED_PERIODS = array( 1, 7, 30, 90 );

	private const CACHE_GROUP   = 'hs_editor_activity';
	private const CACHE_TTL_SEC = 120;

	/**
	 * Records an active-work ping with strict clamping, wall-clock deduplication and daily cap.
	 *
	 * @param int         $user_id          WordPress user ID.
	 * @param int         $reported_seconds Active seconds reported by client.
	 * @param int|null    $now_ts           Optional Unix timestamp override (for deterministic tests).
	 * @param string|null $today_ymd        Optional YYYY-MM-DD date override (site timezone).
	 * @return array{accepted: int, total_today: int, capped: bool}
	 */
	public static function record_ping( int $user_id, int $reported_seconds, ?int $now_ts = null, ?string $today_ymd = null ): array {
		if ( $user_id <= 0 || $reported_seconds <= 0 ) {
			return array(
				'accepted'    => 0,
				'total_today' => $user_id > 0 ? self::today_seconds( $user_id, $today_ymd ) : 0,
				'capped'      => false,
			);
		}

		$now      = null !== $now_ts ? $now_ts : time();
		$today    = self::resolve_today_ymd( $today_ymd, $now );
		$reported = min( $reported_seconds, self::MAX_PING_SECONDS );

		$last_ping = (int) get_user_meta( $user_id, self::META_LAST_PING, true );
		$allowed   = $reported;
		if ( $last_ping > 0 ) {
			$elapsed = max( 0, $now - $last_ping );
			$allowed = min( $reported, $elapsed );
		}

		$days          = self::get_days( $user_id );
		$current_today = $days[ $today ] ?? 0;
		$remaining_day = max( 0, self::MAX_DAILY_SECONDS - $current_today );
		$credit        = min( $allowed, $remaining_day );
		$capped        = ( $current_today + $credit ) >= self::MAX_DAILY_SECONDS;

		if ( $credit > 0 ) {
			$days[ $today ] = $current_today + $credit;
			$days           = self::prune_days( $days, $today );
			update_user_meta( $user_id, self::META_DAYS, $days );
			update_user_meta( $user_id, self::META_LAST_PING, $now );
		} elseif ( $last_ping <= 0 ) {
			update_user_meta( $user_id, self::META_LAST_PING, $now );
		}

		return array(
			'accepted'    => $credit,
			'total_today' => $current_today + $credit,
			'capped'      => $capped,
		);
	}

	/**
	 * Reads and normalizes a user's stored daily active seconds map.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string, int>
	 */
	public static function get_days( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$raw = get_user_meta( $user_id, self::META_DAYS, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$days = array();
		foreach ( $raw as $date => $seconds ) {
			$key = is_string( $date ) ? $date : '';
			$val = is_numeric( $seconds ) ? (int) $seconds : 0;
			if ( self::is_valid_ymd( $key ) && $val > 0 ) {
				$days[ $key ] = min( $val, self::MAX_DAILY_SECONDS );
			}
		}

		ksort( $days );
		return $days;
	}

	/**
	 * Returns the Unix timestamp of the user's last accepted activity ping, or 0 if none.
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function get_last_ping_ts( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		return max( 0, (int) get_user_meta( $user_id, self::META_LAST_PING, true ) );
	}

	/**
	 * Returns active days within the period sorted newest-first (`YYYY-MM-DD => seconds`).
	 *
	 * @param array<string, int> $days        Daily map `YYYY-MM-DD => seconds`.
	 * @param int                $period_days Period length in days.
	 * @param string|null        $today_ymd   Optional site-timezone date override.
	 * @return array<string, int>
	 */
	public static function get_period_days_breakdown( array $days, int $period_days, ?string $today_ymd = null ): array {
		$period = self::normalize_period( $period_days );
		$today  = self::resolve_today_ymd( $today_ymd );
		$start  = self::shift_ymd( $today, -( $period - 1 ) );

		$slice = array();
		foreach ( $days as $date => $seconds ) {
			if ( self::is_valid_ymd( $date ) && $seconds > 0 && $date >= $start && $date <= $today ) {
				$slice[ $date ] = $seconds;
			}
		}

		krsort( $slice );
		return $slice;
	}

	/**
	 * Summarizes daily active seconds over an inclusive period ending on `$today_ymd`.
	 *
	 * @param array<string, int> $days        Daily map `YYYY-MM-DD => seconds`.
	 * @param int                $period_days Period length in days (1, 7, 30, 90).
	 * @param string|null        $today_ymd   Site-timezone date `YYYY-MM-DD`.
	 * @return array{total_seconds: int, active_days: int, avg_per_active_day: int, avg_per_calendar_day: int, today_seconds: int}
	 */
	public static function summarize_days( array $days, int $period_days, ?string $today_ymd = null ): array {
		$period      = self::normalize_period( $period_days );
		$today       = self::resolve_today_ymd( $today_ymd );
		$in_period   = self::get_period_days_breakdown( $days, $period, $today );
		$total       = array_sum( $in_period );
		$active_days = count( $in_period );

		return array(
			'total_seconds'        => $total,
			'active_days'          => $active_days,
			'avg_per_active_day'   => $active_days > 0 ? (int) round( $total / $active_days ) : 0,
			'avg_per_calendar_day' => (int) round( $total / $period ),
			'today_seconds'        => $days[ $today ] ?? 0,
		);
	}

	/**
	 * Filters an integer list to sorted unique positive IDs.
	 *
	 * @param array<int, mixed> $ids Candidate IDs.
	 * @return list<int>
	 */
	private static function sanitize_id_list( array $ids ): array {
		$clean = array();
		foreach ( $ids as $id ) {
			$val = absint( $id );
			if ( $val > 0 ) {
				$clean[ $val ] = $val;
			}
		}
		ksort( $clean, SORT_NUMERIC );
		return array_values( $clean );
	}

	/**
	 * Batch-loads published post counts for multiple users in bounded lightweight WP_Query pages.
	 *
	 * @param array<int, int> $user_ids    User IDs to count.
	 * @param int             $period_days Inclusive period in days.
	 * @param string|null     $today_ymd   Optional site-timezone date override.
	 * @return array<int, int>
	 */
	public static function batch_published_counts( array $user_ids, int $period_days, ?string $today_ymd = null ): array {
		$clean_ids = self::sanitize_id_list( $user_ids );
		if ( empty( $clean_ids ) ) {
			return array();
		}
		$period    = self::normalize_period( $period_days );
		$today     = self::resolve_today_ymd( $today_ymd );
		$start_ymd = self::shift_ymd( $today, -( $period - 1 ) );

		$cache_key = 'counts_' . $period . '_' . $today . '_' . md5( implode( ',', $clean_ids ) );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return self::normalize_count_map( $cached, $clean_ids );
		}

		$counts     = array_fill_keys( $clean_ids, 0 );
		$batch_size = 100;
		$max_pages  = 20;

		add_filter( 'posts_fields', array( self::class, 'filter_minimal_author_fields' ), 10, 1 );
		try {
			for ( $page = 1; $page <= $max_pages; ++$page ) {
				$query = new WP_Query(
					array(
						'post_type'              => 'post',
						'post_status'            => 'publish',
						'author__in'             => $clean_ids,
						'date_query'             => array(
							array(
								'after'     => $start_ymd . ' 00:00:00',
								'inclusive' => true,
							),
						),
						'posts_per_page'         => $batch_size,
						'paged'                  => $page,
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						'cache_results'          => false,
						'ignore_sticky_posts'    => true,
					)
				);

				foreach ( $query->posts as $post ) {
					if ( ! $post instanceof WP_Post ) {
						continue;
					}
					$author_id = (int) $post->post_author;
					if ( isset( $counts[ $author_id ] ) ) {
						++$counts[ $author_id ];
					}
				}

				if ( count( $query->posts ) < $batch_size ) {
					break;
				}
			}
		} finally {
			remove_filter( 'posts_fields', array( self::class, 'filter_minimal_author_fields' ), 10 );
		}

		wp_cache_set( $cache_key, $counts, self::CACHE_GROUP, self::CACHE_TTL_SEC );
		return $counts;
	}

	/**
	 * Filters WP_Query SELECT fields to only ID and post_author for lightweight counting.
	 *
	 * @param string $fields Default SELECT columns.
	 */
	public static function filter_minimal_author_fields( string $fields ): string {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->posts ) ) {
			return $fields;
		}
		return "{$wpdb->posts}.ID, {$wpdb->posts}.post_author";
	}

	/**
	 * Queries published articles for the selected user (or all users) within the period.
	 *
	 * @param int             $user_id     Target user ID, or 0 for all authors.
	 * @param int             $period_days Inclusive period in days.
	 * @param int             $per_page    Items per page (1..100).
	 * @param int             $paged       1-based page number.
	 * @param string|null     $today_ymd   Optional site-timezone date override.
	 * @param array<int, int> $author_ids  Optional list of author IDs when `$user_id` is 0.
	 * @return array{posts: list<array{id: int, title: string, date: string, author_id: int, author_name: string, permalink: string, edit_link: string, word_count: int}>, total: int, max_pages: int}
	 */
	public static function get_published_posts( int $user_id, int $period_days, int $per_page = 25, int $paged = 1, ?string $today_ymd = null, array $author_ids = array() ): array {
		$period    = self::normalize_period( $period_days );
		$limit     = max( 1, min( 100, $per_page ) );
		$page      = max( 1, $paged );
		$today     = self::resolve_today_ymd( $today_ymd );
		$start_ymd = self::shift_ymd( $today, -( $period - 1 ) );

		$args = array(
			'post_type'              => 'post',
			'post_status'            => 'publish',
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'posts_per_page'         => $limit,
			'paged'                  => $page,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'ignore_sticky_posts'    => true,
			'date_query'             => array(
				array(
					'after'     => $start_ymd . ' 00:00:00',
					'inclusive' => true,
				),
			),
		);

		if ( $user_id > 0 ) {
			$args['author'] = $user_id;
		} elseif ( ! empty( $author_ids ) ) {
			$clean_authors = self::sanitize_id_list( $author_ids );
			if ( ! empty( $clean_authors ) ) {
				$args['author__in'] = $clean_authors;
			}
		}

		$query = new WP_Query( $args );
		$items = array();

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$post_id     = (int) $post->ID;
			$author_id   = (int) $post->post_author;
			$author_user = get_userdata( $author_id );
			$author_name = $author_user instanceof WP_User ? (string) $author_user->display_name : '—';
			$permalink   = get_permalink( $post_id );
			$edit_link   = current_user_can( 'edit_post', $post_id ) ? get_edit_post_link( $post_id, 'raw' ) : '';

			$items[] = array(
				'id'          => $post_id,
				'title'       => '' !== trim( (string) $post->post_title ) ? (string) $post->post_title : '(без заголовка)',
				'date'        => (string) $post->post_date,
				'author_id'   => $author_id,
				'author_name' => $author_name,
				'permalink'   => is_string( $permalink ) ? $permalink : '',
				'edit_link'   => is_string( $edit_link ) ? $edit_link : '',
				'word_count'  => self::count_words( (string) $post->post_content ),
			);
		}

		return array(
			'posts'     => $items,
			'total'     => (int) $query->found_posts,
			'max_pages' => max( 1, (int) $query->max_num_pages ),
		);
	}

	/**
	 * Formats active seconds into compact Russian human-readable duration.
	 *
	 * @param int $seconds Duration in seconds.
	 */
	public static function format_duration( int $seconds ): string {
		if ( $seconds <= 0 ) {
			return '—';
		}
		if ( $seconds < 60 ) {
			return '< 1 мин';
		}
		$total_minutes = (int) round( $seconds / 60 );
		$hours         = intdiv( $total_minutes, 60 );
		$minutes       = $total_minutes % 60;

		if ( $hours <= 0 ) {
			return sprintf( '%d мин', $minutes );
		}
		if ( 0 === $minutes ) {
			return sprintf( '%d ч', $hours );
		}
		return sprintf( '%d ч %d мин', $hours, $minutes );
	}

	/**
	 * Normalizes a requested period against the allowed list (default 30 days).
	 *
	 * @param int $days Requested days.
	 */
	public static function normalize_period( int $days ): int {
		return in_array( $days, self::ALLOWED_PERIODS, true ) ? $days : 30;
	}

	/**
	 * Counts Cyrillic/Latin words in post content while preserving prose inside wrapper shortcodes.
	 *
	 * @param string $content Post content.
	 */
	public static function count_words( string $content ): int {
		if ( '' === trim( $content ) ) {
			return 0;
		}
		$text     = $content;
		$patterns = array(
			'@<(script|style)\b[^>]*?>.*?</\1>@si',
			'/<!--.*?-->/s',
			'/\[\/?[a-zA-Z0-9_-]+(?:\s[^\[\]\r\n]*)?\]/u',
			'/<[^>]+>/',
		);
		foreach ( $patterns as $pattern ) {
			$next = preg_replace( $pattern, ' ', $text );
			$text = is_string( $next ) ? $next : $text;
		}
		$decoded = html_entity_decode( wp_strip_all_tags( $text, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$matches = preg_match_all( '/[\p{L}\p{N}]+(?:[-\'\x{2019}][\p{L}\p{N}]+)*/u', $decoded );
		return is_int( $matches ) ? $matches : 0;
	}

	/**
	 * Prunes daily records older than the retention window.
	 *
	 * @param array<string, int> $days      Daily map.
	 * @param string             $today_ymd Current site date `YYYY-MM-DD`.
	 * @return array<string, int>
	 */
	public static function prune_days( array $days, string $today_ymd ): array {
		$cutoff = self::shift_ymd( $today_ymd, -( self::RETENTION_DAYS - 1 ) );
		$pruned = array();
		foreach ( $days as $date => $seconds ) {
			if ( self::is_valid_ymd( $date ) && $date >= $cutoff && $seconds > 0 ) {
				$pruned[ $date ] = min( $seconds, self::MAX_DAILY_SECONDS );
			}
		}
		ksort( $pruned );
		return $pruned;
	}

	/**
	 * Shifts a `YYYY-MM-DD` date string by a signed number of days.
	 *
	 * @param string $ymd        Base date.
	 * @param int    $delta_days Signed offset in days.
	 */
	public static function shift_ymd( string $ymd, int $delta_days ): string {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) );
		if ( ! $date instanceof DateTimeImmutable ) {
			return $ymd;
		}
		$sign = $delta_days >= 0 ? '+' : '-';
		return $date->modify( $sign . abs( $delta_days ) . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Validates `YYYY-MM-DD` date format.
	 *
	 * @param string $ymd Candidate string.
	 */
	private static function is_valid_ymd( string $ymd ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd );
	}

	/**
	 * Resolves a validated YYYY-MM-DD date string in site timezone.
	 *
	 * @param string|null $today_ymd Optional date override.
	 * @param int|null    $timestamp Optional Unix timestamp.
	 */
	private static function resolve_today_ymd( ?string $today_ymd, ?int $timestamp = null ): string {
		if ( null !== $today_ymd && self::is_valid_ymd( $today_ymd ) ) {
			return $today_ymd;
		}
		$formatted = wp_date( 'Y-m-d', $timestamp );
		return is_string( $formatted ) && self::is_valid_ymd( $formatted ) ? $formatted : gmdate( 'Y-m-d', $timestamp ?? time() );
	}

	/**
	 * Returns stored active seconds for today.
	 *
	 * @param int         $user_id   User ID.
	 * @param string|null $today_ymd Optional date override.
	 */
	private static function today_seconds( int $user_id, ?string $today_ymd ): int {
		$today = self::resolve_today_ymd( $today_ymd );
		$days  = self::get_days( $user_id );
		return $days[ $today ] ?? 0;
	}

	/**
	 * Normalizes cached integer count maps for PHPStan strict typing.
	 *
	 * @param array<mixed, mixed> $cached    Cached array.
	 * @param array<int, int>     $clean_ids Expected user IDs.
	 * @return array<int, int>
	 */
	private static function normalize_count_map( array $cached, array $clean_ids ): array {
		$result = array();
		foreach ( $clean_ids as $id ) {
			$result[ $id ] = isset( $cached[ $id ] ) && is_numeric( $cached[ $id ] ) ? (int) $cached[ $id ] : 0;
		}
		return $result;
	}
}
