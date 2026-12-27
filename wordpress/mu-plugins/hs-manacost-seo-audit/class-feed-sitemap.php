<?php
/**
 * Keep IndexPilot's page sitemap in sync with the two dynamic listings.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Observe the rendered results instead of repeating the feed plugins' visibility queries. */
final class HS_Manacost_SEO_Feed_Sitemap {
	private const HOST  = 'https://hs-manacost.ru';
	private const MAP   = '/sitemap-pt-page-1.xml';
	private const NEWS  = '/lenta-sajta-hearthstone/';
	private const DECKS = '/hearthstone-top-decks/';

	/** Only the public primary host owns sitemap dates. */
	private static function available(): bool {
		return 'production' === wp_get_environment_type() && self::HOST === home_url()
			&& ( ! class_exists( 'Manacost_Domain_Mirror' ) || ! Manacost_Domain_Mirror::is_mirror() )
			&& '1' === (string) get_option( 'blog_public' );
	}

	/** Exact path, including any query string so variants cannot change the dates. */
	private static function request(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only to literal public routes.
		return isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	}

	/**
	 * Cache a new public timestamp only when the listing advances.
	 *
	 * @param string $key Cache key.
	 * @param int    $stamp Unix timestamp.
	 */
	private static function remember( string $key, int $stamp ): void {
		if ( $stamp > 0 && $stamp <= time() && $stamp > (int) get_transient( $key ) ) {
			set_transient( $key, $stamp, 30 * DAY_IN_SECONDS );
		}
	}

	/**
	 * The deck shortcode supplies the publication time of its first visible card.
	 *
	 * @param int $stamp Feed timestamp.
	 */
	public static function deck( int $stamp ): void {
		if ( self::DECKS === self::request() && self::available() && ! is_user_logged_in() && ! is_preview() ) {
			self::remember( 'hs_seo_decks_lastmod', $stamp );
		}
	}

	/**
	 * Use only public articles actually included on the first page.
	 *
	 * @param WP_Post[] $posts Latest and regular rows.
	 */
	public static function news( array $posts ): void {
		if ( self::NEWS !== self::request() || ! self::available() || is_user_logged_in() || is_preview() ) {
			return;
		}
		$latest = 0;
		foreach ( $posts as $post ) {
			if ( '' === $post->post_password ) {
				$latest = max( $latest, (int) get_post_time( 'U', true, $post ), (int) get_post_modified_time( 'U', true, $post ) );
			}
		}
		self::remember( 'hs_seo_news_lastmod', $latest );
	}

	/** Observe visible rows on the feed, or capture IndexPilot XML before parse_request priority 1. */
	public static function start(): void {
		$request = self::request();
		if ( self::NEWS === $request ) {
			add_action( 'hs_site_feed_visible_posts', array( self::class, 'news' ) );
			return;
		}
		$path = explode( '?', $request, 2 )[0];
		if ( ! in_array( $path, array( '/sitemap.xml', self::MAP ), true ) || ! self::available() ) {
			return;
		}
		$dates = array(
			self::NEWS  => (int) get_transient( 'hs_seo_news_lastmod' ),
			self::DECKS => (int) get_transient( 'hs_seo_decks_lastmod' ),
		);
		if ( '/sitemap.xml' === $path ) {
			$dates = array( self::MAP => max( $dates ) );
		}
		ob_start(
			static function ( string $xml ) use ( $dates ): string {
				foreach ( $dates as $route => $stamp ) {
					if ( $stamp <= 0 || $stamp > time() ) {
						continue;
					}
					$loc = preg_quote( self::HOST . $route, '~' );
					$xml = preg_replace_callback(
						'~(<loc>' . $loc . '</loc>\s*<lastmod>)([^<]{10,35})(</lastmod>)~',
						static function ( array $parts ) use ( $stamp ): string {
							$existing = strtotime( $parts[2] );
							return false !== $existing && $existing < $stamp ? $parts[1] . gmdate( 'c', $stamp ) . $parts[3] : $parts[0];
						},
						$xml,
						1
					) ?? $xml;
				}
				return $xml;
			}
		);
	}
}
