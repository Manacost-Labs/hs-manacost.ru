<?php
/**
 * Daily ladder snapshots, checked hourly. Only interactive queries use Ajax.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** All network access is confined to the scheduled import and the read-only Ajax callback. */
final class HS_Leaderboards_Sync {
	public const HOOK  = 'hs_leaderboards_sync';
	private const API  = '/v1/leaderboards';
	private const LOCK = 'hs_leaderboards_busy';
	/** Largest page of the source and the seconds one import may spend on nicknames. */
	private const SCAN_PAGE = 100;
	private const SCAN_TIME = 60;

	/** Register both guest and authenticated readers. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'wp_ajax_hs_leaderboards', array( self::class, 'read' ) );
		add_action( 'wp_ajax_nopriv_hs_leaderboards', array( self::class, 'read' ) );
	}

	/** Schedule the first import without delaying the reader. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) && ! HS_Leaderboards_Page::disabled() ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * Shared client owns negative cache, timeouts and provider backoff.
	 *
	 * @param string                   $suffix Resource.
	 * @param array<string,int|string> $query Allowlisted parameters.
	 * @return array<mixed>
	 */
	private static function fetch( string $suffix, array $query = array() ): array {
		$result = Manacost_Koloda_API::get( self::API . $suffix, $query, 300 );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			return array();
		}
		$data = $result['data']['data'] ?? null;
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Whether the source has answered that there is no such record. The shared client keeps the refusal, so this sends nothing new.
	 *
	 * @param string                   $suffix Resource.
	 * @param array<string,int|string> $query  Allowlisted parameters.
	 */
	private static function missing( string $suffix, array $query ): bool {
		$result = Manacost_Koloda_API::get( self::API . $suffix, $query, 300 );
		return is_wp_error( $result ) && 'koloda_http_404' === $result->get_error_code();
	}

	/** Refresh independent entries without discarding healthy regions on partial failure. */
	public static function run(): void {
		if ( HS_Leaderboards_Page::disabled() || get_transient( self::LOCK ) || ! class_exists( 'Manacost_Koloda_API' ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );
		try {
			$before   = HS_Leaderboards_Data::snapshot();
			$snapshot = $before;
			$modes    = self::fetch( '/seasons' )['modes'] ?? null;
			foreach ( is_array( $modes ) ? array_slice( $modes, 0, count( HS_Leaderboards_Data::MODES ) ) : array() as $item ) {
				$mode = $item['mode'] ?? null;
				if ( is_string( $mode ) && isset( HS_Leaderboards_Data::MODES[ $mode ] ) ) {
					$updated = self::refresh( $mode, $item, $before[ $mode ] ?? array() );
					if ( $updated ) {
						$snapshot[ $mode ] = $updated;
					}
				}
			}
			$changed = HS_Leaderboards_Decks::refresh();
			$changed = HS_Leaderboards_Places::refresh( self::names( $snapshot ) ) || $changed;
			if ( ( $snapshot !== $before && update_option( HS_Leaderboards_Data::OPTION, $snapshot, false ) ) || $changed ) {
				HS_Leaderboards_Page::purge();
			}
			do_action(
				'hs_leaderboards_sync_result',
				array(
					'changed' => $snapshot !== $before,
					'modes'   => count( $snapshot ),
				)
			);
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Keep the newest complete snapshot for each region.
	 *
	 * @param string              $mode Mode.
	 * @param array<string,mixed> $item Season catalog entry.
	 * @param array<string,mixed> $saved Previous region snapshots.
	 * @return array<string,mixed>
	 */
	private static function refresh( string $mode, array $item, array $saved ): array {
		foreach ( array_keys( HS_Leaderboards_Data::REGIONS ) as $region ) {
			$list    = $item['regions'][ $region ]['seasons'] ?? null;
			$seasons = array();
			foreach ( is_array( $list ) ? $list : array() as $season ) {
				$id = $season['season_id'] ?? null;
				if ( is_int( $id ) && $id > 0 && $id <= 10000 && ! empty( $season['has_data'] ) ) {
					$seasons[] = $id;
				}
			}
			if ( ! $seasons ) {
				continue;
			}
			$season   = max( $seasons );
			$query    = compact( 'mode', 'region', 'season' ) + array(
				'limit'  => HS_Leaderboards_Data::SIZE,
				'offset' => 0,
			);
			$table    = self::fetch( '', $query );
			$previous = $saved[ $region ]['table']['snapshot']['captured_at'] ?? '1970-01-01';
			if ( ! empty( $table['rows'] ) && HS_Leaderboards_Data::valid( $table, $query ) && strtotime( $table['snapshot']['captured_at'] ) >= strtotime( $previous ) ) {
				$stats            = self::fetch( '/stats', compact( 'mode', 'region', 'season' ) );
				$thresholds       = is_array( $stats['thresholds'] ?? null ) ? array_slice( $stats['thresholds'], 0, 3 ) : array();
				$saved[ $region ] = compact( 'seasons', 'table', 'thresholds' );
			}
		}
		return $saved;
	}

	/**
	 * Nicknames of the first thousand of the constructed boards. A board is read again only after its table has changed.
	 *
	 * @param array<string,mixed> $snapshot Saved boards.
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	private static function names( array $snapshot ): array {
		$saved    = get_option( HS_Leaderboards_Places::NAMES, array() );
		$names    = is_array( $saved ) ? $saved : array();
		$deadline = time() + self::SCAN_TIME;
		foreach ( HS_Leaderboards_Decks::MODES as $mode ) {
			foreach ( $snapshot[ $mode ] ?? array() as $region => $entry ) {
				$at = $entry['table']['snapshot']['captured_at'];
				if ( ( $names[ $mode ][ $region ]['at'] ?? '' ) !== $at ) {
					$season = (int) $entry['table']['board']['season_id'];
					$top    = self::top( $mode, (string) $region, $season, $at, $deadline );
					if ( $top ) {
						$names[ $mode ][ $region ] = compact( 'at', 'season', 'top' );
					} elseif ( ( $names[ $mode ][ $region ]['season'] ?? $season ) !== $season ) {
						// Places of a finished season are not the present ones.
						unset( $names[ $mode ][ $region ] );
					}
				}
			}
		}
		if ( $names !== $saved ) {
			update_option( HS_Leaderboards_Places::NAMES, $names, false );
		}
		return $names;
	}

	/**
	 * First thousand of one board, whole or nothing.
	 *
	 * @param string $mode     Mode.
	 * @param string $region   Region.
	 * @param int    $season   Season.
	 * @param string $at       Time of the saved table: a newer one waits for the next import.
	 * @param int    $deadline Stop before another request.
	 * @return array<array-key,array{0:int,1:string}> Rank and spelling by nickname key.
	 */
	private static function top( string $mode, string $region, int $season, string $at, int $deadline ): array {
		$top   = array();
		$total = HS_Leaderboards_Places::DEPTH;
		for ( $offset = 0; $offset < $total; $offset += self::SCAN_PAGE ) {
			$query = compact( 'mode', 'region', 'season', 'offset' ) + array( 'limit' => self::SCAN_PAGE );
			$table = time() < $deadline ? self::fetch( '', $query ) : array();
			if ( ! $table || ! HS_Leaderboards_Data::valid( $table, $query ) || $table['snapshot']['captured_at'] !== $at ) {
				return array();
			}
			$total = min( $total, $table['total'] );
			foreach ( $table['rows'] as $row ) {
				$key = HS_Leaderboards_Decks::key( $row['name'] );
				if ( '' !== $key ) {
					$top[ $key ] ??= array( $row['rank'], $row['name'] );
				}
			}
		}
		return $top;
	}

	/** Public read with no account, stored user state or privileged operations. */
	public static function read(): void {
		if ( HS_Leaderboards_Page::disabled() || 'GET' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! class_exists( 'Manacost_Koloda_API' ) ) {
			wp_send_json_error( null, 404 );
		}
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key   = 'hs_lb_' . wp_hash( $ip . '|' . intdiv( time(), 60 ) );
		$count = (int) get_transient( $key );
		if ( $count >= 60 ) {
			wp_send_json_error( null, 429 );
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		$args = HS_Leaderboards_Data::selection( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only filters.
		$html = self::details( $args, HS_Leaderboards_Data::overview( wp_unslash( $_GET ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only filters.
		if ( '' === $html ) {
			wp_send_json_error( null, 503 );
		}
		wp_send_json_success( $html );
	}

	/**
	 * Only published board/season combinations may be requested.
	 *
	 * @param array<string,int|string> $args     Selection.
	 * @param bool                     $overview Whether no region is chosen.
	 */
	public static function details( array $args, bool $overview = false ): string {
		if ( '' !== $args['player'] ) {
			return self::player( $args );
		}
		if ( $overview && '' !== $args['q'] ) {
			return self::everywhere( $args );
		}
		$entry  = HS_Leaderboards_Data::snapshot()[ $args['mode'] ][ $args['region'] ] ?? array();
		$season = $args['season'] ? $args['season'] : ( $entry['table']['board']['season_id'] ?? 0 );
		if ( ! in_array( $season, $entry['seasons'] ?? array(), true ) ) {
			return '';
		}
		$query = array(
			'mode'   => $args['mode'],
			'region' => $args['region'],
			'season' => $season,
		);
		$table = HS_Leaderboards_Data::local( $args );
		if ( ! $table ) {
			$request = $query + array(
				'limit'  => HS_Leaderboards_Data::SIZE,
				'offset' => ( (int) $args['page'] - 1 ) * HS_Leaderboards_Data::SIZE,
			);
			if ( '' !== $args['q'] ) {
				$request['q'] = rawurlencode( (string) $args['q'] );
			}
			$table = self::fetch( '', $request );
			if ( ! HS_Leaderboards_Data::valid( $table, $request ) ) {
				return '';
			}
		}
		$extra = '';
		$tools = '';
		if ( '' !== $args['q'] ) {
			$extra = empty( $table['total'] ) ? self::others( $args ) : '';
		} else {
			$latest = (int) ( $entry['table']['board']['season_id'] ?? 0 );
			$stats  = $season === $latest && ! empty( $entry['thresholds'] ) ? $entry : self::fetch( '/stats', $query );
			$tools  = HS_Leaderboards_Render::summary( $args, $stats );
		}
		return $extra . HS_Leaderboards_Render::table( $args, $table, $tools );
	}

	/**
	 * Search in the present tables of all regions. «Nobody» needs the answer of each, otherwise it is a retry.
	 *
	 * @param array<string,int|string> $args Selection with the search.
	 */
	private static function everywhere( array $args ): string {
		$views = array();
		$total = 0;
		foreach ( array_keys( HS_Leaderboards_Data::REGIONS ) as $region ) {
			$season = (int) ( HS_Leaderboards_Data::snapshot()[ $args['mode'] ][ $region ]['table']['board']['season_id'] ?? 0 );
			if ( $season ) {
				$query            = array(
					'mode'   => $args['mode'],
					'region' => $region,
					'season' => $season,
					'limit'  => HS_Leaderboards_Board::OVERVIEW,
					'offset' => 0,
					'q'      => rawurlencode( (string) $args['q'] ),
				);
				$table            = self::fetch( '', $query );
				$views[ $region ] = HS_Leaderboards_Data::valid( $table, $query ) ? $table : array();
				$total           += (int) ( $views[ $region ]['total'] ?? 0 );
			}
		}
		if ( $total ) {
			return HS_Leaderboards_Board::found( $args, $views );
		}
		if ( in_array( array(), $views, true ) ) {
			return '';
		}
		return '<p role="status">По запросу «' . esc_html( (string) $args['q'] ) . '» в этом режиме игроков не найдено.</p>' . self::others( $args );
	}

	/**
	 * The same nickname in the other tables. The provider answers from two characters.
	 *
	 * @param array<string,int|string> $args Selection with the search.
	 */
	private static function others( array $args ): string {
		return mb_strlen( (string) $args['q'] ) < 2 ? '' : HS_Leaderboards_Render::hits(
			$args,
			self::fetch(
				'/players',
				array(
					'q'     => rawurlencode( (string) $args['q'] ),
					'limit' => 8,
				)
			)
		);
	}

	/**
	 * Career of one player. An unanswered request is a retry, not «no data».
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	private static function player( array $args ): string {
		$name    = rawurlencode( (string) $args['player'] );
		$query   = array(
			'region' => $args['region'],
			'name'   => $name,
		);
		$profile = self::fetch( '/player', $query );
		if ( ! $profile && ! self::missing( '/player', $query ) ) {
			return '';
		}
		$modes = HS_Leaderboards_Player::seasons( $profile );
		if ( $modes && ! isset( $modes[ $args['mode'] ] ) ) {
			$args['mode'] = (string) array_key_first( $modes );
		}
		$hits = mb_strlen( (string) $args['player'] ) < 2 ? array() : self::fetch(
			'/players',
			array(
				'q'     => $name,
				'limit' => 8,
			)
		);
		$last = $modes[ $args['mode'] ][0] ?? array();
		return HS_Leaderboards_Player::career( $args, $modes, $hits, $last ? self::nearby( $args, $last ) : array(), ! empty( $profile['shared_name'] ) );
	}

	/**
	 * Current table page with the player, from the snapshot when it is the first one.
	 *
	 * @param array<string,int|string> $args Selection.
	 * @param array<string,mixed>      $last Latest season of the player.
	 * @return array<string,mixed>
	 */
	private static function nearby( array $args, array $last ): array {
		$season = (int) ( HS_Leaderboards_Data::snapshot()[ $args['mode'] ][ $args['region'] ]['table']['board']['season_id'] ?? 0 );
		if ( $season !== $last['season_id'] || ! ( $last['in_latest_snapshot'] ?? true ) ) {
			return array();
		}
		$place = array(
			'season' => 0,
			'q'      => '',
			'page'   => (int) ceil( $last['last_rank'] / HS_Leaderboards_Data::SIZE ),
		) + $args;
		$table = HS_Leaderboards_Data::local( $place );
		if ( $table ) {
			return $table;
		}
		$request = array(
			'mode'   => $args['mode'],
			'region' => $args['region'],
			'season' => $season,
			'limit'  => HS_Leaderboards_Data::SIZE,
			'offset' => ( $place['page'] - 1 ) * HS_Leaderboards_Data::SIZE,
		);
		$table   = self::fetch( '', $request );
		return HS_Leaderboards_Data::valid( $table, $request ) ? $table : array();
	}
}
