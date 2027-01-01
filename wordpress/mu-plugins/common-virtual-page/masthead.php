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

	/** Width of a page's own head picture (960x260). Phones state less than they show: the small file is sharp enough there. */
	public const HEAD_SIZES = '(max-width: 767px) 320px, 960px';

	/** Head pictures, one hero per page: <key>-960.webp and <key>-1680.webp, drawn by ops/page-heads/build.py. */
	private const HEADS = 'hs-manacost-category-archive/heads/';

	/** Empty scenes for the pages of one card, three per class: <class>-<0..2>.webp, 960x260. */
	private const SCENES = 'hs-manacost-category-archive/scenes/';

	/** Cut-outs of card art and the places of their heads, made by ops/page-heads/cuts.py. */
	private const HEROES = 'hs-manacost-category-archive/heroes/';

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
		$own   = self::is_head( $images );
		$page  = array(
			'title'  => $title,
			'crumbs' => $crumbs,
			'crest'  => $crest,
			'art'    => array(
				'kind'   => $own ? 'own' : 'wide',
				'src'    => $images[ $small ] ?? '',
				'srcset' => self::srcset( $images ),
				'sizes'  => $own ? self::HEAD_SIZES : self::SIZES,
				'focus'  => 50,
				'width'  => $small,
				'height' => $own ? 260 : $height,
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
	 * A page's own head picture: file widths => URLs, empty when the page has none.
	 * Addresses carry a content version: the edges keep a bare static address for hours.
	 *
	 * @param string $key Page key, a name in HEADS of ops/page-heads/build.py.
	 * @return array<int, string>
	 */
	public static function head_images( string $key ): array {
		$file = dirname( __DIR__ ) . '/' . self::HEADS . $key;
		if ( 1 !== preg_match( '/^[a-z-]+$/D', $key ) || ! is_file( $file . '-960.webp' ) || ! is_file( $file . '-1680.webp' ) ) {
			return array();
		}
		$base = plugin_dir_url( $file . '-960.webp' ) . $key;
		return array(
			960  => $base . '-960.webp?ver=' . hs_static_asset_version( $file . '-960.webp', self::STYLE_VERSION ),
			1680 => $base . '-1680.webp?ver=' . hs_static_asset_version( $file . '-1680.webp', self::STYLE_VERSION ),
		);
	}

	/**
	 * The same picture as the art of heading(); null when the page has none.
	 *
	 * @param string $key Page key.
	 * @return array{kind: string, src: string, srcset: string, sizes: string, width: int, height: int, focus: int}|null
	 */
	public static function head_art( string $key ): ?array {
		$images = self::head_images( $key );
		return array() === $images ? null : array(
			'kind'   => 'own',
			'src'    => $images[960],
			'srcset' => self::srcset( $images ),
			'sizes'  => self::HEAD_SIZES,
			'width'  => 960,
			'height' => 260,
			'focus'  => 50,
		);
	}

	/**
	 * Art of a page that belongs to one card or hero: its 512px picture over a scene of its class.
	 * With a cut-out (heroes/<card>.webp, a mask drawn by ops/page-heads/cuts.py) the hero stands in the scene with the
	 * head at the top; the picture of a newer card keeps its own ground and fades into the scene at the edges.
	 *
	 * @param string $card      Card id, the name of the art.
	 * @param string $class_key Class key, or another name in scenes/.
	 * @param string $src       The 512px picture.
	 * @param string $avif      The same picture as AVIF, or ''.
	 * @return array{kind: string, src: string, srcset: string, sizes: string, width: int, height: int, focus: int, hero: string}|null Null without a scene.
	 */
	public static function hero_art( string $card, string $class_key, string $src, string $avif = '' ): ?array {
		$folder = dirname( __DIR__ ) . '/' . self::SCENES;
		$scene  = $class_key . '-' . ( crc32( $card ) % 3 ) . '.webp';
		if ( 1 !== preg_match( '/^[a-z]+$/D', $class_key ) || ! is_file( $folder . $scene ) ) {
			return null;
		}
		return array(
			'kind'   => 'own',
			'src'    => plugin_dir_url( $folder . $scene ) . $scene . '?ver=' . hs_static_asset_version( $folder . $scene, self::STYLE_VERSION ),
			'srcset' => '',
			'sizes'  => '',
			'width'  => 960,
			'height' => 260,
			'focus'  => 50,
			'hero'   => self::hero( $card, $src, $avif ),
		);
	}

	/**
	 * The hero of hero_art(). The mask goes straight into the style of the picture, without the host: a mask from
	 * another domain of the site would hide the picture.
	 *
	 * @param string $card Card id.
	 * @param string $src  The 512px picture.
	 * @param string $avif The same picture as AVIF, or ''.
	 */
	private static function hero( string $card, string $src, string $avif ): string {
		static $places = null;

		$folder = dirname( __DIR__ ) . '/' . self::HEROES;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of this module, not a remote address.
		$places ??= is_readable( $folder . 'places.json' ) ? (array) json_decode( (string) file_get_contents( $folder . 'places.json' ), true ) : array();
		$place    = $places[ $card ] ?? null;
		$style    = '';
		$cut      = '';
		if ( is_array( $place ) ) {
			list( $x, $y, $light ) = $place;
			$style                 = ' style="' . esc_attr( '--x:' . (float) $x . ';--y:' . (float) $y . ';--light:#' . $light ) . '"';
			$mask                  = $folder . $card . '.webp';
			if ( is_file( $mask ) ) {
				$url = 'url(' . wp_make_link_relative( plugin_dir_url( $mask ) ) . $card . '.webp?ver=' . hs_static_asset_version( $mask, self::STYLE_VERSION ) . ')';
				$cut = ' style="' . esc_attr( '-webkit-mask-image:' . $url . ';mask-image:' . $url ) . '"';
			}
		}
		return '<picture class="hs-cat-head__hero"' . $style . '>'
			. ( '' !== $avif ? '<source type="image/avif" srcset="' . esc_url( $avif ) . '">' : '' )
			. '<img src="' . esc_url( $src ) . '"' . $cut . ' width="512" height="512" alt="" loading="eager" fetchpriority="high" decoding="async" data-no-lazy="1"></picture>';
	}

	/**
	 * WP Rocket remembers the main picture of every URL and preloads it even when the page no longer shows it.
	 * On a page with its own head picture, drop such a hint for any of our pictures missing from the page body.
	 *
	 * @param mixed $html Page markup in WP Rocket's buffer.
	 * @return mixed
	 */
	public static function drop_stale_hints( $html ) {
		$body = is_string( $html ) ? (string) stristr( $html, '<body' ) : '';
		if ( ! str_contains( $body, '/' . self::HEADS ) && ! str_contains( $body, '/' . self::SCENES ) ) {
			return $html;
		}
		return preg_replace_callback(
			'~<link\b(?=[^>]*\bdata-rocket-preload\b)(?=[^>]*\bas=["\']image["\'])[^>]*/mu-plugins/[^>]*>\s*~i',
			static function ( array $hint ) use ( $body ): string {
				$named = preg_match( '~\bimagesrcset=["\']([^"\']+)~i', $hint[0], $files ) || preg_match( '~\bhref=["\']([^"\']+)~i', $hint[0], $files );
				return $named && str_contains( $body, $files[1] ) ? $hint[0] : '';
			},
			$html
		) ?? $html;
	}

	/**
	 * Whether these are a page's own head pictures rather than a banner of its section.
	 *
	 * @param array<int, string> $images Banner URLs keyed by width.
	 */
	private static function is_head( array $images ): bool {
		return str_contains( $images[960] ?? '', '/' . self::HEADS );
	}

	/**
	 * Preload of the banner, the largest picture of the first screen: the same candidates as the image.
	 *
	 * @param array<int, string> $images Banner URLs keyed by width, smallest first.
	 */
	public static function preload( array $images ): string {
		return array() === $images ? '' : '<link rel="preload" as="image" href="' . esc_url( (string) reset( $images ) ) . '" imagesrcset="' . esc_attr( self::srcset( $images ) ) . '" imagesizes="' . esc_attr( self::is_head( $images ) ? self::HEAD_SIZES : self::SIZES ) . '" fetchpriority="high">' . "\n";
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
