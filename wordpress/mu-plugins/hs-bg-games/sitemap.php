<?php
/**
 * Battlegrounds games: XML sitemap, robots.txt discovery and IndexNow notifications.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exposes indexable landing pages (/battleground/games/, qualifying minion-type pages and
 * qualifying hero pages) in /sitemap-bg-games.xml, advertises it in robots.txt on the public
 * primary host and queues IndexNow pings through IndexPilot when landings change or once a day.
 */
final class HS_BG_Games_Sitemap {

	public const PATH            = '/sitemap-bg-games.xml';
	public const INDEXNOW_OPTION = 'hs_bg_games_indexnow';

	private const INDEXNOW_HOOK = 'indexpilot_indexnow_send';

	/** Hook registration. */
	public static function register(): void {
		// After Manacost_Domain_Mirror (-1000) and IndexPilot Sitemap Router (1).
		add_action( 'parse_request', array( self::class, 'serve' ), 2 );
		// After IndexPilot (20) and before Manacost_Domain_Mirror (1000), which strips Sitemap lines on the mirror.
		add_filter( 'robots_txt', array( self::class, 'robots' ), 30, 2 );
	}

	/** Public URL of the Battlegrounds games sitemap. */
	public static function url(): string {
		return home_url( self::PATH );
	}

	/**
	 * Whether a request URI targets this sitemap.
	 *
	 * @param string $request_uri Raw request URI.
	 */
	public static function matches( string $request_uri ): bool {
		$path = wp_parse_url( $request_uri, PHP_URL_PATH );
		return self::PATH === $path;
	}

	/**
	 * Sitemap XML of every indexable landing page, or null when the feed has no games.
	 *
	 * @param list<array<string, mixed>> $games Stored games.
	 */
	public static function xml( array $games ): ?string {
		$entries = HS_BG_Games_Meta::landings( $games );
		if ( array() === $entries ) {
			return null;
		}
		$lines = array(
			'<?xml version="1.0" encoding="UTF-8"?>',
			'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
		);
		foreach ( $entries as $entry ) {
			$loc = htmlspecialchars( $entry['url'], ENT_XML1 | ENT_QUOTES, 'UTF-8' );
			if ( '' === $loc ) {
				continue;
			}
			$lines[] = "\t<url>";
			$lines[] = "\t\t<loc>" . $loc . '</loc>';
			if ( $entry['lastmod'] > 0 ) {
				$lines[] = "\t\t<lastmod>" . gmdate( 'c', $entry['lastmod'] ) . '</lastmod>';
			}
			$lines[] = "\t</url>";
		}
		$lines[] = '</urlset>';
		return implode( "\n", $lines ) . "\n";
	}

	/** Whether the site is open to indexing and not the staging host. */
	public static function is_public(): bool {
		if ( '0' === (string) get_option( 'blog_public' ) ) {
			return false;
		}
		return ! function_exists( 'wp_get_environment_type' ) || 'staging' !== wp_get_environment_type();
	}

	/** Serve /sitemap-bg-games.xml directly without rewrite rules. */
	public static function serve(): void {
		if ( HS_BG_Games_Page::disabled() || ! self::is_public() ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared strictly against PATH.
		if ( ! self::matches( $uri ) ) {
			return;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && Manacost_Domain_Mirror::is_mirror() ) {
			return;
		}
		$xml = self::xml( HS_BG_Games_Sync::feed()['games'] );
		if ( null === $xml ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML values escaped with ENT_XML1 in xml().
		exit;
	}

	/**
	 * Advertise the sitemap in robots.txt on public hosts when the feed has games.
	 *
	 * @param mixed $output    Robots.txt content.
	 * @param mixed $is_public Whether the site is open to search engines.
	 */
	public static function robots( $output, $is_public ): string {
		$text = is_string( $output ) ? $output : '';
		if ( ! $is_public || ! self::is_public() || HS_BG_Games_Page::disabled() || array() === HS_BG_Games_Sync::feed()['games'] ) {
			return $text;
		}
		$line = 'Sitemap: ' . self::url();
		if ( false !== strpos( $text, $line ) ) {
			return $text;
		}
		return '' === trim( $text ) ? $line . "\n" : rtrim( $text ) . "\n" . $line . "\n";
	}

	/**
	 * Queue changed or daily-refreshed landing URLs into IndexPilot's IndexNow queue.
	 *
	 * Returns how many URLs were queued (0 when IndexNow is unavailable, disabled or already fresh).
	 *
	 * @param list<array<string, mixed>> $games    Stored games.
	 * @param object|null                $notifier Optional IndexPilot notifier (tests).
	 * @param int|null                   $now      Optional timestamp (tests).
	 */
	public static function notify( array $games, ?object $notifier = null, ?int $now = null ): int {
		if ( HS_BG_Games_Page::disabled() || ! self::is_public() ) {
			return 0;
		}
		$current = array_column( HS_BG_Games_Meta::landings( $games ), 'url' );
		if ( array() === $current ) {
			return 0;
		}
		$notifier ??= self::notifier();
		if ( null === $notifier || ! method_exists( $notifier, 'enabled' ) || ! method_exists( $notifier, 'queue' ) || ! $notifier->enabled() ) {
			return 0;
		}
		$queue = $notifier->queue();
		if ( ! is_object( $queue ) || ! method_exists( $queue, 'add' ) ) {
			return 0;
		}
		$time  = $now ?? time();
		$state = self::state();
		$full  = $time - $state['at'] >= DAY_IN_SECONDS;
		$added = array_values( array_diff( $current, $state['urls'] ) );
		$send  = $full ? $current : ( array() === $added ? array() : array_values( array_unique( array_merge( array( HS_BG_Games_Page::url() ), $added ) ) ) );
		if ( array() === $send ) {
			return 0;
		}
		foreach ( $send as $url ) {
			$queue->add( $url );
		}
		if ( ! wp_next_scheduled( self::INDEXNOW_HOOK ) ) {
			wp_schedule_single_event( $time + MINUTE_IN_SECONDS, self::INDEXNOW_HOOK );
		}
		update_option(
			self::INDEXNOW_OPTION,
			array(
				'at'   => $full ? $time : $state['at'],
				'urls' => $full ? $current : array_values( array_unique( array_merge( $state['urls'], $added ) ) ),
			),
			false
		);
		return count( $send );
	}

	/**
	 * Last notification timestamp and already-notified landing URLs.
	 *
	 * @return array{at: int, urls: list<string>}
	 */
	private static function state(): array {
		$stored = get_option( self::INDEXNOW_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array(
				'at'   => 0,
				'urls' => array(),
			);
		}
		$urls = is_array( $stored['urls'] ?? null ) ? array_values( array_filter( array_map( 'strval', $stored['urls'] ), static fn( string $url ): bool => '' !== $url ) ) : array();
		return array(
			'at'   => (int) ( $stored['at'] ?? 0 ),
			'urls' => $urls,
		);
	}

	/** Active IndexPilot IndexNow notifier, or null when the plugin is absent. */
	private static function notifier(): ?object {
		$factory = array( 'IndexPilot\\Plugin', 'instance' );
		if ( ! is_callable( $factory ) ) {
			return null;
		}
		$plugin = $factory();
		if ( ! is_object( $plugin ) || ! method_exists( $plugin, 'indexnow' ) ) {
			return null;
		}
		$notifier = $plugin->indexnow();
		return is_object( $notifier ) ? $notifier : null;
	}
}
