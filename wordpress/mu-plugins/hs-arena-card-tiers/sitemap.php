<?php
/**
 * Arena card tier list: the sitemap of the pages and its robots.txt line.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lists the overview and every class page that has cards, on the open primary host only.
 */
final class HS_Arena_Card_Tiers_Sitemap {

	public const SITEMAP_PATH = '/sitemap-arena-card-tiers.xml';

	/** Hook registration. */
	public static function register(): void {
		// After Manacost_Domain_Mirror::redirect_mirror_sitemaps (-1000), which redirects .com sitemaps to .ru.
		add_action( 'parse_request', array( self::class, 'serve_sitemap' ), 10 );
		// After AIOSEO (10000), which rebuilds robots.txt and drops every Sitemap line but its own.
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 10010, 2 );
	}

	/** Serve the sitemap of the pages with cards on the primary public host. */
	public static function serve_sitemap(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared strictly against the constant sitemap path.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( self::SITEMAP_PATH !== $path || ! self::sitemap_enabled() ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo self::sitemap_xml(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built from esc_url() and gmdate().
		exit;
	}

	/** The overview and every class page that has cards, with the collection time. */
	public static function sitemap_xml(): string {
		$stored  = HS_Arena_Card_Tiers_Sync::stored();
		$lastmod = $stored['fetched_at'] > 0 ? "\n\t\t<lastmod>" . gmdate( 'c', $stored['fetched_at'] ) . '</lastmod>' : '';
		$urls    = '';
		foreach ( array_merge( array( 'all' ), array_keys( HS_Arena_Card_Tiers_Data::CLASSES ) ) as $page ) {
			if ( array() !== HS_Arena_Card_Tiers_Data::for_page( $stored['cards'], $page ) ) {
				$urls .= "\t<url>\n\t\t<loc>" . esc_url( HS_Arena_Card_Tiers_Page::url( $page ) ) . '</loc>' . $lastmod . "\n\t</url>\n";
			}
		}
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" . $urls . "</urlset>\n";
	}

	/**
	 * Advertise the sitemap in robots.txt on the canonical public host only.
	 *
	 * @param mixed $output    Robots.txt content.
	 * @param mixed $is_public Whether search engines are allowed.
	 */
	public static function robots_txt( $output, $is_public ): string {
		$output = is_string( $output ) ? $output : '';
		if ( ! $is_public || ! self::sitemap_enabled() ) {
			return $output;
		}
		$line = 'Sitemap: ' . home_url( self::SITEMAP_PATH );
		return str_contains( $output, $line ) ? $output : rtrim( $output ) . "\n" . $line . "\n";
	}

	/** Whether the sitemap may be served and advertised on the current host. */
	private static function sitemap_enabled(): bool {
		if ( HS_Arena_Card_Tiers_Page::disabled() || array() === HS_Arena_Card_Tiers_Sync::stored()['cards'] ) {
			return false;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && Manacost_Domain_Mirror::is_mirror() ) {
			return false;
		}
		return '0' !== (string) get_option( 'blog_public', '1' );
	}
}
