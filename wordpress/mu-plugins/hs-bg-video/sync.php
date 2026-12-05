<?php
/**
 * Battlegrounds videos: background reading of the channel feed.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron job: reads the channel feed every half hour, keeps Battlegrounds videos and copies
 * their covers. Page views only read the stored list; they never call YouTube.
 */
final class HS_BG_Video_Sync {

	public const HOOK     = 'hs_bg_video_sync';
	public const OPTION   = 'hs_bg_video_feed';
	public const SCHEDULE = 'hs_bg_video_half_hour';

	public const MAX_VIDEOS = 200;

	private const TIMEOUT   = 8;
	private const MAX_BYTES = 1048576;
	private const THUMBS    = 3;
	private const BUDGET    = 40;
	private const LOCK_TTL  = 300;
	private const LOCK      = 'hs_bg_video_sync_lock';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 30 minutes: a new video appears within half an hour.
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * Half-hour interval.
	 *
	 * @param mixed $schedules Registered schedules.
	 * @return mixed
	 */
	public static function schedules( $schedules ) {
		if ( is_array( $schedules ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 30 * MINUTE_IN_SECONDS,
				'display'  => 'Every 30 minutes (Battlegrounds videos)',
			);
		}
		return $schedules;
	}

	/** Book the recurring job; switched off together with the page. */
	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( HS_BG_Video_Page::disabled() ) {
			if ( false !== $next ) {
				wp_clear_scheduled_hook( self::HOOK );
			}
			return;
		}
		if ( false === $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	/** Cron entry point. */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Stored videos, newest first.
	 *
	 * @return array{videos: list<array<string, mixed>>, updated: int, checked: int, error: string}
	 */
	public static function feed(): array {
		$feed = get_option( self::OPTION );
		$feed = is_array( $feed ) ? $feed : array();
		return array(
			'videos'  => array_values( array_filter( array_map( array( HS_BG_Video_Feed::class, 'normalize' ), is_array( $feed['videos'] ?? null ) ? $feed['videos'] : array() ) ) ),
			'updated' => (int) ( $feed['updated'] ?? 0 ),
			'checked' => (int) ( $feed['checked'] ?? 0 ),
			'error'   => (string) ( $feed['error'] ?? '' ),
		);
	}

	/**
	 * One bounded pass: read the feed, merge it, copy missing covers, drop cached pages on change.
	 *
	 * @return array{added: int, removed: int, thumbs: int, error: string, skipped: string}
	 */
	public static function run(): array {
		$stats = array(
			'added'   => 0,
			'removed' => 0,
			'thumbs'  => 0,
			'error'   => '',
			'skipped' => '',
		);
		if ( HS_BG_Video_Page::disabled() ) {
			$stats['skipped'] = 'disabled';
			return $stats;
		}
		if ( ! self::lock() ) {
			$stats['skipped'] = 'locked';
			return $stats;
		}
		try {
			$started         = time();
			$feed            = self::feed();
			$previous        = $feed['checked'];
			$feed['checked'] = $started;
			$fresh           = self::fetch();
			if ( is_string( $fresh ) ) {
				// Keep the stored list: a failed reading never empties the page.
				$feed['error']  = $fresh;
				$stats['error'] = $fresh;
				self::save( $feed );
				// The «Новое» mark still expires on time; that needs no reading.
				if ( self::marked( $feed['videos'], $previous ) !== self::marked( $feed['videos'], $started ) ) {
					HS_BG_Video_Page::purge();
				}
			} else {
				$merged = HS_BG_Video_Feed::merge( $feed['videos'], $fresh );
				$kept   = array_slice( $merged['videos'], 0, self::MAX_VIDEOS );
				self::forget( $feed['videos'], $kept );
				$feed['videos']   = $kept;
				$feed['error']    = '';
				$stats['added']   = $merged['added'];
				$stats['removed'] = $merged['removed'];
				if ( $merged['changed'] ) {
					$feed['updated'] = $started;
				}
				self::save( $feed );
				$stats['thumbs'] = self::covers( $feed, $started );
				// The «Новое» mark is part of the cached page: purge when a video outgrows it.
				$aged = self::marked( $kept, $previous ) !== self::marked( $kept, $started );
				if ( $merged['changed'] || $stats['thumbs'] > 0 || $aged ) {
					HS_BG_Video_Page::purge();
				}
			}
		} finally {
			self::unlock();
		}
		do_action( 'hs_bg_video_sync_result', $stats );
		return $stats;
	}

	/**
	 * Read the channel feed.
	 *
	 * @return list<array{id: string, title: string, description: string, published: int, views: int}>|string Videos, or a short error code.
	 */
	private static function fetch() {
		$response = wp_safe_remote_get(
			HS_BG_Video_Feed::FEED_URL,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 2,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'Mozilla/5.0 (compatible; hs-manacost-video-feed/1.0)',
				'headers'             => array( 'Accept' => 'application/atom+xml, application/xml;q=0.9' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'http_error';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return 'http_' . $code;
		}
		$videos = HS_BG_Video_Feed::parse( (string) wp_remote_retrieve_body( $response ) );
		if ( null === $videos ) {
			return 'malformed';
		}
		// An empty reading is a provider glitch, not a channel without videos.
		return array() === $videos ? 'empty' : $videos;
	}

	/**
	 * Ids of videos that carry the «Новое» mark at a moment.
	 *
	 * @param list<array<string, mixed>> $videos Videos.
	 * @param int                        $time   Moment.
	 * @return list<string>
	 */
	private static function marked( array $videos, int $time ): array {
		$ids = array();
		foreach ( $videos as $video ) {
			if ( $time - (int) $video['published'] < HS_BG_Video_Render::FRESH ) {
				$ids[] = (string) $video['id'];
			}
		}
		return $ids;
	}

	/**
	 * Delete the local covers of videos that left the list.
	 *
	 * @param list<array<string, mixed>> $before Videos before the reading.
	 * @param list<array<string, mixed>> $after  Videos kept.
	 */
	private static function forget( array $before, array $after ): void {
		$kept = array_flip( array_column( $after, 'id' ) );
		foreach ( $before as $video ) {
			if ( ! isset( $kept[ $video['id'] ] ) && is_array( $video['thumb'] ?? null ) && array() !== $video['thumb'] ) {
				HS_BG_Video_Thumbs::remove( $video['thumb'] );
			}
		}
	}

	/**
	 * Copy covers that are missing, and take one more look a day after publication, when
	 * YouTube has finished processing and a custom cover has replaced the automatic frame.
	 * A failed copy is retried after 30 minutes, then twice as long each time, at most a day.
	 *
	 * @param array{videos: list<array<string, mixed>>, updated: int, checked: int, error: string} $feed    Feed, saved after each cover.
	 * @param int                                                                                  $started Pass start time.
	 * @return int Covers stored.
	 */
	private static function covers( array &$feed, int $started ): int {
		$stored = 0;
		$tries  = 0;
		foreach ( $feed['videos'] as $index => $video ) {
			if ( $tries >= self::THUMBS || time() - $started > self::BUDGET ) {
				break;
			}
			$thumb   = is_array( $video['thumb'] ?? null ) ? $video['thumb'] : array();
			$first   = array() === $thumb && $started >= (int) ( $video['thumb_retry'] ?? 0 );
			$refresh = array() !== $thumb && (int) ( $thumb['at'] ?? 0 ) < (int) $video['published'] + DAY_IN_SECONDS && $started >= (int) $video['published'] + DAY_IN_SECONDS;
			if ( ! $first && ! $refresh ) {
				continue;
			}
			++$tries;
			$result = HS_BG_Video_Thumbs::store( (string) $video['id'], $thumb );
			if ( null === $result ) {
				if ( $refresh ) {
					// Keep the cover we have; do not ask again.
					$feed['videos'][ $index ]['thumb']['at'] = $started;
				} else {
					$attempts                                   = (int) ( $video['thumb_attempts'] ?? 0 ) + 1;
					$feed['videos'][ $index ]['thumb_attempts'] = $attempts;
					$feed['videos'][ $index ]['thumb_retry']    = $started + min( DAY_IN_SECONDS, 30 * MINUTE_IN_SECONDS * 2 ** min( $attempts - 1, 6 ) );
				}
			} else {
				if ( ( $thumb['name'] ?? '' ) !== $result['name'] ) {
					++$stored;
				}
				$feed['videos'][ $index ]['thumb']          = $result;
				$feed['videos'][ $index ]['thumb_attempts'] = 0;
				$feed['videos'][ $index ]['thumb_retry']    = 0;
			}
			self::save( $feed );
		}
		return $stored;
	}

	/**
	 * Store the feed outside autoload.
	 *
	 * @param array{videos: list<array<string, mixed>>, updated: int, checked: int, error: string} $feed Feed.
	 */
	private static function save( array $feed ): void {
		update_option( self::OPTION, $feed, false );
	}

	/** Take the run lock; an abandoned lock expires. Redis makes it atomic on production. */
	private static function lock(): bool {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( self::LOCK, 1, 'hs_bg_video', self::LOCK_TTL );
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
			wp_cache_delete( self::LOCK, 'hs_bg_video' );
			return;
		}
		delete_transient( self::LOCK );
	}
}
