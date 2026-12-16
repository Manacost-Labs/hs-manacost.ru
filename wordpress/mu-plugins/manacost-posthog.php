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
 * Configuration in wp-config.php (all three are required; nothing is printed otherwise):
 *   define( 'MANACOST_POSTHOG_ENABLED', true );
 *   define( 'MANACOST_POSTHOG_KEY', 'phc_...' );                 // Public project token, not a personal API key.
 *   define( 'MANACOST_POSTHOG_HOST', 'https://hs-manacost.ru/ph' ); // Reverse proxy without the client IP, or the PostHog ingest host.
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

	/**
	 * Returns the validated configuration, or null when PostHog is off.
	 *
	 * @return array{key: string, host: string}|null
	 */
	public static function config(): ?array {
		if ( ! defined( 'MANACOST_POSTHOG_ENABLED' ) || true !== MANACOST_POSTHOG_ENABLED ) {
			return null;
		}
		$key  = defined( 'MANACOST_POSTHOG_KEY' ) ? (string) MANACOST_POSTHOG_KEY : '';
		$host = defined( 'MANACOST_POSTHOG_HOST' ) ? rtrim( (string) MANACOST_POSTHOG_HOST, '/' ) : '';
		if ( ! preg_match( '/^phc_[A-Za-z0-9_-]{20,80}$/D', $key ) || ! preg_match( '#^https://[a-z0-9.-]+(?::\d{2,5})?(?:/[a-z0-9_-]+)*$#D', $host ) ) {
			return null;
		}

		return array(
			'key'  => $key,
			'host' => $host,
		);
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

		echo "\n<style id=\"hs-analytics-consent-css\">#hs-analytics-consent{position:fixed;inset:auto 12px 12px 12px;z-index:99999;max-width:560px;margin:0 auto;padding:12px 14px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;background:#1f2430;color:#fff;font:14px/1.4 system-ui,sans-serif;border-radius:8px;box-shadow:0 4px 16px rgba(0,0,0,.25)}#hs-analytics-consent p{margin:0;flex:1 1 100%}#hs-analytics-consent a{color:#9ecbff}#hs-analytics-consent button{min-height:40px;padding:6px 16px;border:0;border-radius:6px;font:inherit;cursor:pointer}#hs-analytics-consent button:first-of-type{background:#f2b705;color:#111}#hs-analytics-consent button:last-of-type{background:#3a4152;color:#fff}</style>\n";
		echo '<script>window.hsPostHogConfig=' . $payload . ";</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with hex-escaped tags.
		echo '<script>' . file_get_contents( $bridge ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- static file from this repository.
	}
}
