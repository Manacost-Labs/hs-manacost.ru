<?php
/**
 * Arena legendary groups: markup of the page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/links.php';
require_once __DIR__ . '/../common-virtual-page/masthead.php';

/**
 * Pure HTML builders; every value is escaped where it is printed. The list, most picked first, is
 * printed in portions with a page address each (?page=2), so without JavaScript every group is one
 * link away and every card opens full size as a plain link. The groups of the other portions wait in
 * inert templates: legendaries.js filters, searches and sorts all of them without a request.
 */
final class HS_Arena_Legendaries_Render {

	public const ART_HOST = 'https://art.hearthstonejson.com';

	private const RENDER = self::ART_HOST . '/v1/render/latest/ruRU/';
	private const ART    = self::ART_HOST . '/v1/256x/';

	/** Groups of one portion: whole rows of three and of two. */
	public const PORTION = 24;

	/**
	 * Groups printed with immediate images: the first row on a wide screen. The others keep the
	 * browser's lazy loading, which already starts a screen or two ahead of the reader.
	 */
	private const EAGER = 3;

	/** Immediate image: WP Rocket leaves it alone (loading="eager" and data-no-lazy exclude it). */
	private const NOW = ' loading="eager" data-no-lazy="1"';

	/** Image the browser loads when the reader comes near it. */
	private const LATER = ' loading="lazy"';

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

	private const SEARCH = '<svg class="hs-alg-search__icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M15.5 14h-.79l-.28-.27A6.47 6.47 0 0 0 16 9.5 6.5 6.5 0 1 0 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14"/></svg>';
	private const DOWN   = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M11 4h2v12l5.5-5.5 1.42 1.42L12 19.84l-7.92-7.92L5.5 10.5 11 16z"/></svg>';
	private const UP     = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M13 20h-2V8l-5.5 5.5-1.42-1.42L12 4.16l7.92 7.92-1.42 1.42L13 8z"/></svg>';
	private const CLOSE  = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>';

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $groups  Stored groups, most picked first.
	 * @param int                        $fetched When the statistics were collected.
	 * @param int                        $page    Portion on the page, from 1.
	 */
	public static function page( array $groups, int $fetched, int $page = 1 ): string {
		$head = self::masthead( count( $groups ), $fetched );
		if ( array() === $groups ) {
			return self::frame( '<p class="hs-alg-empty">Статистика загружается и появится здесь в течение часа. Пока можно посмотреть <a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">колоды для Арены на 12 побед</a>.</p>', $head );
		}
		$from  = ( $page - 1 ) * self::PORTION;
		$parts = array(
			'before' => '',
			'items'  => '',
			'after'  => '',
		);
		foreach ( $groups as $index => $group ) {
			$at            = $index < $from ? 'before' : ( $index < $from + self::PORTION ? 'items' : 'after' );
			$parts[ $at ] .= self::group( $group, 'items' === $at && $index - $from < self::EAGER );
		}
		return self::frame(
			self::controls( $groups )
			. '<ol class="hs-alg-grid" data-grid' . ( $from > 0 ? ' start="' . ( $from + 1 ) . '"' : '' ) . '>' . $parts['items'] . '</ol>'
			. self::waiting( 'before', $parts['before'] ) . self::waiting( 'after', $parts['after'] )
			. self::portions( count( $groups ), $page )
			. '<p class="hs-alg-empty" data-empty hidden>Ничего не нашлось. Проверьте название карты или выберите другой класс. <button type="button" class="hs-alg-reset" data-reset>Сбросить фильтры</button></p>'
			. self::more(),
			$head
		);
	}

	/**
	 * Groups of the other portions: parsed by the browser, but neither shown nor loaded.
	 *
	 * @param string $name  Side of the printed portion.
	 * @param string $items Escaped markup of the groups.
	 */
	private static function waiting( string $name, string $items ): string {
		return '' === $items ? '' : '<template data-groups="' . esc_attr( $name ) . '">' . $items . '</template>';
	}

	/**
	 * «Показать ещё» as a link to the next portion, what is on the page, and the numbers of all portions.
	 *
	 * @param int $count Groups in the list.
	 * @param int $page  Portion on the page, from 1.
	 */
	private static function portions( int $count, int $page ): string {
		$pages = (int) ceil( $count / self::PORTION );
		if ( $pages < 2 ) {
			return '';
		}
		$numbers = '';
		for ( $number = 1; $number <= $pages; $number++ ) {
			$numbers .= '<li>' . ( $number === $page
				? '<span aria-current="page">' . $number . '</span>'
				: '<a href="' . esc_url( HS_Arena_Legendaries_Page::url( $number ) ) . '"' . ( $number === $page - 1 ? ' rel="prev"' : '' ) . '>' . $number . '</a>' ) . '</li>';
		}
		$from = ( $page - 1 ) * self::PORTION;
		$to   = min( $count, $from + self::PORTION );
		// no-prerender: legendaries.js shows the next portion in place, a prerender would load it twice.
		return '<nav class="hs-alg-more no-prerender" aria-label="Страницы списка" data-more>'
			. ( $page < $pages ? '<a class="hs-alg-more__btn" href="' . esc_url( HS_Arena_Legendaries_Page::url( $page + 1 ) ) . '" rel="next" data-next>Показать ещё</a>' : '' )
			. '<p class="hs-alg-more__shown" data-shown>' . esc_html( $from > 0 ? 'Показаны ' . ( $from + 1 ) . '–' . $to . ' из ' . $count : 'Показано ' . $to . ' из ' . $count ) . '</p>'
			. '<ul class="hs-alg-more__pages" data-pages>' . $numbers . '</ul></nav>';
	}

	/**
	 * Section masthead with the number of groups and the collection time.
	 *
	 * @param int $count   Groups on the page.
	 * @param int $fetched When the statistics were collected.
	 */
	private static function masthead( int $count, int $fetched ): string {
		$facts = array();
		if ( $count > 0 ) {
			$facts[] = $count . ' ' . self::plural( $count, 'группа', 'группы', 'групп' );
		}
		if ( $fetched > 0 ) {
			$facts[] = HS_Section_Masthead::updated( $fetched );
		}
		return HS_Section_Masthead::tier_list_head( 'Легендарные группы на Арене', self::trail(), HS_Section_Masthead::head_images( 'arena-legendaries' ), $facts, 233 );
	}

	/**
	 * Breadcrumbs shared with the schema.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public static function trail(): array {
		return array(
			array( 'Главная', home_url( '/' ) ),
			array( 'Арена', home_url( '/arena/' ) ),
			array( 'Легендарные группы', HS_Arena_Legendaries_Page::url() ),
		);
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
			. '<h2 class="hs-alg-group__name" id="hs-alg-' . esc_attr( $id ) . '">' . esc_html( $label ) . '</h2>'
			. '<a class="hs-alg-group__card" href="' . esc_url( self::render( $id, 512 ) ) . '" data-hs-lightbox data-caption="' . esc_attr( $label ) . '">'
			. '<img src="' . esc_url( self::render( $id, 256 ) ) . '" alt="' . esc_attr( $label . ( 'neutral' === $class ? '' : ', ' . HS_Arena_Legendaries_Data::CLASSES[ $class ] ) ) . '" width="256" height="388" data-hs-skeleton="card" decoding="async"' . $loading . '></a>'
			. self::panel( $group['cards'], $eager )
			. self::stats( $group['stats']['all'] )
			. '</div></article></li>';
	}

	/** Where to go next on the Arena: the decks and the guides of the rubric. */
	private static function more(): string {
		$links = array(
			array( '/arena/', 'Обзор Арены' ),
			array( '/arena/class-tier-list/', 'Тир-лист классов' ),
			array( '/arena/card-tier-list/', 'Тир-лист карт' ),
			array( '/arena-decks/', 'Колоды для Арены' ),
		);
		return HS_Section_Links::html( 'Ещё по Арене', array_merge( $links, HS_Section_Links::category( 'arena-hearthstone', 'Гайды по Арене' ) ) );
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
		return '<div class="hs-alg-group__panel">'
			. ( '' === $tiles ? '<p class="hs-alg-group__none">Только сама легендарная карта.</p>' : '<ul class="hs-alg-tiles" aria-label="Карты в группе">' . $tiles . '</ul>' )
			. '</div>';
	}

	/**
	 * Included card as a deck-list tile: cost in a rarity gem, name over the card art.
	 *
	 * @param array<string, mixed> $card    Stored card.
	 * @param bool                 $eager Load without deferring.
	 */
	private static function tile( array $card, bool $eager ): string {
		$id = (string) $card['id'];
		return HS_Card_Tile::html(
			$id,
			(string) $card['name'],
			null === $card['cost'] ? null : (int) $card['cost'],
			(string) $card['rarity'],
			(int) $card['count'],
			array(
				'href'  => self::render( $id, 512 ),
				'eager' => $eager,
			)
		);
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
	 * Russian card image: ours, or the public render of a card our server does not have.
	 *
	 * @param string $id    Card id.
	 * @param int    $width 256 or 512.
	 */
	public static function render( string $id, int $width ): string {
		$url = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, $width ) : '';
		return '' !== $url ? $url : self::RENDER . $width . 'x/' . rawurlencode( $id ) . '.png';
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
	 * The masthead across the site's content width, then the Newspaper content frame.
	 *
	 * @param string $body Page markup.
	 * @param string $head Masthead.
	 */
	private static function frame( string $body, string $head ): string {
		$marks = array( 'winrate' => array( self::WINRATE_GOOD, self::WINRATE_WEAK ) );
		return $head . '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-arena-legendaries" class="hs-alg" data-marks="' . esc_attr( (string) wp_json_encode( $marks ) ) . '" data-portion="' . self::PORTION . '">'
			. $body . '</main></div></div></div></div>';
	}
}
