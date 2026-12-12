<?php
/**
 * Battlegrounds heroes: page markup — heading, slice switch and the tier list.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every value is escaped while the markup is built. The tier list works without the script:
 * filters, details, the hero window and the table view are enhancements added by heroes.js.
 */
final class HS_BG_Heroes_Render {

	private const CARD_BASE = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/';
	private const ART_BASE  = 'https://art.hearthstonejson.com/v1/';

	/** Portraits above the fold load eagerly. */
	private const EAGER = 16;

	/** Slices older than this are flagged as outdated. */
	private const OUTDATED = 2 * DAY_IN_SECONDS;

	/** Minion types: plural label for filters, label of a build «через …». */
	public const TRIBES = array(
		'BEAST'      => array( 'Звери', 'Звери' ),
		'DEMON'      => array( 'Демоны', 'Демоны' ),
		'DRAGON'     => array( 'Драконы', 'Драконы' ),
		'ELEMENTAL'  => array( 'Элементали', 'Элементали' ),
		'MECHANICAL' => array( 'Механизмы', 'Механизмы' ),
		'MURLOC'     => array( 'Мурлоки', 'Мурлоки' ),
		'NAGA'       => array( 'Наги', 'Наги' ),
		'PIRATE'     => array( 'Пираты', 'Пираты' ),
		'QUILBOAR'   => array( 'Свинобразы', 'Свинобразы' ),
		'UNDEAD'     => array( 'Нежить', 'Нежить' ),
		'ABERRATION' => array( 'Аберрации', 'Аберрации' ),
	);

	/** Related Battlegrounds pages under the tier list. */
	private const RELATED = array(
		array( '/battleground/timewarp/', 'Хрономальные карты' ),
		array( '/battleground/games/', 'Финальные столы' ),
		array( '/battleground/video/', 'Видео' ),
		array( '/category/polya-srazhenij/gajdy-geroi-polej-srazhenij/', 'Гайды по героям' ),
	);

	/**
	 * Whole page inside the Newspaper content frame.
	 *
	 * @param array<string, mixed>|null          $slice     Heroes of the chosen slice, or null.
	 * @param array{mmr: string, period: string} $selection Chosen slice.
	 * @param array<int, string>                 $available Keys of imported slices.
	 */
	public static function page( ?array $slice, array $selection, array $available ): string {
		$heroes = null === $slice ? array() : $slice['heroes'];
		$html   = self::banner( $heroes, $slice, $selection ) . self::switcher( $selection, $available );
		if ( null === $slice ) {
			$html .= array() === $available
				? '<p class="hs-bgh-empty">Статистика героев загружается. Загляните через несколько минут.</p>'
				: '<p class="hs-bgh-empty">Для этой выборки статистики пока нет. <a href="' . esc_url( HS_BG_Heroes_Page::url() ) . '">Показать основную выборку</a></p>';
			return self::frame( $html . self::related() );
		}
		$html .= self::notice( $slice )
			. '<p>Топ-4 показывает, как часто герой заканчивает партию на местах с первого по четвёртое. В топ-1 засчитывается только первое место.</p>'
			. HS_BG_Heroes_Tools::render( $heroes ) . self::group( $heroes );
		$html .= '<p class="hs-bgh-empty" data-hs-bgh-none hidden>Таких героев нет. <button type="button" class="hs-bgh-link" data-hs-bgh-reset>Сбросить фильтры</button></p>';
		return self::frame( $html . self::examples( $heroes ) . self::related() );
	}

	/**
	 * Show counts from the separate final-board feed, never as the tier list sample size.
	 *
	 * @param list<array<string, mixed>> $heroes Heroes of the slice.
	 */
	private static function examples( array $heroes ): string {
		if ( ! class_exists( 'HS_BG_Games_Page' ) || HS_BG_Games_Page::disabled() ) {
			return '';
		}
		$names = array_column( $heroes, 'name', 'id' );
		$links = array();
		foreach ( HS_BG_Games_Filters::heroes( HS_BG_Games_Sync::feed()['games'] ) as $id => $count ) {
			if ( ! isset( $names[ $id ] ) ) {
				continue;
			}
			$url     = HS_BG_Games_Filters::url(
				array(
					'hero'   => $id,
					'type'   => '',
					'rating' => 0,
				)
			);
			$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html( $names[ $id ] ) . ' (' . (int) $count . ')</a>';
		}
		return array() === $links ? '' : '<details><summary>Финальные столы по героям</summary><p>В скобках указано число партий в ленте финальных столов. У этой ленты своя выборка.</p>'
			. implode( ' · ', $links ) . '</details>';
	}

	/**
	 * Compact banner like the HearthPulse tier lists: breadcrumbs, the title and one line about the
	 * sample over hero portraits that fill the whole banner.
	 *
	 * @param list<array<string, mixed>>         $heroes    Heroes of the slice.
	 * @param array<string, mixed>|null          $slice     Slice.
	 * @param array{mmr: string, period: string} $selection Chosen slice.
	 */
	private static function banner( array $heroes, ?array $slice, array $selection ): string {
		$facts = array( HS_BG_Heroes_Data::MMR[ $selection['mmr'] ][1] . ', ' . mb_strtolower( HS_BG_Heroes_Data::PERIODS[ $selection['period'] ][1] ) );
		if ( array() !== $heroes ) {
			$facts[] = count( $heroes ) . ' ' . self::plural( count( $heroes ), 'герой', 'героя', 'героев' );
		}
		if ( null !== $slice && $slice['fetched'] > 0 ) {
			$facts[] = 'обновлено ' . self::date( (int) $slice['fetched'] );
		}
		$items = '';
		foreach ( $facts as $fact ) {
			$items .= '<li>' . esc_html( $fact ) . '</li>';
		}
		$crumbs = '';
		foreach ( HS_BG_Heroes_Seo::trail() as $index => list( $name, $url ) ) {
			$last    = count( HS_BG_Heroes_Seo::trail() ) - 1 === $index;
			$crumbs .= '<li>' . ( $last ? '<span aria-current="page">' . esc_html( $name ) . '</span>' : '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>' ) . '</li>';
		}
		$art = HS_BG_Heroes_Page::asset( 'banner-820.webp' );
		return '<header class="hs-bgh-hero">'
			. '<img class="hs-bgh-hero__art" src="' . esc_url( $art ) . '" srcset="' . esc_attr( esc_url( $art ) . ' 820w, ' . esc_url( HS_BG_Heroes_Page::asset( 'banner-1240.webp' ) ) . ' 1240w, ' . esc_url( HS_BG_Heroes_Page::asset( 'banner-1640.webp' ) ) . ' 1640w' ) . '" sizes="(max-width: 1040px) 100vw, 1040px" alt="" width="820" height="315" loading="eager" fetchpriority="high" decoding="async" data-no-lazy="1">'
			. '<div class="hs-bgh-hero__text"><nav class="hs-bgh-hero__crumbs" aria-label="Навигация по разделам"><ol>' . $crumbs . '</ol></nav>'
			. '<h1 class="hs-bgh-hero__title">Тир-лист героев</h1>'
			. '<ul class="hs-bgh-hero__facts">' . $items . '</ul></div>'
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
			'mmr'    => array( 'Рейтинг игроков', HS_BG_Heroes_Data::MMR ),
			'period' => array( 'Период', HS_BG_Heroes_Data::PERIODS ),
		);
		$html   = '<nav class="hs-bgh-switch" aria-label="Выборка статистики">';
		foreach ( $groups as $name => $group ) {
			$html .= '<div class="hs-bgh-switch__group"><span class="hs-bgh-switch__label">' . esc_html( $group[0] ) . '</span><ul class="hs-bgh-seg">';
			foreach ( $group[1] as $value => $option ) {
				$mmr    = 'mmr' === $name ? (string) $value : $selection['mmr'];
				$period = 'period' === $name ? (string) $value : $selection['period'];
				$label  = esc_html( $option[1] );
				$empty  = array() !== $available && ! in_array( HS_BG_Heroes_Data::key( $mmr, $period ), $available, true );
				$html  .= $value === $selection[ $name ]
					? '<li><span class="is-active" aria-current="true">' . $label . '</span></li>'
					: '<li><a' . ( $empty ? ' class="is-empty"' : '' ) . ' href="' . esc_url( HS_BG_Heroes_Page::url( $mmr, $period ) ) . '" rel="nofollow">' . $label . '</a></li>';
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
			$notes[] = 'Сейчас доступна только сокращённая статистика: тиры рассчитаны по среднему месту.';
		}
		return array() === $notes ? '' : '<p class="hs-bgh-notice">' . esc_html( implode( ' ', $notes ) ) . '</p>';
	}

	/**
	 * The tier list and an empty table the script fills.
	 *
	 * @param list<array<string, mixed>> $heroes Heroes of the slice.
	 */
	private static function group( array $heroes ): string {
		if ( array() === $heroes ) {
			return '';
		}
		$ranks = array_flip( array_column( HS_BG_Heroes_Data::sort( $heroes ), 'dbf' ) );
		$index = 0;
		$html  = '<section class="hs-bgh-group" data-hs-bgh-group="heroes" aria-label="Тир-лист героев">'
			. '<div class="hs-bgh-tiers" data-hs-bgh-tiers data-total="' . count( $heroes ) . '">';
		foreach ( HS_BG_Heroes_Data::by_tier( $heroes ) as $tier => $members ) {
			$html .= self::tier( (string) $tier, $members, $ranks, $index );
		}
		return $html . '</div><div class="hs-bgh-table" data-hs-bgh-table data-caption="Герои Полей сражений: статистика" hidden></div></section>';
	}

	/**
	 * One tier row: the tier emblem and the heroes.
	 *
	 * @param string                     $tier    Tier letter.
	 * @param list<array<string, mixed>> $members Heroes of the tier, best first.
	 * @param array<int, int>            $ranks   Hero dbf id => rank, from 0.
	 * @param int                        $index   Heroes rendered before this row.
	 */
	private static function tier( string $tier, array $members, array $ranks, int &$index ): string {
		$html = '<section class="hs-bgh-tier hs-bgh-tier--' . esc_attr( strtolower( $tier ) ) . '" data-hs-bgh-tier="' . esc_attr( $tier ) . '" aria-label="' . esc_attr( 'Тир ' . $tier ) . '">'
			. '<div class="hs-bgh-tier__label"><img class="hs-bgh-tier__letter" src="' . esc_url( HS_BG_Heroes_Page::asset( 'tier-' . strtolower( $tier ) . '.webp' ) ) . '" alt="" width="80" height="80" decoding="async" data-no-lazy="1"></div>'
			. '<ul class="hs-bgh-cards">';
		foreach ( $members as $hero ) {
			$html .= self::tile( $hero, $tier, (int) ( $ranks[ $hero['dbf'] ] ?? 0 ) + 1, $index < self::EAGER );
			++$index;
		}
		return $html . '</ul></section>';
	}

	/**
	 * Hero tile: the portrait cropped past its white margins, the armor, the name, the average
	 * place and the pick rate. The statistics travel in data attributes, from which the script
	 * builds the details, the hero window and the table.
	 *
	 * @param array<string, mixed> $hero  Hero with statistics.
	 * @param string               $tier  Tier letter.
	 * @param int                  $rank  Rank in the slice, from 1.
	 * @param bool                 $eager Whether the portrait loads immediately.
	 */
	private static function tile( array $hero, string $tier, int $rank, bool $eager ): string {
		$name = (string) $hero['name'];
		return '<li class="hs-bgh-card" ' . self::attributes( $hero, $tier, $rank ) . '>'
			. '<button type="button" class="hs-bgh-card__link" data-hs-bgh-open aria-haspopup="dialog">'
			. '<span class="hs-bgh-card__art"><img src="' . esc_url( self::art( (string) $hero['id'], 256 ) ) . '" alt="" width="256" height="256" ' . ( $eager ? 'loading="eager" decoding="async" data-no-lazy="1"' : 'loading="lazy" decoding="async"' ) . '></span>'
			. self::armor( $hero['armor'] ?? null ) . '<span class="hs-bgh-card__name">' . esc_html( $name ) . '</span></button>'
			. '<p class="hs-bgh-card__stats">'
			. '<span class="hs-bgh-card__avg" title="Среднее итоговое место">' . esc_html( self::place( (float) $hero['avg'] ) ) . '</span>'
			. '<span class="hs-bgh-card__pick" title="Частота выбора">' . esc_html( self::percent( (float) $hero['pick'] ) ) . '</span></p>'
			. '</li>';
	}

	/**
	 * Armor on the portrait corner, like the in-game shield.
	 *
	 * @param mixed $armor Armor or null.
	 */
	private static function armor( $armor ): string {
		return is_int( $armor ) ? '<span class="hs-bgh-card__armor" title="' . esc_attr( 'Броня: ' . $armor ) . '">' . $armor . '</span>' : '';
	}

	/**
	 * Data attributes for the filters, the details and the table (numbers in machine format).
	 *
	 * @param array<string, mixed> $hero Hero with statistics.
	 * @param string               $tier Tier letter.
	 * @param int                  $rank Rank in the slice, from 1.
	 */
	private static function attributes( array $hero, string $tier, int $rank ): string {
		$build  = is_array( $hero['build'] ?? null ) ? $hero['build']['tribes'] : array();
		$values = array(
			'hero'  => (string) $hero['id'],
			'name'  => (string) $hero['name'],
			'en'    => (string) $hero['en'],
			'tier'  => $tier,
			'rank'  => (string) $rank,
			'avg'   => (string) $hero['avg'],
			'top1'  => null === $hero['top1'] ? '' : (string) $hero['top1'],
			'top4'  => null === $hero['top4'] ? '' : (string) $hero['top4'],
			'pick'  => (string) $hero['pick'],
			'armor' => is_int( $hero['armor'] ?? null ) ? (string) $hero['armor'] : '',
			'dist'  => is_array( $hero['dist'] ) ? implode( ',', array_map( 'strval', $hero['dist'] ) ) : '',
		) + self::power_attributes( is_array( $hero['power'] ?? null ) ? $hero['power'] : null ) + array(
			'keys'  => self::keys_attribute( $hero['keys'] ?? array() ),
			'build' => implode( ' ', $build ),
		);
		$html   = array();
		foreach ( array_filter( $values, static fn( string $value ): bool => '' !== $value ) as $key => $value ) {
			$html[] = 'data-' . $key . '="' . esc_attr( $value ) . '"';
		}
		return implode( ' ', $html );
	}

	/**
	 * Hero power attributes: card id, name, plain text and gold cost.
	 *
	 * @param array<string, mixed>|null $power Hero power or null.
	 * @return array<string, string>
	 */
	private static function power_attributes( ?array $power ): array {
		if ( null === $power ) {
			return array();
		}
		return array(
			'power'      => (string) $power['id'],
			'power-name' => (string) $power['name'],
			'power-text' => (string) $power['text'],
			'power-cost' => null === $power['cost'] ? '' : (string) $power['cost'],
		);
	}

	/**
	 * Key minions as compact JSON for the script: id, name, tavern tier.
	 *
	 * @param array<int, array<string, mixed>> $minions Key minions.
	 */
	private static function keys_attribute( array $minions ): string {
		if ( array() === $minions ) {
			return '';
		}
		$keys = array_map(
			static fn( array $minion ): array => array(
				'id' => $minion['id'],
				'n'  => $minion['name'],
				't'  => $minion['tech'],
			),
			$minions
		);
		return (string) wp_json_encode( $keys, JSON_UNESCAPED_UNICODE );
	}

	/** Links to the other Battlegrounds pages. */
	private static function related(): string {
		$html = '';
		foreach ( self::RELATED as list( $path, $label ) ) {
			$html .= '<li><a href="' . esc_url( home_url( $path ) ) . '">' . esc_html( $label ) . '</a></li>';
		}
		return '<nav class="hs-bgh-related" aria-label="Ещё по Полям сражений"><span class="hs-bgh-related__label">Ещё по Полям сражений</span><ul>' . $html . '</ul></nav>';
	}

	/**
	 * Newspaper content frame; the root id scopes every style.
	 *
	 * @param string $body Escaped page body.
	 */
	private static function frame( string $body ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-bg-heroes" class="hs-bgh" data-art-base="' . esc_url( self::ART_BASE ) . '" data-card-base="' . esc_url( self::CARD_BASE ) . '" data-asset-base="' . esc_url( HS_BG_Heroes_Page::asset( '' ) ) . '">' . $body . '</main></div></div></div></div>';
	}

	/**
	 * Square hero or minion art, WebP.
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
