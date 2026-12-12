<?php
/**
 * Arena class tier list: page frame, heading band and the tier list.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure HTML builders; every value is escaped where it is printed. Without JavaScript the page is
 * complete: tiers, charts, the trend of the best class and the full table. tiers.js adds the
 * metric and class switches of the trend chart, its day readout and table sorting.
 */
final class HS_Arena_Class_Tiers_Render {

	/** Arena rubric art of the category pages (hs-manacost-category-archive), without its -700/-1400 suffix. */
	private const BAND_ART = 'hs-manacost-category-archive/art/gurubashi';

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

	private const ICON_TIME  = '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 0a8 8 0 1 1 0 16A8 8 0 0 1 8 0zm0 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zM7.25 3.5h1.5v4.2l2.9 1.7-.75 1.3-3.65-2.1V3.5z"/></svg>';
	private const ICON_RUNS  = '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M2 13.5h12V15H2zM3 8h2v4.5H3zm4-4h2v8.5H7zm4 2h2v6.5h-2z"/></svg>';
	private const ICON_PATCH = '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 1 15 5v6l-7 4-7-4V5zm0 1.7L2.5 5.85v4.3L8 13.3l5.5-3.15v-4.3z"/></svg>';

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param array{classes: array<string, list<float>>, fetched_at: int, history: array<string, array<string, list<float>>>, patches: list<array{version: string, at: int, url: string}>} $stored Stored data.
	 */
	public static function page( array $stored ): string {
		$classes = $stored['classes'];
		$history = $stored['history'];
		$head    = self::masthead( $classes, $stored['fetched_at'], $stored['patches'][0] ?? null );
		if ( array() === $classes ) {
			return self::frame( '<p class="hs-act-empty">Статистика классов загружается и появится здесь в течение часа. Пока можно посмотреть <a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">колоды для Арены на 12 побед</a>.</p>', $head );
		}
		$trend = HS_Arena_Class_Tiers_Sections::trend( $history, $stored['patches'], (string) array_key_first( $classes ) );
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
	 * Heading band in the style of the site's category pages.
	 *
	 * @param array<string, list<float>>                        $classes Classes.
	 * @param int                                               $fetched When the statistics were collected.
	 * @param array{version: string, at: int, url: string}|null $patch Latest patch.
	 */
	private static function masthead( array $classes, int $fetched, ?array $patch ): string {
		$stats = '';
		if ( $fetched > 0 ) {
			$stats .= '<li>' . self::ICON_TIME . 'обновлено <b><time datetime="' . esc_attr( gmdate( 'c', $fetched ) ) . '">' . esc_html( HS_Arena_Class_Tiers_Format::moment( $fetched ) ) . '</time></b></li>';
		}
		$runs = (int) array_sum( array_column( $classes, 3 ) );
		if ( $runs > 0 ) {
			$stats .= '<li>' . self::ICON_RUNS . '<b>' . esc_html( HS_Arena_Class_Tiers_Format::number( $runs ) ) . '</b> ' . esc_html( HS_Arena_Class_Tiers_Format::plural( $runs, 'забег', 'забега', 'забегов' ) ) . ' за сутки</li>';
		}
		if ( null !== $patch ) {
			$version = 'патч <b>' . esc_html( $patch['version'] ) . '</b> от ' . esc_html( HS_Arena_Class_Tiers_Format::day( $patch['at'] ) );
			$stats  .= '<li>' . self::ICON_PATCH . ( '' !== $patch['url'] ? '<a href="' . esc_url( $patch['url'] ) . '">' . $version . '</a>' : $version ) . '</li>';
		}
		return '<header class="hs-act-band">' . self::band_art()
			. '<div class="td-container hs-act-band__in"><div class="hs-act-band__text">'
			. self::crumbs()
			. '<h1 class="hs-act-band__title">Тир-лист классов Арены</h1>'
			. '<p class="hs-act-band__desc">Какой класс брать на Арене: процент побед, доля забегов на 7+ побед, частота выбора и как они меняются по дням патча.</p>'
			. ( '' !== $stats ? '<ul class="hs-act-band__stats">' . $stats . '</ul>' : '' )
			. '</div></div></header>';
	}

	/** Главная › Арена › Тир-лист классов, the Arena rubric as on its category page. */
	private static function crumbs(): string {
		$crumbs   = array( '<a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>' );
		$category = get_category_by_slug( 'arena-hearthstone' );
		if ( $category instanceof WP_Term ) {
			$crumbs[] = '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">' . esc_html( $category->name ) . '</a>';
		}
		$crumbs[] = '<span aria-current="page">Тир-лист классов</span>';
		return '<nav class="hs-act-band__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-act-band__sep" aria-hidden="true">›</span>', $crumbs ) . '</nav>';
	}

	/** The Arena art of the category pages behind the band; the band keeps its gradient without it. */
	private static function band_art(): string {
		$file = dirname( __DIR__ ) . '/' . self::BAND_ART;
		if ( ! is_file( $file . '-700.webp' ) || ! is_file( $file . '-1400.webp' ) ) {
			return '';
		}
		$base = plugin_dir_url( $file . '-700.webp' ) . basename( self::BAND_ART );
		return '<img class="hs-act-band__art" src="' . esc_url( $base . '-700.webp' ) . '" srcset="' . esc_attr( esc_url( $base . '-700.webp' ) . ' 700w, ' . esc_url( $base . '-1400.webp' ) . ' 1319w' ) . '" sizes="(max-width: 767px) 100vw, 900px" alt="" width="1319" height="439" fetchpriority="high" decoding="async" data-no-lazy="1">';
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
			. '<h2 class="hs-act-h2" id="hs-act-tiers-title">Тир-лист классов</h2>'
			. '<p class="hs-act-lead">Тир — по проценту побед за последние сутки. Под каждым классом — доля забегов на 7+ побед, частота выбора и линия процента побед по дням.</p>'
			. self::leaders( $classes )
			. '<ol class="hs-act-tiers">' . $rows . '</ol></section>';
	}

	/**
	 * Single leaders by two different measures. Never break ties using the display order.
	 *
	 * @param array<string, list<float>> $classes Daily class rows.
	 */
	private static function leaders( array $classes ): string {
		$minimum  = HS_Arena_Class_Tiers_Data::FEW_DRAFTS;
		$eligible = array_filter( $classes, static fn( array $row ): bool => $row[3] >= $minimum );
		if ( count( $eligible ) < 2 ) {
			return '';
		}
		$lines = array();
		foreach ( array(
			'winrate' => 'По доле выигранных партий',
			'seven'   => 'По доле забегов с 7+ победами',
		) as $metric => $label ) {
			$index = HS_Arena_Class_Tiers_Data::FIGURES[ $metric ];
			$rates = array_map( static fn( array $row ): float => round( $row[ $index ], 1 ), $eligible );
			$best  = max( $rates );
			$keys  = array_keys( $rates, $best, true );
			if ( 1 === count( $keys ) && $best > 0 ) {
				$key     = $keys[0];
				$lines[] = $label . ' лидирует ' . HS_Arena_Class_Tiers_Data::name( $key ) . ' — ' . HS_Arena_Class_Tiers_Format::percent( $best )
					. ' (забегов — ' . HS_Arena_Class_Tiers_Format::number( $eligible[ $key ][3] ) . ').';
			}
		}
		if ( array() === $lines ) {
			return '';
		}
		return '<p class="hs-act-lead">' . esc_html( implode( ' ', $lines ) . ' Сравниваем классы с выборкой от ' . $minimum . ' забегов за сутки. При близких результатах порядок может измениться.' ) . '</p>';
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
		$few  = $row[3] < HS_Arena_Class_Tiers_Data::FEW_DRAFTS ? '<span class="hs-act-few" title="Меньше ' . esc_attr( (string) HS_Arena_Class_Tiers_Data::FEW_DRAFTS ) . ' забегов за сутки: цифры могут сильно меняться">мало забегов</span>' : '';
		$figs = '<div><dt>7+ побед</dt><dd>' . esc_html( HS_Arena_Class_Tiers_Format::percent( $row[2] ) ) . '</dd></div>'
			. '<div><dt>Выбор</dt><dd>' . esc_html( HS_Arena_Class_Tiers_Format::percent( $row[1], 0 ) ) . '</dd></div>'
			. '<div><dt>Забегов</dt><dd>' . esc_html( HS_Arena_Class_Tiers_Format::number( $row[3] ) ) . '</dd></div>';
		return '<li class="hs-act-class" data-class="' . esc_attr( $key ) . '">'
			. '<div class="hs-act-class__head">' . self::class_art( $key, $eager )
			. '<h3 class="hs-act-class__name">' . HS_Arena_Class_Tiers_Charts::crest( $key, 24 ) . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</h3></div>'
			. '<div class="hs-act-class__body">'
			. '<p class="hs-act-class__wr"><b>' . esc_html( HS_Arena_Class_Tiers_Format::percent( $row[0] ) ) . '</b> побед ' . self::delta_text( self::delta( $history, $key, 0 ) ) . $few . '</p>'
			. '<dl class="hs-act-class__figs">' . $figs . '</dl>'
			. HS_Arena_Class_Tiers_Charts::spark( $history, $key )
			. '</div></li>';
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
	 * The band across the site's content width, then the Newspaper content frame.
	 *
	 * @param string $body Page markup.
	 * @param string $head Heading band.
	 */
	private static function frame( string $body, string $head ): string {
		return '<main id="hs-arena-class-tiers" class="hs-act">'
			. '<div class="td-container-wrap hs-act-headwrap">' . $head . '</div>'
			. '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content"><div class="hs-act-body">'
			. $body . '</div></div></div></div></div></main>';
	}
}
