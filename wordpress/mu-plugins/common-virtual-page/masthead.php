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

	/** Layout widths of a tool banner, shared by the image and the preloads of the pages. */
	public const SIZES = '(max-width: 767px) 100vw, 78vw';

	/** Arena rubric art of the category pages, without its -700/-1400 suffix. */
	private const ARENA_ART = 'hs-manacost-category-archive/art/gurubashi';

	/** Load only the shared styles. The archive owns its pagination script. */
	public static function enqueue_style(): void {
		$file = dirname( __DIR__ ) . '/hs-manacost-category-archive/category-archive.css';
		wp_enqueue_style( 'hs-category-archive', plugin_dir_url( $file ) . basename( $file ), array(), hs_static_asset_version( $file, self::STYLE_VERSION ) );
	}

	/**
	 * Tools use the category masthead with a sample summary in place of article counters.
	 *
	 * @param string                                                                            $title  Page title.
	 * @param list<array{0: string, 1: string, 2?: bool}>                                       $trail  Breadcrumbs from the page schema; the third item marks a link that swaps the tool in place.
	 * @param array<int, string>                                                                $images Banner URLs keyed by width, smallest first; empty keeps the plain band.
	 * @param array<int, string|array{text: string, before?: string, url?: string, time?: int}> $facts  Statistics of the selected sample.
	 * @param int                                                                               $height Height of the smallest banner in pixels.
	 * @param string                                                                            $crest  Class crest URL, or ''.
	 */
	public static function tier_list_head( string $title, array $trail, array $images, array $facts, int $height = 315, string $crest = '' ): string {
		$crumbs = array();
		foreach ( $trail as $index => $step ) {
			$crumbs[] = array(
				'label' => $step[0],
				'url'   => array_key_last( $trail ) === $index ? '' : $step[1],
				'soft'  => $step[2] ?? false,
			);
		}
		$small = (int) array_key_first( $images );
		$page  = array(
			'title'  => $title,
			'crumbs' => $crumbs,
			'crest'  => $crest,
			'art'    => array(
				'kind'   => 'wide',
				'src'    => $images[ $small ] ?? '',
				'srcset' => self::srcset( $images ),
				'sizes'  => self::SIZES,
				'focus'  => 50,
				'width'  => $small,
				'height' => $height,
			),
		);
		$html  = '<div class="hs-cat td-container-wrap hs-tool-head">' . self::heading( $page, true );
		return $html . self::facts( $facts ) . '</div></div></section></div>';
	}

	/**
	 * Facts line under the title; nothing without facts.
	 *
	 * @param array<int, string|array{text: string, before?: string, url?: string, time?: int}> $facts Facts.
	 */
	public static function facts( array $facts ): string {
		if ( array() === $facts ) {
			return '';
		}
		$html = '<ul class="hs-cat-head__stats">';
		foreach ( $facts as $fact ) {
			$html .= '<li>' . self::fact( $fact ) . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * When the statistics were collected: one wording and one date format for every tool.
	 *
	 * @param int  $timestamp Unix time.
	 * @param bool $outdated  Whether the date is too old for this tool: the fact says so itself, no second note is needed.
	 * @return array{text: string, before: string, time: int}
	 */
	public static function updated( int $timestamp, bool $outdated = false ): array {
		return array(
			'before' => $outdated ? 'устаревшие данные от ' : 'обновлено ',
			'text'   => (string) wp_date( 'j F, H:i', $timestamp ),
			'time'   => $timestamp,
		);
	}

	/**
	 * Art of the Arena rubric for the Arena tools: file widths => URLs, empty when a file is missing.
	 * Addresses carry a content version: the edges keep a bare static address for hours.
	 *
	 * @return array<int, string>
	 */
	public static function arena_art(): array {
		$file = dirname( __DIR__ ) . '/' . self::ARENA_ART;
		if ( ! is_file( $file . '-700.webp' ) || ! is_file( $file . '-1400.webp' ) ) {
			return array();
		}
		$base = plugin_dir_url( $file . '-700.webp' ) . basename( self::ARENA_ART );
		return array(
			700  => $base . '-700.webp?ver=' . hs_static_asset_version( $file . '-700.webp', self::STYLE_VERSION ),
			1319 => $base . '-1400.webp?ver=' . hs_static_asset_version( $file . '-1400.webp', self::STYLE_VERSION ),
		);
	}

	/**
	 * Preload of the banner, the largest picture of the first screen: the same candidates as the image.
	 *
	 * @param array<int, string> $images Banner URLs keyed by width, smallest first.
	 */
	public static function preload( array $images ): string {
		return array() === $images ? '' : '<link rel="preload" as="image" href="' . esc_url( (string) reset( $images ) ) . '" imagesrcset="' . esc_attr( self::srcset( $images ) ) . '" imagesizes="' . esc_attr( self::SIZES ) . '" fetchpriority="high">' . "\n";
	}

	/**
	 * Responsive set with escaped URLs; the caller escapes the attribute.
	 *
	 * @param array<int, string> $images Banner URLs keyed by width.
	 */
	private static function srcset( array $images ): string {
		$sources = array();
		foreach ( $images as $width => $image ) {
			$sources[] = esc_url( $image ) . ' ' . (int) $width . 'w';
		}
		return implode( ', ', $sources );
	}

	/**
	 * One fact: plain text, or text with a link or a machine-readable time.
	 *
	 * @param string|array{text: string, before?: string, url?: string, time?: int} $fact Fact.
	 */
	public static function fact( $fact ): string {
		if ( ! is_array( $fact ) ) {
			return esc_html( $fact );
		}
		$html = esc_html( $fact['text'] );
		if ( isset( $fact['time'] ) ) {
			$html = '<time datetime="' . esc_attr( gmdate( 'c', $fact['time'] ) ) . '">' . $html . '</time>';
		}
		if ( '' !== ( $fact['url'] ?? '' ) ) {
			$html = '<a href="' . esc_url( $fact['url'] ) . '">' . $html . '</a>';
		}
		return esc_html( $fact['before'] ?? '' ) . $html;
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
		$html .= '' === $art['src'] ? '' : '<img class="hs-cat-head__art" src="' . esc_url( $art['src'] ) . '"'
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
	 * @param list<array{label: string, url: string, soft?: bool}> $crumbs Trail.
	 */
	private static function crumbs( array $crumbs ): string {
		$parts = array();
		foreach ( $crumbs as $crumb ) {
			$parts[] = '' !== $crumb['url']
				? '<a href="' . esc_url( $crumb['url'] ) . '"' . ( empty( $crumb['soft'] ) ? '' : ' data-hs-soft' ) . '>' . esc_html( $crumb['label'] ) . '</a>'
				: '<span aria-current="page">' . esc_html( $crumb['label'] ) . '</span>';
		}
		return '<nav class="hs-cat-head__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-cat-head__sep" aria-hidden="true">›</span>', $parts ) . '</nav>';
	}
}
