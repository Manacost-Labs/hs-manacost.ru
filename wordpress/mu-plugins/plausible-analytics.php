<?php
/**
 * Plugin Name: Plausible Analytics
 * Description: Adds Plausible tracking, article metadata, read-depth events and Koloda redirects for hs-manacost.ru.
 *
 * @package Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Self-hosted Plausible tracker, article reading events and server-side Koloda redirect events. */
final class Manacost_Plausible_Analytics {

	private const DOMAIN               = 'hs-manacost.ru';
	private const TRACKER_SRC          = 'https://hs-manacost.ru/mca/script.js';
	private const TRACKER_API          = 'https://hs-manacost.ru/mca/event';
	private const LOCAL_EVENT_ENDPOINT = 'http://127.0.0.1:8000/api/event';
	/**
	 * Whether this request already reported its Koloda redirect.
	 *
	 * @var bool
	 */
	private static bool $tracked_koloda_redirect = false;

	/** Registers tracker output and redirect tracking. */
	public static function bootstrap(): void {
		add_action( 'wp_head', array( __CLASS__, 'render_tracker' ), 20 );
		add_action( 'redirection_visit', array( __CLASS__, 'track_redirection_visit' ), 20, 3 );
		add_filter( 'wp_redirect', array( __CLASS__, 'track_koloda_redirect' ), 1, 2 );
	}

	/** Prints the tracker with page metadata and, on articles, the reading events. */
	public static function render_tracker(): void {
		if ( is_admin() ) {
			return;
		}

		// Optional PostHog bridge; off unless configured. It must run before any window.plausible stub.
		if ( class_exists( 'Manacost_PostHog' ) ) {
			Manacost_PostHog::render();
		}

		$props = self::content_props();
		$attrs = array(
			'defer'       => true,
			'data-domain' => self::DOMAIN,
			'data-api'    => self::TRACKER_API,
			'src'         => self::TRACKER_SRC,
		);

		// Only public article rubrics. No account data, search text or per-reader markup in cached HTML.
		if ( ! is_search() && ! is_404() && ! ( function_exists( 'hs_manacost_reader_is_account_request' ) && hs_manacost_reader_is_account_request() ) ) {
			$attrs['data-reading-kind'] = $props['content_type'];
			if ( is_singular( 'post' ) && get_queried_object_id() ) {
				$terms                        = get_the_category( get_queried_object_id() );
				$attrs['data-reading-topics'] = implode( ' ', wp_list_pluck( $terms, 'slug' ) );
			}
			$reading = 'plausible-analytics/reading.js';
			wp_enqueue_script( 'hs-reading-time', plugins_url( $reading, __FILE__ ), array(), (string) filemtime( __DIR__ . '/' . $reading ), true );
		}

		foreach ( $props as $name => $value ) {
			if ( '' !== $value ) {
				$attrs[ 'event-' . $name ] = $value;
			}
		}

		echo "\n" . '<script' . self::html_attrs( $attrs ) . '></script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html_attrs() escapes every name and value.

		// Share the existing tracker gate, including staging, previews and account exclusions.
		if ( is_singular() || ( class_exists( 'HS_BG_Games_Page' ) && HS_BG_Games_Page::current() > 0 ) ) {
			$path = 'hs-manacost-seo-audit/events.js';
			wp_enqueue_script( 'hs-public-actions', plugins_url( $path, __FILE__ ), array(), (string) filemtime( __DIR__ . '/' . $path ), true );
		}

		if ( is_singular( 'post' ) ) {
			self::render_koloda_click_script( $props );
		}
	}

	/**
	 * Reports a redirect to the legacy Koloda domain once per request.
	 *
	 * @param string $location Redirect target.
	 * @param int    $status   HTTP status.
	 * @return string Unchanged target.
	 */
	public static function track_koloda_redirect( $location, $status ) {
		if ( self::$tracked_koloda_redirect ) {
			return $location;
		}

		self::maybe_track_koloda_redirect( $location, $status );

		return $location;
	}

	/**
	 * Reports Redirection plugin visits that lead to the legacy Koloda domain.
	 *
	 * @param object $redirect Redirection item.
	 * @param string $url      Requested path.
	 * @param string $target   Redirect target.
	 */
	public static function track_redirection_visit( $redirect, $url, $target ): void {
		$status = method_exists( $redirect, 'get_action_code' ) ? (int) $redirect->get_action_code() : 0;
		// The raw path keeps percent-encoded Cyrillic slugs; clean_prop() normalizes what is sent.
		$request    = $_SERVER['REQUEST_URI'] ?? '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$source_url = home_url( $url ? $url : $request );

		self::maybe_track_koloda_redirect( $target, $status, $source_url );
	}

	/**
	 * Sends the server-side event when the redirect target is the legacy Koloda host.
	 *
	 * @param string      $location   Redirect target.
	 * @param int         $status     HTTP status.
	 * @param string|null $source_url Source URL, or the current request.
	 */
	private static function maybe_track_koloda_redirect( $location, $status, ?string $source_url = null ): void {
		$host = wp_parse_url( $location, PHP_URL_HOST );

		if ( ! $host && str_starts_with( $location, '//' ) ) {
			$host = wp_parse_url( 'https:' . $location, PHP_URL_HOST );
		}

		$host = strtolower( (string) $host );

		if ( 'kolodahearthstone.ru' !== $host && 'www.kolodahearthstone.ru' !== $host ) {
			return;
		}

		if ( null === $source_url ) {
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- percent-encoded path; clean_prop() normalizes what is sent.
			$source_url  = home_url( $request_uri ? $request_uri : '/' );
		}

		$path = wp_parse_url( $source_url, PHP_URL_PATH );
		$path = $path ? $path : '/';

		self::send_server_event(
			'Koloda Redirect',
			$source_url,
			array(
				'source_path'     => self::clean_prop( $path, 240 ),
				'target_host'     => self::clean_prop( $host, 120 ),
				'target_url'      => self::clean_prop( $location, 300 ),
				'redirect_status' => (string) absint( $status ),
			)
		);

		self::$tracked_koloda_redirect = true;
	}

	/**
	 * Collects the page metadata sent with every pageview.
	 *
	 * @return array<string, string>
	 */
	private static function content_props(): array {
		$props = array(
			'content_type'     => self::content_type(),
			'post_type'        => is_singular() ? (string) get_post_type() : '',
			'author'           => '',
			'primary_category' => '',
			'categories'       => '',
			'tags'             => '',
		);

		if ( ! is_singular() ) {
			return array_filter( $props, static fn( $value ) => '' !== $value );
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return array_filter( $props, static fn( $value ) => '' !== $value );
		}

		$author_id = (int) get_post_field( 'post_author', $post_id );
		if ( $author_id ) {
			$props['author'] = self::clean_prop( get_the_author_meta( 'display_name', $author_id ), 120 );
		}

		$categories = self::term_names( $post_id, 'category', 8 );
		$tags       = self::term_names( $post_id, 'post_tag', 16 );

		if ( $categories ) {
			$props['primary_category'] = self::clean_prop( $categories[0], 120 );
			$props['categories']       = self::clean_prop( implode( ', ', $categories ), 240 );
		}

		if ( $tags ) {
			$props['tags'] = self::clean_prop( implode( ', ', $tags ), 240 );
		}

		return array_filter( $props, static fn( $value ) => '' !== $value );
	}

	/** Classifies the current request for analytics. */
	private static function content_type(): string {
		if ( is_singular( 'post' ) ) {
			return 'article';
		}
		if ( is_page() ) {
			return 'page';
		}
		if ( is_front_page() || is_home() ) {
			return 'home';
		}
		if ( is_category() ) {
			return 'category_archive';
		}
		if ( is_tag() ) {
			return 'tag_archive';
		}
		if ( is_search() ) {
			return 'search';
		}
		if ( is_404() ) {
			return '404';
		}
		if ( is_archive() ) {
			return 'archive';
		}

		return 'other';
	}

	/**
	 * Returns unique, cleaned term names of one taxonomy.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy name.
	 * @param int    $limit    Maximum number of names.
	 * @return array<int, string>
	 */
	private static function term_names( int $post_id, string $taxonomy, int $limit ): array {
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return array();
		}

		$names = array();
		foreach ( $terms as $term ) {
			$names[] = self::clean_prop( $term->name, 80 );
		}

		return array_slice( array_values( array_filter( array_unique( $names ) ) ), 0, $limit );
	}

	/**
	 * Prints the article's Koloda click handler. Reading events share the clock in reading.js.
	 *
	 * @param array<string, string> $props Page metadata.
	 */
	private static function render_koloda_click_script( array $props ): void {
		// Hex-escaped tags keep the JSON inert inside the script element.
		$payload = wp_json_encode( $props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );

		echo "<script>\n";
		echo "(function(){\n";
		echo "function run(){\n";
		echo "var baseProps={$payload};\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with hex-escaped tags.
		echo "window.plausible=window.plausible||function(){(window.plausible.q=window.plausible.q||[]).push(arguments)};\n";
		echo "function copy(extra){var out={},k;for(k in baseProps){if(Object.prototype.hasOwnProperty.call(baseProps,k)){out[k]=String(baseProps[k]);}}for(k in extra){if(Object.prototype.hasOwnProperty.call(extra,k)){out[k]=String(extra[k]);}}return out;}\n";
		echo "function send(name,props){window.plausible(name,{props:copy(props||{})});}\n";
		echo "document.addEventListener('click',function(event){var link=event.target&&event.target.closest?event.target.closest('a[href]'):null;if(!link)return;var url;try{url=new URL(link.href,window.location.href);}catch(e){return;}if(url.hostname==='kolodahearthstone.ru'||url.hostname==='www.kolodahearthstone.ru'){send('Koloda Click',{source_path:window.location.pathname,target_host:url.hostname,target_url:url.href});}},true);\n";
		echo "}\n";
		echo "if(document.prerendering){document.addEventListener('prerenderingchange',run,{once:true});}else{run();}\n";
		echo "})();\n";
		echo "</script>\n";
	}

	/**
	 * Posts one event to the local Plausible API without blocking the reader for long.
	 *
	 * @param string                $name  Event name.
	 * @param string                $url   Page URL.
	 * @param array<string, string> $props Event properties.
	 */
	private static function send_server_event( string $name, string $url, array $props ): void {
		$body = array(
			'n' => $name,
			'u' => $url,
			'd' => self::DOMAIN,
			'r' => isset( $_SERVER['HTTP_REFERER'] ) ? self::clean_prop( wp_unslash( $_SERVER['HTTP_REFERER'] ), 300 ) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_prop() strips tags and bounds length.
			'p' => $props,
		);

		wp_remote_post(
			self::LOCAL_EVENT_ENDPOINT,
			array(
				'blocking'    => true,
				'timeout'     => 1,
				'redirection' => 0,
				'headers'     => self::event_headers(),
				'body'        => (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			)
		);
	}

	/**
	 * Forwards the reader's user agent and IP so Plausible counts the right visitor.
	 *
	 * @return array<string, string>
	 */
	private static function event_headers(): array {
		$headers = array(
			'Content-Type' => 'text/plain',
			'Host'         => 'stats.hs-manacost.ru',
		);

		if ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$headers['User-Agent'] = self::clean_prop( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ), 300 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_prop() strips tags and bounds length.
		}

		$ip = self::client_ip();
		if ( '' !== $ip ) {
			$headers['X-Forwarded-For']  = $ip;
			$headers['X-Real-IP']        = $ip;
			$headers['CF-Connecting-IP'] = $ip;
		}

		return $headers;
	}

	/** Returns the first valid client IP from the proxy chain. */
	private static function client_ip(): string {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $key ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}

			$value = trim( (string) wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- accepted only if FILTER_VALIDATE_IP passes.
			if ( 'HTTP_X_FORWARDED_FOR' === $key ) {
				$value = trim( explode( ',', $value )[0] );
			}

			if ( filter_var( $value, FILTER_VALIDATE_IP ) ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Builds escaped HTML attributes; true renders a boolean attribute.
	 *
	 * @param array<string, string|bool> $attrs Attributes.
	 */
	private static function html_attrs( array $attrs ): string {
		$html = '';
		foreach ( $attrs as $name => $value ) {
			if ( true === $value ) {
				$html .= ' ' . esc_attr( $name );
				continue;
			}
			$html .= ' ' . esc_attr( $name ) . '="' . esc_attr( (string) $value ) . '"';
		}

		return $html;
	}

	/**
	 * Strips markup and whitespace runs and bounds the length of one property.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Maximum length in characters.
	 */
	private static function clean_prop( $value, int $max ): string {
		$charset = get_bloginfo( 'charset' );
		$value   = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, $charset ? $charset : 'UTF-8' );
		$value   = wp_strip_all_tags( $value );
		$value   = preg_replace( '/\s+/u', ' ', trim( $value ) );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $max );
		}

		return substr( $value, 0, $max );
	}
}

require_once __DIR__ . '/plausible-analytics/covers.php';
Manacost_Cover_Events::boot();
Manacost_Plausible_Analytics::bootstrap();
