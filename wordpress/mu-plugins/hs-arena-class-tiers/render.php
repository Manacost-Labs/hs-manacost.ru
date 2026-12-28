<?php
/**
 * Arena class tier list: page frame, heading band and the tier list.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/masthead.php';

/**
 * Pure HTML builders; every value is escaped where it is printed. Without JavaScript the page is
 * complete: tiers, charts, the trend of the best class and the full table. tiers.js adds the
 * metric and class switches of the trend chart, its day readout and table sorting.
 */
final class HS_Arena_Class_Tiers_Render {

	/** Class hero art of the category pages, 480×240. */
	private const CLASS_ART = 'hs-manacost-category-archive/art/card-';

	/** Tier cards printed with eager images: the first row on a wide screen. */
	private const EAGER = 3;

	/** Short meaning of each tier, printed under its letter. */
	private const TIER_NOTES = array(
		'S' => 'от 52%',
		'A' => '50–52%',
		'B' => '48–50%',
		'C' => '45–48%',
		'D' => 'ниже 45%',
	);

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param array{classes: array<string, list<float>>, fetched_at: int, history: array<string, array<string, list<float>>>, patches: list<array{version: string, at: int, url: string}>} $stored Stored data.
	 */
	public static function page( array $stored ): string {
		$classes = $stored['classes'];
		$history = $stored['history'];
		$patches = self::released( $stored['patches'] );
		$trail   = array( array( 'Главная', home_url( '/' ) ), array( 'Арена', home_url( '/arena/' ) ), array( 'Тир-лист классов', '' ) );
		$facts   = self::facts( $classes, $stored['fetched_at'], $patches[0] ?? null );
		$head    = HS_Section_Masthead::tier_list_head( 'Тир-лист классов Арены', $trail, HS_Section_Masthead::arena_art(), $facts, 233 );
		if ( array() === $classes ) {
			return self::frame( '<p class="hs-act-empty">Статистика классов загружается и появится здесь в течение часа. Пока можно посмотреть <a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">колоды для Арены на 12 побед</a>.</p>', $head );
		}
		$trend = HS_Arena_Class_Tiers_Sections::trend( $history, $patches, (string) array_key_first( $classes ) );
		return self::frame(
			self::contents( '' !== $trend )
			. self::tiers( $classes, $history )
			. HS_Arena_Class_Tiers_Sections::charts( $classes )
			. HS_Arena_Class_Tiers_Sections::table( $classes, $history )
			. $trend
			. HS_Arena_Class_Tiers_Sections::links(),
			$head
		);
	}

	/**
	 * Patches dated by their release day: the linked report can arrive after midnight. The chart and the
	 * line under the title format local timestamps.
	 *
	 * @param list<array{version: string, at: int, url: string}> $patches Stored patches, newest first.
	 * @return list<array{version: string, at: int, url: string}>
	 */
	public static function released( array $patches ): array {
		if ( array() === $patches || ! class_exists( 'HS_Patch_Archive' ) ) {
			return $patches;
		}
		$catalog = HS_Patch_Archive::catalog();
		foreach ( $patches as $index => $patch ) {
			$day = $catalog[ $patch['version'] ]['date'] ?? '';
			if ( '' !== $day ) {
				$patches[ $index ]['at'] = ( new DateTimeImmutable( $day, wp_timezone() ) )->getTimestamp();
			}
		}
		return $patches;
	}

	/**
	 * Change of a figure since the day before, when the last two stored days are neighbours and both have the class.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 * @param string                                    $key     Class.
	 * @param int                                       $index   Figure index.
	 */
	public static function delta( array $history, string $key, int $index ): ?float {
		$days = array_slice( $history, -2, null, true );
		$keys = array_keys( $days );
		// After a gap the two last days are not neighbours: no change rather than a several-day one.
		if ( 2 !== count( $keys ) || gmdate( 'Y-m-d', (int) strtotime( $keys[1] . ' 00:00:00 UTC' ) - DAY_IN_SECONDS ) !== $keys[0] ) {
			return null;
		}
		$days = array_values( $days );
		return isset( $days[0][ $key ], $days[1][ $key ] ) ? round( $days[1][ $key ][ $index ] - $days[0][ $key ][ $index ], 2 ) : null;
	}

	/**
	 * Printed change since the day before, with an icon for its direction.
	 *
	 * @param float|null $delta Change in percentage points.
	 */
	public static function delta_text( ?float $delta ): string {
		if ( null === $delta ) {
			return '';
		}
		$text  = HS_Arena_Class_Tiers_Format::signed( $delta );
		$state = 'is-flat';
		if ( round( $delta, 1 ) > 0 ) {
			$state = 'is-up';
		} elseif ( round( $delta, 1 ) < 0 ) {
			$state = 'is-down';
		}
		return '<span class="hs-act-delta ' . $state . '" title="Изменение за сутки, процентных пунктов"><svg viewBox="0 0 10 10" aria-hidden="true" focusable="false"><path d="M5 1.5 9 8H1z"/></svg>' . esc_html( $text ) . '<span class="screen-reader-text"> п.п. за сутки</span></span>';
	}

	/**
	 * Line under the title of the Arena pages: the runs, the patch and the collection time.
	 *
	 * @param array<string, list<float>>                        $classes Classes.
	 * @param int                                               $fetched When the statistics were collected.
	 * @param array{version: string, at: int, url: string}|null $patch Latest patch.
	 * @return array<int, string|array{text: string, before?: string, url?: string, time?: int}>
	 */
	public static function facts( array $classes, int $fetched, ?array $patch ): array {
		$facts = array();
		$runs  = (int) array_sum( array_column( $classes, 3 ) );
		if ( $runs > 0 ) {
			$facts[] = HS_Arena_Class_Tiers_Format::number( $runs ) . ' ' . HS_Arena_Class_Tiers_Format::plural( $runs, 'забег', 'забега', 'забегов' ) . ' за сутки';
		}
		if ( null !== $patch ) {
			$facts[] = array(
				'text' => 'патч ' . $patch['version'] . ' от ' . HS_Arena_Class_Tiers_Format::day( $patch['at'] ),
				'url'  => $patch['url'],
			);
		}
		if ( $fetched > 0 ) {
			$facts[] = HS_Section_Masthead::updated( $fetched );
		}
		return $facts;
	}

	/**
	 * Links to the sections of the page.
	 *
	 * @param bool $trend The page has the rise and fall section.
	 */
	private static function contents( bool $trend ): string {
		$links = array(
			'hs-act-tiers'  => 'Тир-лист',
			'hs-act-charts' => 'Графики',
			'hs-act-table'  => 'Таблица',
		);
		if ( $trend ) {
			$links['hs-act-trend'] = 'Кто растёт';
		}
		$items = '';
		foreach ( $links as $id => $label ) {
			$items .= '<li><a href="#' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a></li>';
		}
		return '<nav class="hs-act-toc" aria-label="Разделы страницы"><ul>' . $items . '</ul></nav>';
	}

	/**
	 * Classes grouped by tier, best tier first.
	 *
	 * @param array<string, list<float>>                $classes Classes, best first.
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 */
	private static function tiers( array $classes, array $history ): string {
		$by_tier = array_fill_keys( array_keys( HS_Arena_Class_Tiers_Data::TIERS ), array() );
		foreach ( $classes as $key => $row ) {
			$by_tier[ HS_Arena_Class_Tiers_Data::tier( $row[0] ) ][ $key ] = $row;
		}
		$rows  = '';
		$shown = 0;
		foreach ( $by_tier as $tier => $members ) {
			if ( array() === $members ) {
				continue;
			}
			$cards = '';
			foreach ( $members as $key => $row ) {
				$cards .= self::card( $key, $row, $history, $shown < self::EAGER );
				++$shown;
			}
			$rows .= '<li class="hs-act-tier hs-act-tier--' . esc_attr( strtolower( $tier ) ) . '">'
				. '<div class="hs-act-tier__label">' . self::tier_letter( $tier, 80 ) . '<span class="screen-reader-text">Тир ' . esc_html( $tier ) . ', </span><span>' . esc_html( self::TIER_NOTES[ $tier ] ) . '</span></div>'
				. '<ul class="hs-act-tier__classes">' . $cards . '</ul></li>';
		}
		return '<section class="hs-act-section" id="hs-act-tiers" aria-labelledby="hs-act-tiers-title">'
			. '<h2 class="screen-reader-text" id="hs-act-tiers-title">Тир-лист классов</h2>'
			. '<ol class="hs-act-tiers">' . $rows . '</ol></section>';
	}

	/**
	 * Tier emblem, the letters of the site's Battlegrounds tier lists.
	 *
	 * @param string $tier Tier letter.
	 * @param int    $size Intrinsic size.
	 */
	public static function tier_letter( string $tier, int $size ): string {
		return '<img class="hs-act-letter" src="' . esc_url( plugin_dir_url( __FILE__ ) . 'tiers/tier-' . strtolower( $tier ) . '.webp' ) . '" alt="" width="' . $size . '" height="' . $size . '" decoding="async" data-no-lazy="1">';
	}

	/**
	 * One class in its tier.
	 *
	 * @param string                                    $key     Class.
	 * @param float[]                                   $row     Figures.
	 * @param array<string, array<string, list<float>>> $history Days.
	 * @param bool                                      $eager   Image loads at once.
	 */
	private static function card( string $key, array $row, array $history, bool $eager ): string {
		$few  = $row[3] < HS_Arena_Class_Tiers_Data::FEW_DRAFTS ? ' <span class="hs-act-few" title="Меньше ' . esc_attr( (string) HS_Arena_Class_Tiers_Data::FEW_DRAFTS ) . ' забегов за сутки: цифры могут сильно меняться">мало<span class="screen-reader-text"> забегов</span></span>' : '';
		$figs = '<div><dt>7+ побед</dt><dd>' . esc_html( HS_Arena_Class_Tiers_Format::percent( $row[2] ) ) . '</dd></div>'
			. '<div><dt>Выбор</dt><dd>' . esc_html( HS_Arena_Class_Tiers_Format::percent( $row[1], 0 ) ) . '</dd></div>'
			. '<div><dt>Забегов</dt><dd>' . esc_html( HS_Arena_Class_Tiers_Format::number( $row[3] ) ) . $few . '</dd></div>';
		return '<li class="hs-act-class" data-class="' . esc_attr( $key ) . '"><div class="hs-act-class__in">'
			. '<div class="hs-act-class__head">' . self::class_art( $key, $eager )
			. '<h3 class="hs-act-class__name">' . HS_Arena_Class_Tiers_Charts::crest( $key, 24 ) . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</h3></div>'
			. '<div class="hs-act-class__body">'
			. '<p class="hs-act-class__wr"><b>' . esc_html( HS_Arena_Class_Tiers_Format::percent( $row[0] ) ) . '</b> побед ' . self::delta_text( self::delta( $history, $key, 0 ) ) . '</p>'
			. '<dl class="hs-act-class__figs">' . $figs . '</dl>'
			. HS_Arena_Class_Tiers_Charts::spark( $history, $key )
			. '</div></div></li>';
	}

	/**
	 * Hero art of a class.
	 *
	 * @param string $key   Class.
	 * @param bool   $eager Image loads at once.
	 */
	private static function class_art( string $key, bool $eager ): string {
		$file = dirname( __DIR__ ) . '/' . self::CLASS_ART . $key . '.webp';
		if ( ! is_file( $file ) ) {
			return '';
		}
		$loading = $eager ? ' data-no-lazy="1"' : ' loading="lazy"';
		return '<img class="hs-act-class__art" src="' . esc_url( plugin_dir_url( $file ) . basename( $file ) ) . '" alt="" width="480" height="240" decoding="async" fetchpriority="low"' . $loading . '>';
	}

	/**
	 * The masthead across the site's content width, then the Newspaper content frame.
	 *
	 * @param string $body Page markup.
	 * @param string $head Masthead.
	 */
	private static function frame( string $body, string $head ): string {
		return $head . '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-arena-class-tiers" class="hs-act">' . $body . '</main></div></div></div></div>';
	}
}
