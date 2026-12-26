<?php
/**
 * Archetypes: own sitemap /sitemap-archetypes.xml and its robots.txt line.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Base of HS_Archetypes_Seo: the sitemap lists both lists and the indexable archetype pages, on the public
 * primary host only.
 */
abstract class HS_Archetypes_Seo_Sitemap {

	public const SITEMAP_PATH = '/sitemap-archetypes.xml';

	// --- Sitemap ----------------------------------------------------------------------

	/** Serve /sitemap-archetypes.xml on the primary public host once a catalogue is stored. */
	public static function serve_sitemap(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared strictly against the constant sitemap path.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( self::SITEMAP_PATH !== $path || ! self::sitemap_enabled() ) {
			return;
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo self::sitemap_xml(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built from esc_url() and gmdate().
		exit;
	}

	/** Sitemap of both lists and every indexable archetype page. */
	public static function sitemap_xml(): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $format ) {
			$items = HS_Archetypes_Data::items( $format );
			if ( array() === $items ) {
				continue;
			}
			$xml .= self::entry( $format );
			uasort( $items, static fn( array $a, array $b ): int => $b['games'] <=> $a['games'] );
			foreach ( $items as $item ) {
				if ( HS_Archetypes_Data::indexable( $item ) ) {
					$xml .= self::entry( $format, (string) $item['slug'] );
				}
			}
		}
		return $xml . "</urlset>\n";
	}

	/**
	 * One canonical URL with the same modification date as its WebPage node.
	 *
	 * @param string $format Format key.
	 * @param string $slug   Empty for the list.
	 */
	private static function entry( string $format, string $slug = '' ): string {
		$url     = '' === $slug ? HS_Archetypes_Page::list_url( $format ) : HS_Archetypes_Page::detail_url( $format, $slug );
		$updated = HS_Archetypes_Data::modified( $format, $slug );
		$lastmod = $updated > 0 ? '<lastmod>' . gmdate( 'c', $updated ) . '</lastmod>' : '';
		return "\t<url><loc>" . esc_url( $url ) . '</loc>' . $lastmod . "</url>\n";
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
		if ( HS_Archetypes_Page::disabled() || ( ! HS_Archetypes_Data::items( 'standard' ) && ! HS_Archetypes_Data::items( 'wild' ) ) ) {
			return false;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && Manacost_Domain_Mirror::is_mirror() ) {
			return false;
		}
		return '0' !== (string) get_option( 'blog_public', '1' );
	}
}
