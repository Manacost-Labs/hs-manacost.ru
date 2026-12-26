<?php
/**
 * Common section banner, title and breadcrumbs for archives and virtual pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';

/** A page supplies its own art, trail and statistics. */
final class HS_Section_Masthead {

	/** Fallback for an unavailable local stylesheet. */
	private const STYLE_VERSION = '1.2.5';

	/** Load only the shared styles. The archive owns its pagination script. */
	public static function enqueue_style(): void {
		$file = dirname( __DIR__ ) . '/hs-manacost-category-archive/category-archive.css';
		wp_enqueue_style( 'hs-category-archive', plugin_dir_url( $file ) . basename( $file ), array(), hs_static_asset_version( $file, self::STYLE_VERSION ) );
	}

	/**
	 * Tier lists use the category masthead with a sample summary in place of article counters.
	 *
	 * @param string                            $title  Page title.
	 * @param list<array{0: string, 1: string}> $trail  Breadcrumbs from the page schema.
	 * @param non-empty-array<int, string>      $images Banner URLs keyed by width, smallest first.
	 * @param array<int, string>                $facts  Statistics of the selected sample.
	 * @param int                               $height Height of the smallest banner in pixels.
	 */
	public static function tier_list_head( string $title, array $trail, array $images, array $facts, int $height = 315 ): string {
		$crumbs = array();
		foreach ( $trail as $index => list( $name, $url ) ) {
			$crumbs[] = array(
				'label' => $name,
				'url'   => array_key_last( $trail ) === $index ? '' : $url,
			);
		}
		$small   = array_key_first( $images );
		$sources = array();
		foreach ( $images as $width => $image ) {
			$sources[] = esc_url( $image ) . ' ' . (int) $width . 'w';
		}
		$page = array(
			'title'  => $title,
			'crumbs' => $crumbs,
			'crest'  => '',
			'art'    => array(
				'kind'   => 'wide',
				'src'    => $images[ $small ],
				'srcset' => implode( ', ', $sources ),
				'sizes'  => '(max-width: 767px) 100vw, 78vw',
				'focus'  => 50,
				'width'  => $small,
				'height' => $height,
			),
		);
		$html = '<div class="hs-cat td-container-wrap">' . self::heading( $page, true );
		if ( $facts ) {
			$html .= '<ul class="hs-cat-head__stats">';
			foreach ( $facts as $fact ) {
				$html .= '<li>' . esc_html( $fact ) . '</li>';
			}
			$html .= '</ul>';
		}
		return $html . '</div></div></section></div>';
	}

	/**
	 * Open the shared masthead through the title row.
	 *
	 * @param array<string, mixed> $page  Art, breadcrumbs, crest and title.
	 * @param bool                 $eager Keep the tier list banner out of lazy loading.
	 */
	public static function heading( array $page, bool $eager = false ): string {
		$art   = $page['art'];
		$html  = '<section class="hs-cat-head hs-cat-head--' . esc_attr( $art['kind'] ) . '">';
		$html .= '<img class="hs-cat-head__art" src="' . esc_url( $art['src'] ) . '"'
			. ( '' !== $art['srcset'] ? ' srcset="' . esc_attr( $art['srcset'] ) . '" sizes="' . esc_attr( $art['sizes'] ) . '"' : '' )
			. ( 'wide' === $art['kind'] && 50 !== $art['focus'] ? ' style="object-position:' . (int) $art['focus'] . '% 50%"' : '' )
			. ' width="' . (int) $art['width'] . '" height="' . (int) $art['height'] . '" alt=""'
			. ( $eager ? ' loading="eager"' : '' )
			. ' fetchpriority="high" decoding="async" data-no-lazy="1">';
		$html .= '<div class="td-container hs-cat-head__in"><div class="hs-cat-head__text">' . self::crumbs( $page['crumbs'] );
		// The class crest sits in the title line, so crumbs, description and counters share the page's left edge.
		$crest = '' !== $page['crest'] ? '<img class="hs-cat-head__crest" src="' . esc_url( $page['crest'] ) . '" width="56" height="56" alt="" data-no-lazy="1">' : '';
		$html .= '<div class="hs-cat-head__titlerow">' . $crest . '<h1 class="hs-cat-head__title">' . esc_html( $page['title'] ) . '</h1></div>';
		return $html;
	}

	/**
	 * Breadcrumbs.
	 *
	 * @param list<array{label: string, url: string}> $crumbs Trail.
	 */
	private static function crumbs( array $crumbs ): string {
		$parts = array();
		foreach ( $crumbs as $crumb ) {
			$parts[] = '' !== $crumb['url']
				? '<a href="' . esc_url( $crumb['url'] ) . '">' . esc_html( $crumb['label'] ) . '</a>'
				: '<span aria-current="page">' . esc_html( $crumb['label'] ) . '</span>';
		}
		return '<nav class="hs-cat-head__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-cat-head__sep" aria-hidden="true">›</span>', $parts ) . '</nav>';
	}
}
