<?php
/**
 * Meta lists inside the standard category masthead and Newspaper grid.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/links.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';

/**
 * Server-rendered controls and statistics.
 *
 * @phpstan-import-type View from HS_Meta_Data
 */
final class HS_Meta_Render extends HS_Archetypes_Render_Parts {

	/**
	 * Wrap all format-dependent content in one swap region.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @phpstan-param View $view
	 */
	public static function page( array $view ): string {
		$format = $view['format'];
		$title  = 'wild' === $format ? 'Мета Вольного формата' : 'Мета Hearthstone';
		$facts  = array( HS_Archetypes_Data::FORMATS[ $format ][1], HS_Archetypes_Data::RANKS[ $view['filters']['rank'] ][1] );
		if ( $view['rows'] ) {
			$facts[] = HS_Section_Masthead::updated( (int) $view['fetched'] );
		}
		$html  = self::masthead( $title, HS_Meta_Seo::trail( $format ), self::list_art( $format ), '', '', $facts );
		$html .= '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-meta">' . self::controls( $format, $view['filters'] ) . self::table( $view ) . '</main>'
			. HS_Section_Links::html( 'Ещё по мете', array( array( '/matchups/', 'Матчапы' ), array( '/archetypes/', 'Архетипы' ), array( '/hearthstone-top-decks/', 'Лента колод' ), array( '/library/', 'Библиотека карт' ) ) ) . '</div></div></div></div>';
		return class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::region( 'meta', $html ) : $html;
	}

	/**
	 * Build links that retain the other active filters.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $filters Active filters.
	 */
	private static function controls( string $format, array $filters ): string {
		$minimums = array( 'auto' => 'Доля от ' . self::pct( HS_Meta_Data::MIN_SHARE ) ) + array_combine( HS_Meta_Data::MINIMUMS, array_map( static fn( int $games ): string => 'Игр от ' . self::number( $games ), HS_Meta_Data::MINIMUMS ) );
		$groups   = array(
			'rank'   => array( 'Ранг', array_map( static fn( array $rank ): string => $rank[1], HS_Archetypes_Data::RANKS ) ),
			'period' => array( 'Период', array_map( static fn( array $period ): string => $period[1], HS_Archetypes_Data::PERIODS ) ),
			'min'    => array( 'Порог отбора', $minimums ),
		);
		$formats  = array();
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $key ) {
			$formats[ $key ] = HS_Meta_Page::url( $key, $filters );
		}
		$nav           = array_fill_keys( array_keys( $groups ), '' );
		$nav['format'] = HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $formats, $format ) );
		foreach ( $groups as $key => list( $label, $options ) ) {
			$links = array();
			foreach ( $options as $value => $name ) {
				$links[ $value ] = array( $name, HS_Meta_Page::url( $format, array( $key => (string) $value ) + $filters ) );
			}
			$nav[ $key ] = HS_Tool_Controls::filter( $key, $label, $links, $filters[ $key ] );
		}
		$items = '';
		foreach ( array( '' => 'Все' ) + HS_Archetypes_Data::CLASSES as $value => $name ) {
			$url    = HS_Meta_Page::url( $format, array( 'class' => $value ) + $filters );
			$crest  = '' !== $value;
			$items .= '<li><a href="' . esc_url( $url ) . '"' . ( $filters['class'] === $value ? ' aria-current="page"' : '' )
				. ( $crest ? ' aria-label="' . esc_attr( $name ) . '" title="' . esc_attr( $name ) . '"' : '' ) . '>'
				. ( $crest ? self::crest( $value, 32 ) : esc_html( $name ) ) . '</a></li>';
		}
		$nav['class'] = HS_Tool_Controls::nav( 'class', 'Класс', $items );
		$sample       = $minimums[ $filters['min'] ];
		$detail       = HS_Archetypes_Data::PERIODS[ $filters['period'] ][1] . ' · ' . $sample;
		return '<div class="hm-controls">' . $nav['format'] . $nav['rank']
			. '<details><summary>Фильтры <span>' . esc_html( $detail ) . '</span></summary>'
			. $nav['period'] . $nav['min'] . '</details>'
			. $nav['class'] . '</div>';
	}

	/**
	 * Sortable column headings and one row per local archetype.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @phpstan-param View $view
	 */
	private static function table( array $view ): string {
		if ( ! $view['rows'] ) {
			return '<div class="hm-empty" role="status">Нет данных для этой выборки</div>';
		}
		$links = '';
		$title = '';
		$html  = '<table><caption>Статистика архетипов</caption><thead><tr>';
		foreach ( HS_Meta_Data::COLUMNS as $key => list( , $label ) ) {
			$filters = $view['filters'];
			$current = $filters['sort'] === $key;
			$asc     = $current ? 'desc' === $filters['order'] : 'name' === $key;
			$url     = HS_Meta_Page::url(
				$view['format'],
				array(
					'sort'  => $key,
					'order' => $asc ? 'asc' : 'desc',
				) + $filters
			);
			if ( $current ) {
				$title = $label . ( $asc ? ' ↓' : ' ↑' );
			}
			$links .= '<a data-hs-soft href="' . esc_url( $url ) . '">' . esc_html( $label . ( $asc ? ' ↑' : ' ↓' ) ) . '</a>';
			$sort   = $current ? ' aria-sort="' . ( $asc ? 'descending' : 'ascending' ) . '"' : '';
			$html  .= '<th scope="col"' . $sort . '><a data-hs-soft href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $view['rows'] as $index => $row ) {
			$html .= self::row( $view['format'], $row, $index + 1 );
		}
		return '<details class="hm-sort"><summary>Сортировка · ' . esc_html( $title ) . '</summary>' . $links . '</details>' . $html . '</tbody></table>';
	}

	/**
	 * Link archetype artwork and name to the local detail page.
	 *
	 * @param string              $format Format.
	 * @param array<string,mixed> $row    Archetype and rank metrics.
	 * @param int                 $number Position in the sorted selection.
	 */
	private static function row( string $format, array $row, int $number ): string {
		$class = (string) $row['class'];
		$art   = self::thumb( $format, (string) $row['slug'], $class, $number <= 6 );
		$url   = HS_Archetypes_Page::detail_path( $format, (string) $row['slug'] );
		return '<tr><th scope="row"><a href="' . esc_url( $url ) . '"><span class="hm-place">' . $number . '</span>' . $art
			. '<span>' . esc_html( $row['name'] ) . '<small>' . esc_html( HS_Archetypes_Data::CLASSES[ $class ] ?? '' ) . '</small></span></a></th>'
			. self::metric( 'winrate', $row['wr'] ) . self::metric( 'popularity', $row['pop'] )
			. '<td data-label="Игры">' . esc_html( self::number( $row['games'] ) ) . '</td>'
			. '<td data-label="Ходы">' . esc_html( self::decimal( $row['turns'] ) ) . '</td>'
			. '<td data-label="Минуты">' . esc_html( self::decimal( $row['mins'] ) ) . '</td>'
			. '<td data-label="Звёзд/ч">' . esc_html( self::signed( $row['climb'] ) ) . '</td></tr>';
	}

	/**
	 * Draw a percentage on a common zero to one hundred scale.
	 *
	 * @param string     $key Column key.
	 * @param float|null $value Percentage, or no estimate.
	 */
	private static function metric( string $key, ?float $value ): string {
		$bar = null === $value ? '' : '<span aria-hidden="true"><i style="width:' . esc_attr( (string) $value ) . '%"></i></span>';
		return '<td class="hm-rate" data-label="' . esc_attr( HS_Meta_Data::COLUMNS[ $key ][1] ) . '">' . esc_html( self::pct( $value ) ) . $bar . '</td>';
	}
}
