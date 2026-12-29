<?php
/**
 * Titled list of neighbouring sections, the last block of a statistics tool.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** One look for every tool; the styles live with the section title in hs-soft-nav/tools.css. */
final class HS_Section_Links {

	/**
	 * Plain links under the common section title; nothing without links.
	 *
	 * @param string                            $title Section title.
	 * @param list<array{0: string, 1: string}> $links Paths or full URLs, and labels.
	 */
	public static function html( string $title, array $links ): string {
		if ( array() === $links ) {
			return '';
		}
		$id   = 'hs-links-' . substr( md5( $title ), 0, 6 );
		$html = '<nav class="hs-links" aria-labelledby="' . esc_attr( $id ) . '"><div class="hs-sec"><h2 id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2></div><ul>';
		foreach ( $links as list( $url, $label ) ) {
			$own   = str_starts_with( $url, '/' ) || str_starts_with( $url, home_url( '/' ) );
			$html .= '<li><a href="' . esc_url( str_starts_with( $url, '/' ) ? home_url( $url ) : $url ) . '"' . ( $own ? '' : ' target="_blank" rel="nofollow noopener"' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * Link to a category page while the category exists.
	 *
	 * @param string $slug  Category slug.
	 * @param string $label Link text.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function category( string $slug, string $label ): array {
		$category = function_exists( 'get_category_by_slug' ) ? get_category_by_slug( $slug ) : false;
		return $category instanceof WP_Term ? array( array( (string) get_category_link( $category ), $label ) ) : array();
	}
}
