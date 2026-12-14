<?php
/**
 * Arena legendary groups: markup of the page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure HTML builders; every value is escaped where it is printed. Without JavaScript the page is
 * the full list, most picked first, and every card opens full size as a plain link.
 * legendaries.js adds the class filter, search and sorting on top of the same markup.
 */
final class HS_Arena_Legendaries_Render {

	public const ART_HOST = 'https://art.hearthstonejson.com';

	private const RENDER = self::ART_HOST . '/v1/render/latest/ruRU/';
	private const ART    = self::ART_HOST . '/v1/256x/';
	private const TILE   = self::ART_HOST . '/v1/tiles/';

	/**
	 * Groups printed with immediate images: the first row on a wide screen. The others keep the
	 * browser's lazy loading, which already starts a screen or two ahead of the reader.
	 */
	private const EAGER = 2;

	/** Immediate image: WP Rocket leaves it alone (loading="eager" and data-no-lazy exclude it). */
	private const NOW = ' loading="eager" data-no-lazy="1"';

	/** Image the browser loads when the reader comes near it. */
	private const LATER = ' loading="lazy"';

	/** Layout widths of the heading art, shared by the image and its preload. */
	public const BAND_SIZES = '(max-width: 767px) 100vw, 900px';

	/** Win rate (percent) from which a figure is marked good, and below which it is marked weak. */
	public const WINRATE_GOOD = 50.0;
	public const WINRATE_WEAK = 45.0;

	/**
	 * Figures on the page: key, label and index in the stored statistics. The dataset also has the
	 * offer rate and score (indexes 2 and 3); they stay stored but are not shown.
	 */
	public const FIGURES = array(
		'winrate' => array( 'Побед', 0 ),
		'pick'    => array( 'Частота выбора', 1 ),
	);

	/** Sorting choices: key and label; the first one is the default. */
	public const SORTS = array(
		'pick'    => 'Частота выбора',
		'winrate' => 'Процент побед',
	);

	/** Arena rubric art of the category pages (hs-manacost-category-archive), without its -700/-1400 suffix. */
	private const BAND_ART = 'hs-manacost-category-archive/art/gurubashi';

	private const SEARCH      = '<svg class="hs-alg-search__icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M15.5 14h-.79l-.28-.27A6.47 6.47 0 0 0 16 9.5 6.5 6.5 0 1 0 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14"/></svg>';
	private const DOWN        = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M11 4h2v12l5.5-5.5 1.42 1.42L12 19.84l-7.92-7.92L5.5 10.5 11 16z"/></svg>';
	private const UP          = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M13 20h-2V8l-5.5 5.5-1.42-1.42L12 4.16l7.92 7.92-1.42 1.42L13 8z"/></svg>';
	private const ICON_GROUPS = '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M2 2h12v12H2V2zm1.5 1.5v9h9v-9h-9zM5 5h6v1.5H5V5zm0 3h6v1.5H5V8zm0 3h4v1.5H5V11z"/></svg>';
	private const ICON_TIME   = '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 0a8 8 0 1 1 0 16A8 8 0 0 1 8 0zm0 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zM7.25 3.5h1.5v4.2l2.9 1.7-.75 1.3-3.65-2.1V3.5z"/></svg>';
	private const CLOSE       = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>';

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $groups  Stored groups, most picked first.
	 * @param int                        $fetched When the statistics were collected.
	 */
	public static function page( array $groups, int $fetched ): string {
		$head = self::masthead( count( $groups ), $fetched );
		if ( array() === $groups ) {
			return self::frame( '<p class="hs-alg-empty">Статистика загружается и появится здесь в течение часа. Пока можно посмотреть <a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">колоды для Арены на 12 побед</a>.</p>', $head );
		}
		$items = '';
		foreach ( $groups as $index => $group ) {
			$items .= self::group( $group, $index < self::EAGER );
		}
		return self::frame(
			self::controls( $groups )
			. self::legend()
			. '<ol class="hs-alg-grid" data-grid>' . $items . '</ol>'
			. '<p class="hs-alg-empty" data-empty hidden>Ничего не нашлось. Проверьте название карты или выберите другой класс. <button type="button" class="hs-alg-reset" data-reset>Сбросить фильтры</button></p>'
			. self::more(),
			$head
		);
	}

	/**
	 * Heading band in the style of the site's category pages: Arena art, crumbs, title, one line and two counters.
	 *
	 * @param int $count   Groups on the page.
	 * @param int $fetched When the statistics were collected.
	 */
	private static function masthead( int $count, int $fetched ): string {
		$stats = '';
		if ( $count > 0 ) {
			$stats .= '<li>' . self::ICON_GROUPS . '<b>' . $count . '</b> ' . esc_html( self::plural( $count, 'группа', 'группы', 'групп' ) ) . '</li>';
		}
		if ( $fetched > 0 ) {
			$stats .= '<li>' . self::ICON_TIME . 'обновлено <b><time datetime="' . esc_attr( gmdate( 'c', $fetched ) ) . '">' . esc_html( self::date( $fetched ) ) . '</time></b></li>';
		}
		return '<header class="hs-alg-band">' . self::band_art()
			. '<div class="td-container hs-alg-band__in"><div class="hs-alg-band__text">'
			. self::crumbs()
			. '<h1 class="hs-alg-band__title">Легендарные группы на Арене</h1>'
			. '<p class="hs-alg-band__desc">Какую легендарку брать на Арене: процент побед, частота выбора и карты, которые приходят вместе с ней.</p>'
			. ( '' !== $stats ? '<ul class="hs-alg-band__stats">' . $stats . '</ul>' : '' )
			. '</div></div></header>';
	}

	/** Главная › Арена › Легендарные группы, the Arena rubric as on its category page. */
	private static function crumbs(): string {
		$crumbs   = array( '<a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>' );
		$category = get_category_by_slug( 'arena-hearthstone' );
		if ( $category instanceof WP_Term ) {
			$crumbs[] = '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">' . esc_html( $category->name ) . '</a>';
		}
		$crumbs[] = '<span aria-current="page">Легендарные группы</span>';
		return '<nav class="hs-alg-band__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-alg-band__sep" aria-hidden="true">›</span>', $crumbs ) . '</nav>';
	}

	/** The Arena art of the category pages behind the band; the band keeps its gradient without it. */
	private static function band_art(): string {
		$art = self::band_sources();
		if ( null === $art ) {
			return '';
		}
		return '<img class="hs-alg-band__art" src="' . esc_url( $art['small'] ) . '" srcset="' . esc_attr( self::band_srcset( $art ) ) . '" sizes="' . esc_attr( self::BAND_SIZES ) . '" alt="" width="1319" height="439" fetchpriority="high" decoding="async"' . self::NOW . '>';
	}

	/**
	 * Files of the heading art: 700 px wide and 1319 px wide (also the page picture for search
	 * engines and social networks). Null when the category art is missing.
	 *
	 * @return array{small: string, large: string, width: int, height: int}|null
	 */
	public static function band_sources(): ?array {
		$file = dirname( __DIR__ ) . '/' . self::BAND_ART;
		if ( ! is_file( $file . '-700.webp' ) || ! is_file( $file . '-1400.webp' ) ) {
			return null;
		}
		$base = plugin_dir_url( $file . '-700.webp' ) . basename( self::BAND_ART );
		return array(
			'small'  => $base . '-700.webp',
			'large'  => $base . '-1400.webp',
			'width'  => 1319,
			'height' => 439,
		);
	}

	/**
	 * Responsive set of the heading art, escaped as URLs (the caller escapes the attribute).
	 *
	 * @param array{small: string, large: string} $art Heading art files.
	 */
	public static function band_srcset( array $art ): string {
		return esc_url( $art['small'] ) . ' 700w, ' . esc_url( $art['large'] ) . ' 1319w';
	}

	/**
	 * Address of a local image with its content hash (edges keep an unversioned address for hours after it changes).
	 *
	 * @param string $file Absolute path of the image.
	 */
	private static function versioned( string $file ): string {
		static $versions = array();
		if ( ! isset( $versions[ $file ] ) ) {
			$hash              = is_readable( $file ) ? hash_file( 'crc32b', $file ) : false;
			$versions[ $file ] = false === $hash ? '' : $hash;
		}
		$url = plugin_dir_url( $file ) . basename( $file );
		return '' === $versions[ $file ] ? $url : $url . '?ver=' . $versions[ $file ];
	}

	/**
	 * Class filter, search, sorting and the group count. Hidden until the script takes over.
	 *
	 * @param list<array<string, mixed>> $groups Stored groups, most picked first.
	 */
	private static function controls( array $groups ): string {
		$classes = '<button type="button" class="hs-alg-class hs-alg-class--all" data-class="" aria-pressed="true">Все</button>';
		foreach ( HS_Arena_Legendaries_Data::CLASSES as $key => $label ) {
			$classes .= '<button type="button" class="hs-alg-class" data-class="' . esc_attr( $key ) . '" aria-pressed="false" title="' . esc_attr( $label ) . '">'
				. '<img src="' . esc_url( self::versioned( __DIR__ . '/classes/' . str_replace( '-', '', $key ) . '.webp' ) ) . '" alt="" width="40" height="40" decoding="async"' . self::NOW . '>'
				. '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button>';
		}
		$examples = array_filter( array_map( static fn( array $group ): string => (string) $group['name'], array_slice( $groups, 0, 2 ) ) );
		$sorts    = '';
		foreach ( self::SORTS as $key => $label ) {
			$sorts .= '<option value="' . esc_attr( $key ) . '"' . selected( 'pick', $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$count = count( $groups );
		// Shown from the first paint, so the list never jumps when the script arrives; without
		// JavaScript a noscript style in the head (HS_Arena_Legendaries_Page::head) hides them.
		return '<div class="hs-alg-bar" data-controls>'
			. '<div class="hs-alg-classes" role="group" aria-label="Класс">' . $classes . '</div>'
			// The clear button stays outside the label: inside it, its text would join the field's name.
			. '<div class="hs-alg-search"><label>' . self::SEARCH . '<span class="screen-reader-text">Найти карту</span>'
			. '<input type="search" data-query placeholder="' . esc_attr( 'Найти карту' . ( array() === $examples ? '' : ': ' . implode( ', ', $examples ) ) ) . '" autocomplete="off" spellcheck="false" enterkeyhint="search" aria-keyshortcuts="/"></label>'
			. '<button type="button" class="hs-alg-search__clear" data-clear hidden title="Очистить поиск">' . self::CLOSE . '<span class="screen-reader-text">Очистить поиск</span></button></div>'
			. '</div>'
			. '<div class="hs-alg-tools" data-controls>'
			. '<label class="hs-alg-sort"><span class="hs-alg-sort__label">Сортировка</span><select data-sort>' . $sorts . '</select></label>'
			. '<span class="hs-alg-order" role="group" aria-label="Порядок">'
			. '<button type="button" data-order="desc" aria-pressed="true" title="По убыванию">' . self::DOWN . '<span class="screen-reader-text">По убыванию</span></button>'
			. '<button type="button" data-order="asc" aria-pressed="false" title="По возрастанию">' . self::UP . '<span class="screen-reader-text">По возрастанию</span></button>'
			. '</span>'
			. '<p class="hs-alg-count" data-count aria-live="polite">Всего групп: <b>' . (int) $count . '</b></p>'
			. '</div>';
	}

	/** What the figures mean. */
	private static function legend(): string {
		return '<details class="hs-alg-legend"><summary>Что значат цифры</summary><dl>'
			. '<div><dt>Побед</dt><dd>доля побед в забегах с этой группой.</dd></div>'
			. '<div><dt>Частота выбора</dt><dd>как часто группу берут, когда она есть среди предложенных.</dd></div>'
			. '</dl></details>';
	}

	/**
	 * One group: the legendary card, its included cards and the figures.
	 *
	 * @param array<string, mixed> $group Stored group.
	 * @param bool                 $eager Whether its images load right away.
	 */
	public static function group( array $group, bool $eager ): string {
		$id      = (string) $group['id'];
		$name    = (string) $group['name'];
		$label   = '' !== $name ? $name : $id;
		$loading = $eager ? self::NOW : self::LATER;
		$search  = array( $name );
		foreach ( $group['cards'] as $card ) {
			$search[] = (string) $card['name'];
		}
		$class = (string) $group['class'];
		// Only the shown figures go to the script, in FIGURES order, for the whole Arena and each class,
		// as whole hundredths: floats would print as 94.700000000000003 with the server's precision.
		$shown = array_map( static fn( array $bucket ): array => array_map( static fn( array $figure ): ?int => null === $bucket[ $figure[1] ] ? null : (int) round( $bucket[ $figure[1] ] * 100 ), array_values( self::FIGURES ) ), $group['stats'] );
		return '<li class="hs-alg-group" data-class="' . esc_attr( $class ) . '" data-search="' . esc_attr( self::search_text( implode( ' ', $search ) ) ) . '" data-stats="' . esc_attr( (string) wp_json_encode( $shown ) ) . '">'
			. '<article class="hs-alg-group__in" aria-labelledby="hs-alg-' . esc_attr( $id ) . '">'
			. '<div class="hs-alg-group__body">'
			// Decorative backdrop: never ahead of the band art or the cards.
			. '<img class="hs-alg-group__art" src="' . esc_url( self::ART . rawurlencode( $id ) . '.webp' ) . '" alt="" width="256" height="256" decoding="async" fetchpriority="low"' . $loading . '>'
			. '<h2 class="screen-reader-text" id="hs-alg-' . esc_attr( $id ) . '">' . esc_html( $label ) . '</h2>'
			. '<a class="hs-alg-group__card" href="' . esc_url( self::render( $id, 512 ) ) . '" data-hs-lightbox data-caption="' . esc_attr( $label ) . '">'
			. '<img src="' . esc_url( self::render( $id, 256 ) ) . '" alt="' . esc_attr( $label . ( 'neutral' === $class ? '' : ', ' . HS_Arena_Legendaries_Data::CLASSES[ $class ] ) ) . '" width="256" height="388" decoding="async"' . $loading . '></a>'
			. self::panel( $group['cards'], $eager ) . '</div>'
			. self::stats( $group['stats']['all'] )
			. '</article></li>';
	}

	/** Where to go next on the Arena: the decks and the guides of the rubric. */
	private static function more(): string {
		$links    = array( array( home_url( '/arena-decks/' ), 'Колоды для Арены', 'сборки, которые дошли до 12 побед' ) );
		$category = get_category_by_slug( 'arena-hearthstone' );
		if ( $category instanceof WP_Term ) {
			$links[] = array( (string) get_category_link( $category ), 'Гайды по Арене', 'как драфтить и играть забеги' );
		}
		$items = '';
		foreach ( $links as list( $url, $title, $note ) ) {
			$items .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a><span>' . esc_html( $note ) . '</span></li>';
		}
		return '<nav class="hs-alg-more" aria-labelledby="hs-alg-more-title"><h2 class="hs-alg-more__title" id="hs-alg-more-title">Ещё по Арене</h2><ul>' . $items . '</ul></nav>';
	}

	/**
	 * Card list shared by the Arena overview and the full group.
	 *
	 * @param list<array<string, mixed>> $cards Included cards in cost order.
	 * @param bool                       $eager Load without deferring.
	 */
	public static function panel( array $cards, bool $eager ): string {
		$tiles = '';
		foreach ( $cards as $card ) {
			$tiles .= '<li>' . self::tile( $card, $eager ) . '</li>';
		}
		return '<div class="hs-alg-group__panel"><p class="hs-alg-group__label">Карты в группе</p>'
			. ( '' === $tiles ? '<p class="hs-alg-group__none">Только сама легендарная карта.</p>' : '<ul class="hs-alg-tiles">' . $tiles . '</ul>' )
			. '</div>';
	}

	/**
	 * Included card as a deck-list tile: cost in a rarity gem, name over the card art.
	 *
	 * @param array<string, mixed> $card    Stored card.
	 * @param bool                 $eager Load without deferring.
	 */
	private static function tile( array $card, bool $eager ): string {
		$loading = $eager ? self::NOW : self::LATER;
		$id      = (string) $card['id'];
		$name    = '' !== (string) $card['name'] ? (string) $card['name'] : $id;
		$rarity  = strtolower( (string) $card['rarity'] );
		$count   = (int) $card['count'];
		return '<a class="hs-alg-tile' . ( '' === $rarity ? '' : ' hs-alg-tile--' . esc_attr( $rarity ) ) . '" href="' . esc_url( self::render( $id, 512 ) ) . '" data-hs-lightbox data-card="' . esc_attr( $id ) . '" data-caption="' . esc_attr( $name ) . '">'
			. '<span class="hs-alg-tile__cost">' . ( null === $card['cost'] ? '' : (int) $card['cost'] ) . '</span>'
			. '<span class="hs-alg-tile__name">' . esc_html( $name ) . '</span>'
			. ( $count > 1 ? '<span class="hs-alg-tile__count"><span class="screen-reader-text">, копий: </span>×' . $count . '</span>' : '' )
			. '<img class="hs-alg-tile__art" src="' . esc_url( self::TILE . rawurlencode( $id ) . '.webp' ) . '" alt="" width="256" height="59" decoding="async"' . $loading . '>'
			. '</a>';
	}

	/**
	 * The figures of the whole Arena; legendaries.js rewrites them for a class.
	 *
	 * @param array<int, float|null> $values Stored figures: win rate, pick rate, offer rate, score.
	 */
	private static function stats( array $values ): string {
		$items = '';
		foreach ( self::FIGURES as $metric => $figure ) {
			$value  = $values[ $figure[1] ];
			$items .= '<div class="hs-alg-stat"><dt>' . esc_html( $figure[0] ) . '</dt>'
				. '<dd data-metric="' . esc_attr( $metric ) . '"' . self::mark( $metric, $value ) . '>' . esc_html( self::figure( $value ) ) . '</dd></div>';
		}
		return '<dl class="hs-alg-stats">' . $items . '</dl>';
	}

	/**
	 * «60,8%» (half up, like the script) or a dash.
	 *
	 * @param float|null $value Percent.
	 */
	public static function figure( ?float $value ): string {
		return null === $value ? '—' : number_format( $value, 1, ',', '' ) . '%';
	}

	/**
	 * Good or weak mark of a win rate.
	 *
	 * @param string     $metric Metric key.
	 * @param float|null $value  Value.
	 */
	private static function mark( string $metric, ?float $value ): string {
		if ( null === $value || 'winrate' !== $metric ) {
			return '';
		}
		if ( $value >= self::WINRATE_GOOD ) {
			return ' class="is-good"';
		}
		return $value < self::WINRATE_WEAK ? ' class="is-weak"' : '';
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $count Number.
	 * @param string $one   Form for 1, 21.
	 * @param string $few   Form for 2–4, 22–24.
	 * @param string $many  Form for 0, 5–20.
	 */
	public static function plural( int $count, string $one, string $few, string $many ): string {
		$mod100 = $count % 100;
		$mod10  = $count % 10;
		if ( $mod100 >= 11 && $mod100 <= 14 ) {
			return $many;
		}
		if ( 1 === $mod10 ) {
			return $one;
		}
		return $mod10 >= 2 && $mod10 <= 4 ? $few : $many;
	}

	/**
	 * Rendered Russian card image.
	 *
	 * @param string $id    Card id.
	 * @param int    $width 256 or 512.
	 */
	public static function render( string $id, int $width ): string {
		return self::RENDER . $width . 'x/' . rawurlencode( $id ) . '.png';
	}

	/**
	 * Lower case without «ё», as the script compares it.
	 *
	 * @param string $text Card names.
	 */
	private static function search_text( string $text ): string {
		return str_replace( 'ё', 'е', mb_strtolower( $text ) );
	}

	/**
	 * «5 декабря, 20:00» in the site time zone, as on the other heading bands.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function date( int $timestamp ): string {
		$text = wp_date( 'j F, H:i', $timestamp );
		return false === $text ? '' : $text;
	}

	/**
	 * The heading band across the site's content width, then the Newspaper content frame.
	 *
	 * @param string $body Page markup.
	 * @param string $head Heading band.
	 */
	private static function frame( string $body, string $head ): string {
		$marks = array( 'winrate' => array( self::WINRATE_GOOD, self::WINRATE_WEAK ) );
		return '<main id="hs-arena-legendaries" class="hs-alg" data-card-base="' . esc_url( self::RENDER . '256x/' ) . '" data-marks="' . esc_attr( (string) wp_json_encode( $marks ) ) . '">'
			. '<div class="td-container-wrap hs-alg-headwrap">' . $head . '</div>'
			. '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content"><div class="hs-alg-body">'
			. $body . '</div></div></div></div></div></main>';
	}
}
