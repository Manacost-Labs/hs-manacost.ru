<?php
/**
 * Card library: sitemap of the indexable pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Own XML sitemap of the library, advertised in robots.txt on the primary host.
 */
final class HS_Card_Library_Sitemap {


	/**
	 * Every indexable address with its update time, or zero to omit lastmod.
	 * Catalog and statistics import times cannot tell us when a page actually changed.
	 *
	 * @return list<array{0: string, 1: int}>
	 */
	public static function sitemap_urls(): array {
		$urls  = array();
		$cards = HS_Card_Library_Snapshot::cards();
		if ( array() !== $cards ) {
			$urls[] = array( HS_Card_Library_Page::PATH, 0 );
			$urls[] = array( HS_Card_Library_Page::WILD_PATH, 0 );
		}
		$bg = HS_Card_Library_Snapshot::bg();
		if ( array() !== $bg['counts'] ) {
			$urls[] = array( HS_Card_Library_Page::BG_PATH, 0 );
			foreach ( HS_Card_Library_Data::BG_KINDS as $slug => $info ) {
				if ( array() !== HS_Card_Library_Snapshot::bg_cards( $info[0] ) ) {
					$urls[] = array( HS_Card_Library_Page::BG_PATH . $slug . '/', 0 );
				}
			}
		}
		$standard = HS_Card_Library_Snapshot::stats( 'standard' );
		$wild     = HS_Card_Library_Snapshot::stats( 'wild' );
		foreach ( $cards as $dbf => $card ) {
			$played = ( $wild['rows'][ $dbf ]['played'] ?? 0 ) > 0 || ( $card['std'] && ( $standard['rows'][ $dbf ]['played'] ?? 0 ) > 0 );
			if ( ! empty( $card['txt'] ) || $played ) {
				$urls[] = array( HS_Card_Library_Page::card_path( $card ), 0 );
			}
		}
		foreach ( HS_Card_Library_Data::BG_KINDS as $info ) {
			$stats = 'trinket' === $info[0] ? null : HS_Card_Library_Snapshot::bg_stats( $info[0] );
			foreach ( HS_Card_Library_Snapshot::bg_cards( $info[0] ) as $dbf => $card ) {
				if ( '' !== $card['text'] || ( $card['pool'] && isset( $stats['rows'][ $dbf ] ) ) ) {
					$urls[] = array( HS_Card_Library_Page::bg_card_path( $card ), 0 );
				}
			}
		}
		return $urls;
	}

	/** Serve /sitemap-library.xml on the primary public host once the library has cards. */
	public static function serve_sitemap(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared strictly against the constant sitemap path.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( HS_Card_Library_Seo::SITEMAP_PATH !== $path || ! self::sitemap_enabled() ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo self::sitemap_xml(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built from esc_url() and gmdate().
		exit;
	}

	/** XML sitemap of the library. */
	public static function sitemap_xml(): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( self::sitemap_urls() as list( $path, $time ) ) {
			$xml .= "\t<url><loc>" . esc_url( home_url( $path ) ) . '</loc>' . ( $time > 0 ? '<lastmod>' . gmdate( 'c', $time ) . '</lastmod>' : '' ) . "</url>\n";
		}
		return $xml . "</urlset>\n";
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
		$line = 'Sitemap: ' . home_url( HS_Card_Library_Seo::SITEMAP_PATH );
		return str_contains( $output, $line ) ? $output : rtrim( $output ) . "\n" . $line . "\n";
	}

	/** Whether the sitemap may be served and advertised on the current host. */
	private static function sitemap_enabled(): bool {
		if ( HS_Card_Library_Page::disabled() || ( 0 === HS_Card_Library_Snapshot::card_count() && array() === HS_Card_Library_Snapshot::bg()['counts'] ) ) {
			return false;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && Manacost_Domain_Mirror::is_mirror() ) {
			return false;
		}
		return '0' !== (string) get_option( 'blog_public', '1' );
	}
}
