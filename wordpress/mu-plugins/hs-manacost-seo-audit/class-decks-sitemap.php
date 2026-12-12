<?php
/**
 * Discovery of virtual deck class pages. IndexPilot already lists the parent page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A separate, primary-only sitemap for the same classes the router accepts. */
final class HS_Manacost_SEO_Decks_Sitemap {

	private const PATH = '/sitemap-deck-classes.xml';

	/** Run after the mirror redirect and the regular IndexPilot router. */
	public static function register(): void {
		add_action( 'parse_request', array( self::class, 'serve' ), 2 );
		add_filter( 'robots_txt', array( self::class, 'robots' ), 30, 2 );
	}

	/** Both the main host and the WordPress site must allow discovery. */
	private static function available(): bool {
		return 'production' === wp_get_environment_type()
			&& 'https://hs-manacost.ru' === home_url()
			&& ( ! class_exists( 'Manacost_Domain_Mirror' ) || ! Manacost_Domain_Mirror::is_mirror() )
			&& '1' === (string) get_option( 'blog_public' );
	}

	/**
	 * Append the discovery directive once, preserving other sitemap providers.
	 *
	 * @param string $output    Existing directives.
	 * @param bool   $is_public WordPress visibility flag.
	 */
	public static function robots( string $output, bool $is_public ): string {
		if ( ! $is_public || ! self::available() ) {
			return $output;
		}
		$line = 'Sitemap: ' . home_url( self::PATH );
		if ( str_contains( $output, $line ) ) {
			return $output;
		}
		return rtrim( $output ) . "\n" . $line . "\n";
	}

	/** No guessed lastmod dates or per-request lookups of individual decks. */
	public static function serve(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact path comparison only.
		if ( ! is_string( $uri ) || self::PATH !== explode( '?', $uri, 2 )[0] || ! self::available() ) {
			return;
		}

		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( array_keys( HS_Manacost_SEO_Decks_Routes::CLASSES ) as $slug ) {
			$info = HS_Manacost_SEO_Decks_Routes::class_info( $slug );
			if ( null !== $info ) {
				echo '<url><loc>' . esc_xml( $info['url'] ) . '</loc></url>' . "\n";
			}
		}
		echo '</urlset>' . "\n";
		exit;
	}
}
