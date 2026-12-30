<?php
/**
 * Plugin Name: Manacost Koloda Data API
 * Description: Cached, read-only access to Hearthstone cards and statistics.
 * Version: 1.0.0
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Shared server-side client. Loading this file never makes an HTTP request. */
final class Manacost_Koloda_API {

	private const BASE_URL  = 'https://api.kolodahearthstone.com';
	private const MAX_BODY  = 2097152;
	private const FRESH_TTL = 300;
	private const STALE_TTL = 86400;

	/**
	 * Whole-format card statistics datasets are larger (Wild diamond is about 5 MB); only background
	 * imports read them, once, so they are never cached as a transient.
	 */
	private const MAX_DATASET     = 12582912;
	private const DATASET_TIMEOUT = 20;
	private const DATASET         = '#/datasets/hsreplay_cards_(?:wild_)?(?:legend|diamond)_(?:1d|3d|7d|patch)$#D';

	/** Archived match replays are the only binary resource; they are fetched by background jobs. */
	private const REPLAY_ROUTE     = '#^/v1/battlegrounds/matches/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/replay$#D';
	private const MAX_DOWNLOAD     = 16777216;
	private const DOWNLOAD_TIMEOUT = 20;

	/**
	 * Read a documented public data resource; no admin or authentication routes.
	 *
	 * @param string               $path  Absolute API path, without query string.
	 * @param array<string, mixed> $query Public filters and pagination only.
	 * @param int                  $keep  Seconds a successful response stays reusable as stale
	 *                                    data (bounded to 5 minutes … 24 hours). Callers that
	 *                                    read a large resource once pass a short value.
	 * @return array<string, mixed>|WP_Error Original JSON in data, fetched_at,
	 *                                      stale flag and optional error code.
	 */
	public static function get( string $path, array $query = array(), int $keep = self::STALE_TTL ) {
		if ( defined( 'MANACOST_KOLODA_API_ENABLED' ) && ! MANACOST_KOLODA_API_ENABLED ) {
			return new WP_Error( 'koloda_disabled', __( 'Koloda data access is disabled.', 'manacost' ) );
		}
		if ( ! self::valid_path( $path ) || ! self::valid_query( $query, $path ) ) {
			return new WP_Error( 'koloda_invalid_request', __( 'Invalid Koloda data request.', 'manacost' ) );
		}

		ksort( $query );
		$url     = add_query_arg( $query, self::BASE_URL . $path );
		$key     = 'hs_koloda_' . hash( 'sha256', $url );
		$dataset = 1 === preg_match( self::DATASET, $path );
		$cached  = $dataset ? false : get_transient( $key );
		if ( is_array( $cached ) && $cached['fresh_until'] > time() ) {
			return self::result( $path, $cached );
		}

		$error = get_transient( 'hs_koloda_rate_limit' );
		if ( ! is_wp_error( $error ) ) {
			$error = get_transient( $key . '_error' );
		}
		if ( ! is_wp_error( $error ) ) {
			$error = self::fetch( $url );
		}
		if ( is_wp_error( $error ) ) {
			return self::failure( $path, $key, $cached, $error );
		}

		$entry = array(
			'data'        => $error,
			'fetched_at'  => time(),
			'fresh_until' => time() + self::FRESH_TTL,
		);
		if ( ! $dataset ) {
			set_transient( $key, $entry, max( self::FRESH_TTL, min( self::STALE_TTL, $keep ) ) );
		}
		delete_transient( $key . '_error' );
		return self::result( $path, $entry );
	}

	/**
	 * Save an archived match replay ZIP to a temporary file for a background job.
	 *
	 * Nothing is cached: the caller parses the file once and must delete it.
	 *
	 * @param string $path      Replay path /v1/battlegrounds/matches/{uuid}/replay.
	 * @param int    $max_bytes Largest accepted archive.
	 * @return string|WP_Error Absolute temporary file path.
	 */
	public static function download( string $path, int $max_bytes ) {
		if ( defined( 'MANACOST_KOLODA_API_ENABLED' ) && ! MANACOST_KOLODA_API_ENABLED ) {
			return new WP_Error( 'koloda_disabled', __( 'Koloda data access is disabled.', 'manacost' ) );
		}
		if ( 1 !== preg_match( self::REPLAY_ROUTE, $path ) || $max_bytes < 1 || $max_bytes > self::MAX_DOWNLOAD ) {
			return new WP_Error( 'koloda_invalid_request', __( 'Invalid Koloda data request.', 'manacost' ) );
		}
		$limited = get_transient( 'hs_koloda_rate_limit' );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$file = tempnam( get_temp_dir(), 'koloda-replay-' );
		if ( false === $file ) {
			return self::error( 'koloda_unavailable' );
		}

		$response = wp_safe_remote_get(
			self::BASE_URL . $path,
			array(
				'timeout'             => self::DOWNLOAD_TIMEOUT,
				'redirection'         => 0,
				'sslverify'           => true,
				'stream'              => true,
				'filename'            => $file,
				'limit_response_size' => $max_bytes + 1,
				'headers'             => array( 'Accept' => 'application/zip' ),
			)
		);
		$error    = self::download_error( $response, $file, $max_bytes );
		if ( null !== $error ) {
			wp_delete_file( $file );
			$details = $error->get_error_data();
			if ( 429 === $details['upstream_status'] && false === get_transient( 'hs_koloda_rate_limit' ) ) {
				set_transient( 'hs_koloda_rate_limit', $error, (int) $details['retry_after'] );
			}
			do_action( 'manacost_koloda_api_result', '/v1/battlegrounds/matches/replay', $error->get_error_code(), 0 );
			return $error;
		}
		do_action( 'manacost_koloda_api_result', '/v1/battlegrounds/matches/replay', 'ok', 0 );
		return $file;
	}

	/**
	 * Validate a streamed download: status, type, size and the ZIP signature.
	 *
	 * @param array<string, mixed>|WP_Error $response  HTTP response.
	 * @param string                        $file      Streamed file.
	 * @param int                           $max_bytes Largest accepted archive.
	 */
	private static function download_error( $response, string $file, int $max_bytes ): ?WP_Error {
		if ( is_wp_error( $response ) ) {
			return self::error( 'koloda_unavailable' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			$retry = wp_remote_retrieve_header( $response, 'retry-after' );
			$delay = is_string( $retry ) && ctype_digit( $retry ) ? (int) $retry : 0;
			return self::error( 'koloda_http_' . $status, $status, max( 30, min( 3600, $delay ) ) );
		}
		$type = wp_remote_retrieve_header( $response, 'content-type' );
		clearstatcache( true, $file );
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;
		if ( ! is_string( $type ) || ! preg_match( '#^application/(?:zip|octet-stream)(?:\s*;|$)#i', $type ) || $size < 4 || $size > $max_bytes ) {
			return self::error( 'koloda_invalid_response' );
		}
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads four bytes of a local temporary file.
		$magic  = false === $handle ? '' : (string) fread( $handle, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- same temporary file.
		if ( false !== $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same temporary file.
		}
		return "PK\x03\x04" === $magic ? null : self::error( 'koloda_invalid_response' );
	}

	/**
	 * Only the provider's documented data paths are reachable.
	 *
	 * @param string $path API path.
	 * @return bool
	 */
	private static function valid_path( string $path ): bool {
		$library = 'cards|constructed-cards|heroes|hero-skins|pets|coins|timewarped-cards|diamond-cards|anomalies|quests|dark-gifts|darkmoon-prizes|rewards|trinkets';
		$routes  = array(
			'#^/api/v1/(?:' . $library . ')(?:/(?:by-dbf/)?[A-Za-z0-9_-]+(?:/wiki)?)?$#D',
			'#^/api/v1/(?:meta|libraries/(?:anomaly|quest|darkmoon_prize|reward|trinket))$#D',
			'#^/v1/(?:constructed/(?:decks|archetypes|deck-radar|hsguru-deck)|(?:bg|battlegrounds)/(?:heroes|minions)|battlegrounds/minions/stats|battlegrounds/timewarped(?:/slices)?|battlegrounds/heroes/stats(?:/slices)?|arena/classes|hsguru/(?:meta(?:/slice)?|archetypes(?:/(?:history|analysis))?))$#D',
			'#^/v1/hsguru/mulligan(?:/(?:slices|coverage))?$#D',
			'#^/datasets/hsguru_fun_decks$#D',
			'#^/v1/leaderboards(?:/(?:seasons|stats|player|players))?$#D',
			'#^/v1/hsguru/(?:streaming-now|streamers(?:/[a-z0-9_]{1,64}/decks)?)$#D',
			'#^/v1/hsreplay/assemble(?:/cards)?$#D',
			'#^/v1/battlegrounds/matches(?:/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})?$#D',
			'#^/v1/battlegrounds/firestone/(?:compositions|composition-strategies)$#D',
			// Only the published datasets used by the tier lists and the streamers.
			'#^/datasets/(?:hsreplay_(?:arena_legendaries|battlegrounds_comps|streamer_decks)|firestone_bg_composition_strategies)$#D',
			// Card statistics of the card library, one dataset per format and rank group.
			'#^/datasets/hsreplay_cards_(?:wild_)?(?:legend|diamond)_(?:1d|3d|7d|patch)$#D',
			'#^/datasets/hsguru_matchups_(?:legend|wild_legend|diamond_4to1)$#D',
			// Compact view of the Arena card statistics (card tier list); only this one view.
			'#^/demo/view/hsreplay_arena_cards_advanced$#D',
			'#^/api/(?:db/(?:decks|archetypes(?:/[0-9]+(?:/(?:mulligan|matchups|decks|history))?)?|cards/trends|bg/minions(?:/[0-9]+(?:/history)?)?)|bg/(?:trinkets|heroes(?:/(?:duos|[0-9]+(?:/(?:tavern-up|hero-power|best-composition))?))?)|hsreplay/archetypes|patches(?:/[0-9][A-Za-z0-9_.-]*)?)$#D',
		);
		foreach ( $routes as $route ) {
			if ( preg_match( $route, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Bound filters, pagination and request cardinality; never accept credentials.
	 *
	 * @param array<string, mixed> $query Public query parameters.
	 * @param string               $path  Allowlisted route.
	 * @return bool
	 */
	private static function valid_query( array $query, string $path = '' ): bool {
		if ( in_array( $path, array( '/datasets/hsguru_fun_decks', '/datasets/hsreplay_streamer_decks', '/v1/leaderboards/seasons' ), true ) ) {
			return array() === $query;
		}
		if ( str_starts_with( $path, '/v1/leaderboards' ) || str_starts_with( $path, '/v1/hsguru/stream' ) ) {
			return self::catalogue_query( $path, $query );
		}
		if ( str_starts_with( $path, '/datasets/hsguru_matchups_' ) ) {
			return array() === $query;
		}
		if ( str_starts_with( $path, '/v1/hsreplay/assemble' ) ) {
			return self::assemble_query( $path, $query );
		}
		if ( '/v1/hsguru/meta/slice' === $path ) {
			return self::slice_query( $query );
		}
		if ( '/v1/battlegrounds/minions/stats' === $path ) {
			return 3 === count( $query ) && '500' === ( $query['limit'] ?? null ) && 'TOP_50_PERCENT' === ( $query['mmr'] ?? null ) && 'LAST_7_DAYS' === ( $query['period'] ?? null );
		}
		return self::library_query( $query );
	}

	/**
	 * Validate shared pagination, card filters and public game parameters.
	 *
	 * @param array<string,mixed> $query Public filters.
	 */
	private static function library_query( array $query ): bool {
		$allowed = explode( ' ', 'page per_page limit offset q search format format_name rank rank_range period coin min_games has_decks sort order class class_name source_id min_win_rate game_type mode mmr timeRange time_range tavern_tier card_type include card_set rarity creature_type minion_type spell_school mana_cost collectible in_pool duos_only variant active_only trinket_tier archetype card_name status region display_only include_cards hl match_state include_content complete' );
		if ( count( $query ) > 20 ) {
			return false;
		}
		foreach ( $query as $name => $value ) {
			if ( ! in_array( $name, $allowed, true ) || ! is_scalar( $value ) || strlen( (string) $value ) > 200 ) {
				return false;
			}
			if ( in_array( $name, array( 'page', 'per_page', 'limit', 'offset' ), true ) ) {
				$maximum = in_array( $name, array( 'limit', 'per_page' ), true ) ? 100 : 100000;
				$minimum = 'offset' === $name ? 0 : 1;
				if ( ! ctype_digit( (string) $value ) || (int) $value < $minimum || (int) $value > $maximum ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Bound public ladder and broadcaster queries separately from card searches.
	 *
	 * @param string              $path  Allowlisted endpoint.
	 * @param array<string,mixed> $query Public filters, search text already URL encoded.
	 */
	private static function catalogue_query( string $path, array $query ): bool {
		$rules = array(
			'/v1/leaderboards'         => 'mode region season limit offset q',
			'/v1/leaderboards/stats'   => 'mode region season',
			'/v1/leaderboards/player'  => 'region name',
			'/v1/leaderboards/players' => 'region q limit',
			'/v1/hsguru/streamers'     => 'days limit offset decks sort',
			'/v1/hsguru/streaming-now' => 'limit',
		);
		$keys  = $rules[ $path ] ?? 'limit offset';
		if ( isset( $rules[ $path ], $query['limit'] ) && is_scalar( $query['limit'] ) && (int) $query['limit'] > 100 ) {
			return false;
		}
		if ( array_diff( array_keys( $query ), explode( ' ', $keys ) ) ) {
			return false;
		}
		foreach ( $query as $key => $value ) {
			if ( ! is_int( $value ) && ! is_string( $value ) ) {
				return false;
			}
			$valid = match ( $key ) {
				'region' => in_array( $value, array( 'EU', 'US', 'AP' ), true ),
				'mode' => in_array( $value, array( 'standard', 'wild', 'battlegrounds', 'battlegroundsduo', 'arena', 'undergroundarena', 'twist' ), true ),
				'sort' => in_array( $value, array( 'active', 'rank' ), true ),
				'name', 'q' => strlen( (string) $value ) <= 300 && preg_match( '/^(?:[a-zA-Z0-9_.~-]|%[0-9a-fA-F]{2})+$/D', (string) $value ),
				default => self::catalogue_number( $key, (string) $value ),
			};
			if ( ! $valid ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Check the upper bound for each numeric catalogue filter.
	 *
	 * @param string $key Parameter name.
	 * @param string $value Numeric string.
	 */
	private static function catalogue_number( string $key, string $value ): bool {
		$max = array(
			'limit'  => 200,
			'offset' => 100000,
			'days'   => 90,
			'decks'  => 100,
			'season' => 10000,
		);
		return isset( $max[ $key ] ) && ctype_digit( $value ) && strlen( $value ) <= 6
			&& (int) $value >= ( 'offset' === $key ? 0 : 1 ) && (int) $value <= $max[ $key ];
	}

	/**
	 * Card and base identifiers are specific to Assemble. Never request an unbounded full tree.
	 *
	 * @param string               $path  Assemble path.
	 * @param array<string, mixed> $query Exact resource parameters.
	 */
	private static function assemble_query( string $path, array $query ): bool {
		if ( ! in_array( $query['format'] ?? null, array( 'standard', 'wild' ), true ) ) {
			return false;
		}
		if ( '/v1/hsreplay/assemble/cards' === $path ) {
			return 1 === count( $query );
		}
		return 3 === count( $query ) && is_string( $query['card'] ?? null ) && is_string( $query['base'] ?? null )
			&& preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $query['card'] ) && preg_match( '/^(?:top|[1-9][0-9]{0,11})$/D', $query['base'] );
	}

	/**
	 * A meta slice always names every filter, so equal selections share one cached answer.
	 *
	 * @param array<string, mixed> $query Exact resource parameters.
	 */
	private static function slice_query( array $query ): bool {
		$rules = array(
			'format'         => 'standard|wild|brawl',
			'rank'           => 'all|bronze_plat|diamond_4to1|diamond_to_legend|legend|top_(?:5k|legend|500|100)',
			'period'         => '[a-z][a-z0-9_.]{1,39}',
			'coin'           => 'any_player|going_first|on_coin',
			'opponent_class' => 'any|DEATHKNIGHT|DEMONHUNTER|DRUID|HUNTER|MAGE|PALADIN|PRIEST|ROGUE|SHAMAN|WARLOCK|WARRIOR',
			'region'         => 'any|EU|AM|AP|CN|unknown',
			'mode'           => 'aggregated|fresh',
			'min_games'      => '10',
		);
		if ( count( $query ) !== count( $rules ) ) {
			return false;
		}
		foreach ( $rules as $name => $rule ) {
			if ( ! is_string( $query[ $name ] ?? null ) || ! preg_match( '/^(?:' . $rule . ')$/D', $query[ $name ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Perform one bounded GET with verified TLS and no redirects or site cookies.
	 *
	 * @param string $url Fixed-host URL.
	 * @return array<mixed>|WP_Error
	 */
	private static function fetch( string $url ) {
		$dataset  = 1 === preg_match( self::DATASET, $url );
		$limit    = $dataset ? self::MAX_DATASET : self::MAX_BODY;
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => $dataset ? self::DATASET_TIMEOUT : 5,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => $limit + 1,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::error( 'koloda_unavailable' );
		}
		// Core may return a numeric string; normalize the HTTP boundary once.
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			$retry = wp_remote_retrieve_header( $response, 'retry-after' );
			$delay = is_string( $retry ) && ctype_digit( $retry ) ? (int) $retry : 0;
			if ( is_string( $retry ) && 0 === $delay ) {
				$delay = max( 0, (int) strtotime( $retry ) - time() );
			}
			return self::error( 'koloda_http_' . $status, $status, max( 30, min( 3600, $delay ) ) );
		}

		$body = wp_remote_retrieve_body( $response );
		$type = wp_remote_retrieve_header( $response, 'content-type' );
		unset( $response ); // The transport keeps another copy of the body; free it before decoding.
		if ( strlen( $body ) > $limit ) {
			return self::error( 'koloda_too_large' );
		}
		if ( ! is_string( $type ) || ! preg_match( '#^application/json(?:\s*;|$)#i', $type ) ) {
			return self::error( 'koloda_invalid_response' );
		}
		$data = json_decode( $body, true, 64 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			return self::error( 'koloda_invalid_response' );
		}
		return $data;
	}

	/**
	 * Return a safe error without transport details or remote payloads.
	 *
	 * @param string $code   Error code.
	 * @param int    $status HTTP status or zero for transport/schema failures.
	 * @param int    $retry  Cooldown seconds.
	 * @return WP_Error
	 */
	private static function error( string $code, int $status = 0, int $retry = 30 ): WP_Error {
		return new WP_Error(
			$code,
			__( 'Koloda data is temporarily unavailable.', 'manacost' ),
			array(
				'upstream_status' => $status,
				'retry_after'     => $retry,
			)
		);
	}

	/**
	 * Back off without blocking sleeps; reuse public data only for transient faults.
	 *
	 * @param string   $path   API path.
	 * @param string   $key    Cache key.
	 * @param mixed    $cached Last successful response.
	 * @param WP_Error $error  Safe error.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function failure( string $path, string $key, $cached, WP_Error $error ) {
		$details = $error->get_error_data();
		$status  = (int) $details['upstream_status'];
		if ( false === get_transient( $key . '_error' ) ) {
			set_transient( $key . '_error', $error, (int) $details['retry_after'] );
		}
		if ( 429 === $status && false === get_transient( 'hs_koloda_rate_limit' ) ) {
			set_transient( 'hs_koloda_rate_limit', $error, (int) $details['retry_after'] );
		}
		if ( is_array( $cached ) && ( 0 === $status || 429 === $status || $status >= 500 ) ) {
			return self::result( $path, $cached, (string) $error->get_error_code() );
		}
		do_action( 'manacost_koloda_api_result', $path, $error->get_error_code(), 0 );
		return $error;
	}

	/**
	 * Make freshness explicit and emit metadata only, without queries or payloads.
	 *
	 * @param string               $path  Public API path.
	 * @param array<string, mixed> $entry Cached JSON and timestamps.
	 * @param string|null          $error Stale response reason.
	 * @return array<string, mixed>
	 */
	private static function result( string $path, array $entry, ?string $error = null ): array {
		do_action( 'manacost_koloda_api_result', $path, $error ?? 'ok', time() - $entry['fetched_at'] );
		return array(
			'data'       => $entry['data'],
			'fetched_at' => $entry['fetched_at'],
			'stale'      => null !== $error,
			'error'      => $error,
		);
	}
}
