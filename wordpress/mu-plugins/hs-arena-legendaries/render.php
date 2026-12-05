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

	/** Groups printed with eager images: the first row or two on a wide screen. */
	private const EAGER = 4;

	/** Win rate (percent) from which a figure is marked good, and below which it is marked weak. */
	public const WINRATE_GOOD = 50.0;
	public const WINRATE_WEAK = 45.0;
	/** Same marks for the score. */
	public const SCORE_GOOD = 40.0;
	public const SCORE_WEAK = 10.0;

	/** Sorting choices: key, label and index in the stored statistics. */
	public const SORTS = array(
		'pick'    => array( 'Частота выбора', 1 ),
		'winrate' => array( 'Процент побед', 0 ),
		'offer'   => array( 'Частота предложения', 2 ),
		'score'   => array( 'Оценка', 3 ),
	);

	private const SEARCH = '<svg class="hs-alg-search__icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M15.5 14h-.79l-.28-.27A6.47 6.47 0 0 0 16 9.5 6.5 6.5 0 1 0 9.5 16c1.61 0 3.09-.59 4.23-1.57l.27.28v.79l5 4.99L20.49 19zm-6 0C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14"/></svg>';
	private const DOWN   = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M11 4h2v12l5.5-5.5 1.42 1.42L12 19.84l-7.92-7.92L5.5 10.5 11 16z"/></svg>';
	private const UP     = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M13 20h-2V8l-5.5 5.5-1.42-1.42L12 4.16l7.92 7.92-1.42 1.42L13 8z"/></svg>';

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $groups  Stored groups, most picked first.
	 * @param int                        $fetched When the statistics were collected.
	 */
	public static function page( array $groups, int $fetched ): string {
		$html = self::head( $fetched );
		if ( array() === $groups ) {
			$html .= '<p class="hs-alg-empty">Статистика загружается и появится здесь в течение часа. Пока можно посмотреть <a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">колоды для Арены на 12 побед</a>.</p>';
			return self::frame( $html );
		}
		$items = '';
		foreach ( $groups as $index => $group ) {
			$items .= self::group( $group, $index < self::EAGER );
		}
		$html .= self::controls( $groups )
			. self::legend()
			. '<ol class="hs-alg-grid" data-grid>' . $items . '</ol>'
			. '<p class="hs-alg-empty" data-empty hidden>Ничего не нашлось. Проверьте название карты или выберите другой класс.</p>';
		return self::frame( $html );
	}

	/**
	 * Heading, lead and freshness.
	 *
	 * @param int $fetched When the statistics were collected.
	 */
	private static function head( int $fetched ): string {
		$updated = '';
		if ( $fetched > 0 ) {
			$updated = 'Статистика от <time datetime="' . esc_attr( gmdate( 'c', $fetched ) ) . '">' . esc_html( self::date( $fetched ) ) . '</time>, обновляется каждый час. ';
		}
		return '<header class="hs-alg-head">'
			. '<h1 class="hs-alg__title">Легендарные группы на Арене</h1>'
			. '<p class="hs-alg__lead">На Арене легендарная карта приходит в колоду вместе со своей группой карт. Здесь видно, как часто каждую группу выбирают, когда она выпадает, и сколько побед она приносит. Выберите класс, чтобы увидеть цифры только для него.</p>'
			. '<p class="hs-alg__meta">' . $updated . '<a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">Колоды для Арены на 12 побед</a></p>'
			. '</header>';
	}

	/**
	 * Class filter, search, sorting and the group count. Hidden until the script takes over.
	 *
	 * @param list<array<string, mixed>> $groups Stored groups, most picked first.
	 */
	private static function controls( array $groups ): string {
		$base    = plugin_dir_url( __FILE__ ) . 'classes/';
		$classes = '<button type="button" class="hs-alg-class hs-alg-class--all" data-class="" aria-pressed="true">Все</button>';
		foreach ( HS_Arena_Legendaries_Data::CLASSES as $key => $label ) {
			$classes .= '<button type="button" class="hs-alg-class" data-class="' . esc_attr( $key ) . '" aria-pressed="false" title="' . esc_attr( $label ) . '">'
				. '<img src="' . esc_url( $base . str_replace( '-', '', $key ) . '.webp' ) . '" alt="" width="40" height="40" decoding="async">'
				. '<span class="screen-reader-text">' . esc_html( $label ) . '</span></button>';
		}
		$examples = array_filter( array_map( static fn( array $group ): string => (string) $group['name'], array_slice( $groups, 0, 2 ) ) );
		$sorts    = '';
		foreach ( self::SORTS as $key => $sort ) {
			$sorts .= '<option value="' . esc_attr( $key ) . '"' . selected( 'pick', $key, false ) . '>' . esc_html( $sort[0] ) . '</option>';
		}
		$count = count( $groups );
		return '<div class="hs-alg-bar" data-controls hidden>'
			. '<div class="hs-alg-classes" role="group" aria-label="Класс">' . $classes . '</div>'
			. '<label class="hs-alg-search">' . self::SEARCH . '<span class="screen-reader-text">Найти карту</span>'
			. '<input type="search" data-query placeholder="' . esc_attr( 'Найти карту' . ( array() === $examples ? '' : ': ' . implode( ', ', $examples ) ) ) . '" autocomplete="off" spellcheck="false" enterkeyhint="search"></label>'
			. '</div>'
			. '<div class="hs-alg-tools" data-controls hidden>'
			. '<label class="hs-alg-sort"><span class="hs-alg-sort__label">Сортировка</span><select data-sort>' . $sorts . '</select></label>'
			. '<span class="hs-alg-order" role="group" aria-label="Порядок">'
			. '<button type="button" data-order="desc" aria-pressed="true" title="По убыванию">' . self::DOWN . '<span class="screen-reader-text">По убыванию</span></button>'
			. '<button type="button" data-order="asc" aria-pressed="false" title="По возрастанию">' . self::UP . '<span class="screen-reader-text">По возрастанию</span></button>'
			. '</span>'
			. '<p class="hs-alg-count" data-count aria-live="polite">Всего групп: <b>' . (int) $count . '</b></p>'
			. '</div>';
	}

	/** What the four figures mean. */
	private static function legend(): string {
		return '<details class="hs-alg-legend"><summary>Что значат цифры</summary><dl>'
			. '<div><dt>Побед</dt><dd>доля побед в забегах с этой группой.</dd></div>'
			. '<div><dt>Частота выбора</dt><dd>как часто группу берут, когда она есть среди предложенных.</dd></div>'
			. '<div><dt>Частота предложения</dt><dd>как часто группа попадается в выборе.</dd></div>'
			. '<div><dt>Оценка</dt><dd>сводный рейтинг группы: чем выше, тем сильнее.</dd></div>'
			. '</dl></details>';
	}

	/**
	 * One group: the legendary card, its included cards and the four figures.
	 *
	 * @param array<string, mixed> $group Stored group.
	 * @param bool                 $eager Whether its images load right away.
	 */
	public static function group( array $group, bool $eager ): string {
		$id      = (string) $group['id'];
		$name    = (string) $group['name'];
		$label   = '' !== $name ? $name : $id;
		$loading = $eager ? '' : ' loading="lazy"';
		$search  = array( $name );
		$tiles   = '';
		foreach ( $group['cards'] as $card ) {
			$search[] = (string) $card['name'];
			$tiles   .= '<li>' . self::tile( $card, $loading ) . '</li>';
		}
		$class = (string) $group['class'];
		$all   = $group['stats']['all'];
		return '<li class="hs-alg-group" data-class="' . esc_attr( $class ) . '" data-search="' . esc_attr( self::search_text( implode( ' ', $search ) ) ) . '" data-stats="' . esc_attr( (string) wp_json_encode( $group['stats'] ) ) . '">'
			. '<article class="hs-alg-group__in" aria-labelledby="hs-alg-' . esc_attr( $id ) . '">'
			. '<div class="hs-alg-group__body">'
			. '<img class="hs-alg-group__art" src="' . esc_url( self::ART . rawurlencode( $id ) . '.jpg' ) . '" alt="" width="256" height="256" decoding="async"' . $loading . '>'
			. '<h2 class="screen-reader-text" id="hs-alg-' . esc_attr( $id ) . '">' . esc_html( $label ) . '</h2>'
			. '<a class="hs-alg-group__card" href="' . esc_url( self::render( $id, 512 ) ) . '" data-hs-lightbox data-caption="' . esc_attr( $label ) . '">'
			. '<img src="' . esc_url( self::render( $id, 256 ) ) . '" alt="' . esc_attr( $label . ( 'neutral' === $class ? '' : ', ' . HS_Arena_Legendaries_Data::CLASSES[ $class ] ) ) . '" width="256" height="388" decoding="async"' . $loading . '></a>'
			. '<div class="hs-alg-group__panel"><p class="hs-alg-group__label">Карты в группе</p>'
			. ( '' === $tiles ? '<p class="hs-alg-group__none">Только сама легендарная карта.</p>' : '<ul class="hs-alg-tiles">' . $tiles . '</ul>' )
			. '</div></div>'
			. self::stats( $all )
			. '</article></li>';
	}

	/**
	 * Included card as a deck-list tile: cost in a rarity gem, name over the card art.
	 *
	 * @param array<string, mixed> $card    Stored card.
	 * @param string               $loading Loading attribute of its group's images.
	 */
	private static function tile( array $card, string $loading ): string {
		$id     = (string) $card['id'];
		$name   = '' !== (string) $card['name'] ? (string) $card['name'] : $id;
		$rarity = strtolower( (string) $card['rarity'] );
		$count  = (int) $card['count'];
		return '<a class="hs-alg-tile' . ( '' === $rarity ? '' : ' hs-alg-tile--' . esc_attr( $rarity ) ) . '" href="' . esc_url( self::render( $id, 512 ) ) . '" data-hs-lightbox data-card="' . esc_attr( $id ) . '" data-caption="' . esc_attr( $name ) . '">'
			. '<span class="hs-alg-tile__cost">' . ( null === $card['cost'] ? '' : (int) $card['cost'] ) . '</span>'
			. '<span class="hs-alg-tile__name">' . esc_html( $name ) . '</span>'
			. ( $count > 1 ? '<span class="hs-alg-tile__count"><span class="screen-reader-text">, копий: </span>×' . $count . '</span>' : '' )
			. '<img class="hs-alg-tile__art" src="' . esc_url( self::TILE . rawurlencode( $id ) . '.webp' ) . '" alt="" width="256" height="59" decoding="async"' . $loading . '>'
			. '</a>';
	}

	/**
	 * The four figures of the chosen bucket; legendaries.js rewrites them for a class.
	 *
	 * @param array<int, float|null> $values Win rate, pick rate, offer rate, score.
	 */
	private static function stats( array $values ): string {
		$items = '';
		foreach ( array(
			array( 'winrate', 'Побед', 0 ),
			array( 'pick', 'Частота выбора', 1 ),
			array( 'offer', 'Частота предложения', 2 ),
			array( 'score', 'Оценка', 3 ),
		) as $stat ) {
			$value  = $values[ $stat[2] ];
			$items .= '<div class="hs-alg-stat"><dt>' . esc_html( $stat[1] ) . '</dt>'
				. '<dd data-metric="' . esc_attr( $stat[0] ) . '"' . self::mark( $stat[0], $value ) . '>' . esc_html( self::figure( $stat[0], $value ) ) . '</dd></div>';
		}
		return '<dl class="hs-alg-stats">' . $items . '</dl>';
	}

	/**
	 * «60,8%», «54», «1,2» or a dash.
	 *
	 * @param string     $metric Metric key.
	 * @param float|null $value  Value.
	 */
	public static function figure( string $metric, ?float $value ): string {
		if ( null === $value ) {
			return '—';
		}
		if ( 'score' === $metric ) {
			return str_replace( '.', ',', (string) round( $value, 1 ) );
		}
		return number_format( $value, 1, ',', '' ) . '%';
	}

	/**
	 * Good or weak mark of a win rate or score.
	 *
	 * @param string     $metric Metric key.
	 * @param float|null $value  Value.
	 */
	private static function mark( string $metric, ?float $value ): string {
		if ( null === $value || ! in_array( $metric, array( 'winrate', 'score' ), true ) ) {
			return '';
		}
		$good = 'winrate' === $metric ? self::WINRATE_GOOD : self::SCORE_GOOD;
		$weak = 'winrate' === $metric ? self::WINRATE_WEAK : self::SCORE_WEAK;
		if ( $value >= $good ) {
			return ' class="is-good"';
		}
		return $value < $weak ? ' class="is-weak"' : '';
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
	 * «5 декабря в 20:00» in the site time zone.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function date( int $timestamp ): string {
		$text = wp_date( 'j F в H:i', $timestamp );
		return false === $text ? '' : $text;
	}

	/**
	 * Newspaper content frame around the page.
	 *
	 * @param string $body Page markup.
	 */
	private static function frame( string $body ): string {
		$marks = array(
			'winrate' => array( self::WINRATE_GOOD, self::WINRATE_WEAK ),
			'score'   => array( self::SCORE_GOOD, self::SCORE_WEAK ),
		);
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-arena-legendaries" class="hs-alg" data-card-base="' . esc_url( self::RENDER . '256x/' ) . '" data-marks="' . esc_attr( (string) wp_json_encode( $marks ) ) . '">' . $body . '</main></div></div></div></div>';
	}
}
