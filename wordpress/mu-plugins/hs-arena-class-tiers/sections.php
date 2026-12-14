<?php
/**
 * Arena class tier list: charts, trend, table and method sections.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sections below the tier list. Pure HTML builders; every value is escaped where it is printed.
 */
final class HS_Arena_Class_Tiers_Sections {

	/** Days of the trend printed as a table under the chart. */
	private const TABLE_DAYS = 14;

	/**
	 * Bar charts of the three figures and the strength/popularity plot.
	 *
	 * @param array<string, list<float>> $classes Classes, best first.
	 */
	public static function charts( array $classes ): string {
		return '<section class="hs-act-section" id="hs-act-charts" aria-labelledby="hs-act-charts-title">'
			. '<h2 class="hs-act-h2" id="hs-act-charts-title">Графики по классам</h2>'
			. HS_Arena_Class_Tiers_Charts::winrate_bars( $classes )
			. '<div class="hs-act-charts">'
			. HS_Arena_Class_Tiers_Charts::bars( $classes, 'seven' )
			. HS_Arena_Class_Tiers_Charts::bars( $classes, 'pick' )
			. '</div>'
			. HS_Arena_Class_Tiers_Charts::scatter( $classes )
			. '</section>';
	}

	/**
	 * Who rises and who falls: change of win rate and popularity over the stored days, then the daily
	 * lines with their metric and class switches. Nothing until there are two days to compare.
	 *
	 * @param array<string, array<string, list<float>>>          $history Days, oldest first.
	 * @param list<array{version: string, at: int, url: string}> $patches Patches, newest first.
	 * @param string                                             $active  Class drawn in colour first.
	 */
	public static function trend( array $history, array $patches, string $active ): string {
		$days = array_keys( $history );
		if ( count( $days ) < 2 ) {
			return '';
		}
		$span = 'с ' . HS_Arena_Class_Tiers_Format::long_day( $days[0] ) . ' по ' . HS_Arena_Class_Tiers_Format::long_day( (string) end( $days ) );
		return '<section class="hs-act-section" id="hs-act-trend" aria-labelledby="hs-act-trend-title">'
			. '<h2 class="hs-act-h2" id="hs-act-trend-title">Кто растёт, а кто падает</h2>'
			. '<p class="hs-act-lead">' . esc_html( 'Изменение процента побед и популярности классов ' . $span . ', ниже — по дням.' ) . '</p>'
			. '<div class="hs-act-charts hs-act-moves">' . HS_Arena_Class_Tiers_Charts::change_bars( $history, 'winrate' ) . HS_Arena_Class_Tiers_Charts::change_bars( $history, 'pick' ) . '</div>'
			. '<div class="hs-act-trend" data-active="' . esc_attr( $active ) . '" data-history="' . esc_attr( (string) wp_json_encode( self::history_data( $history ) ) ) . '">'
			. '<div class="hs-act-trend__controls">' . self::metric_switch() . self::class_switch( $active ) . '</div>'
			. '<p class="hs-act-trend__legend"><span class="hs-act-key is-active" aria-hidden="true"></span><b data-active-name>' . esc_html( HS_Arena_Class_Tiers_Data::name( $active ) ) . '</b>'
			. '<span class="hs-act-key" aria-hidden="true"></span>остальные классы</p>'
			. '<div class="hs-act-trend__box">' . HS_Arena_Class_Tiers_Charts::trend( $history, $patches, $active ) . '</div>'
			. self::history_table( $history ) . '</div></section>';
	}

	/**
	 * Every figure of every class, sortable.
	 *
	 * @param array<string, list<float>>                $classes Classes, best first.
	 * @param array<string, array<string, list<float>>> $history Days.
	 */
	public static function table( array $classes, array $history ): string {
		$columns = array(
			'winrate' => array( 'Победы', 0, 2 ),
			'seven'   => array( '7+ побед', 2, 2 ),
			'pick'    => array( 'Выбор', 1, 2 ),
			'drafts'  => array( 'Забегов', 3, 0 ),
		);
		$head    = '<th scope="col">Класс</th><th scope="col">Тир</th>';
		foreach ( $columns as $key => $column ) {
			$head .= '<th scope="col" data-sort="' . esc_attr( $key ) . '"' . ( 'winrate' === $key ? ' aria-sort="descending"' : '' ) . '><button type="button">' . esc_html( $column[0] ) . '</button></th>';
		}
		$head .= '<th scope="col" data-sort="delta"><button type="button">За сутки</button></th>';
		$rows  = '';
		foreach ( $classes as $key => $row ) {
			$cells = '';
			foreach ( $columns as $sort => $column ) {
				$value  = 3 === $column[1] ? HS_Arena_Class_Tiers_Format::number( $row[3] ) : HS_Arena_Class_Tiers_Format::percent( $row[ $column[1] ], $column[2] );
				$cells .= '<td data-' . esc_attr( $sort ) . '="' . esc_attr( (string) $row[ $column[1] ] ) . '">' . esc_html( $value ) . '</td>';
			}
			$delta = HS_Arena_Class_Tiers_Render::delta( $history, $key, 0 );
			$rows .= '<tr data-class="' . esc_attr( $key ) . '"><th scope="row">' . HS_Arena_Class_Tiers_Charts::crest( $key, 20 ) . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</th>'
				. '<td class="hs-act-table__tier">' . HS_Arena_Class_Tiers_Render::tier_letter( HS_Arena_Class_Tiers_Data::tier( $row[0] ), 80 ) . '<span class="screen-reader-text">' . esc_html( HS_Arena_Class_Tiers_Data::tier( $row[0] ) ) . '</span></td>'
				. $cells . '<td data-delta="' . esc_attr( null === $delta ? '' : (string) $delta ) . '">' . ( null === $delta ? '—' : HS_Arena_Class_Tiers_Render::delta_text( $delta ) ) . '</td></tr>';
		}
		return '<section class="hs-act-section" id="hs-act-table" aria-labelledby="hs-act-table-title">'
			. '<h2 class="hs-act-h2" id="hs-act-table-title">Все цифры</h2>'
			. '<div class="hs-act-scroll"><table class="hs-act-table" data-sortable>'
			. '<caption class="screen-reader-text">Классы Арены: тир, процент побед, доля забегов на 7+ побед, частота выбора, число забегов и изменение процента побед за сутки</caption>'
			. '<thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div></section>';
	}

	/** Links to the other Arena pages. */
	public static function links(): string {
		$links = array(
			'/arena/'                  => 'Обзор Арены',
			'/arena/legendary-groups/' => 'Легендарные группы на Арене',
			'/arena/card-tier-list/'   => 'Тир-лист карт Арены',
			'/arena-decks/'            => 'Колоды для Арены на 12 побед',
		);
		$items = '';
		foreach ( $links as $path => $label ) {
			$items .= '<li><a href="' . esc_url( home_url( $path ) ) . '">' . esc_html( $label ) . '</a></li>';
		}
		$category = get_category_by_slug( 'arena-hearthstone' );
		if ( $category instanceof WP_Term ) {
			$items .= '<li><a href="' . esc_url( (string) get_category_link( $category ) ) . '">Гайды по Арене</a></li>';
		}
		return '<nav class="hs-act-section hs-act-more" aria-labelledby="hs-act-more-title"><h2 class="hs-act-h3" id="hs-act-more-title">Ещё про Арену</h2><ul class="hs-act-links">' . $items . '</ul></nav>';
	}

	/** Metric buttons of the trend chart. */
	private static function metric_switch(): string {
		$buttons = '';
		foreach ( HS_Arena_Class_Tiers_Charts::METRICS as $metric => $info ) {
			$buttons .= '<button type="button" data-metric="' . esc_attr( $metric ) . '" aria-pressed="' . ( 'winrate' === $metric ? 'true' : 'false' ) . '">' . esc_html( $info[1] ) . '</button>';
		}
		return '<div class="hs-act-switch" role="group" aria-label="Показатель на графике">' . $buttons . '</div>';
	}

	/**
	 * Class buttons of the trend chart.
	 *
	 * @param string $active Class drawn in colour first.
	 */
	private static function class_switch( string $active ): string {
		$buttons = '';
		foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
			$name     = HS_Arena_Class_Tiers_Data::name( $key );
			$buttons .= '<button type="button" class="hs-act-pick" data-class="' . esc_attr( $key ) . '" aria-pressed="' . ( $key === $active ? 'true' : 'false' ) . '" title="' . esc_attr( $name ) . '">'
				. HS_Arena_Class_Tiers_Charts::crest( $key, 32 ) . '<span class="screen-reader-text">' . esc_html( $name ) . '</span></button>';
		}
		return '<div class="hs-act-picks" role="group" aria-label="Выделить класс на графике">' . $buttons . '</div>';
	}

	/**
	 * Values the day readout of the chart needs: days and every metric of every class.
	 *
	 * @param array<string, array<string, list<float>>> $history Days.
	 * @return array<string, mixed>
	 */
	private static function history_data( array $history ): array {
		$days = array_keys( $history );
		$data = array(
			'days'    => array_map( array( HS_Arena_Class_Tiers_Format::class, 'long_day' ), $days ),
			'x'       => array_map( static fn( int $index ): float => round( HS_Arena_Class_Tiers_Charts::day_share( $days, $index ), 2 ), array_keys( $days ) ),
			'names'   => array_map( static fn( array $info ): string => $info[1], HS_Arena_Class_Tiers_Data::CLASSES ),
			'metrics' => array(),
		);
		foreach ( HS_Arena_Class_Tiers_Charts::METRICS as $metric => $info ) {
			foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
				$data['metrics'][ $metric ][ $key ] = array_values( array_map( static fn( array $rows ): ?float => $rows[ $key ][ $info[0] ] ?? null, $history ) );
			}
		}
		return $data;
	}

	/**
	 * Win rate of the last days as a table, newest day first.
	 *
	 * @param array<string, array<string, list<float>>> $history Days.
	 */
	private static function history_table( array $history ): string {
		$head = '<th scope="col">День</th>';
		foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
			$head .= '<th scope="col" title="' . esc_attr( HS_Arena_Class_Tiers_Data::name( $key ) ) . '">' . HS_Arena_Class_Tiers_Charts::crest( $key, 20 ) . '<span class="screen-reader-text">' . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</span></th>';
		}
		$rows = '';
		foreach ( array_reverse( array_slice( $history, -self::TABLE_DAYS, null, true ), true ) as $day => $classes ) {
			$rows .= '<tr><th scope="row">' . esc_html( HS_Arena_Class_Tiers_Format::short_day( (string) $day ) ) . '</th>';
			foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
				$rows .= '<td>' . ( isset( $classes[ $key ] ) ? esc_html( HS_Arena_Class_Tiers_Format::number( $classes[ $key ][0], 1 ) ) : '—' ) . '</td>';
			}
			$rows .= '</tr>';
		}
		return '<details class="hs-act-days"><summary>Процент побед по дням таблицей</summary><div class="hs-act-scroll"><table class="hs-act-table hs-act-table--days">'
			. '<thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div></details>';
	}
}
