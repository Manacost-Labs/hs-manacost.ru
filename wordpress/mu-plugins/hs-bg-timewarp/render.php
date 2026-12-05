<?php
/**
 * Battlegrounds timewarp: page markup — heading, slice switch, filters and the tier lists.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every value is escaped while the markup is built. The tier list works without the script:
 * filters, the table view and sorting are enhancements added by timewarp.js.
 */
final class HS_BG_Timewarp_Render {

	private const CARD_BASE = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/';
	private const ART_BASE  = 'https://art.hearthstonejson.com/v1/';
	private const SOURCE    = 'https://hsreplay.net/battlegrounds/timewarp/';

	/** Cards above the fold load eagerly. */
	private const EAGER = 12;

	/** Slices older than this are flagged as outdated. */
	private const OUTDATED = 2 * DAY_IN_SECONDS;

	/** Minion types: plural label for filters, singular for the card line. */
	public const TRIBES = array(
		'BEAST'      => array( 'Звери', 'Зверь' ),
		'DEMON'      => array( 'Демоны', 'Демон' ),
		'DRAGON'     => array( 'Драконы', 'Дракон' ),
		'ELEMENTAL'  => array( 'Элементали', 'Элементаль' ),
		'MECHANICAL' => array( 'Механизмы', 'Механизм' ),
		'MURLOC'     => array( 'Мурлоки', 'Мурлок' ),
		'NAGA'       => array( 'Наги', 'Нага' ),
		'PIRATE'     => array( 'Пираты', 'Пират' ),
		'QUILBOAR'   => array( 'Свинобразы', 'Свинобраз' ),
		'UNDEAD'     => array( 'Нежить', 'Нежить' ),
		'ABERRATION' => array( 'Аберрации', 'Аберрация' ),
		'ALL'        => array( 'Все типы', 'Все типы' ),
	);

	/** Timewarps: heading and the tavern tier on which they are offered. */
	public const WARPS = array(
		'minor' => array( 'Малые хрономалии', 'Малые', 3 ),
		'major' => array( 'Большие хрономалии', 'Большие', 5 ),
	);

	/**
	 * Whole page inside the Newspaper content frame.
	 *
	 * @param array<string, mixed>|null          $slice     Cards of the chosen slice, or null.
	 * @param array{mmr: string, period: string} $selection Chosen slice.
	 * @param array<int, string>                 $available Keys of imported slices.
	 */
	public static function page( ?array $slice, array $selection, array $available ): string {
		$cards = null === $slice ? array() : $slice['cards'];
		$html  = self::masthead( $cards, $slice ) . self::switcher( $selection, $available );
		if ( null === $slice ) {
			$html .= array() === $available
				? '<p class="hs-bgt-empty">Статистика хрономальных карт загружается. Загляните через несколько минут.</p>'
				: '<p class="hs-bgt-empty">Для этой выборки статистики пока нет. <a href="' . esc_url( HS_BG_Timewarp_Page::url() ) . '">Показать основную выборку</a></p>';
			return self::frame( $html . self::about( $selection, null ) );
		}
		$html .= self::notice( $slice ) . self::tools( $cards );
		$index = 0;
		foreach ( self::WARPS as $warp => $labels ) {
			$group = array_values( array_filter( $cards, static fn( array $card ): bool => $warp === $card['warp'] ) );
			$html .= self::group( $warp, $labels, $group, $index );
		}
		$html .= '<p class="hs-bgt-empty" data-hs-bgt-none hidden>Таких хрономальных карт нет. <button type="button" class="hs-bgt-link" data-hs-bgt-reset>Сбросить фильтры</button></p>';
		return self::frame( $html . self::about( $selection, $slice ) );
	}

	/**
	 * Heading with the size of the sample and a fan of the three strongest cards.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 * @param array<string, mixed>|null  $slice Slice.
	 */
	private static function masthead( array $cards, ?array $slice ): string {
		$stats = '';
		if ( array() !== $cards ) {
			$games  = array_sum( array_column( $cards, 'games' ) );
			$stats .= '<div><dt>хрономальных карт</dt><dd>' . count( $cards ) . '</dd></div>';
			$stats .= '<div><dt>выборов в статистике</dt><dd>' . esc_html( self::count( (int) $games ) ) . '</dd></div>';
		}
		if ( null !== $slice && $slice['fetched'] > 0 ) {
			$stats .= '<div><dt>обновлено</dt><dd>' . esc_html( self::date( (int) $slice['fetched'] ) ) . '</dd></div>';
		}
		$fan = '';
		foreach ( array_slice( HS_BG_Timewarp_Data::sort( $cards ), 0, 3 ) as $position => $card ) {
			$fan .= '<span class="hs-bgt-hero__card hs-bgt-hero__card--' . ( $position + 1 ) . '"><img src="' . esc_url( self::art( (string) $card['id'], 512 ) ) . '" alt="" width="512" height="512" decoding="async"' . ( 0 === $position ? ' fetchpriority="high"' : '' ) . '></span>';
		}
		return '<header class="hs-bgt-hero">'
			. '<div class="hs-bgt-hero__text"><p class="hs-bgt-hero__eyebrow">Hearthstone · Поля сражений</p>'
			. '<h1 class="hs-bgt-hero__title">Хрономальные карты: тир-лист</h1>'
			. '<p class="hs-bgt-hero__lead">Какие карты брать на малой и большой хрономалии. Тиры, среднее итоговое место, доля первых мест и частота выбора по статистике HSReplay. Наведите на карту, чтобы увидеть подробности, нажмите, чтобы открыть её крупно.</p>'
			. ( '' !== $stats ? '<dl class="hs-bgt-hero__stats">' . $stats . '</dl>' : '' )
			. '</div>'
			. ( '' !== $fan ? '<div class="hs-bgt-hero__fan" aria-hidden="true">' . $fan . '</div>' : '' )
			. '</header>';
	}

	/**
	 * Links to the other MMR groups and periods.
	 *
	 * @param array{mmr: string, period: string} $selection Chosen slice.
	 * @param array<int, string>                 $available Keys of imported slices.
	 */
	private static function switcher( array $selection, array $available ): string {
		$groups = array(
			'mmr'    => array( 'Рейтинг игроков', HS_BG_Timewarp_Data::MMR ),
			'period' => array( 'Период', HS_BG_Timewarp_Data::PERIODS ),
		);
		$html   = '<nav class="hs-bgt-switch" aria-label="Выборка статистики">';
		foreach ( $groups as $name => $group ) {
			$html .= '<div class="hs-bgt-switch__group"><span class="hs-bgt-switch__label">' . esc_html( $group[0] ) . '</span><ul>';
			foreach ( $group[1] as $value => $option ) {
				$mmr    = 'mmr' === $name ? (string) $value : $selection['mmr'];
				$period = 'period' === $name ? (string) $value : $selection['period'];
				$label  = esc_html( $option[1] );
				$empty  = array() !== $available && ! in_array( HS_BG_Timewarp_Data::key( $mmr, $period ), $available, true );
				$html  .= $value === $selection[ $name ]
					? '<li><span class="hs-bgt-chip is-active" aria-current="true">' . $label . '</span></li>'
					: '<li><a class="hs-bgt-chip' . ( $empty ? ' is-empty' : '' ) . '" href="' . esc_url( HS_BG_Timewarp_Page::url( $mmr, $period ) ) . '" rel="nofollow">' . $label . '</a></li>';
			}
			$html .= '</ul></div>';
		}
		return $html . '</nav>';
	}

	/**
	 * Note about outdated or free-only statistics.
	 *
	 * @param array<string, mixed> $slice Slice.
	 */
	private static function notice( array $slice ): string {
		$notes = array();
		if ( $slice['stale'] || ( $slice['fetched'] > 0 && time() - (int) $slice['fetched'] > self::OUTDATED ) ) {
			$notes[] = 'Статистика давно не обновлялась' . ( $slice['fetched'] > 0 ? ' (данные от ' . self::date( (int) $slice['fetched'] ) . ')' : '' ) . '.';
		}
		if ( 'premium' !== $slice['level'] ) {
			$notes[] = 'Сейчас доступны только частота выбора и число игр: тиры рассчитаны по частоте выбора.';
		}
		return array() === $notes ? '' : '<p class="hs-bgt-notice">' . esc_html( implode( ' ', $notes ) ) . '</p>';
	}

	/**
	 * Filters; hidden until the script takes over, the plain page shows every card.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the slice.
	 */
	private static function tools( array $cards ): string {
		$counts = array_count_values( array_column( $cards, 'warp' ) );
		$warps  = '';
		foreach ( self::WARPS as $warp => $labels ) {
			$warps .= '<button type="button" class="hs-bgt-chip" data-hs-bgt-warp="' . esc_attr( $warp ) . '" aria-pressed="' . ( 'minor' === $warp ? 'true' : 'false' ) . '">'
				. esc_html( $labels[1] ) . ' <small>' . (int) $labels[2] . ' таверна</small> <span class="hs-bgt-count">' . (int) ( $counts[ $warp ] ?? 0 ) . '</span></button>';
		}
		$types  = self::options(
			'type',
			array(
				'minion' => 'Существа',
				'spell'  => 'Заклинания',
			),
			array_column( $cards, 'type' )
		);
		$costs  = array();
		$tribes = array();
		foreach ( $cards as $card ) {
			if ( null !== $card['cost'] ) {
				$costs[ (string) $card['cost'] ] = self::chronum( (int) $card['cost'] );
			}
			foreach ( $card['tribes'] as $tribe ) {
				$tribes[ $tribe ] = self::TRIBES[ $tribe ][0];
			}
		}
		ksort( $costs, SORT_NUMERIC );
		$tribes = array_intersect_key( self::TRIBES, $tribes );
		return '<section class="hs-bgt-tools" aria-label="Фильтры хрономальных карт" data-hs-bgt-tools hidden>'
			. '<div class="hs-bgt-tools__row"><span class="hs-bgt-tools__label">Хрономалия</span><div class="hs-bgt-chips hs-bgt-chips--warp" role="group" aria-label="Хрономалия">' . $warps . '</div></div>'
			. '<div class="hs-bgt-tools__row"><span class="hs-bgt-tools__label">Карта</span><div class="hs-bgt-chips" role="group" aria-label="Тип карты">' . $types . '</div></div>'
			. ( array() !== $costs ? '<div class="hs-bgt-tools__row"><span class="hs-bgt-tools__label">Цена</span><div class="hs-bgt-chips" role="group" aria-label="Цена в хронумах">' . self::options( 'cost', $costs, array() ) . '</div></div>' : '' )
			. ( array() !== $tribes ? '<div class="hs-bgt-tools__row"><span class="hs-bgt-tools__label">Тип существ</span><div class="hs-bgt-chips" role="group" aria-label="Тип существ">' . self::options( 'tribe', array_map( static fn( array $labels ): string => $labels[0], $tribes ), array() ) . '</div></div>' : '' )
			. '<div class="hs-bgt-tools__row hs-bgt-tools__row--end">'
			. '<label class="hs-bgt-search"><span class="screen-reader-text">Найти карту</span><input type="search" placeholder="Найти карту" autocomplete="off" maxlength="60" data-hs-bgt-search></label>'
			. '<div class="hs-bgt-chips hs-bgt-view" role="group" aria-label="Вид"><button type="button" class="hs-bgt-chip" data-hs-bgt-view="tiers" aria-pressed="true">Тир-лист</button><button type="button" class="hs-bgt-chip" data-hs-bgt-view="table" aria-pressed="false">Таблица</button></div>'
			. '</div>'
			. '<p class="hs-bgt-tools__found" aria-live="polite" data-hs-bgt-found></p>'
			. '</section>';
	}

	/**
	 * «All» and one toggle per value of a filter.
	 *
	 * @param string                $filter  Filter name.
	 * @param array<string, string> $options Value => label.
	 * @param array<int, mixed>     $present Values present in the slice; empty keeps every option.
	 */
	private static function options( string $filter, array $options, array $present ): string {
		$html = '<button type="button" class="hs-bgt-chip" data-hs-bgt-' . esc_attr( $filter ) . '="" aria-pressed="true">Все</button>';
		foreach ( $options as $value => $label ) {
			if ( array() !== $present && ! in_array( $value, $present, true ) ) {
				continue;
			}
			$html .= '<button type="button" class="hs-bgt-chip" data-hs-bgt-' . esc_attr( $filter ) . '="' . esc_attr( (string) $value ) . '" aria-pressed="false">' . esc_html( $label ) . '</button>';
		}
		return $html;
	}

	/**
	 * One timewarp: its tier list and an empty table the script fills from the tiles.
	 *
	 * @param string                              $warp   Timewarp kind.
	 * @param array{0: string, 1: string, 2: int} $labels Heading, short label, tavern tier.
	 * @param list<array<string, mixed>>          $cards  Cards of this timewarp.
	 * @param int                                 $index  Cards rendered before this group (eager loading).
	 */
	private static function group( string $warp, array $labels, array $cards, int &$index ): string {
		if ( array() === $cards ) {
			return '';
		}
		$id   = 'hs-bgt-' . $warp;
		$html = '<section class="hs-bgt-group" data-hs-bgt-group="' . esc_attr( $warp ) . '" aria-labelledby="' . esc_attr( $id ) . '">'
			. '<h2 class="hs-bgt-group__title" id="' . esc_attr( $id ) . '">' . esc_html( $labels[0] ) . ' <small>' . (int) $labels[2] . '-й уровень таверны · ' . count( $cards ) . ' ' . esc_html( self::plural( count( $cards ), 'карта', 'карты', 'карт' ) ) . '</small></h2>'
			. '<div class="hs-bgt-tiers" data-hs-bgt-tiers>';
		foreach ( HS_BG_Timewarp_Data::by_tier( $cards ) as $tier => $members ) {
			$html .= self::tier( (string) $tier, $members, $warp, $index );
		}
		return $html . '</div><div class="hs-bgt-table" data-hs-bgt-table data-caption="' . esc_attr( $labels[0] . ': статистика карт' ) . '" hidden></div></section>';
	}

	/**
	 * One tier row: the letter, the range of average places and the cards.
	 *
	 * @param string                     $tier    Tier letter.
	 * @param list<array<string, mixed>> $members Cards of the tier, best first.
	 * @param string                     $warp    Timewarp kind.
	 * @param int                        $index   Cards rendered before this row.
	 */
	private static function tier( string $tier, array $members, string $warp, int &$index ): string {
		$places = array_filter( array_column( $members, 'avg' ), 'is_float' );
		$range  = array() === $places ? '' : ( min( $places ) === max( $places ) ? self::place( min( $places ) ) : self::place( min( $places ) ) . '–' . self::place( max( $places ) ) );
		$html   = '<section class="hs-bgt-tier hs-bgt-tier--' . esc_attr( strtolower( $tier ) ) . '" data-hs-bgt-tier="' . esc_attr( $tier ) . '" aria-label="' . esc_attr( 'Тир ' . $tier ) . '">'
			. '<div class="hs-bgt-tier__label"><span class="hs-bgt-tier__letter" aria-hidden="true">' . esc_html( $tier ) . '</span>'
			. ( '' !== $range ? '<span class="hs-bgt-tier__range"><span class="screen-reader-text">Среднее место </span>' . esc_html( $range ) . '</span>' : '' )
			. '</div><ul class="hs-bgt-cards gallery" data-group="' . esc_attr( 'timewarp-' . $warp ) . '">';
		foreach ( $members as $card ) {
			$html .= self::tile( $card, $tier, $index < self::EAGER );
			++$index;
		}
		return $html . '</ul></section>';
	}

	/**
	 * Card tile: the rendered card with its average place and pick rate. The statistics travel in
	 * data attributes, from which the script builds the hover details and the table.
	 *
	 * @param array<string, mixed> $card  Card with statistics.
	 * @param string               $tier  Tier letter.
	 * @param bool                 $eager Whether the image loads immediately.
	 */
	private static function tile( array $card, string $tier, bool $eager ): string {
		$id   = (string) $card['id'];
		$name = (string) $card['name'];
		$line = array( 'тир ' . $tier );
		if ( null !== $card['avg'] ) {
			$line[] = 'среднее место ' . self::place( (float) $card['avg'] );
		}
		if ( null !== $card['top1'] ) {
			$line[] = 'топ-1 ' . self::percent( (float) $card['top1'] );
		}
		$line[] = 'выбирают ' . self::percent( (float) $card['pick'] );
		$cost   = null === $card['cost'] ? '' : '<span class="hs-bgt-card__cost" aria-hidden="true">' . (int) $card['cost'] . '</span>';
		return '<li class="hs-bgt-card" ' . self::attributes( $card, $tier ) . '>'
			. '<a class="hs-bgt-card__link" href="' . esc_url( self::card_image( $id, 512 ) ) . '" data-hs-lightbox data-caption="' . esc_attr( $name . ' · ' . implode( ' · ', $line ) ) . '">'
			. '<span class="hs-bgt-card__art"><img src="' . esc_url( self::art( $id, 256 ) ) . '" alt="" width="256" height="256" loading="' . ( $eager ? 'eager' : 'lazy' ) . '" decoding="async"></span>'
			. $cost . '<span class="hs-bgt-card__name">' . esc_html( $name ) . '</span></a>'
			. '<p class="hs-bgt-card__stats">'
			. ( null !== $card['avg'] ? '<span class="hs-bgt-card__avg" title="Среднее итоговое место">' . esc_html( self::place( (float) $card['avg'] ) ) . '</span>' : '' )
			. '<span class="hs-bgt-card__pick" title="Частота выбора">' . esc_html( self::percent( (float) $card['pick'] ) ) . '</span></p>'
			. '</li>';
	}

	/**
	 * Data attributes for the filters, the hover details and the table (numbers in machine format).
	 *
	 * @param array<string, mixed> $card Card with statistics.
	 * @param string               $tier Tier letter.
	 */
	private static function attributes( array $card, string $tier ): string {
		$values = array(
			'card'   => (string) $card['id'],
			'en'     => (string) $card['en'],
			'type'   => (string) $card['type'],
			'cost'   => null === $card['cost'] ? '' : (string) $card['cost'],
			'tribes' => implode( ' ', $card['tribes'] ),
			'meta'   => self::meta( $card ),
			'tier'   => $tier,
			'avg'    => null === $card['avg'] ? '' : (string) $card['avg'],
			'top1'   => null === $card['top1'] ? '' : (string) $card['top1'],
			'pick'   => (string) $card['pick'],
			'pop'    => null === $card['pop'] ? '' : (string) $card['pop'],
			'games'  => (string) (int) $card['games'],
			'dist'   => is_array( $card['dist'] ) ? implode( ',', array_map( 'strval', $card['dist'] ) ) : '',
		);
		$html   = array();
		foreach ( $values as $key => $value ) {
			$html[] = 'data-' . $key . '="' . esc_attr( $value ) . '"';
		}
		return implode( ' ', $html );
	}

	/**
	 * «Существо · Элементаль · 2 хронума».
	 *
	 * @param array<string, mixed> $card Card.
	 */
	public static function meta( array $card ): string {
		$parts = array( 'spell' === $card['type'] ? 'Заклинание' : 'Существо' );
		foreach ( $card['tribes'] as $tribe ) {
			$parts[] = self::TRIBES[ $tribe ][1];
		}
		if ( null !== $card['cost'] ) {
			$parts[] = self::chronum( (int) $card['cost'] );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * How to read the page and where the numbers come from.
	 *
	 * @param array{mmr: string, period: string} $selection Chosen slice.
	 * @param array<string, mixed>|null          $slice     Slice.
	 */
	private static function about( array $selection, ?array $slice ): string {
		$sample = HS_BG_Timewarp_Data::MMR[ $selection['mmr'] ][1] . ', ' . mb_strtolower( HS_BG_Timewarp_Data::PERIODS[ $selection['period'] ][1] );
		return '<section class="hs-bgt-about" aria-labelledby="hs-bgt-about">'
			. '<h2 id="hs-bgt-about">Как читать тир-лист</h2>'
			. '<p>На хрономалии — на 3-м и 5-м уровне таверны — игрок выбирает одну из предложенных хрономальных карт и платит за неё хронумами. Тир показывает, насколько выбор карты связан с высоким итоговым местом: S — лучшие карты, F — самые слабые. Тиры малых и больших хрономалий считаются отдельно.</p>'
			. '<ul><li><b>Среднее место</b> — средний итоговый результат игроков, взявших карту: чем меньше, тем лучше.</li>'
			. '<li><b>Топ-1</b> — доля партий с картой, закончившихся первым местом.</li>'
			. '<li><b>Выбирают</b> — как часто карту берут, когда её предлагают; <b>популярность</b> — доля партий, в которых её взяли.</li></ul>'
			. '<p class="hs-bgt-about__source">Статистика <a href="' . esc_url( self::SOURCE ) . '" rel="nofollow noopener" target="_blank">HSReplay<span class="screen-reader-text"> (откроется в новой вкладке)</span></a> через API Колоды; выборка: ' . esc_html( $sample )
			. ( null !== $slice && $slice['fetched'] > 0 ? '; обновлено ' . esc_html( self::date( (int) $slice['fetched'] ) ) : '' ) . '.</p>'
			. '</section>';
	}

	/**
	 * Newspaper content frame; the root id scopes every style.
	 *
	 * @param string $body Escaped page body.
	 */
	private static function frame( string $body ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-bg-timewarp" class="hs-bgt" data-art-base="' . esc_url( self::ART_BASE . '256x/' ) . '" data-card-base="' . esc_url( self::CARD_BASE ) . '">' . $body . '</main></div></div></div></div>';
	}

	/**
	 * Rendered Battlegrounds card in Russian.
	 *
	 * @param string $card Card id.
	 * @param int    $size 256 or 512.
	 */
	public static function card_image( string $card, int $size ): string {
		return self::CARD_BASE . ( 512 === $size ? '512x/' : '256x/' ) . rawurlencode( $card ) . '.png';
	}

	/**
	 * Square card art, WebP.
	 *
	 * @param string $card Card id.
	 * @param int    $size 256 or 512.
	 */
	public static function art( string $card, int $size ): string {
		return self::ART_BASE . ( 512 === $size ? '512x/' : '256x/' ) . rawurlencode( $card ) . '.webp';
	}

	/**
	 * «3,84».
	 *
	 * @param float $place Average place.
	 */
	public static function place( float $place ): string {
		return number_format( $place, 2, ',', '' );
	}

	/**
	 * «27,1%».
	 *
	 * @param float $share Percentage.
	 */
	public static function percent( float $share ): string {
		return number_format( $share, 1, ',', '' ) . '%';
	}

	/**
	 * «26 872», «1,2 млн».
	 *
	 * @param int $value Count.
	 */
	public static function count( int $value ): string {
		if ( $value >= 1000000 ) {
			return number_format( $value / 1000000, 1, ',', '' ) . "\u{00A0}млн";
		}
		return number_format( $value, 0, ',', "\u{00A0}" );
	}

	/**
	 * «2 хронума».
	 *
	 * @param int $cost Price in chronum.
	 */
	public static function chronum( int $cost ): string {
		return $cost . "\u{00A0}" . self::plural( $cost, 'хронум', 'хронума', 'хронумов' );
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $number Number.
	 * @param string $one    Form for 1, 21 and so on.
	 * @param string $few    Form for 2–4, 22–24 and so on.
	 * @param string $many   Form for 0, 5–20 and so on.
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
	 * Local date and time, «5 декабря, 21:52».
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function date( int $timestamp ): string {
		$text = wp_date( 'j F, H:i', $timestamp );
		return false === $text ? '' : $text;
	}
}
