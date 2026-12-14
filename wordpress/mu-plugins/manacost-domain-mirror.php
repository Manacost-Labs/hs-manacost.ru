<?php
/**
 * Plugin Name: Manacost Domain Mirror
 * Description: Keeps hs-manacost.com as a functional, non-indexed mirror of hs-manacost.ru.
 * Version: 1.0.0
 * Author: Manacost
 *
 * @package Manacost_Domain_Mirror
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps hs-manacost.com as a functional, non-indexed mirror of hs-manacost.ru.
 */
final class Manacost_Domain_Mirror {

	private const PRIMARY_HOST = 'hs-manacost.ru';
	private const MIRROR_HOST  = 'hs-manacost.com';
	private const DIRECT_HOST  = 'direct.hs-manacost.ru';

	/**
	 * Whether output buffering has already started for the current request.
	 *
	 * @var bool
	 */
	private static bool $buffer_started = false;

	/**
	 * Registers mirror hooks.
	 */
	public static function bootstrap(): void {
		add_action( 'init', array( __CLASS__, 'start_output_buffer' ), -1000 );
		add_action( 'parse_request', array( __CLASS__, 'redirect_mirror_sitemaps' ), -1000 );
		add_action( 'send_headers', array( __CLASS__, 'send_mirror_headers' ), 1000 );
		add_filter( 'wp_headers', array( __CLASS__, 'filter_headers' ), 1000 );
		add_filter( 'wp_robots', array( __CLASS__, 'filter_robots' ), 999999 );
		add_filter( 'indexpilot_robots', array( __CLASS__, 'filter_indexpilot_robots' ), 999999 );
		add_filter( 'robots_txt', array( __CLASS__, 'filter_robots_txt' ), 1000, 2 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'filter_redirect' ), 1000, 2 );
		add_filter( 'wp_redirect', array( __CLASS__, 'filter_redirect' ), 1000, 2 );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allowed_redirect_hosts' ), 1000 );
		add_filter( 'get_canonical_url', array( __CLASS__, 'primary_url' ), 1000 );
		add_filter( 'aioseo_canonical_url', array( __CLASS__, 'primary_url' ), 1000 );
		add_filter( 'indexpilot_canonical', array( __CLASS__, 'primary_url' ), 1000 );

		foreach (
			array(
				'attachment_link',
				'author_link',
				'feed_link',
				'page_link',
				'post_link',
				'post_type_link',
				'preview_post_link',
				'term_link',
				'wp_get_attachment_url',
			)
			as $filter
		) {
			add_filter( $filter, array( __CLASS__, 'mirror_url' ), 1000 );
		}

		add_filter( 'rest_post_dispatch', array( __CLASS__, 'filter_rest_response' ), 1000, 3 );
	}

	/**
	 * Checks whether the current request is served on the mirror domain.
	 *
	 * @return bool
	 */
	public static function is_mirror(): bool {
		if ( defined( 'MANACOST_PUBLIC_HOST' ) ) {
			return self::MIRROR_HOST === MANACOST_PUBLIC_HOST;
		}

		$raw_host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$host     = strtolower( $raw_host );
		$cleaned  = preg_replace( '/:\d+$/', '', $host );
		$host     = is_string( $cleaned ) ? $cleaned : '';

		return in_array( rtrim( $host, '.' ), array( self::MIRROR_HOST, 'www.' . self::MIRROR_HOST ), true );
	}

	/**
	 * Checks whether the current request targets the Novosibirsk direct health-check hostname.
	 *
	 * The direct.hs-manacost.ru host must keep serving HTTP 200 for failover probes without being indexed.
	 *
	 * @return bool
	 */
	public static function is_direct_host(): bool {
		$raw_host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$host     = strtolower( $raw_host );
		$cleaned  = preg_replace( '/:\d+$/', '', $host );
		$host     = is_string( $cleaned ) ? $cleaned : '';

		return self::DIRECT_HOST === rtrim( $host, '.' );
	}

	/**
	 * Starts output buffering on mirror requests so URLs can be rewritten.
	 */
	public static function start_output_buffer(): void {
		if ( ! self::is_mirror() || self::$buffer_started ) {
			return;
		}

		self::$buffer_started = true;
		ob_start( array( __CLASS__, 'rewrite_output' ) );
	}

	/**
	 * Redirects sitemap requests on the mirror host to the canonical primary domain
	 * before any sitemap generator builds and caches mirror URLs.
	 */
	public static function redirect_mirror_sitemaps(): void {
		if ( ( ! self::is_mirror() && ! self::is_direct_host() ) || headers_sent() ) {
			return;
		}

		$path = self::current_request_path();
		if ( 1 !== preg_match( '#^/sitemap[A-Za-z0-9._-]*\.xml$#i', $path ) ) {
			return;
		}

		header( self::is_direct_host() ? 'X-Robots-Tag: noindex, nofollow' : 'X-Robots-Tag: noindex, follow', true );
		header( 'Location: https://' . self::PRIMARY_HOST . $path, true, 301 );
		exit;
	}

	/**
	 * Sends noindex and mirror identification headers on mirror requests.
	 */
	public static function send_mirror_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		if ( self::is_direct_host() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
			return;
		}
		if ( ! self::is_mirror() ) {
			return;
		}

		header( 'X-Robots-Tag: noindex, follow', true );
		header( 'X-Manacost-Mirror: active', true );
	}

	/**
	 * Adds mirror HTTP headers to the WordPress response header array.
	 *
	 * @param array<string,string> $headers Existing HTTP response headers.
	 * @return array<string,string>
	 */
	public static function filter_headers( array $headers ): array {
		if ( self::is_direct_host() ) {
			$headers['X-Robots-Tag'] = 'noindex, nofollow';
			return $headers;
		}
		if ( self::is_mirror() ) {
			$headers['X-Robots-Tag']      = 'noindex, follow';
			$headers['X-Manacost-Mirror'] = 'active';
		}

		return $headers;
	}

	/**
	 * Forces noindex, follow directives in wp_robots on mirror requests and noindex, nofollow on direct host.
	 *
	 * @param array<string,bool|string> $robots Robots meta directives.
	 * @return array<string,bool|string>
	 */
	public static function filter_robots( array $robots ): array {
		if ( self::is_direct_host() ) {
			unset( $robots['index'], $robots['follow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
			return $robots;
		}
		if ( self::is_mirror() ) {
			unset( $robots['index'], $robots['noindex'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}

		return $robots;
	}

	/**
	 * Applies mirror and direct-host robots directives inside IndexPilot.
	 *
	 * @param mixed $robots Existing IndexPilot directives.
	 * @return mixed
	 */
	public static function filter_indexpilot_robots( $robots ) {
		if ( ! is_array( $robots ) ) {
			return $robots;
		}
		if ( self::is_direct_host() ) {
			return array( 'noindex', 'nofollow' );
		}
		if ( self::is_mirror() ) {
			return array( 'noindex', 'follow' );
		}

		return $robots;
	}

	/**
	 * Removes sitemap directives from robots.txt on the mirror and direct hosts.
	 *
	 * @param string $output      Robots.txt content.
	 * @param bool   $is_public   Whether the site is public.
	 * @return string
	 */
	public static function filter_robots_txt( string $output, bool $is_public ): string {
		unset( $is_public );

		if ( ! self::is_mirror() && ! self::is_direct_host() ) {
			return $output;
		}

		return (string) preg_replace( '/^Sitemap:\s*https?:\/\/[^\r\n]+\R?/mi', '', $output );
	}

	/**
	 * Keeps redirect targets on the mirror host during mirror requests.
	 *
	 * @param mixed $location Redirect target URL.
	 * @param mixed ...$unused Unused hook arguments.
	 * @return mixed
	 */
	public static function filter_redirect( $location, ...$unused ) {
		unset( $unused );

		if ( ! self::is_mirror() || ! is_string( $location ) ) {
			return $location;
		}

		return self::mirror_url( $location );
	}

	/**
	 * Allows safe redirects between the primary and mirror hosts.
	 *
	 * @param array<int,string> $hosts Allowed redirect hostnames.
	 * @return array<int,string>
	 */
	public static function allowed_redirect_hosts( array $hosts ): array {
		$hosts[] = self::PRIMARY_HOST;
		$hosts[] = self::MIRROR_HOST;

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Normalizes canonical URLs back to the primary domain.
	 *
	 * @param mixed $url Candidate URL.
	 * @return mixed
	 */
	public static function primary_url( $url ) {
		if ( ! is_string( $url ) ) {
			return $url;
		}

		$normalized = self::replace_host( $url, self::MIRROR_HOST, self::PRIMARY_HOST );
		return self::replace_host( $normalized, self::DIRECT_HOST, self::PRIMARY_HOST );
	}

	/**
	 * Rewrites primary-domain URLs to the mirror host during mirror requests.
	 *
	 * @param mixed $url Candidate URL.
	 * @return mixed
	 */
	public static function mirror_url( $url ) {
		if ( ! self::is_mirror() || ! is_string( $url ) ) {
			return $url;
		}

		return self::replace_host( $url, self::PRIMARY_HOST, self::MIRROR_HOST );
	}

	/**
	 * Rewrites primary-domain URLs inside REST API payloads on mirror requests.
	 *
	 * @param mixed $response  REST response object.
	 * @param mixed ...$unused Unused hook arguments.
	 * @return mixed
	 */
	public static function filter_rest_response( $response, ...$unused ) {
		unset( $unused );

		if ( ! self::is_mirror() || ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) {
			return $response;
		}

		$response->set_data( self::rewrite_data( $response->get_data() ) );

		return $response;
	}

	/**
	 * Recursively rewrites URLs inside strings and arrays for mirror responses.
	 *
	 * @param mixed $value Arbitrary payload value.
	 * @return mixed
	 */
	public static function rewrite_data( $value ) {
		if ( is_string( $value ) ) {
			return self::mirror_url( $value );
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::rewrite_data( $item );
		}

		return $value;
	}

	/**
	 * Rewrites buffered HTML/text output for mirror requests while preserving primary canonical links.
	 *
	 * @param string $output Buffered response body.
	 * @return string
	 */
	public static function rewrite_output( string $output ): string {
		if ( ! self::is_mirror() || '' === $output || ! self::is_textual_response() ) {
			return $output;
		}

		$canonical_tags = array();
		$replaced       = preg_replace_callback(
			'#<link\b[^>]*\brel=(["\'])canonical\1[^>]*>#i',
			static function ( array $matches ) use ( &$canonical_tags ): string {
				$token                    = '___MANACOST_PRIMARY_CANONICAL_' . count( $canonical_tags ) . '___';
				$canonical_tags[ $token ] = self::replace_host( $matches[0], self::MIRROR_HOST, self::PRIMARY_HOST );

				return $token;
			},
			$output
		);
		if ( is_string( $replaced ) ) {
			$output = $replaced;
		}

		$output = self::replace_host( $output, self::PRIMARY_HOST, self::MIRROR_HOST );

		if ( self::is_robots_request() ) {
			$output = (string) preg_replace( '/^Sitemap:\s*https?:\/\/[^\r\n]+\R?/mi', '', $output );
		}

		if ( ! empty( $canonical_tags ) ) {
			$output = strtr( $output, $canonical_tags );
		}

		return $output;
	}

	/**
	 * Replaces host variants (including JSON-escaped URLs) in a string.
	 *
	 * @param string $value Input string.
	 * @param string $from  Source host.
	 * @param string $to    Destination host.
	 * @return string
	 */
	private static function replace_host( string $value, string $from, string $to ): string {
		$replacements = array(
			'https://www.' . $from     => 'https://www.' . $to,
			'http://www.' . $from      => 'https://www.' . $to,
			'https://' . $from         => 'https://' . $to,
			'http://' . $from          => 'https://' . $to,
			'//www.' . $from           => '//www.' . $to,
			'//' . $from               => '//' . $to,
			'https:\\/\\/www.' . $from => 'https:\\/\\/www.' . $to,
			'http:\\/\\/www.' . $from  => 'https:\\/\\/www.' . $to,
			'https:\\/\\/' . $from     => 'https:\\/\\/' . $to,
			'http:\\/\\/' . $from      => 'https:\\/\\/' . $to,
		);

		return strtr( $value, $replacements );
	}

	/**
	 * Checks whether the current HTTP response has a textual Content-Type.
	 *
	 * @return bool
	 */
	private static function is_textual_response(): bool {
		foreach ( headers_list() as $header ) {
			if ( 0 !== stripos( $header, 'Content-Type:' ) ) {
				continue;
			}

			return (bool) preg_match( '#(?:text/|application/(?:json|ld\+json|javascript|xml|xhtml\+xml))#i', $header );
		}

		return true;
	}

	/**
	 * Returns the normalized URL path for the current request.
	 *
	 * @return string
	 */
	private static function current_request_path(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed strictly via wp_parse_url( PHP_URL_PATH ).
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = wp_parse_url( $uri, PHP_URL_PATH );

		return is_string( $path ) ? $path : '';
	}

	/**
	 * Checks whether the current request is for /robots.txt.
	 *
	 * @return bool
	 */
	private static function is_robots_request(): bool {
		return '/robots.txt' === self::current_request_path();
	}
}

if ( function_exists( 'add_action' ) ) {
	Manacost_Domain_Mirror::bootstrap();
}
