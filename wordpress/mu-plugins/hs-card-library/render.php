<?php
/**
 * Card library: shared frame and the constructed card pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/masthead.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';

require_once __DIR__ . '/render-controls.php';

/**
 * Server markup; every value is escaped while building. Lists, filters and pages are links and a
 * GET form, so everything works without the script. Sections without data are left out.
 */
final class HS_Card_Library_Render {
	/**
	 * Keep zoom retries independent of the thumbnail's one-shot error handler.
	 *
	 * @param string $id     Card ID.
	 * @param string $legacy Original provider or local image.
	 */
	public static function zoom_backups( string $id, string $legacy ): string {
		$medium = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, 512 ) : '';
		return '' === $medium ? '' : ' data-zoom-medium="' . esc_url( $medium ) . '" data-zoom-legacy="' . esc_url( $legacy ) . '"';
	}

	/**
	 * Preview URLs for compact rows.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	public static function preview( array $card ): string {
		list( $src, $raw ) = HS_Card_Library_Art::card( $card, false );
		return ' data-hscl-art="' . esc_url( $src ) . '"' . ( $raw ? ' data-image-raw="' . esc_url( $raw ) . '"' : '' );
	}


	/** Card images above the fold load eagerly. */
	public const EAGER = 4;

	/** Banner of the Standard and card pages: newest set band. */
	public const BANNER = 'reign-of-the-black-empire';

	/** Banner of the Wild list. */
	public const WILD_BANNER = 'caverns-of-time';

	/**
	 * Whole page for a route.
	 *
	 * @param array<string, mixed> $route     Route.
	 * @param array<string, mixed> $selection Validated filters.
	 */
	public static function page( array $route, array $selection ): string {
		switch ( $route['view'] ) {
			case 'card':
				return HS_Card_Library_Render_Card::card_page( (int) $route['dbf'], $selection );
			case 'bg':
				return HS_Card_Library_Render_BG::landing();
			case 'kind':
				return HS_Card_Library_Render_BG::kind( (string) $route['kind'], $selection );
			case 'bgcard':
				return HS_Card_Library_Render_BG::card( (string) $route['kind'], (int) $route['dbf'] );
			default:
				return HS_Card_Library_Render_List::list_page( (string) $route['format'], $selection );
		}
	}

	/* ---------- Shared parts ---------- */

	/**
	 * Category header used by the site's tool pages.
	 *
	 * @param string                                                                            $title  Visible H1.
	 * @param list<array{0: string, 1: string}>                                                 $trail  Breadcrumbs.
	 * @param non-empty-array<int, string>                                                      $images Banner widths => URLs.
	 * @param array<int, string|array{text: string, before?: string, url?: string, time?: int}> $facts Short facts under the title.
	 * @param int                                                                               $height Height of the smallest banner.
	 */
	public static function banner( string $title, array $trail, array $images, array $facts, int $height = 233 ): string {
		return HS_Section_Masthead::tier_list_head( $title, $trail, $images, array_values( array_filter( $facts ) ), $height );
	}

	/**
	 * Banner images of a set band from the expansions section, or the default band.
	 *
	 * @param string $slug Expansion slug.
	 * @return non-empty-array<int, string>
	 */
	public static function band( string $slug ): array {
		$base = WPMU_PLUGIN_DIR . '/hs-expansions/band/';
		if ( '' === $slug || ! file_exists( $base . $slug . '-700.webp' ) ) {
			$slug = self::BANNER;
		}
		$images = array( 700 => content_url( 'mu-plugins/hs-expansions/band/' . $slug . '-700.webp' ) );
		if ( file_exists( $base . $slug . '-1400.webp' ) ) {
			$images[1400] = content_url( 'mu-plugins/hs-expansions/band/' . $slug . '-1400.webp' );
		}
		return $images;
	}

	/**
	 * Newspaper content frame; the root id scopes every style.
	 *
	 * @param string $body     Escaped body.
	 * @param string $modifier Extra root class.
	 */
	public static function frame( string $body, string $modifier = '' ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-card-library" class="hscl' . ( '' === $modifier ? '' : ' ' . esc_attr( $modifier ) ) . '">' . $body . '</main></div></div></div></div>';
	}

	/**
	 * Region the filters change: count, cards and pages. The script swaps it without a reload.
	 *
	 * @param string $html Escaped content.
	 */
	public static function results( string $html ): string {
		return '<div class="hscl-results" id="hscl-results">' . $html . '</div>';
	}

	/**
	 * Mode switch: Standard, Wild, Battlegrounds.
	 *
	 * @param string $active standard, wild or bg.
	 */
	public static function modes( string $active ): string {
		$links = array(
			'standard' => home_url( HS_Card_Library_Page::PATH ),
			'wild'     => home_url( HS_Card_Library_Page::WILD_PATH ),
			'bg'       => home_url( HS_Card_Library_Page::BG_PATH ),
		);
		return '<nav class="hscl-modes" data-hs-modes aria-label="Раздел библиотеки"><ul>' . HS_Tool_Controls::modes( $links, $active ) . '</ul></nav>';
	}

	/**
	 * Section heading with the site's gold and navy rule.
	 *
	 * @param string $title Text.
	 * @param string $id    Anchor id.
	 */
	public static function heading( string $title, string $id = '' ): string {
		return '<h2 class="hscl-h2"' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . '>' . esc_html( $title ) . '</h2>';
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $number Number.
	 * @param string $one    1 карта.
	 * @param string $few    2 карты.
	 * @param string $many   5 карт.
	 */
	public static function plural( int $number, string $one, string $few, string $many ): string {
		$last = $number % 10;
		$teen = $number % 100 >= 11 && $number % 100 <= 14;
		if ( 1 === $last && ! $teen ) {
			return $one;
		}
		return $last >= 2 && $last <= 4 && ! $teen ? $few : $many;
	}

	/**
	 * Number with a group space.
	 *
	 * @param int $number Number.
	 */
	public static function count( int $number ): string {
		return number_format( $number, 0, ',', ' ' );
	}

	/**
	 * Percentage with a decimal comma.
	 *
	 * @param float|null $value Percentage.
	 * @param int        $digits Decimals.
	 */
	public static function percent( ?float $value, int $digits = 1 ): string {
		return null === $value ? '—' : number_format( $value, $digits, ',', ' ' ) . '%';
	}

	/**
	 * Decimal with a comma.
	 *
	 * @param float|null $value Value.
	 * @param int        $digits Decimals.
	 */
	public static function decimal( ?float $value, int $digits = 2 ): string {
		return null === $value ? '—' : number_format( $value, $digits, ',', ' ' );
	}

	/**
	 * Date of a snapshot.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function date( int $timestamp ): string {
		$text = $timestamp > 0 ? wp_date( 'j F Y, H:i', $timestamp ) : false;
		return false === $text ? '' : $text;
	}

	/**
	 * Card image from the site's art folder: dimensions, alt text, lazy loading below the fold, and a
	 * one-time fallback through the site proxy while the picture is not stored yet.
	 *
	 * @param string                           $src    Source image URL.
	 * @param string                           $alt    Card name.
	 * @param int                              $width  Width.
	 * @param int                              $height Height.
	 * @param bool                             $eager  Above the fold.
	 * @param string                           $big    Optional source of the 2x picture.
	 * @param array{0: string, 1: string}|null $art Resolved address and fallback (HS_Card_Library_Art::card()).
	 * @param bool                             $priority Request high priority for a leading eager image.
	 */
	public static function image( string $src, string $alt, int $width, int $height, bool $eager = false, string $big = '', ?array $art = null, bool $priority = true ): string {
		list( $url, $fallback ) = $art ?? HS_Card_Library_Art::url( $src );
		$srcset                 = '';
		if ( '' !== $big && $big !== $src ) {
			// Both densities come from the same place: a stored 1x never pairs with an unreachable 2x.
			$pair   = HS_Card_Library_Art::url( $big );
			$srcset = str_starts_with( $big, 'https://api.hs-manacost.ru/v1/renders/' ) || ( '' === $fallback ) === ( '' === $pair[1] ) ? $url . ' 1x, ' . $pair[0] . ' 2x' : '';
			if ( '' !== $srcset && '' === $fallback ) {
				// If a high-density file fails, retry the base size without srcset.
				$fallback = $url;
			}
		}
		$sizes = '';
		if ( '' === $big && $width >= 192 && str_starts_with( $url, 'https://api.hs-manacost.ru/v1/renders/' ) && str_contains( $url, '_256.webp?' ) ) {
			$srcset = $url . ' 256w, ' . str_replace( '_256.webp?', '_512.webp?', $url ) . ' 512w';
			$sizes  = ' sizes="' . ( $eager ? '' : 'auto, ' ) . '(max-width: 520px) 44vw, (max-width: 767px) 30vw, (max-width: 1019px) 23vw, 170px"';
		}
		return '<img src="' . esc_url( $url ) . '"' . ( '' === $srcset ? '' : ' srcset="' . esc_attr( $srcset ) . '"' . $sizes )
			. ' width="' . $width . '" height="' . $height . '" alt="' . esc_attr( $alt ) . '"'
			. ( $width >= 192 && $height > $width ? ' data-hs-skeleton="card"' : '' )
			. ( $eager ? ' loading="eager" data-no-lazy="1"' : ' loading="lazy"' )
			. ( $eager && $priority ? ' fetchpriority="high"' : '' )
			. ' decoding="async" referrerpolicy="no-referrer"' . HS_Card_Library_Art::attributes( $fallback ) . '>';
	}

	/**
	 * Page links of a list.
	 *
	 * @param string               $path      Clean path.
	 * @param array<string, mixed> $selection Selection.
	 * @param int                  $page      Current page.
	 * @param int                  $pages     Pages.
	 */
	public static function pages( string $path, array $selection, int $page, int $pages ): string {
		if ( $pages < 2 ) {
			return '';
		}
		if ( $pages <= 7 ) {
			$numbers = range( 1, $pages );
		} else {
			// Jump halfway across each gap without printing hundreds of page links.
			$start   = max( 1, $page - 2 );
			$end     = min( $pages, $page + 2 );
			$jumps   = array( 1, intdiv( 1 + $start, 2 ), intdiv( $end + $pages, 2 ), $pages );
			$numbers = array_unique( array_merge( range( $start, $end ), $jumps ) );
			sort( $numbers );
		}
		$html = '<nav class="hscl-pages" aria-label="Страницы списка"><ul>';
		if ( $page > 1 ) {
			$html .= '<li><a href="' . esc_url( HS_Card_Library_Filters::url( $path, $selection, array( 'page' => $page - 1 ) ) ) . '" rel="prev">Назад</a></li>';
		}
		$last = 0;
		foreach ( $numbers as $number ) {
			if ( $number - $last > 1 ) {
				$html .= '<li aria-hidden="true">…</li>';
			}
			$html .= $number === $page
				? '<li><span aria-current="page">' . $number . '</span></li>'
				: '<li><a href="' . esc_url( HS_Card_Library_Filters::url( $path, $selection, array( 'page' => $number ) ) ) . '">' . $number . '</a></li>';
			$last  = $number;
		}
		if ( $page < $pages ) {
			$html .= '<li><a href="' . esc_url( HS_Card_Library_Filters::url( $path, $selection, array( 'page' => $page + 1 ) ) ) . '" rel="next">Дальше</a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * A select of the filter form.
	 *
	 * @param string                    $name    Field name.
	 * @param string                    $label   Visible label.
	 * @param array<int|string, string> $options Value => label; '' is «all».
	 * @param string                    $value   Selected value.
	 * @param string                    $fallback Value left out of the address.
	 * @param string[]                  $disabled Values without data; the selected one is never disabled.
	 */
	public static function select( string $name, string $label, array $options, string $value, string $fallback = '', array $disabled = array() ): string {
		$html = '<label class="hscl-field"><span>' . esc_html( $label ) . '</span><select name="' . esc_attr( $name ) . '" data-default="' . esc_attr( $fallback ) . '">';
		foreach ( $options as $key => $text ) {
			$html .= '<option value="' . esc_attr( (string) $key ) . '"' . ( (string) $key === $value ? ' selected' : ( in_array( (string) $key, $disabled, true ) ? ' disabled' : '' ) ) . '>' . esc_html( $text ) . '</option>';
		}
		return $html . '</select></label>';
	}

	/**
	 * Search field.
	 *
	 * @param string $value       Current text.
	 * @param string $placeholder Hint.
	 */
	public static function search_field( string $value, string $placeholder ): string {
		return '<label class="hscl-field hscl-field--search"><span>Поиск</span><input type="search" name="q" value="' . esc_attr( $value ) . '" maxlength="60" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off" enterkeyhint="search"></label>';
	}

	/**
	 * Hidden fields keeping filters the form does not show.
	 *
	 * @param array<string, string> $values Name => value.
	 */
	public static function hidden( array $values ): string {
		$html = '';
		foreach ( $values as $name => $value ) {
			if ( '' !== $value ) {
				$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
			}
		}
		return $html;
	}

	/**
	 * Row of link filters (mana, tavern tier, pool).
	 *
	 * @param string                    $label   Group label.
	 * @param string                    $path    Clean path.
	 * @param array<string, mixed>      $selection Selection.
	 * @param string                    $key     Filter key.
	 * @param array<int|string, string> $options Value => label; '' is «all».
	 */
	public static function links( string $label, string $path, array $selection, string $key, array $options ): string {
		$html = '<div class="hscl-links"><span class="hscl-links__label" id="hscl-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</span><ul aria-labelledby="hscl-' . esc_attr( $key ) . '">';
		foreach ( $options as $value => $text ) {
			$current = (string) $value === (string) $selection[ $key ];
			$html   .= '<li><a href="' . esc_url( HS_Card_Library_Filters::url( $path, $selection, array( $key => (string) $value ) ) ) . '"' . ( $current ? ' aria-current="true"' : '' ) . '>' . esc_html( $text ) . '</a></li>';
		}
		return $html . '</ul></div>';
	}

	/**
	 * Row of picture filters (class crests, mana crystals, rarity gems): each choice is a link, its name
	 * the picture's text and tooltip; «all» is a word.
	 *
	 * @param string                                                     $label     Group label.
	 * @param string                                                     $path      Clean path.
	 * @param array<string, mixed>                                       $selection Selection.
	 * @param string                                                     $key       Filter key.
	 * @param array<int|string, array{0: string, 1: string, 2?: string}> $options Value => [name, picture URL or '', text on the picture].
	 */
	public static function icon_links( string $label, string $path, array $selection, string $key, array $options ): string {
		$html = '<div class="hscl-links hscl-icons hscl-icons--' . esc_attr( $key ) . '"><span class="hscl-links__label" id="hscl-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</span><ul aria-labelledby="hscl-' . esc_attr( $key ) . '">';
		foreach ( $options as $value => $option ) {
			$current = (string) $value === (string) $selection[ $key ];
			$inner   = '' === $option[1] ? esc_html( $option[0] )
				: '<img src="' . esc_url( $option[1] ) . '" width="32" height="32" alt="' . esc_attr( isset( $option[2] ) ? '' : $option[0] ) . '" decoding="async">'
					. ( isset( $option[2] ) ? '<span class="hscl-icons__on" aria-hidden="true">' . esc_html( $option[2] ) . '</span><span class="screen-reader-text">' . esc_html( $option[0] ) . '</span>' : '' );
			$html   .= '<li><a href="' . esc_url( HS_Card_Library_Filters::url( $path, $selection, array( $key => $current && 'tribe' === $key ? '' : (string) $value ) ) ) . '"'
				. self::nofollow( $selection, $key, (string) $value )
				. ( '' === $option[1] ? ' class="hscl-icons__all"' : ' title="' . esc_attr( $option[0] ) . '"' )
				. ( $current ? ' aria-current="true"' : '' ) . '>' . $inner . '</a></li>';
		}
		return $html . '</ul></div>';
	}

	/**
	 * The rel="nofollow" of a filter link that combines two or more filters: crawlers keep to the pages of
	 * one filter instead of every combination (those pages stay noindex either way).
	 *
	 * @param array<string, mixed> $selection Selection.
	 * @param string               $key       Filter the link sets.
	 * @param string               $value     Its value.
	 */
	private static function nofollow( array $selection, string $key, string $value ): string {
		$target = array( $key => $value ) + $selection;
		$set    = 0;
		foreach ( array( 'class', 'cost', 'rarity', 'set', 'type', 'tier', 'tribe', 'pool', 'group' ) as $name ) {
			$set += '' === (string) ( $target[ $name ] ?? '' ) ? 0 : 1;
		}
		return $set > 1 ? ' rel="nofollow"' : '';
	}

	/**
	 * Set picker: the current set with its logo, opening a list of every set as links with logos.
	 *
	 * @param string                                     $path      Clean path.
	 * @param array<string, mixed>                       $selection Selection.
	 * @param array<string, array{0: string, 1: string}> $sets    Value => [name, logo URL or ''] ('' is every set).
	 */
	public static function set_picker( string $path, array $selection, array $sets ): string {
		$value   = (string) $selection['set'];
		$current = $sets[ $value ] ?? $sets[''];
		$logo    = static fn( string $url ): string => '' === $url ? '<span class="hscl-setpick__none" aria-hidden="true"></span>' : '<img src="' . esc_url( $url ) . '" width="28" height="28" alt="" decoding="async" loading="lazy">';
		$html    = '<details class="hscl-setpick"><summary><span class="hscl-setpick__label">Набор</span><span class="hscl-setpick__value">' . $logo( $current[1] ) . '<span>' . esc_html( $current[0] ) . '</span></span></summary><ul>';
		foreach ( $sets as $key => $set ) {
			$html .= '<li><a href="' . esc_url( HS_Card_Library_Filters::url( $path, $selection, array( 'set' => (string) $key ) ) ) . '"' . self::nofollow( $selection, 'set', (string) $key ) . ( (string) $key === $value ? ' aria-current="true"' : '' ) . '>' . $logo( $set[1] ) . '<span>' . esc_html( $set[0] ) . '</span></a></li>';
		}
		return $html . '</ul></details>';
	}

	/** Pictures of neighbouring sections, by path (files of the site's category art and menu tiles). */
	private const RELATED_ART = array(
		'/hearthstone-top-decks/'    => 'hs-manacost-category-archive/art/leeroy-700.webp',
		'/category/meta-game/'       => 'hs-manacost-category-archive/art/brann-700.webp',
		'/standard/assemble/'        => 'hs-manacost-category-archive/art/arcane-intellect-700.webp',
		'/expansions/'               => 'hs-manacost-category-archive/art/deathwing-700.webp',
		'/archetypes/'               => 'hs-manacost-category-archive/art/kelthuzad-700.webp',
		'/library/'                  => 'hs-manacost-category-archive/art/reno-700.webp',
		'/library/wild/'             => 'hs-manacost-category-archive/art/elise-700.webp',
		'/library/battlegrounds/'    => 'hs-manacost-category-archive/art/battlegrounds-820.webp',
		'/battleground/heroes/'      => 'hs-manacost-nav-menu/tiles/heroes.webp',
		'/battleground/strategies/'  => 'hs-manacost-nav-menu/tiles/seasons.webp',
		'/battleground/timewarp/'    => 'hs-manacost-nav-menu/tiles/timewarp.webp',
		'/battleground/games/'       => 'hs-manacost-nav-menu/tiles/games.webp',
		'/category/polya-srazhenij/' => 'hs-expansions/art/season-7.webp',
	);

	/** Picture of a section without its own. */
	private const RELATED_FALLBACK = 'hs-manacost-category-archive/art/gurubashi-700.webp';

	/**
	 * Neighbouring sections as picture tiles: the art of the section with its name under it.
	 *
	 * @param string                                        $title Heading.
	 * @param list<array{0: string, 1: string, 2?: string}> $links Path or URL, label, optional picture URL.
	 */
	public static function related( string $title, array $links ): string {
		$html = '';
		foreach ( $links as $link ) {
			list( $url, $label ) = $link;
			$html               .= '<li><a href="' . esc_url( str_starts_with( $url, 'http' ) ? $url : home_url( $url ) ) . '"><span class="hscl-related__art"><img src="' . esc_url( $link[2] ?? self::related_art( $url ) ) . '" width="480" height="240" alt="" loading="lazy" decoding="async"></span><span class="hscl-related__name">' . esc_html( $label ) . '</span></a></li>';
		}
		return '' === $html ? '' : '<nav class="hscl-related" aria-label="' . esc_attr( $title ) . '"><h2 class="hscl-h2">' . esc_html( $title ) . '</h2><ul>' . $html . '</ul></nav>';
	}

	/**
	 * Picture of a section by its path: the table above, a class picture for class deck lists and
	 * class card lists, else the common picture.
	 *
	 * @param string $url Path or URL.
	 */
	public static function related_art( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$file = self::RELATED_ART[ $path ] ?? '';
		if ( '' === $file ) {
			$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
			parse_str( $query, $args );
			$slug = is_string( $args['class'] ?? null ) ? $args['class'] : '';
			if ( '' === $slug && 1 === preg_match( '#^/hearthstone-top-decks/([a-z-]+)/$#', $path, $deck ) ) {
				$slug = (string) array_search( $deck[1], HS_Card_Library_Data::CLASS_DECKS, true );
			}
			$file = isset( HS_Card_Library_Data::CLASS_DECKS[ $slug ] ) ? 'hs-manacost-category-archive/art/card-' . $slug . '.webp' : self::RELATED_FALLBACK;
		}
		return content_url( 'mu-plugins/' . $file );
	}

	/**
	 * Neighbouring sections of the constructed library.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public static function constructed_related(): array {
		$links = array();
		if ( class_exists( 'HS_Assemble_Page' ) && ! HS_Assemble_Page::disabled() ) {
			$links[] = array( '/standard/assemble/', 'Сборка: что выбрать' );
		}
		if ( class_exists( 'HS_Expansions_Page' ) && ! HS_Expansions_Page::disabled() ) {
			$links[] = array( '/expansions/', 'Все дополнения' );
		}
		if ( class_exists( 'HS_Archetypes_Page' ) && ! HS_Archetypes_Page::disabled() ) {
			$links[] = array( '/archetypes/', 'Архетипы' );
		}
		$links[] = array( HS_Card_Library_Page::BG_PATH, 'Библиотека Полей сражений' );
		return $links;
	}
}
