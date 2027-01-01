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
 * One filter panel over two looks of the same rows: tiers by winrate and the full table.
 *
 * @phpstan-import-type View from HS_Meta_Data
 */
final class HS_Meta_Render extends HS_Archetypes_Render_Parts {

	/** Head picture of the page by format. */
	public const LIST_ART = array(
		'standard' => 'meta',
		'wild'     => 'meta-wild',
	);

	/**
	 * Wrap all format-dependent content in one swap region.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @phpstan-param View $view
	 */
	public static function page( array $view ): string {
		$format  = $view['format'];
		$filters = $view['filters'];
		$title   = 'wild' === $format ? 'Мета Вольного формата' : 'Мета Hearthstone';
		$facts   = array( HS_Archetypes_Data::FORMATS[ $format ][1], HS_Meta_Source::RANKS[ $filters['rank'] ][1] );
		foreach ( HS_Meta_Data::extras( $filters ) as $key => $value ) {
			$facts[] = HS_Meta_Source::labels( $key )[ $value ];
		}
		if ( $view['rows'] ) {
			$facts[] = HS_Section_Masthead::updated( (int) $view['fetched'] );
		}
		$html  = self::masthead( $title, HS_Meta_Seo::trail( $format ), self::list_art( $format ), '', '', $facts );
		$html .= '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-meta">' . self::controls( $view ) . self::body( $view ) . '</main>'
			. HS_Section_Links::html( 'Ещё по мете', array( array( '/matchups/', 'Матчапы' ), array( '/archetypes/', 'Архетипы' ), array( '/hearthstone-top-decks/', 'Лента колод' ), array( '/library/', 'Библиотека карт' ) ) ) . '</div></div></div></div>';
		return class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::region( 'meta', $html ) : $html;
	}

	/**
	 * Lists and links that retain the other active filters.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @phpstan-param View $view
	 */
	private static function controls( array $view ): string {
		$format   = $view['format'];
		$filters  = $view['filters'];
		$changed  = array_diff_assoc( $filters, HS_Meta_Data::DEFAULTS );
		$minimums = array( 'auto' => 'Доля от ' . self::pct( HS_Meta_Data::MIN_SHARE ) );
		foreach ( HS_Meta_Data::MINIMUMS as $games ) {
			$minimums[ $games ] = 'Игр от ' . self::number( $games );
		}
		$formats = array();
		foreach ( array_keys( HS_Meta_Page::PATHS ) as $key ) {
			$formats[ $key ] = HS_Meta_Page::url( $key, $filters );
		}
		$links  = static function ( string $key, array $names ) use ( $format, $filters ): array {
			$options = array();
			foreach ( $names as $value => $name ) {
				$options[ $value ] = array( $name, HS_Meta_Page::url( $format, HS_Meta_Data::selection( array( $key => (string) $value ) + $filters ) ) );
			}
			return $options;
		};
		$crests = $links( 'class', array( '' => 'Все' ) + HS_Archetypes_Data::CLASSES );
		foreach ( $crests as $class => $option ) {
			$crests[ $class ][] = '' === $class ? '' : self::crest_url( $class );
		}
		$list   = static fn( string $key, string $label ): string => self::select( $key, $label, HS_Meta_Source::labels( $key ), $view );
		$fields = $list( 'rank', 'Ранг' ) . $list( 'period', 'Период' );
		$more   = array( 'vs', 'coin', 'region', 'data', 'min' );
		$shown  = array( 'rank', 'period', ...$more );
		if ( 'table' === $filters['view'] ) {
			// Phones print two columns of numbers, so the other orders are in this list.
			$columns = array();
			$sorted  = $filters;
			foreach ( HS_Meta_Data::COLUMNS as $key => list( , $name ) ) {
				if ( $key === $filters['sort'] && HS_Meta_Data::selection( array( 'sort' => $key ) )['order'] !== $filters['order'] ) {
					$key           .= '-' . $filters['order'];
					$sorted['sort'] = $key;
				}
				$columns[ $key ] = $name;
			}
			$fields .= str_replace( 'class="', 'class="hs-bar__phone ', self::select( 'sort', 'Сортировка', $columns, array( 'filters' => $sorted ) + $view ) );
			array_push( $shown, 'sort', 'order' );
		}
		$fields .= HS_Tool_Controls::more(
			$list( 'vs', 'Противник' ) . $list( 'coin', 'Монетка' ) . $list( 'region', 'Регион' ) . $list( 'data', 'Режим данных' ) . self::select( 'min', 'Минимум игр', $minimums, $view ),
			array() !== array_intersect_key( $changed, array_flip( $more ) )
		);
		return HS_Tool_Controls::bar(
			HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $formats, $format ) ),
			HS_Meta_Page::PATHS[ $format ],
			$fields . HS_Card_Library_Render::hidden( array_diff_key( $changed, array_flip( $shown ) ) ),
			HS_Tool_Controls::crests( $crests, $filters['class'], 'page' ) . HS_Tool_Controls::filter( 'view', 'Вид', $links( 'view', HS_Meta_Data::VIEWS ), $filters['view'] )
		);
	}

	/**
	 * A list of the panel form. The default choice sends an empty value, which stays out of the address. A value
	 * without data beside the other filters cannot be chosen.
	 *
	 * @param string                  $key   Filter.
	 * @param string                  $label Accessible name.
	 * @param array<array-key,string> $names Value => name.
	 * @param array<string,mixed>     $view  Selected snapshot.
	 * @phpstan-param View $view
	 */
	private static function select( string $key, string $label, array $names, array $view ): string {
		$default  = HS_Meta_Data::DEFAULTS[ $key ];
		$known    = $view['options'][ $key ] ?? array();
		$options  = array();
		$disabled = array();
		foreach ( $names as $value => $name ) {
			$sent             = (string) $value === $default ? '' : (string) $value;
			$options[ $sent ] = $name;
			if ( $known && empty( $known[ $value ] ) ) {
				$disabled[] = $sent;
			}
		}
		$current = $view['filters'][ $key ];
		return HS_Card_Library_Render::select( $key, $label, $options, $current === $default ? '' : $current, '', $disabled );
	}

	/**
	 * Rows in the selected look.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @phpstan-param View $view
	 */
	private static function body( array $view ): string {
		if ( ! $view['rows'] ) {
			$clean = HS_Meta_Page::url( $view['format'] );
			$reset = array_diff_assoc( $view['filters'], HS_Meta_Data::DEFAULTS ) ? ' <a data-hs-soft href="' . esc_url( $clean ) . '">Сбросить фильтры</a>' : '';
			return '<p class="hm-empty" role="status">' . ( $view['failed'] ? 'Статистика временно недоступна. Попробуйте через несколько минут.' : 'Нет данных для этой выборки.' ) . $reset . '</p>';
		}
		return 'table' === $view['filters']['view'] ? self::table( $view ) : self::tiers( $view );
	}

	/**
	 * Archetypes by winrate: a letter, then portraits with their names and numbers on common lines.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @phpstan-param View $view
	 */
	private static function tiers( array $view ): string {
		$html    = '';
		$shown   = 0;
		$letters = plugin_dir_url( dirname( __DIR__ ) . '/hs-arena-class-tiers/data.php' ) . 'tiers/tier-';
		foreach ( HS_Meta_Data::tiers( $view['rows'] ) as $tier => $rows ) {
			$key   = strtolower( $tier );
			$items = '';
			foreach ( $rows as $row ) {
				$tag    = '' === $row['path'] ? 'span' : 'a';
				$items .= '<li><' . $tag . ( '' === $row['path'] ? '' : ' href="' . esc_url( $row['path'] ) . '"' ) . '>'
					. self::thumb( $view['format'], (string) $row['slug'], (string) $row['class'], ++$shown <= 9, 80 )
					. '<span class="hm-tile__name">' . esc_html( $row['name'] ) . '</span>'
					. '<span class="hm-tile__rate"><b><span class="screen-reader-text">Винрейт </span>' . esc_html( self::pct( $row['wr'] ) ) . '</b> <small><span class="screen-reader-text">популярность </span>' . esc_html( self::pct( $row['pop'] ) ) . '</small></span></' . $tag . '></li>';
			}
			$html .= '<section class="hm-tier hm-tier--' . $key . '" aria-labelledby="hm-tier-' . $key . '"><h2 id="hm-tier-' . $key . '"><img src="' . esc_url( $letters . $key . '.webp' ) . '" width="58" height="58" alt="Тир ' . $tier . '" data-no-lazy="1"><small>'
				. esc_html( HS_Meta_Data::TIERS[ $tier ][1] ) . '</small></h2><ul>' . $items . '</ul></section>';
		}
		return '<div class="hm-tiers">' . $html . '</div>';
	}

	/**
	 * Sortable column headings and one row per local archetype.
	 *
	 * @param array<string,mixed> $view Selected snapshot.
	 * @phpstan-param View $view
	 */
	private static function table( array $view ): string {
		$sort = $view['filters']['sort'];
		$html = '';
		foreach ( HS_Meta_Data::COLUMNS as $key => list( , $label ) ) {
			$current = $sort === $key;
			$asc     = $current ? 'desc' === $view['filters']['order'] : 'name' === $key;
			$url     = HS_Meta_Page::url(
				$view['format'],
				array(
					'sort'  => $key,
					'order' => $asc ? 'asc' : 'desc',
				) + $view['filters']
			);
			$html   .= '<th scope="col"' . ( $current ? ' aria-sort="' . ( $asc ? 'descending' : 'ascending' ) . '"' : '' ) . '><a data-hs-soft href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></th>';
		}
		// Phones have room for the winrate and one more number: the one sorted by, popularity otherwise.
		$second = in_array( $sort, array( 'name', 'winrate' ), true ) ? 'popularity' : $sort;
		$html   = '<div class="hm-rows"><table class="hm-table hm-table--' . esc_attr( $second ) . '"><caption>Статистика архетипов</caption><thead><tr>' . $html . '</tr></thead><tbody>';
		$leader = max( 0.0, ...array_map( static fn( array $row ): float => (float) $row['pop'], $view['rows'] ) );
		foreach ( $view['rows'] as $index => $row ) {
			$html .= self::row( $view['format'], $row, $index + 1, $leader );
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * Link archetype artwork and name to the local detail page, if there is one.
	 *
	 * @param string              $format Format.
	 * @param array<string,mixed> $row    Archetype and rank metrics.
	 * @param int                 $number Position in the sorted selection.
	 * @param float               $leader Largest popularity of the list.
	 */
	private static function row( string $format, array $row, int $number, float $leader ): string {
		$class = (string) $row['class'];
		$art   = self::thumb( $format, (string) $row['slug'], $class, $number <= 6 );
		$tag   = '' === $row['path'] ? 'div' : 'a';
		$games = self::number( $row['games'] );
		return '<tr><th scope="row"><' . $tag . ( '' === $row['path'] ? '' : ' href="' . esc_url( $row['path'] ) . '"' ) . '><span class="hm-place">' . $number . '</span>' . $art
			. '<span>' . esc_html( $row['name'] ) . '<small>' . esc_html( HS_Archetypes_Data::CLASSES[ $class ] ?? '' ) . '<span class="hm-games">' . esc_html( $games . ' ' . self::plural( $row['games'], 'игра', 'игры', 'игр' ) ) . '</span></small></span></' . $tag . '></th>'
			. self::winrate( $row['wr'] )
			. '<td>' . self::bar( 'popularity', $row['pop'], 0, $leader > 0 ? 100 * (float) $row['pop'] / $leader : 0 ) . '</td>'
			. '<td>' . esc_html( $games ) . '</td>'
			. '<td>' . esc_html( self::decimal( $row['turns'] ) ) . '</td>'
			. '<td>' . esc_html( self::decimal( $row['mins'] ) ) . '</td>'
			. '<td>' . esc_html( self::signed( $row['climb'] ) ) . '</td></tr>';
	}

	/**
	 * Winrate against an even fifty: the bar grows to the right above it and to the left below, full at ten points.
	 *
	 * @param float|null $value Percentage, or no estimate.
	 */
	private static function winrate( ?float $value ): string {
		$width = null === $value ? 0 : min( 50, abs( $value - 50 ) * 5 );
		$good  = null === $value || $value >= 50;
		return '<td>' . self::bar( $good ? 'winrate' : 'winrate is-low', $value, $good ? 50 : 50 - $width, $width ) . '</td>';
	}

	/**
	 * A number with its decorative bar.
	 *
	 * @param string     $kind  Class suffix.
	 * @param float|null $value Percentage; nothing is drawn without it.
	 * @param float      $from  Left edge in percent.
	 * @param float      $width Width in percent.
	 */
	private static function bar( string $kind, ?float $value, float $from, float $width ): string {
		return '<div class="hm-rate hm-' . esc_attr( $kind ) . '">' . ( null === $value ? '' : '<span aria-hidden="true"><i style="left:' . round( $from, 1 ) . '%;width:' . round( $width, 1 ) . '%"></i></span>' )
			. '<b>' . esc_html( self::pct( $value ) ) . '</b></div>';
	}
}
