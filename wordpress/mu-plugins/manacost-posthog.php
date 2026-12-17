<?php
/**
 * Plugin Name: PostHog bridge
 * Description: Optional, consent-based PostHog events next to Plausible: site_visit for D1/D7/D30 retention and goals. Off until configured.
 *
 * @package Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the PostHog bridge from Manacost_Plausible_Analytics::render_tracker(), so every gate that
 * removes the Plausible tracker (staging, previews, account pages, galleries) also removes PostHog.
 *
 * Configuration, off unless one of these is present:
 *   1. A JSON file outside the repository, /etc/hs-manacost-posthog/<environment>.json (root:koloda 640):
 *      {"enabled": true, "key": "phc_...", "host": "https://eu.i.posthog.com"}
 *      Removing the file or setting "enabled": false switches PostHog off without a deploy;
 *      purge the page cache and the CDN afterwards, cached pages keep the old markup until then.
 *   2. Or constants in wp-config.php, which take priority over the file:
 *      define( 'MANACOST_POSTHOG_ENABLED', true );
 *      define( 'MANACOST_POSTHOG_KEY', 'phc_...' );   // Public project token, not a personal API key.
 *      define( 'MANACOST_POSTHOG_HOST', 'https://eu.i.posthog.com' ); // Optional; EU Cloud by default.
 */
final class Manacost_PostHog {

	/** Section names sent with every event; paths are never sent. */
	private const SECTIONS = array(
		'#^/battleground/strategies/#'                    => 'bg_strategies',
		'#^/battleground/#'                               => 'bg',
		'#^/(?:standard/)?meta/|^/vs-radar/|^/matchups/#' => 'meta',
		'#^/archetypes/#'                                 => 'archetypes',
		'#^/(?:hearthstone-top-decks|deck|standard|volnyj)/#' => 'decks',
		'#^/arena(?:-decks)?/#'                           => 'arena',
		'#^/(?:library|expansions)/#'                     => 'cards',
		'#^/viprazdel/#'                                  => 'vip',
		'#^/(?:lenta-sajta-hearthstone|category)/#'       => 'feed',
	);

	/** Text present in both inline scripts; page optimizers must leave them as printed. */
	private const MARKER = 'hsPostHogConfig';

	/** PostHog EU Cloud ingestion host. */
	public const DEFAULT_HOST = 'https://eu.i.posthog.com';

	/**
	 * Returns the validated configuration, or null when PostHog is off.
	 *
	 * @return array{key: string, host: string}|null
	 */
	public static function config(): ?array {
		$settings = self::settings();
		if ( true !== $settings['enabled'] ) {
			return null;
		}
		$key  = $settings['key'];
		$host = rtrim( '' === $settings['host'] ? self::DEFAULT_HOST : $settings['host'], '/' );
		if ( ! preg_match( '/^phc_[A-Za-z0-9_-]{20,80}$/D', $key ) || ! preg_match( '#^https://[a-z0-9.-]+(?::\d{2,5})?(?:/[a-z0-9_-]+)*$#D', $host ) ) {
			return null;
		}

		return array(
			'key'  => $key,
			'host' => $host,
		);
	}

	/**
	 * Raw settings from wp-config constants or the server file.
	 *
	 * @return array{enabled: mixed, key: string, host: string}
	 */
	private static function settings(): array {
		if ( defined( 'MANACOST_POSTHOG_ENABLED' ) ) {
			return array(
				'enabled' => MANACOST_POSTHOG_ENABLED,
				'key'     => defined( 'MANACOST_POSTHOG_KEY' ) ? (string) MANACOST_POSTHOG_KEY : '',
				'host'    => defined( 'MANACOST_POSTHOG_HOST' ) ? (string) MANACOST_POSTHOG_HOST : '',
			);
		}

		static $from_file = null;
		if ( null === $from_file ) {
			$from_file = array(
				'enabled' => false,
				'key'     => '',
				'host'    => '',
			);
			$file      = self::settings_file();
			$data      = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local server file.
			if ( is_array( $data ) ) {
				$from_file = array(
					'enabled' => $data['enabled'] ?? false,
					'key'     => is_string( $data['key'] ?? null ) ? $data['key'] : '',
					'host'    => is_string( $data['host'] ?? null ) ? $data['host'] : '',
				);
			}
		}

		return $from_file;
	}

	/** Server settings file for this environment. */
	private static function settings_file(): string {
		if ( defined( 'MANACOST_POSTHOG_CONFIG_FILE' ) ) {
			return (string) MANACOST_POSTHOG_CONFIG_FILE;
		}
		$environment = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';

		return '/etc/hs-manacost-posthog/' . preg_replace( '/[^a-z]/', '', $environment ) . '.json';
	}

	/** Section of the current request, from the path and WordPress conditionals. */
	public static function section(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against fixed patterns, never printed.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$path = '' === $path ? '/' : strtolower( $path );

		foreach ( self::SECTIONS as $pattern => $name ) {
			if ( preg_match( $pattern, $path ) ) {
				return $name;
			}
		}
		if ( is_front_page() || is_home() ) {
			return 'home';
		}
		if ( is_singular( 'post' ) ) {
			return 'article';
		}
		if ( is_search() ) {
			return 'search';
		}
		if ( is_404() ) {
			return 'not_found';
		}
		if ( is_page() ) {
			return 'page';
		}

		return 'other';
	}

	/** Keeps the inline config and bridge out of WP Rocket and Perfmatters delay, defer and minify. */
	public static function boot(): void {
		foreach ( array( 'rocket_delay_js_exclusions', 'rocket_excluded_inline_js_content', 'rocket_exclude_defer_js', 'perfmatters_delay_js_exclusions', 'perfmatters_defer_js_exclusions', 'perfmatters_minify_js_exclusions' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'exclude_from_optimizers' ) );
		}
	}

	/**
	 * Adds the marker to an optimizer exclusion list.
	 *
	 * @param mixed $exclusions Existing exclusions.
	 * @return array<int, mixed>
	 */
	public static function exclude_from_optimizers( $exclusions ): array {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		return array_values( array_unique( array_merge( $exclusions, array( self::MARKER ) ) ) );
	}

	/** Prints the configuration and the bridge before the Plausible tracker. */
	public static function render(): void {
		$config = self::config();
		// Editors and readers with an account are not tracked, so no event can be tied to an account.
		if ( null === $config || is_user_logged_in() ) {
			return;
		}

		$bridge = __DIR__ . '/manacost-posthog/bridge.js';
		if ( ! is_readable( $bridge ) ) {
			return;
		}

		$payload = wp_json_encode(
			array(
				'key'     => $config['key'],
				'host'    => $config['host'],
				'section' => self::section(),
			),
			JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
		);

		echo "\n<style id=\"hs-analytics-consent-css\">#hs-analytics-consent{position:fixed;inset:auto 12px 12px 12px;z-index:99999;max-width:560px;margin:0 auto;padding:12px 14px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:#1f2430;color:#fff;font:14px/1.4 system-ui,sans-serif;border-radius:8px;box-shadow:0 4px 16px rgba(0,0,0,.25)}#hs-analytics-consent p{margin:0;flex:1 1 100%}#hs-analytics-consent a{color:#9ecbff}#hs-analytics-consent button{min-height:40px;padding:6px 16px;border:0;border-radius:6px;font:inherit;cursor:pointer}#hs-analytics-consent button:first-of-type{background:#f2b705;color:#111}#hs-analytics-consent button:last-of-type{background:#3a4152;color:#fff}#hs-analytics-consent :focus-visible,.hs-analytics-settings:focus-visible{outline:2px solid #9ecbff;outline-offset:2px}.hs-analytics-settings{padding:0;border:0;background:none;color:inherit;font:inherit;text-decoration:underline;cursor:pointer}.hs-analytics-settings--floating{position:fixed;left:8px;bottom:8px;z-index:99998;padding:4px 10px;border-radius:12px;background:#1f2430;color:#fff;font:12px/1.4 system-ui,sans-serif;text-decoration:none;opacity:.85}</style>\n";
		echo '<script>window.hsPostHogConfig=' . $payload . ";</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with hex-escaped tags.
		echo '<script>' . file_get_contents( $bridge ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- static file from this repository.
	}
}

Manacost_PostHog::boot();
