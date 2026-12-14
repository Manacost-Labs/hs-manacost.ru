<?php
/**
 * Card library: shared frame and the constructed card pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server markup; every value is escaped while building. Lists, filters and pages are links and a
 * GET form, so everything works without the script. Sections without data are left out.
 */
final class HS_Card_Library_Render {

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
	 * @param string                            $title  Visible H1.
	 * @param list<array{0: string, 1: string}> $trail  Breadcrumbs.
	 * @param non-empty-array<int, string>      $images Banner widths => URLs.
	 * @param string[]                          $facts  Short facts under the title.
	 * @param int                               $height Height of the smallest banner.
	 */
	public static function banner( string $title, array $trail, array $images, array $facts, int $height = 233 ): string {
		return HS_Category_Archive_View::tier_list_head( $title, $trail, $images, array_values( array_filter( $facts ) ), $height );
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
		$modes = array(
			'standard' => array( 'Стандарт', HS_Card_Library_Page::PATH ),
			'wild'     => array( 'Вольный', HS_Card_Library_Page::WILD_PATH ),
			'bg'       => array( 'Поля сражений', HS_Card_Library_Page::BG_PATH ),
		);
		$html  = '<nav class="hscl-modes" aria-label="Раздел библиотеки"><ul>';
		foreach ( $modes as $mode => list( $label, $path ) ) {
			$current = $mode === $active ? ' aria-current="page"' : '';
			$html   .= '<li><a href="' . esc_url( home_url( $path ) ) . '"' . $current . '>' . esc_html( $label ) . '</a></li>';
		}
		return $html . '</ul></nav>';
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
	 * Card image: dimensions, alt text and lazy loading below the fold.
	 *
	 * @param string $src    Image URL.
	 * @param string $alt    Card name.
	 * @param int    $width  Width.
	 * @param int    $height Height.
	 * @param bool   $eager  Above the fold.
	 * @param string $srcset Optional srcset.
	 */
	public static function image( string $src, string $alt, int $width, int $height, bool $eager = false, string $srcset = '' ): string {
		return '<img src="' . esc_url( $src ) . '"' . ( '' === $srcset ? '' : ' srcset="' . esc_attr( $srcset ) . '"' )
			. ' width="' . $width . '" height="' . $height . '" alt="' . esc_attr( $alt ) . '"'
			. ( $eager ? ' loading="eager" fetchpriority="high" data-no-lazy="1"' : ' loading="lazy"' )
			. ' decoding="async" referrerpolicy="no-referrer">';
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
		$numbers = array_unique( array_filter( array( 1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages ), static fn( int $n ): bool => $n >= 1 && $n <= $pages ) );
		sort( $numbers );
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
	 * @param string                $name    Field name.
	 * @param string                $label   Visible label.
	 * @param array<string, string> $options Value => label; '' is «all».
	 * @param string                $value   Selected value.
	 * @param string                $fallback Value left out of the address.
	 */
	public static function select( string $name, string $label, array $options, string $value, string $fallback = '' ): string {
		$html = '<label class="hscl-field"><span>' . esc_html( $label ) . '</span><select name="' . esc_attr( $name ) . '" data-default="' . esc_attr( $fallback ) . '">';
		foreach ( $options as $key => $text ) {
			$html .= '<option value="' . esc_attr( (string) $key ) . '"' . ( (string) $key === $value ? ' selected' : '' ) . '>' . esc_html( $text ) . '</option>';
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
	 * Links to neighbouring sections.
	 *
	 * @param string                            $title Heading.
	 * @param list<array{0: string, 1: string}> $links Path or URL, label.
	 */
	public static function related( string $title, array $links ): string {
		$html = '';
		foreach ( $links as list( $url, $label ) ) {
			$html .= '<li><a href="' . esc_url( str_starts_with( $url, 'http' ) ? $url : home_url( $url ) ) . '">' . esc_html( $label ) . '</a></li>';
		}
		return '' === $html ? '' : '<nav class="hscl-related" aria-label="' . esc_attr( $title ) . '"><h2 class="hscl-h2">' . esc_html( $title ) . '</h2><ul>' . $html . '</ul></nav>';
	}

	/**
	 * Neighbouring sections of the constructed library.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public static function constructed_related(): array {
		$links = array(
			array( '/hearthstone-top-decks/', 'Лента колод' ),
			array( '/category/meta-game/', 'Мета-отчёт недели' ),
		);
		if ( class_exists( 'HS_Assemble_Page' ) && ! HS_Assemble_Page::disabled() ) {
			$links[] = array( '/standard/assemble/', 'Сборка: что выбрать' );
		}
		if ( class_exists( 'HS_Expansions_Page' ) && ! HS_Expansions_Page::disabled() ) {
			$links[] = array( '/expansions/', 'Все дополнения' );
		}
		$links[] = array( HS_Card_Library_Page::BG_PATH, 'Библиотека Полей сражений' );
		return $links;
	}
}
