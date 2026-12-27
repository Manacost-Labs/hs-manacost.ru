<?php
/**
 * Bounded background refresh. Never fetch while rendering a page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Cron refreshes the directory and live observation, then rotates over deck histories. */
final class HS_Streamers_Sync {
	public const HOOK  = 'hs_streamers_sync';
	private const PATH = '/v1/hsguru/streamers';

	/** Register cron callbacks. */
	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'interval' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Register the refresh interval.
	 *
	 * @param array<mixed> $schedules Cron intervals.
	 * @return array<mixed>
	 */
	public static function interval( array $schedules ): array {
		$schedules['hs_streamers_15m'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Стримеры (15 минут)',
		);
		return $schedules;
	}

	/** Schedule once. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) && ! HS_Streamers_Page::disabled() ) {
			wp_schedule_event( time() + 60, 'hs_streamers_15m', self::HOOK );
		}
	}

	/**
	 * Accept successful responses with a data envelope.
	 *
	 * @param string              $path Allowlisted API path.
	 * @param array<string,mixed> $query Public filters.
	 * @return array<mixed>
	 */
	private static function read( string $path, array $query ): array {
		$response = Manacost_Koloda_API::get( $path, $query );
		if ( is_wp_error( $response ) || ! empty( $response['stale'] ) ) {
			return array();
		}
		$data = $response['data'];
		return is_array( $data['data'] ?? null ) && is_array( $data['meta'] ?? null ) ? $data : array();
	}

	/**
	 * Publish only complete, consistent catalogue pages.
	 *
	 * @param int $previous Last good timestamp.
	 * @return array<mixed>
	 */
	private static function directory( int $previous ): array {
		$players  = array();
		$expected = null;
		$fetched  = time();
		for ( $offset = 0; $offset < 1000; $offset += 100 ) {
			$data       = self::read(
				self::PATH,
				array(
					'days'   => 30,
					'limit'  => 100,
					'offset' => $offset,
					'decks'  => 10,
					'sort'   => 'active',
				)
			);
			$count      = HS_Archetypes_Data::count( $data['meta']['count'] ?? null );
			$expected ??= $count;
			$fetched    = min( $fetched, HS_Archetypes_Data::time( $data['meta']['fetched_at'] ?? null ) );
			if ( ! $count || $count !== $expected || ! $fetched || $fetched < $previous || count( $data['data'] ) !== min( 100, $count - $offset ) ) {
				return array();
			}
			foreach ( $data['data'] as $row ) {
				$player = is_array( $row ) ? HS_Streamers_Data::player( $row ) : array();
				if ( ! $player ) {
					return array();
				}
				$players[ $player['slug'] ] = $player;
			}
			if ( count( $players ) === $expected ) {
				return compact( 'players', 'fetched' );
			}
		}
		return array();
	}

	/** Ignore archived broadcasts even when a provider cache responds with HTTP 200. */
	private static function broadcasts(): bool {
		$data     = self::read( '/v1/hsguru/streaming-now', array( 'limit' => 60 ) );
		$observed = HS_Archetypes_Data::time( $data['meta']['observed_at'] ?? null );
		$old      = get_option( 'hs_streamers_live', array() );
		if ( $observed <= time() - HS_Streamers_Data::LIVE_TTL || $observed > time() + 60 || $observed <= ( $old['observed'] ?? 0 ) || ! empty( $data['meta']['stale'] ) ) {
			return false;
		}
		$channels = array();
		foreach ( $data['data'] as $row ) {
			$login = HS_Streamers_Data::login( $row['login'] ?? '' );
			if ( $login ) {
				$channels[ $login ] = array(
					'title'   => HS_Streamers_Data::text( $row['title'] ?? '', 140 ),
					'name'    => HS_Streamers_Data::text( $row['display_name'] ?? $login ),
					'viewers' => HS_Archetypes_Data::count( $row['viewers'] ?? null ),
					'mode'    => HS_Streamers_Data::text( $row['mode'] ?? '' ),
				);
			}
		}
		return update_option( 'hs_streamers_live', compact( 'channels', 'observed' ), false );
	}

	/**
	 * Select the best current rank for an exact name match.
	 *
	 * @param string $name Exact nickname only.
	 */
	private static function ladder( string $name ): string {
		$result = self::read(
			'/v1/leaderboards/players',
			array(
				'q'     => rawurlencode( $name ),
				'limit' => 10,
			)
		);
		$places = array();
		foreach ( $result['data'] ?? array() as $row ) {
			if ( 0 !== strcasecmp( HS_Streamers_Data::text( $row['name'] ?? '' ), $name ) || ! is_array( $row['current'] ?? null ) ) {
				continue;
			}
			foreach ( $row['current'] as $place ) {
				$rank = HS_Archetypes_Data::count( $place['rank'] ?? null );
				$mode = HS_Streamers_Data::text( $place['mode'] ?? '' );
				if ( $rank && isset( HS_Streamers_Data::FORMATS[ $mode ] ) ) {
					$places[ $rank ] = '#' . $rank . ' ' . HS_Streamers_Data::FORMATS[ $mode ] . ' ' . HS_Streamers_Data::text( $row['region'] ?? '' );
				}
			}
		}
		ksort( $places );
		return (string) reset( $places );
	}

	/**
	 * Keep one recent example and best rank per class and format without reading every history on the directory.
	 *
	 * @param array<mixed> $decks Deck history.
	 * @param int          $fetched Snapshot time.
	 * @return array<mixed>
	 */
	private static function facets( array $decks, int $fetched ): array {
		$groups = array();
		foreach ( $decks as $deck ) {
			if ( $deck['played'] < $fetched - 30 * DAY_IN_SECONDS ) {
				continue;
			}
			$key              = $deck['format'] . ':' . $deck['class'];
			$groups[ $key ] ??= array_intersect_key( $deck, array_flip( array( 'format', 'class', 'name', 'peak', 'played' ) ) );
			if ( $deck['peak'] && $deck['peak'] < ( $groups[ $key ]['peak'] ?? PHP_INT_MAX ) ) {
				$groups[ $key ]['peak'] = $deck['peak'];
			}
		}
		return $groups;
	}

	/**
	 * Store the latest deck history separately from the directory.
	 *
	 * @param array<string,mixed> $player Channel.
	 * @param array<mixed>        $facets Compact directory filters.
	 * @param int                 $deadline Stop before another slow transport.
	 */
	private static function history( array $player, array &$facets, int $deadline ): bool {
		$slug    = $player['slug'];
		$key     = 'hs_streamers_decks_' . $slug;
		$old     = get_option( $key, array() );
		$decks   = array();
		$total   = null;
		$fetched = time();
		for ( $offset = 0; $offset <= 5000; $offset += 200 ) {
			if ( time() >= $deadline ) {
				return false;
			}
			$data    = self::read(
				self::PATH . '/' . $slug . '/decks',
				array(
					'limit'  => 200,
					'offset' => $offset,
				)
			);
			$count   = HS_Archetypes_Data::count( $data['meta']['count'] ?? null );
			$total ??= $count;
			$fetched = min( $fetched, HS_Archetypes_Data::time( $data['meta']['fetched_at'] ?? null ) );
			if ( ! $fetched || $fetched < ( $old['fetched'] ?? 0 ) || ! $count || $count !== $total || ( $data['streamer']['slug'] ?? '' ) !== $slug ) {
				return false;
			}
			if ( count( $data['data'] ) !== min( 200, $count - $offset ) ) {
				return false;
			}
			$decks = array_merge( $decks, HS_Streamers_Data::decks( $data['data'] ) );
			if ( $offset + 200 >= $total ) {
				break;
			}
		}
		if ( ! $decks ) {
			return false;
		}
		$facets[ $slug ] = self::facets( $decks, $fetched );
		$ladder          = self::ladder( $player['name'] );
		return update_option( $key, compact( 'decks', 'fetched', 'ladder' ), false );
	}

	/** Refresh a bounded group; stop after a slow transport. */
	public static function run(): void {
		if ( HS_Streamers_Page::disabled() || ! class_exists( 'Manacost_Koloda_API' ) || get_transient( 'hs_streamers_lock' ) ) {
			return;
		}
		set_transient( 'hs_streamers_lock', 1, 300 );
		try {
			$old      = HS_Streamers_Data::index();
			$index    = self::directory( $old['fetched'] ?? 0 );
			$changed  = $index && update_option( 'hs_streamers_index', $index, false );
			$live     = self::broadcasts();
			$players  = array_values( $index['players'] ?? array() );
			$cursor   = (int) get_option( 'hs_streamers_cursor', 0 );
			$updated  = array();
			$deadline = time() + 15;
			$facets   = array_intersect_key( (array) get_option( 'hs_streamers_facets', array() ), $index['players'] ?? array() );
			$batch    = min( 4, count( $players ) );
			for ( $i = 0; $i < $batch; ++$i ) {
				if ( time() >= $deadline ) {
					break;
				}
				$player = $players[ $cursor % count( $players ) ];
				if ( self::history( $player, $facets, $deadline ) ) {
					$updated[] = $player['slug'];
				}
				++$cursor;
			}
			if ( $players ) {
				update_option( 'hs_streamers_facets', $facets, false );
				update_option( 'hs_streamers_cursor', $cursor % count( $players ), false );
			}
			if ( $changed || $live || $updated ) {
				HS_Streamers_Page::purge( $changed || $live ? array_unique( array_merge( array_keys( $old['players'] ?? array() ), array_keys( $index['players'] ?? array() ) ) ) : $updated );
			}
			do_action(
				'hs_streamers_sync_result',
				array(
					'catalogue'    => (bool) $index,
					'live_updated' => $live,
					'histories'    => count( $updated ),
				)
			);
		} finally {
			delete_transient( 'hs_streamers_lock' );
		}
	}
}
