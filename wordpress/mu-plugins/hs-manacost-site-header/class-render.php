<?php
/**
 * Markup of the new site header, built from tree.php. Desktop bar, second row, phone quick links and the phone
 * panel all come from the same tree; CSS shows the right parts per width.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Builds the header HTML. Everything visible is escaped here; the tree holds plain text and site paths. */
final class HS_Manacost_Site_Header_Render {

	/** Picture sizes of hs-manacost-nav-menu/tiles/ (width, height). */
	private const TILE_SIZE = array( 480, 210 );

	/** Picture sizes of classes/ (ops/site-header/build-class-art.py). */
	private const HERO_SIZE = array( 288, 144 );

	/** Layers of a figure tile, back to front: file suffix in figures/, size (ops/site-header/build-tile-figures.py). */
	private const FIGURE_LAYERS = array(
		'scene' => array( '-scene', 490, 268 ),
		'art'   => array( '', 490, 328 ),
	);

	/** Controls: one-colour outlines, drawn as masks in the text colour (ops/site-header/build-icons.py). */
	public const LINE_ICONS = array( 'home', 'user', 'search', 'chevron', 'next', 'back', 'arrow', 'moon', 'sun' );

	/** Pages and sections: colour pictures (ops/site-header/build-color-icons.py). */
	public const ICONS = array( 'bob', 'build', 'calendar', 'cap', 'cards', 'compare', 'crown', 'deck', 'feed', 'gate', 'grid', 'groups', 'hero', 'house', 'library', 'map', 'mask', 'medal', 'mug', 'orb', 'patch', 'plane', 'rated', 'reader', 'report', 'route', 'sword', 'tier', 'trend', 'trophy' );

	/** A «НОВОЕ» mark stays this long after the release date of its feature (tree.php: `new`). */
	public const NEW_DAYS = 7;

	/** Group layouts that take a dropdown's whole width, above its columns; value: the layout in the phone panel. */
	private const WIDE = array(
		'heroes'  => 'heroes',
		'crests'  => 'classes',
		'banners' => 'tiles',
		'line'    => 'list',
	);

	/** Release dates in tree.php are Moscow dates. */
	private const NEW_ZONE = '+03:00';

	/** Three bars that turn into a cross while the panel is open (site-header.css). */
	private const BURGER = '<span class="hs-hdr__burger" aria-hidden="true"><span></span><span></span><span></span></span>';

	/**
	 * Clock of the header being drawn.
	 *
	 * @var int
	 */
	private static int $now = 0;

	/**
	 * Whole header.
	 *
	 * @param array<string, mixed> $tree  Navigation tree.
	 * @param array<int, string>   $paths Current paths (HS_Manacost_Site_Header::current_paths()).
	 * @param int|null             $now   Unix time for the «НОВОЕ» marks (now by default).
	 */
	public static function header( array $tree, array $paths, ?int $now = null ): string {
		self::$now = $now ?? time();
		$sections  = array_values( array_filter( (array) ( $tree['sections'] ?? array() ), 'is_array' ) );
		$current   = self::current_section( $sections, $paths );
		$here      = $paths[0] ?? '';
		$vip       = (array) ( $tree['vip'] ?? array() );
		$lead      = (array) ( $tree['lead'] ?? array() );
		$html      = '<nav class="hs-hdr" id="hs-hdr" aria-label="Основное меню">'
			. '<div class="hs-hdr__bar">'
			. '<button type="button" class="hs-hdr__menu" aria-expanded="false" aria-controls="hs-hdr-panel">' . self::BURGER . '<span>Меню</span></button>'
			. '<a class="hs-hdr__home" href="' . esc_url( home_url( '/' ) ) . '" aria-label="Главная">' . self::icon( 'home' ) . '</a>'
			. self::logo()
			. '<ul class="hs-hdr__sections">'
			. ( $lead ? '<li class="hs-hdr__lead">' . self::link( 'hs-hdr__label', (string) $lead['url'], self::icon( 'trophy' ) . '<span class="hs-hdr__text">' . esc_html( (string) $lead['label'] ) . '</span>', $here ) . '</li>' : '' );
		foreach ( $sections as $section ) {
			$html .= self::section( $section, ( $section['id'] ?? null ) === $current, $here );
		}
		$html .= '</ul><div class="hs-hdr__tools">'
			. ( $vip ? '<a class="hs-hdr__vip" href="' . esc_url( self::url( (string) $vip['url'] ) ) . '">' . self::icon( 'crown' ) . esc_html( (string) $vip['label'] ) . '</a>' : '' )
			. '<button type="button" class="hs-hdr__tool hs-hdr__scheme hs-scheme-toggle" aria-pressed="false" aria-label="Включить тёмную тему">' . self::icon( 'moon', 'hs-scheme-toggle__moon' ) . self::icon( 'sun', 'hs-scheme-toggle__sun' ) . '</button>'
			. '<button type="button" class="hs-hdr__tool hs-hdr__search" aria-label="Поиск по сайту">' . self::icon( 'search' ) . '</button>'
			. self::account( 'hs-hdr__tool hs-hdr__account', '' )
			. '</div></div>'
			// The phone panel right after the bar: Shift+Tab from its first item goes back to «Меню», not behind it.
			. '<div class="hs-hdr__shade" aria-hidden="true"></div>'
			. self::panel( $tree, $sections, $current, $here )
			. self::second_row( $tree, $here )
			. self::quick( (array) ( $tree['quick'] ?? array() ), $here )
			. '</nav>';
		return $html;
	}

	/**
	 * Id of the section that owns the page: the longest of its addresses that starts one of the current paths.
	 *
	 * @param array<int, array<string, mixed>> $sections Sections.
	 * @param array<int, string>               $paths    Current paths.
	 */
	public static function current_section( array $sections, array $paths ): ?string {
		$best   = null;
		$length = 0;
		foreach ( $sections as $section ) {
			foreach ( self::section_paths( $section ) as $path ) {
				foreach ( $paths as $current ) {
					if ( '/' !== $path && strlen( $path ) > $length && str_starts_with( $current, $path ) ) {
						$best   = (string) ( $section['id'] ?? '' );
						$length = strlen( $path );
					}
				}
			}
		}
		return $best;
	}

	/**
	 * Site paths of a section: its own link, every link in its dropdown and the pages it owns without a link (`also`).
	 *
	 * @param array<string, mixed> $section Section.
	 * @return array<int, string>
	 */
	private static function section_paths( array $section ): array {
		$paths = array( (string) ( $section['url'] ?? '' ), ...array_map( 'strval', (array) ( $section['also'] ?? array() ) ) );
		foreach ( self::section_items( $section ) as $item ) {
			if ( empty( $item['dynamic'] ) ) {
				$paths[] = (string) ( $item['url'] ?? '' );
			}
		}
		return array_values( array_filter( $paths, static fn( $path ) => str_starts_with( $path, '/' ) ) );
	}

	/**
	 * One desktop section: the label link, a separate button for the dropdown and the dropdown itself. A section
	 * without groups is the link alone.
	 *
	 * @param array<string, mixed> $section Section.
	 * @param bool                 $current Whether the page belongs to it.
	 * @param string               $here    Request path.
	 */
	private static function section( array $section, bool $current, string $here ): string {
		$id     = sanitize_key( (string) ( $section['id'] ?? '' ) );
		$label  = (string) ( $section['label'] ?? '' );
		$groups = self::groups( $section, 'desktop' );
		$html   = '<li class="hs-hdr__section' . ( $current ? ' is-current' : '' ) . '" data-hs-section="' . esc_attr( $id ) . '">'
			. self::link( 'hs-hdr__label', (string) ( $section['url'] ?? '' ), self::icon( (string) ( $section['icon'] ?? '' ) ) . '<span class="hs-hdr__text">' . esc_html( $label ) . '</span>', $here );
		if ( ! $groups ) {
			return $html . '</li>';
		}
		$html .= '<button type="button" class="hs-hdr__caret" aria-expanded="false" aria-controls="hs-hdr-dd-' . esc_attr( $id ) . '">'
			. '<span class="screen-reader-text">Подменю «' . esc_html( $label ) . '»</span>' . self::icon( 'chevron' ) . '</button>'
			. '<div class="hs-hdr__dd" id="hs-hdr-dd-' . esc_attr( $id ) . '" hidden>';
		$cols  = '';
		foreach ( $groups as $index => $group ) {
			$block = self::group( $group, $id . '-' . $index, $here, 'dd' );
			if ( isset( self::WIDE[ $group['layout'] ?? '' ] ) ) {
				$html .= $block;
			} else {
				$cols .= $block;
			}
		}
		$cols .= self::card( (array) ( $section['card'] ?? array() ) );
		$html .= '' !== $cols ? '<div class="hs-hdr__cols">' . $cols . '</div>' : '';
		$more  = self::more( $section );
		if ( $more ) {
			$html .= '<a class="hs-hdr__more" href="' . esc_url( self::url( (string) $more['url'] ) ) . '"><span class="hs-hdr__text">' . esc_html( (string) $more['label'] ) . '</span>' . self::icon( 'arrow' ) . '</a>';
		}
		return $html . '</div></li>';
	}

	/**
	 * Groups of a section that this menu shows, with their items: `only` keeps a group or an item out of the other one.
	 *
	 * @param array<string, mixed> $section Section.
	 * @param string               $where   `desktop` or `phone`.
	 * @return array<int, array<string, mixed>>
	 */
	private static function groups( array $section, string $where ): array {
		$shown  = static fn( $entry ): bool => is_array( $entry ) && ( $entry['only'] ?? $where ) === $where;
		$groups = array();
		foreach ( array_filter( (array) ( $section['groups'] ?? array() ), $shown ) as $group ) {
			$group['items'] = array_values( array_filter( (array) ( $group['items'] ?? array() ), $shown ) );
			if ( $group['items'] ) {
				$groups[] = $group;
			}
		}
		return $groups;
	}

	/**
	 * A group of links, titled or not: list rows, picture tiles, figures or banners, class crests or class pictures.
	 *
	 * @param array<string, mixed> $group Group.
	 * @param string               $key   Unique id part.
	 * @param string               $here  Request path.
	 * @param string               $where `dd` (desktop dropdown) or `pn` (phone panel).
	 */
	private static function group( array $group, string $key, string $here, string $where ): string {
		$layout = in_array( $group['layout'] ?? '', array( 'list', 'tiles', 'figures', 'classes', 'heroes', 'crests', 'banners', 'line' ), true ) ? (string) $group['layout'] : 'list';
		$title  = (string) ( $group['title'] ?? '' );
		$id     = 'hs-hdr-' . $where . '-' . sanitize_key( $key );
		$html   = '<div class="hs-hdr__group hs-hdr__group--' . $layout . '">';
		if ( '' !== $title ) {
			$html .= '<p class="hs-hdr__gtitle" id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</p>';
		}
		$html .= '<ul class="hs-hdr__' . $layout . '"' . ( '' !== $title ? ' aria-labelledby="' . esc_attr( $id ) . '"' : '' ) . '>';
		foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
			$html .= '<li>' . self::item( (array) $item, $layout, $here ) . '</li>';
		}
		return $html . '</ul></div>';
	}

	/**
	 * One link of a group.
	 *
	 * @param array<string, mixed> $item   Item.
	 * @param string               $layout Group layout.
	 * @param string               $here   Request path.
	 */
	private static function item( array $item, string $layout, string $here ): string {
		$url   = 'bg-meta' === ( $item['dynamic'] ?? '' ) ? HS_Manacost_Site_Header_Posts::bg_meta_url( (string) $item['url'] ) : (string) ( $item['url'] ?? '' );
		$text  = '<span class="hs-hdr__text">' . esc_html( (string) ( $item['label'] ?? '' ) ) . '</span>' . self::badge( $item );
		$class = 'hs-hdr__link' . ( empty( $item['vip'] ) ? '' : ' hs-hdr__link--vip' );
		if ( in_array( $layout, array( 'tiles', 'banners' ), true ) ) {
			return self::link( 'hs-hdr__tile', $url, self::tile_art( (string) ( $item['art'] ?? '' ) ) . $text, $here );
		}
		if ( 'figures' === $layout ) {
			return self::link( 'hs-hdr__figure', $url, self::figure_art( (string) ( $item['art'] ?? '' ) ) . $text, $here );
		}
		if ( 'heroes' === $layout ) {
			return self::link( 'hs-hdr__hero', $url, self::hero_art( (string) ( $item['art'] ?? '' ) ) . $text, $here );
		}
		if ( 'crests' === $layout ) {
			$class = 'hs-hdr__crest';
		}
		return self::link( $class, $url, self::icon( (string) ( $item['icon'] ?? '' ) ) . $text, $here );
	}

	/**
	 * The «НОВОЕ» mark of an item while it is due: from its release date (`new.since`, a Moscow date) for NEW_DAYS.
	 *
	 * @param array<string, mixed> $item Item.
	 * @param int                  $now  Unix time.
	 * @return array{key: string, until: int}|null Key `id:version` (what a reader has seen) and the end, Unix time.
	 */
	public static function new_mark( array $item, int $now ): ?array {
		$new = $item['new'] ?? null;
		if ( ! is_array( $new ) ) {
			return null;
		}
		$id    = sanitize_key( (string) ( $new['id'] ?? '' ) );
		$since = (string) ( $new['since'] ?? '' );
		$start = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ? strtotime( $since . 'T00:00:00' . self::NEW_ZONE ) : false;
		if ( '' === $id || false === $start ) {
			return null;
		}
		$until = $start + self::NEW_DAYS * DAY_IN_SECONDS;
		return $now >= $start && $now < $until ? array(
			'key'   => $id . ':' . max( 1, (int) ( $new['version'] ?? 1 ) ),
			'until' => $until,
		) : null;
	}

	/**
	 * Marks due now, for site-header.js: it hides a mark once the reader has opened its page, or once it runs out on
	 * a page that stayed in the cache.
	 *
	 * @param array<string, mixed> $tree Navigation tree.
	 * @param int                  $now  Unix time.
	 * @return array<int, array{k: string, p: string, u: int}> Key, site path of the feature, end in milliseconds.
	 */
	public static function news( array $tree, int $now ): array {
		$marks = array();
		foreach ( (array) ( $tree['sections'] ?? array() ) as $section ) {
			foreach ( self::section_items( (array) $section ) as $item ) {
				$mark = self::new_mark( $item, $now );
				$url  = (string) ( $item['url'] ?? '' );
				if ( $mark && str_starts_with( $url, '/' ) ) {
					$marks[ $mark['key'] ] = array(
						'k' => $mark['key'],
						'p' => $url,
						'u' => $mark['until'] * 1000,
					);
				}
			}
		}
		return array_values( $marks );
	}

	/**
	 * Every item of a section's dropdown.
	 *
	 * @param array<string, mixed> $section Section.
	 * @return array<int, array<string, mixed>>
	 */
	private static function section_items( array $section ): array {
		$items = array();
		foreach ( (array) ( $section['groups'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
				$items[] = (array) $item;
			}
		}
		return $items;
	}

	/**
	 * «НОВОЕ» plate of an item, if due.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	private static function badge( array $item ): string {
		$mark = self::new_mark( $item, self::$now );
		return $mark ? '<span class="hs-hdr__new" data-hs-new="' . esc_attr( $mark['key'] ) . '">Новое</span>' : '';
	}

	/**
	 * Dropdown card: the newest article of the section, with the next one as a hidden stand-in (site-header.js shows
	 * it when the page already links to the newest, as the home page does right under the header); the section's tool
	 * when nothing is fresh.
	 *
	 * @param array<string, mixed> $card Card settings.
	 */
	private static function card( array $card ): string {
		if ( ! $card ) {
			return '';
		}
		$options = array();
		foreach ( HS_Manacost_Site_Header_Posts::latest( (array) ( $card['categories'] ?? array() ), 2 ) as $post ) {
			// Opening tag and the rest: all but the first get `hidden` in between.
			$options[] = array(
				'<a class="hs-hdr__card" href="' . esc_url( (string) get_permalink( $post ) ) . '"',
				'><span class="hs-hdr__card-media">' . HS_Manacost_Site_Header_Posts::picture( (int) get_post_thumbnail_id( $post ) ) . '</span>'
				. '<span class="hs-hdr__card-title">' . esc_html( wp_strip_all_tags( get_the_title( $post ) ) ) . '</span></a>',
			);
		}
		$tool = (array) ( $card['tool'] ?? array() );
		if ( ! $options && $tool ) {
			$options[] = array( '<ul class="hs-hdr__tiles hs-hdr__tiles--one"', '><li>' . self::item( $tool, 'tiles', '' ) . '</li></ul>' );
		}
		if ( ! $options ) {
			return '';
		}
		$html = '<div class="hs-hdr__group hs-hdr__group--card"><p class="hs-hdr__gtitle">' . esc_html( (string) ( $card['title'] ?? '' ) ) . '</p>';
		foreach ( $options as $index => $option ) {
			$html .= $option[0] . ( $index ? ' hidden' : '' ) . $option[1];
		}
		return $html . '</div>';
	}

	/**
	 * Desktop second row: a few direct links in plain words and the choice of the home page.
	 *
	 * @param array<string, mixed> $tree Navigation tree.
	 * @param string               $here Request path.
	 */
	private static function second_row( array $tree, string $here ): string {
		$html = '<div class="hs-hdr__row2"><ul class="hs-hdr__secondary">';
		foreach ( (array) ( $tree['secondary'] ?? array() ) as $item ) {
			$html .= '<li>' . self::link( 'hs-hdr__link', (string) $item['url'], '<span class="hs-hdr__text">' . esc_html( (string) $item['label'] ) . '</span>', $here ) . '</li>';
		}
		return $html . '</ul>' . self::home_switch() . '</div>';
	}

	/** «Главная: Новая | Старая» while the hs-new-home module offers both. The module names its picture `home`. */
	private static function home_switch(): string {
		return class_exists( 'HS_New_Home_Switch' ) ? HS_New_Home_Switch::links( static fn( string $name ): string => self::icon( 'home' === $name ? 'house' : $name ) ) : '';
	}

	/**
	 * Phone second row: a few links always in view.
	 *
	 * @param array<int, array<string, string>> $items Links.
	 * @param string                            $here  Request path.
	 */
	private static function quick( array $items, string $here ): string {
		$html = '<ul class="hs-hdr__quick">';
		foreach ( $items as $item ) {
			$html .= '<li>' . self::link( 'hs-hdr__qlink', (string) $item['url'], esc_html( (string) $item['label'] ), $here ) . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Phone panel: the first level and one hidden level per section, with «Назад» back to the first.
	 *
	 * @param array<string, mixed>             $tree     Navigation tree.
	 * @param array<int, array<string, mixed>> $sections Sections.
	 * @param string|null                      $current  Current section id.
	 * @param string                           $here     Request path.
	 */
	private static function panel( array $tree, array $sections, ?string $current, string $here ): string {
		$by_id = array();
		foreach ( $sections as $section ) {
			$by_id[ (string) $section['id'] ] = $section;
		}
		$root   = '<div class="hs-hdr__level" data-hs-level="root"><ul class="hs-hdr__plist">';
		$levels = '';
		foreach ( (array) ( $tree['panel'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) ) {
				$root .= '<li>' . self::link( 'hs-hdr__prow', (string) $entry['url'], self::icon( (string) ( $entry['icon'] ?? '' ) ) . '<span class="hs-hdr__text">' . esc_html( (string) $entry['label'] ) . '</span>', $here ) . '</li>';
				continue;
			}
			$section = $by_id[ (string) $entry ] ?? null;
			if ( ! $section ) {
				continue;
			}
			$id    = sanitize_key( (string) $section['id'] );
			$label = (string) ( $section['mobile'] ?? $section['label'] );
			$mark  = $current === $section['id'] ? ' is-current' : '';
			if ( ! self::groups( $section, 'phone' ) ) {
				$root .= '<li>' . self::link( 'hs-hdr__prow' . $mark, (string) $section['url'], self::icon( (string) ( $section['icon'] ?? '' ) ) . '<span class="hs-hdr__text">' . esc_html( $label ) . '</span>', $here ) . '</li>';
				continue;
			}
			$root   .= '<li><button type="button" class="hs-hdr__prow hs-hdr__next' . $mark . '" data-hs-open="' . esc_attr( $id ) . '" aria-controls="hs-hdr-lv-' . esc_attr( $id ) . '" aria-expanded="false">'
				. self::icon( (string) ( $section['icon'] ?? '' ) ) . '<span class="hs-hdr__text">' . esc_html( $label ) . '</span>' . self::icon( 'next' ) . '</button></li>';
			$levels .= self::level( $section, $id, $label, $here );
		}
		$root .= '</ul>' . self::home_switch() . '<div class="hs-hdr__pfoot">' . self::account( 'hs-hdr__pfoot-link', 'Кабинет' ) . self::telegram( (array) ( $tree['telegram'] ?? array() ), 'hs-hdr__pfoot-link' ) . '</div>';
		// Escaped markup other plugins add under the first level (hs-manacost-ad-slots: the partner menu card that sat
		// under the Newspaper phone menu this header replaces).
		$root .= (string) apply_filters( 'hs_manacost_site_header_panel_end', '' ) . '</div>';
		return '<div class="hs-hdr__panel" id="hs-hdr-panel" role="region" aria-label="Разделы сайта" hidden>' . $root . $levels . '</div>';
	}

	/**
	 * Second level of the phone panel for one section.
	 *
	 * @param array<string, mixed> $section Section.
	 * @param string               $id      Sanitized id.
	 * @param string               $label   Panel label.
	 * @param string               $here    Request path.
	 */
	private static function level( array $section, string $id, string $label, string $here ): string {
		$html = '<div class="hs-hdr__level" id="hs-hdr-lv-' . esc_attr( $id ) . '" data-hs-level="' . esc_attr( $id ) . '" hidden>'
			. '<div class="hs-hdr__lhead"><button type="button" class="hs-hdr__back" aria-label="Назад к разделам">' . self::icon( 'back' ) . '</button>'
			. '<p class="hs-hdr__ltitle" tabindex="-1">' . esc_html( $label ) . '</p></div>';
		foreach ( self::groups( $section, 'phone' ) as $index => $group ) {
			$group['layout'] = self::WIDE[ $group['layout'] ?? '' ] ?? ( $group['layout'] ?? '' );
			$html           .= self::group( $group, $id . '-' . $index, $here, 'pn' );
		}
		$more  = self::more( $section );
		$html .= $more ? '<a class="hs-hdr__prow hs-hdr__pmore" href="' . esc_url( self::url( (string) $more['url'] ) ) . '">' . self::icon( 'grid' ) . '<span class="hs-hdr__text">' . esc_html( (string) $more['label'] ) . '</span>' . self::icon( 'next' ) . '</a>' : '';
		return $html . '</div>';
	}

	/**
	 * The section's footer link, unless a group above already links to the same page.
	 *
	 * @param array<string,mixed> $section Section.
	 * @return array<string,mixed>
	 */
	private static function more( array $section ): array {
		$more = (array) ( $section['more'] ?? array() );
		if ( ! $more ) {
			return array();
		}
		foreach ( self::section_items( $section ) as $item ) {
			if ( (string) ( $item['url'] ?? '' ) === (string) $more['url'] ) {
				return array();
			}
		}
		return $more;
	}

	/**
	 * A link to a site path or an absolute address; the current page gets aria-current.
	 *
	 * @param string $classes Class attribute.
	 * @param string $url   Site path or absolute URL.
	 * @param string $inner Escaped inner HTML.
	 * @param string $here  Request path.
	 */
	private static function link( string $classes, string $url, string $inner, string $here ): string {
		$current = '' !== $here && str_starts_with( $url, '/' ) && rawurldecode( $url ) === $here;
		return '<a class="' . esc_attr( $classes ) . '" href="' . esc_url( self::url( $url ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . $inner . '</a>';
	}

	/**
	 * Absolute address of a site path (the mirror and staging keep their own host).
	 *
	 * @param string $url Site path or absolute URL.
	 */
	private static function url( string $url ): string {
		return str_starts_with( $url, '/' ) ? home_url( $url ) : $url;
	}

	/**
	 * Header icon (site-header.css: an outline or a colour picture) or a class crest (cls-*,
	 * hs-manacost-nav-menu/shared.css); an unknown name draws nothing.
	 *
	 * @param string $name    Icon name.
	 * @param string $classes Extra classes.
	 */
	private static function icon( string $name, string $classes = '' ): string {
		$picture = in_array( $name, self::ICONS, true );
		if ( $picture || in_array( $name, self::LINE_ICONS, true ) ) {
			return '<span class="hs-hdr__i ' . ( $picture ? 'hs-hdr__i-color ' : '' ) . 'hs-hdr__i--' . $name . ( '' !== $classes ? ' ' . esc_attr( $classes ) : '' ) . '" aria-hidden="true"></span>';
		}
		$crests = class_exists( 'HS_Manacost_Nav_Menu' ) ? HS_Manacost_Nav_Menu::ICONS : array();
		return str_starts_with( $name, 'cls-' ) && in_array( $name, $crests, true ) ? '<span class="hs-nav-ico hs-nav-ico--' . esc_attr( $name ) . '" aria-hidden="true"></span>' : '';
	}

	/** Phone logo from the theme settings, or the site name. */
	private static function logo(): string {
		// Newspaper keeps its settings in the td_011 option (the menu logo, else the main one).
		$theme = (array) get_option( 'td_011', array() );
		$src   = (string) ( $theme['tds_logo_menu_upload'] ?? '' );
		$src   = '' !== $src ? $src : (string) ( $theme['tds_logo_upload'] ?? '' );
		$name  = (string) get_bloginfo( 'name' );
		$inner = '' !== $src
			? '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( $name ) . '" width="64" height="44" data-no-lazy="1" decoding="async">'
			: '<span class="hs-hdr__logo-text">' . esc_html( $name ) . '</span>';
		return '<a class="hs-hdr__logo" href="' . esc_url( home_url( '/' ) ) . '">' . $inner . '</a>';
	}

	/**
	 * Link to the reader's cabinet (hs-manacost-reader), if its page exists.
	 *
	 * @param string $classes Class attribute.
	 * @param string $label Visible text, or '' for the icon alone.
	 */
	private static function account( string $classes, string $label ): string {
		$page = function_exists( 'hs_manacost_reader_page' ) ? hs_manacost_reader_page() : null;
		if ( ! $page ) {
			return '';
		}
		$text = '' === $label ? '' : '<span class="hs-hdr__text">' . esc_html( $label ) . '</span>';
		return '<a class="' . esc_attr( $classes ) . '" href="' . esc_url( (string) get_permalink( $page ) ) . '"' . ( '' === $label ? ' aria-label="Личный кабинет"' : '' ) . '>'
			. self::icon( '' === $label ? 'user' : 'reader' ) . $text . '</a>';
	}

	/**
	 * Telegram channel link.
	 *
	 * @param array<string, string> $telegram Label and url.
	 * @param string                $classes  Class attribute.
	 */
	private static function telegram( array $telegram, string $classes ): string {
		if ( empty( $telegram['url'] ) ) {
			return '';
		}
		return '<a class="' . esc_attr( $classes ) . '" href="' . esc_url( (string) $telegram['url'] ) . '" target="_blank" rel="noopener">' . self::icon( 'plane' )
			. '<span class="hs-hdr__text">' . esc_html( (string) ( $telegram['label'] ?? 'Telegram' ) ) . '</span></a>';
	}

	/**
	 * Class picture from classes/, lazy like the tiles: a closed dropdown or phone level downloads nothing, the browser
	 * fetches the pictures when the Arena menu opens. '' if unknown.
	 *
	 * @param string $name Picture name (class without dashes, or neutral).
	 */
	private static function hero_art( string $name ): string {
		$file = __DIR__ . '/classes/' . $name . '.webp';
		if ( 1 !== preg_match( '/^[a-z]{2,16}$/', $name ) || ! is_readable( $file ) ) {
			return '';
		}
		static $versions   = array();
		$versions[ $file ] = $versions[ $file ] ?? (string) hash_file( 'crc32b', $file );
		$src               = plugin_dir_url( $file ) . $name . '.webp?ver=' . $versions[ $file ];
		return '<span class="hs-hdr__hero-art" aria-hidden="true"><img src="' . esc_url( $src ) . '" width="' . self::HERO_SIZE[0] . '" height="' . self::HERO_SIZE[1] . '" alt="" loading="lazy" decoding="async"></span>';
	}

	/**
	 * Pictures of a figure tile from figures/: the scene and its hero, who stands over the top edge of the tile. Lazy
	 * like the tiles; '' if either is missing.
	 *
	 * @param string $name Picture name.
	 */
	private static function figure_art( string $name ): string {
		if ( 1 !== preg_match( '/^[a-z]{2,16}$/', $name ) ) {
			return '';
		}
		static $versions = array();
		$html            = '';
		foreach ( self::FIGURE_LAYERS as $layer => list( $suffix, $width, $height ) ) {
			$file = __DIR__ . '/figures/' . $name . $suffix . '.webp';
			if ( ! is_readable( $file ) ) {
				return '';
			}
			$versions[ $file ] = $versions[ $file ] ?? (string) hash_file( 'crc32b', $file );
			$src               = plugin_dir_url( $file ) . $name . $suffix . '.webp?ver=' . $versions[ $file ];
			$html             .= '<span class="hs-hdr__figure-' . $layer . '" aria-hidden="true"><img src="' . esc_url( $src ) . '" width="' . $width . '" height="' . $height . '" alt="" loading="lazy" decoding="async"></span>';
		}
		return $html;
	}

	/**
	 * Tile picture from hs-manacost-nav-menu/tiles/, lazy (a closed dropdown downloads nothing); '' if unknown.
	 *
	 * @param string $name Picture name.
	 */
	private static function tile_art( string $name ): string {
		$file = dirname( __DIR__ ) . '/hs-manacost-nav-menu/tiles/' . $name . '.webp';
		if ( 1 !== preg_match( '/^[a-z0-9-]{2,32}$/', $name ) || ! is_readable( $file ) ) {
			return '';
		}
		static $versions = array();
		// Each tile shows twice (dropdown and phone level): hash its file once per request.
		$versions[ $file ] = $versions[ $file ] ?? (string) hash_file( 'crc32b', $file );
		$src               = plugin_dir_url( dirname( __DIR__ ) . '/hs-manacost-site-header.php' ) . 'hs-manacost-nav-menu/tiles/' . $name . '.webp?ver=' . $versions[ $file ];
		return '<span class="hs-hdr__tile-art" aria-hidden="true"><img src="' . esc_url( $src ) . '" width="' . self::TILE_SIZE[0] . '" height="' . self::TILE_SIZE[1] . '" alt="" loading="lazy" decoding="async"></span>';
	}
}
