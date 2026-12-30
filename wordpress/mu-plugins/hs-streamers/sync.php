<?php
/**
 * Bounded background refresh. Never fetch while rendering a page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Cron refreshes the directory and live observation, then rotates over deck histories. */
final class HS_Streamers_Sync {
	public const HOOK            = 'hs_streamers_sync';
	private const PATH           = '/v1/hsguru/streamers';
	private const BATCH_SIZE     = 12;
	private const DIR_MAX_OFFSET = 2000;
	private const NEWEST_CODES   = 200;
	private const OLDER_CODES    = 200;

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
	 * Publish only complete, consistent catalogue pages while skipping malformed individual rows.
	 *
	 * @param int $previous Last good timestamp.
	 * @return array<mixed>
	 */
	private static function directory( int $previous ): array {
		$players  = array();
		$expected = null;
		$seen     = 0;
		$fetched  = time();
		for ( $offset = 0; $offset < self::DIR_MAX_OFFSET; $offset += 100 ) {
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
				++$seen;
				$player = is_array( $row ) ? HS_Streamers_Data::player( $row ) : array();
				if ( $player ) {
					$players[ $player['slug'] ] = $player;
				}
			}
			if ( $seen >= min( $expected, self::DIR_MAX_OFFSET ) ) {
				return $players ? compact( 'players', 'fetched' ) : array();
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
			if ( '' !== $login ) {
				$channels[ $login ] = array(
					'title'      => HS_Streamers_Data::text( $row['title'] ?? '', 140 ),
					'name'       => HS_Streamers_Data::text( $row['display_name'] ?? $login ),
					'viewers'    => HS_Archetypes_Data::count( $row['viewers'] ?? null ),
					'mode'       => HS_Streamers_Data::text( $row['mode'] ?? '' ),
					'started_at' => HS_Archetypes_Data::time( $row['started_at'] ?? null ),
				);
			}
		}
		return update_option( 'hs_streamers_live', compact( 'channels', 'observed' ), false );
	}

	/**
	 * Keep the newest deck and best rank per class and format within the 30-day window.
	 *
	 * @param list<array<string,mixed>> $decks   Deck history sorted newest first.
	 * @param int                       $fetched Snapshot time.
	 * @return array<string,array<string,mixed>>
	 */
	private static function facets( array $decks, int $fetched ): array {
		$groups = array();
		$cutoff = $fetched - 30 * DAY_IN_SECONDS;
		foreach ( $decks as $deck ) {
			if ( $deck['played'] < $cutoff ) {
				continue;
			}
			$key = $deck['format'] . ':' . $deck['class'];
			if ( ! isset( $groups[ $key ] ) || $deck['played'] > (int) ( $groups[ $key ]['played'] ?? 0 ) ) {
				$best           = $groups[ $key ]['peak'] ?? null;
				$groups[ $key ] = array_intersect_key( $deck, array_flip( array( 'format', 'class', 'name', 'label', 'peak', 'played' ) ) );
				if ( $best && ( ! $groups[ $key ]['peak'] || $best < $groups[ $key ]['peak'] ) ) {
					$groups[ $key ]['peak'] = $best;
				}
			} elseif ( $deck['peak'] && $deck['peak'] < ( $groups[ $key ]['peak'] ?? PHP_INT_MAX ) ) {
				$groups[ $key ]['peak'] = $deck['peak'];
			}
		}
		return $groups;
	}

	/**
	 * Most recent played timestamp stored inside one streamer's facets.
	 *
	 * @param array<mixed> $entry Streamer facet map.
	 */
	private static function facet_latest( array $entry ): int {
		$latest = 0;
		foreach ( $entry as $row ) {
			if ( is_array( $row ) ) {
				$latest = max( $latest, (int) ( $row['played'] ?? 0 ) );
			}
		}
		return $latest;
	}

	/**
	 * Build prioritized history sync queue: missing histories, then stale ones, then stable sorted rotation.
	 *
	 * @param array<string,array<string,mixed>> $active_map    Active directory keyed by slug.
	 * @param array<string,mixed>               $facets        Stored facets keyed by slug.
	 * @param int                               $cursor        Round-robin cursor over sorted slugs.
	 * @param int                               $index_fetched Directory snapshot timestamp.
	 * @return list<array{slug:string,rotated:bool}>
	 */
	private static function select_batch( array $active_map, array $facets, int $cursor, int $index_fetched ): array {
		$slugs = array_keys( $active_map );
		sort( $slugs, SORT_STRING );
		$count = count( $slugs );
		if ( 0 === $count ) {
			return array();
		}
		$missing = array();
		$stale   = array();
		$cutoff  = ( $index_fetched > 0 ? $index_fetched : time() ) - 30 * DAY_IN_SECONDS;
		foreach ( $slugs as $slug ) {
			if ( ! array_key_exists( $slug, $facets ) ) {
				$missing[] = $slug;
			} elseif ( is_array( $facets[ $slug ] ) ) {
				$played = (int) ( $active_map[ $slug ]['last_played'] ?? 0 );
				if ( $played >= $cutoff && $played > self::facet_latest( $facets[ $slug ] ) ) {
					$stale[] = $slug;
				}
			}
		}
		$queue  = array();
		$queued = 0;
		$seen   = array();
		foreach ( array( $missing, $stale ) as $bucket ) {
			$len = count( $bucket );
			if ( 0 === $len ) {
				continue;
			}
			$start = $cursor % $len;
			for ( $i = 0; $i < $len && $queued < self::BATCH_SIZE; ++$i ) {
				$slug = $bucket[ ( $start + $i ) % $len ];
				if ( ! isset( $seen[ $slug ] ) ) {
					$seen[ $slug ] = true;
					$queue[]       = array(
						'slug'    => $slug,
						'rotated' => false,
					);
					++$queued;
				}
			}
		}
		for ( $i = 0; $i < $count && $queued < self::BATCH_SIZE; ++$i ) {
			$slug = $slugs[ ( $cursor + $i ) % $count ];
			if ( ! isset( $seen[ $slug ] ) ) {
				$seen[ $slug ] = true;
				$queue[]       = array(
					'slug'    => $slug,
					'rotated' => true,
				);
				++$queued;
			}
		}
		return $queue;
	}

	/**
	 * Name decks after the archetype of their code (hs-morph). The newest codes are asked about every time and
	 * the older ones by turns, another portion each day; until its turn comes a deck keeps the name found
	 * earlier. With hs-morph switched off or gone nothing is carried over and the provider's names return.
	 *
	 * @param list<array<string,mixed>> $decks Deck history sorted newest first.
	 * @param array<mixed>              $old   Decks stored by the previous pass.
	 * @param int                       $turn  Which portion of the older codes to ask about.
	 * @return list<array<string,mixed>>
	 */
	public static function name_by_code( array $decks, array $old, int $turn ): array {
		$codes    = array_values( array_unique( array_column( $decks, 'code' ) ) );
		$portions = array_chunk( array_slice( $codes, self::NEWEST_CODES ), self::OLDER_CODES );
		$asked    = array_merge( array_slice( $codes, 0, self::NEWEST_CODES ), $portions ? $portions[ $turn % count( $portions ) ] : array() );
		$names    = (array) apply_filters( 'hs_morph_deck_names', array(), $asked );
		$carry    = class_exists( 'HS_Morph_Client' ) && ! HS_Morph_Client::disabled();
		foreach ( $carry ? $old : array() as $deck ) {
			// Null is an answer too: the service gives this code no name any more.
			if ( isset( $deck['label'] ) && ! array_key_exists( $deck['code'], $names ) ) {
				$names[ $deck['code'] ] = $deck;
			}
		}
		foreach ( $decks as $index => $deck ) {
			$known = $names[ $deck['code'] ] ?? null;
			if ( is_array( $known ) && in_array( $known['class'], array( '', $deck['class'] ), true ) ) {
				$decks[ $index ]['name']  = $known['name'];
				$decks[ $index ]['label'] = $known['label'];
			}
		}
		return $decks;
	}

	/**
	 * Store the latest deck history separately from the directory.
	 *
	 * @param array<string,mixed> $player   Channel.
	 * @param array<mixed>        $facets   Compact directory filters.
	 * @param int                 $deadline Stop before another slow transport.
	 * @return array{saved:bool,aborted:bool}
	 */
	private static function history( array $player, array &$facets, int $deadline ): array {
		$slug     = $player['slug'];
		$key      = 'hs_streamers_decks_' . $slug;
		$old      = get_option( $key, array() );
		$decks    = array();
		$total    = null;
		$complete = false;
		$fetched  = time();
		for ( $offset = 0; $offset <= 5000; $offset += 200 ) {
			if ( time() >= $deadline ) {
				return array(
					'saved'   => false,
					'aborted' => true,
				);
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
			if ( ! $fetched || $fetched < ( $old['fetched'] ?? 0 ) || ! $count || $count !== $total || HS_Streamers_Data::login( $data['streamer']['slug'] ?? '' ) !== $slug ) {
				return array(
					'saved'   => false,
					'aborted' => false,
				);
			}
			if ( count( $data['data'] ) !== min( 200, $count - $offset ) ) {
				return array(
					'saved'   => false,
					'aborted' => false,
				);
			}
			$decks = array_merge( $decks, HS_Streamers_Data::decks( $data['data'] ) );
			if ( $offset + 200 >= $total ) {
				$complete = true;
				break;
			}
		}
		if ( ! $decks ) {
			return array(
				'saved'   => false,
				'aborted' => false,
			);
		}
		usort( $decks, static fn( array $a, array $b ): int => (int) $b['played'] <=> (int) $a['played'] );
		$decks           = self::name_by_code( $decks, (array) ( $old['decks'] ?? array() ), intdiv( time(), DAY_IN_SECONDS ) );
		$facets[ $slug ] = self::facets( $decks, $fetched );
		$profile         = array_diff_key( $player, array( 'decks' => true ) );
		$saved           = update_option( $key, compact( 'decks', 'fetched', 'total', 'complete', 'profile' ), false );
		return array(
			'saved'   => $saved,
			'aborted' => false,
		);
	}

	/**
	 * Refresh the prioritized batch of histories within the cron deadline.
	 *
	 * @param array<string,array<string,mixed>> $active_map    Active channels keyed by slug.
	 * @param array<mixed>                      $facets        Mutable facets map.
	 * @param int                               $cursor        Current rotation cursor.
	 * @param int                               $index_fetched Directory snapshot timestamp.
	 * @param int                               $budget        Maximum seconds before aborting the batch.
	 * @return array{updated:list<string>,advance:int}
	 */
	private static function sync_histories( array $active_map, array &$facets, int $cursor, int $index_fetched, int $budget = 15 ): array {
		$updated  = array();
		$advance  = 0;
		$deadline = time() + $budget;
		foreach ( self::select_batch( $active_map, $facets, $cursor, $index_fetched ) as $item ) {
			if ( time() >= $deadline ) {
				break;
			}
			$result = self::history( $active_map[ $item['slug'] ], $facets, $deadline );
			if ( $result['aborted'] ) {
				if ( 0 === $advance && empty( $updated ) ) {
					++$advance;
				}
				break;
			}
			if ( $result['saved'] ) {
				$updated[] = $item['slug'];
			}
			if ( $item['rotated'] || ! $result['saved'] ) {
				++$advance;
			}
		}
		return compact( 'updated', 'advance' );
	}

	/** Refresh a bounded group; stop after a slow transport. */
	public static function run(): void {
		if ( HS_Streamers_Page::disabled() || ! class_exists( 'Manacost_Koloda_API' ) || get_transient( 'hs_streamers_lock' ) ) {
			return;
		}
		set_transient( 'hs_streamers_lock', 1, 300 );
		try {
			$old           = HS_Streamers_Data::stored();
			$index         = self::directory( (int) ( $old['fetched'] ?? 0 ) );
			$changed       = $index && update_option( 'hs_streamers_index', $index, false );
			$live          = self::broadcasts();
			$fresh         = HS_Streamers_Fresh::sync();
			$active_map    = $index ? $index['players'] : ( $old['players'] ?? array() );
			$index_fetched = (int) ( $index ? $index['fetched'] : ( $old['fetched'] ?? 0 ) );
			$cursor        = (int) get_option( 'hs_streamers_cursor', 0 );
			$stored_facets = get_option( 'hs_streamers_facets', array() );
			$facets        = is_array( $stored_facets ) ? array_intersect_key( $stored_facets, $active_map ) : array();
			$batch_result  = self::sync_histories( $active_map, $facets, $cursor, $index_fetched );
			$updated       = $batch_result['updated'];
			if ( $active_map ) {
				if ( $facets !== $stored_facets ) {
					update_option( 'hs_streamers_facets', $facets, false );
				}
				if ( $batch_result['advance'] > 0 ) {
					update_option( 'hs_streamers_cursor', ( $cursor + $batch_result['advance'] ) % count( $active_map ), false );
				}
			}
			if ( $changed || $live || $updated || $fresh ) {
				$logins = HS_Streamers_Data::logins_map( $active_map );
				$fresh  = array_map( static fn( string $login ): string => $logins[ $login ] ?? $login, $fresh );
				HS_Streamers_Page::purge( array_unique( array_merge( $changed || $live ? array_keys( ( $old['players'] ?? array() ) + $active_map ) : $updated, $fresh ) ) );
			}
			do_action(
				'hs_streamers_sync_result',
				array(
					'catalogue'    => (bool) $index,
					'live_updated' => $live,
					'histories'    => count( $updated ),
					'fresh'        => count( $fresh ),
				)
			);
		} finally {
			delete_transient( 'hs_streamers_lock' );
		}
	}
}
