<?php
/**
 * Read-through cache for Cloudflare's read-only zone metadata GET requests.
 *
 * Cloudflare\APO\WordPress\Hooks::purgeCacheByRelevantURLs() fetches active page
 * rules (~300 ms) and the always_use_https zone setting (~600 ms) before every
 * single URL purge. Caching only those two idempotent HTTP 200 JSON responses
 * eliminates ~900 ms per purge while keeping mutations and settings UI live.
 *
 * @package HSEditorCloudflareDeferredPurge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Caches read-only Cloudflare zone metadata GET calls in object cache and process memory.
 */
final class HS_CF_Zone_Meta_Cache {
	private const CACHE_GROUP = 'hs_cf_zone_meta';
	private const TTL_SECONDS = 600;
	private const ENDPOINT_RE = '#^https://api\.cloudflare\.com/client/v4/zones/([a-f0-9]{32})/(pagerules(?:\?status=active)?|settings/always_use_https)$#i';

	/**
	 * Per-request mirror so repeated purges in the same PHP process stay 0 ms even without Redis.
	 *
	 * @var array<string, string>
	 */
	private static array $local = array();

	/**
	 * Registers WordPress HTTP API filters.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_filter( 'pre_http_request', array( __CLASS__, 'maybe_serve_cached' ), 10, 3 );
		add_filter( 'http_response', array( __CLASS__, 'maybe_store_or_invalidate' ), 10, 3 );
	}

	/**
	 * Resets in-process cache (used by unit tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$local = array();
	}

	/**
	 * Serves cached HTTP 200 JSON responses for Cloudflare's read-only metadata GET endpoints.
	 *
	 * @param false|array<string, mixed>|WP_Error $preempt     Existing preempt value.
	 * @param mixed                               $parsed_args HTTP request arguments.
	 * @param mixed                               $url         Request URL.
	 * @return false|array<string, mixed>|WP_Error
	 */
	public static function maybe_serve_cached( $preempt, $parsed_args = array(), $url = '' ) {
		if ( false !== $preempt
			|| ! is_array( $parsed_args )
			|| ! is_string( $url )
			|| '' === $url
			|| self::is_cloudflare_settings_proxy_request()
		) {
			return $preempt;
		}

		$method = strtoupper( (string) ( $parsed_args['method'] ?? 'GET' ) );
		if ( 'GET' !== $method ) {
			return $preempt;
		}

		$cache_key = self::cache_key_for_get_url( $url );
		if ( null === $cache_key ) {
			return $preempt;
		}

		$body = self::read_cached_body( $cache_key );
		if ( null === $body ) {
			return $preempt;
		}

		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Stores successful HTTP 200 JSON metadata GET responses or invalidates on writes.
	 *
	 * @param array<string, mixed>|WP_Error $response    HTTP response.
	 * @param mixed                         $parsed_args HTTP request arguments.
	 * @param mixed                         $url         Request URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function maybe_store_or_invalidate( $response, $parsed_args = array(), $url = '' ) {
		if ( ! is_array( $parsed_args ) || ! is_string( $url ) || '' === $url ) {
			return $response;
		}

		$method = strtoupper( (string) ( $parsed_args['method'] ?? 'GET' ) );

		if ( 'GET' !== $method ) {
			self::maybe_invalidate_for_mutation( $url );
			return $response;
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$cache_key = self::cache_key_for_get_url( $url );
		if ( null === $cache_key ) {
			return $response;
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $response;
		}

		$body = wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return $response;
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) || empty( $decoded['success'] ) ) {
			return $response;
		}

		// Never cache partial paginated results; let live pagination fetch every page.
		if ( isset( $decoded['result_info']['total_pages'] ) && (int) $decoded['result_info']['total_pages'] > 1 ) {
			return $response;
		}

		self::$local[ $cache_key ] = $body;
		wp_cache_set( $cache_key, $body, self::CACHE_GROUP, self::TTL_SECONDS );

		return $response;
	}

	/**
	 * Resolves a deterministic cache key only for the two read-only zone metadata GET URLs.
	 *
	 * @param string $url Request URL.
	 * @return string|null Cache key or null if not cacheable.
	 */
	public static function cache_key_for_get_url( string $url ): ?string {
		if ( 1 !== preg_match( self::ENDPOINT_RE, $url, $matches ) ) {
			return null;
		}

		$zone     = strtolower( $matches[1] );
		$endpoint = strtolower( $matches[2] );

		if ( 'pagerules?status=active' !== $endpoint && 'settings/always_use_https' !== $endpoint ) {
			return null;
		}

		return 'v1_' . hash( 'sha256', $zone . '|' . $endpoint );
	}

	/**
	 * Invalidates cached zone metadata when a write targets pagerules or always_use_https.
	 *
	 * @param string $url Mutating request URL.
	 * @return void
	 */
	private static function maybe_invalidate_for_mutation( string $url ): void {
		if ( 1 !== preg_match( '#^https://api\.cloudflare\.com/client/v4/zones/([a-f0-9]{32})/(pagerules|settings/always_use_https)#i', $url, $matches ) ) {
			return;
		}

		$zone     = strtolower( $matches[1] );
		$resource = strtolower( $matches[2] );
		$endpoint = 'pagerules' === $resource ? 'pagerules?status=active' : 'settings/always_use_https';
		$key      = 'v1_' . hash( 'sha256', $zone . '|' . $endpoint );

		unset( self::$local[ $key ] );
		wp_cache_delete( $key, self::CACHE_GROUP );
	}

	/**
	 * Reads a cached JSON response body from process memory or object cache.
	 *
	 * @param string $cache_key Deterministic cache key.
	 * @return string|null Cached JSON string or null on miss.
	 */
	private static function read_cached_body( string $cache_key ): ?string {
		if ( isset( self::$local[ $cache_key ] ) && '' !== self::$local[ $cache_key ] ) {
			return self::$local[ $cache_key ];
		}

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( ! is_string( $cached ) || '' === $cached ) {
			return null;
		}

		self::$local[ $cache_key ] = $cached;
		return $cached;
	}

	/**
	 * Bypasses metadata caching on the official Cloudflare settings AJAX proxy.
	 *
	 * @return bool
	 */
	private static function is_cloudflare_settings_proxy_request(): bool {
		if ( ! wp_doing_ajax() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Action name routing only.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		return 'cloudflare_proxy' === $action;
	}
}
