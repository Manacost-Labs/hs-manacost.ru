<?php
/**
 * Battlegrounds timewarp: page markup — heading, slice switch and the tier lists.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every value is escaped while the markup is built. The tier list works without the script:
 * filters, details, animations and the table view are enhancements added by timewarp.js.
 */
final class HS_BG_Timewarp_Render {

	private const CARD_BASE = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/';
	private const ART_BASE  = 'https://art.hearthstonejson.com/v1/';

	/** Cards above the fold load eagerly. */
	private const EAGER = 16;

	/** Slices older than this are flagged as outdated. */
	private const OUTDATED = 2 * DAY_IN_SECONDS;

	/** Fewer games than this make a card's numbers approximate. */
	public const LOW_SAMPLE = 1000;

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

	/** Timewarps: heading, short label, one card's label and the tavern tier on which they are offered. */
	public const WARPS = array(
		'minor' => array( 'Малые хрономалии', 'Малые', 3, 'Малая' ),
		'major' => array( 'Большие хрономалии', 'Большие', 5, 'Большая' ),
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
		$html  = self::hero( $cards, $slice, $selection ) . self::switcher( $selection, $available );
		if ( null === $slice ) {
			$html .= array() === $available
				? '<p class="hs-bgt-empty">Статистика хрономальных карт загружается. Загляните через несколько минут.</p>'
				: '<p class="hs-bgt-empty">Для этой выборки статистики пока нет. <a href="' . esc_url( HS_BG_Timewarp_Page::url() ) . '">Показать основную выборку</a></p>';
			return self::frame( $html );
		}
		$html .= self::notice( $slice ) . HS_BG_Timewarp_Tools::render( $cards );
		$index = 0;
		foreach ( self::WARPS as $warp => $labels ) {
			$group = array_values( array_filter( $cards, static fn( array $card ): bool => $warp === $card['warp'] ) );
			$html .= self::group( $warp, $labels, $group, $index );
		}
		$html .= '<p class="hs-bgt-empty" data-hs-bgt-none hidden>Таких хрономальных карт нет. <button type="button" class="hs-bgt-link" data-hs-bgt-reset>Сбросить фильтры</button></p>'
			. self::related();
		return self::frame( $html );
	}

	/**
	 * Compact banner like the HearthPulse tier lists: breadcrumbs, the title and one line about the
	 * sample over the Battlegrounds art of the games feed, which fills the whole banner.
	 *
	 * @param list<array<string, mixed>>         $cards     Cards of the slice.
	 * @param array<string, mixed>|null          $slice     Slice.
	 * @param array{mmr: string, period: string} $selection Chosen slice.
	 */
	private static function hero( array $cards, ?array $slice, array $selection ): string {
		$facts = array( HS_BG_Timewarp_Data::MMR[ $selection['mmr'] ][1] . ', ' . mb_strtolower( HS_BG_Timewarp_Data::PERIODS[ $selection['period'] ][1] ) );
		if ( array() !== $cards ) {
			$facts[] = count( $cards ) . ' ' . self::plural( count( $cards ), 'карта', 'карты', 'карт' );
			$facts[] = self::count( (int) array_sum( array_column( $cards, 'games' ) ) ) . ' выборов';
		}
		if ( null !== $slice && $slice['fetched'] > 0 ) {
			$facts[] = 'обновлено ' . self::date( (int) $slice['fetched'] );
		}
		$items = '';
		foreach ( $facts as $fact ) {
			$items .= '<li>' . esc_html( $fact ) . '</li>';
		}
		$art = HS_BG_Timewarp_Page::asset( 'banner-820.webp' );
		return '<header class="hs-bgt-hero">'
			. '<img class="hs-bgt-hero__art" src="' . esc_url( $art ) . '" srcset="' . esc_attr( esc_url( $art ) . ' 820w, ' . esc_url( HS_BG_Timewarp_Page::asset( 'banner-1640.webp' ) ) . ' 1640w' ) . '" sizes="(max-width: 1040px) 100vw, 1040px" alt="" width="820" height="315" loading="eager" fetchpriority="high" decoding="async" data-no-lazy="1">'
			. '<div class="hs-bgt-hero__text">' . self::crumbs()
			. '<h1 class="hs-bgt-hero__title">Хрономальные карты</h1>'
			. '<ul class="hs-bgt-hero__facts">' . $items . '</ul></div>'
			. '</header>';
	}

	/** Breadcrumbs matching the page's BreadcrumbList schema: Главная › Поля сражений › Хрономальные карты. */
	private static function crumbs(): string {
		$crumbs   = array( '<a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>' );
		$category = function_exists( 'get_category_by_slug' ) ? get_category_by_slug( 'polya-srazhenij' ) : false;
		if ( $category instanceof WP_Term ) {
			$crumbs[] = '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">' . esc_html( $category->name ) . '</a>';
		}
		$crumbs[] = '<span aria-current="page">Хрономальные карты</span>';
		return '<nav class="hs-bgt-crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-bgt-crumbs__sep" aria-hidden="true">›</span>', $crumbs ) . '</nav>';
	}

	/** Compact internal links to the neighbouring Battlegrounds sections. */
	private static function related(): string {
		$links    = array(
			'<a href="' . esc_url( home_url( '/battleground/games/' ) ) . '">Финальные столы</a>',
			'<a href="' . esc_url( home_url( '/battleground/video/' ) ) . '">Видео по Полям сражений</a>',
		);
		$category = function_exists( 'get_category_by_slug' ) ? get_category_by_slug( 'polya-srazhenij' ) : false;
		if ( $category instanceof WP_Term ) {
			$links[] = '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">Гайды и статьи</a>';
		}
		return '<nav class="hs-bgt-related" aria-label="Другие разделы Полей сражений">'
			. '<span class="hs-bgt-related__label">Поля сражений:</span> '
			. implode( '<span class="hs-bgt-related__sep" aria-hidden="true">·</span>', $links )
			. '</nav>';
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
			$html .= '<div class="hs-bgt-switch__group"><span class="hs-bgt-switch__label">' . esc_html( $group[0] ) . '</span><ul class="hs-bgt-seg">';
			foreach ( $group[1] as $value => $option ) {
				$mmr    = 'mmr' === $name ? (string) $value : $selection['mmr'];
				$period = 'period' === $name ? (string) $value : $selection['period'];
				$label  = esc_html( $option[1] );
				$empty  = array() !== $available && ! in_array( HS_BG_Timewarp_Data::key( $mmr, $period ), $available, true );
				$html  .= $value === $selection[ $name ]
					? '<li><span class="is-active" aria-current="true">' . $label . '</span></li>'
					: '<li><a' . ( $empty ? ' class="is-empty"' : '' ) . ' href="' . esc_url( HS_BG_Timewarp_Page::url( $mmr, $period ) ) . '" rel="nofollow">' . $label . '</a></li>';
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
	 * One timewarp: its tier list (one lightbox gallery) and an empty table the script fills.
	 *
	 * @param string                                         $warp   Timewarp kind.
	 * @param array{0: string, 1: string, 2: int, 3: string} $labels Heading, short label, tavern tier, one card's label.
	 * @param list<array<string, mixed>>                     $cards  Cards of this timewarp.
	 * @param int                                            $index  Cards rendered before this group (eager loading).
	 */
	private static function group( string $warp, array $labels, array $cards, int &$index ): string {
		if ( array() === $cards ) {
			return '';
		}
		$id    = 'hs-bgt-' . $warp;
		$ranks = array_flip( array_column( HS_BG_Timewarp_Data::sort( $cards ), 'dbf' ) );
		$html  = '<section class="hs-bgt-group" data-hs-bgt-group="' . esc_attr( $warp ) . '" aria-labelledby="' . esc_attr( $id ) . '">'
			. '<h2 class="hs-bgt-group__title" id="' . esc_attr( $id ) . '">' . esc_html( $labels[0] ) . ' <small>' . (int) $labels[2] . '-й уровень таверны · ' . count( $cards ) . ' ' . esc_html( self::plural( count( $cards ), 'карта', 'карты', 'карт' ) ) . '</small></h2>'
			. '<div class="hs-bgt-tiers gallery" data-hs-bgt-tiers data-total="' . count( $cards ) . '">';
		foreach ( HS_BG_Timewarp_Data::by_tier( $cards ) as $tier => $members ) {
			$html .= self::tier( (string) $tier, $members, $ranks, $index );
		}
		return $html . '</div><div class="hs-bgt-table" data-hs-bgt-table data-caption="' . esc_attr( $labels[0] . ': статистика карт' ) . '" hidden></div></section>';
	}

	/**
	 * One tier row: the tier emblem and the cards.
	 *
	 * @param string                     $tier    Tier letter.
	 * @param list<array<string, mixed>> $members Cards of the tier, best first.
	 * @param array<int, int>            $ranks   Card dbf id => rank in the timewarp, from 0.
	 * @param int                        $index   Cards rendered before this row.
	 */
	private static function tier( string $tier, array $members, array $ranks, int &$index ): string {
		$html = '<section class="hs-bgt-tier hs-bgt-tier--' . esc_attr( strtolower( $tier ) ) . '" data-hs-bgt-tier="' . esc_attr( $tier ) . '" aria-label="' . esc_attr( 'Тир ' . $tier ) . '">'
			. '<div class="hs-bgt-tier__label"><img class="hs-bgt-tier__letter" src="' . esc_url( HS_BG_Timewarp_Page::asset( 'tier-' . strtolower( $tier ) . '.webp' ) ) . '" alt="" width="80" height="80" decoding="async" data-no-lazy="1"></div>'
			. '<ul class="hs-bgt-cards">';
		foreach ( $members as $card ) {
			$html .= self::tile( $card, $tier, (int) ( $ranks[ $card['dbf'] ] ?? 0 ) + 1, $index < self::EAGER );
			++$index;
		}
		return $html . '</ul></section>';
	}

	/**
	 * Card tile: square art cropped past its white margins, the chronum price, the name, the
	 * average place and the pick rate. The statistics travel in data attributes, from which the
	 * script builds the details and the table.
	 *
	 * @param array<string, mixed> $card  Card with statistics.
	 * @param string               $tier  Tier letter.
	 * @param int                  $rank  Rank in the timewarp, from 1.
	 * @param bool                 $eager Whether the image loads immediately.
	 */
	private static function tile( array $card, string $tier, int $rank, bool $eager ): string {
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
		$low    = (int) $card['games'] < self::LOW_SAMPLE;
		return '<li class="hs-bgt-card' . ( $low ? ' is-low' : '' ) . '" ' . self::attributes( $card, $tier, $rank ) . '>'
			. '<a class="hs-bgt-card__link" href="' . esc_url( self::card_image( $id, 512 ) ) . '" data-hs-lightbox data-caption="' . esc_attr( $name . ' · ' . implode( ' · ', $line ) ) . '">'
			. '<span class="hs-bgt-card__art"><img src="' . esc_url( self::art( $id, 256 ) ) . '" alt="" width="256" height="256" ' . ( $eager ? 'loading="eager" decoding="async" data-no-lazy="1"' : 'loading="lazy" decoding="async"' ) . '></span>'
			. self::cost( $card['cost'] ) . '<span class="hs-bgt-card__name">' . esc_html( $name ) . '</span></a>'
			. '<p class="hs-bgt-card__stats">'
			. ( null !== $card['avg'] ? '<span class="hs-bgt-card__avg" title="Среднее итоговое место">' . esc_html( self::place( (float) $card['avg'] ) ) . '</span>' : '' )
			. '<span class="hs-bgt-card__pick" title="Частота выбора">' . esc_html( self::percent( (float) $card['pick'] ) ) . '</span></p>'
			. '</li>';
	}

	/**
	 * Chronum price on the portrait corner: the in-game gem for 1–3, a plain gem otherwise.
	 *
	 * @param mixed $cost Price or null.
	 */
	private static function cost( $cost ): string {
		if ( ! is_int( $cost ) ) {
			return '';
		}
		$icon = in_array( $cost, HS_BG_Timewarp_Tools::CHRONUM_ICONS, true );
		return '<span class="hs-bgt-card__cost' . ( $icon ? ' hs-bgt-cost-' . $cost : '' ) . '" aria-hidden="true">' . ( $icon ? '' : $cost ) . '</span>';
	}

	/**
	 * Data attributes for the filters, the details and the table (numbers in machine format).
	 *
	 * @param array<string, mixed> $card Card with statistics.
	 * @param string               $tier Tier letter.
	 * @param int                  $rank Rank in the timewarp, from 1.
	 */
	private static function attributes( array $card, string $tier, int $rank ): string {
		$values = array(
			'card'   => (string) $card['id'],
			'en'     => (string) $card['en'],
			'type'   => (string) $card['type'],
			'cost'   => null === $card['cost'] ? '' : (string) $card['cost'],
			'tribes' => implode( ' ', $card['tribes'] ),
			'mech'   => implode( ' ', $card['mech'] ?? array() ),
			'meta'   => self::meta( $card ),
			'text'   => (string) ( $card['text'] ?? '' ),
			'tier'   => $tier,
			'rank'   => (string) $rank,
			'avg'    => null === $card['avg'] ? '' : (string) $card['avg'],
			'top1'   => null === $card['top1'] ? '' : (string) $card['top1'],
			'pick'   => (string) $card['pick'],
			'pop'    => null === $card['pop'] ? '' : (string) $card['pop'],
			'games'  => (string) (int) $card['games'],
			'dist'   => is_array( $card['dist'] ) ? implode( ',', array_map( 'strval', $card['dist'] ) ) : '',
		);
		$html   = array();
		foreach ( array_filter( $values, static fn( string $value ): bool => '' !== $value ) as $key => $value ) {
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
	 * Newspaper content frame; the root id scopes every style.
	 *
	 * @param string $body Escaped page body.
	 */
	private static function frame( string $body ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-bg-timewarp" class="hs-bgt" data-art-base="' . esc_url( self::ART_BASE . '256x/' ) . '" data-card-base="' . esc_url( self::CARD_BASE ) . '" data-asset-base="' . esc_url( HS_BG_Timewarp_Page::asset( '' ) ) . '">' . $body . '</main></div></div></div></div>';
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
