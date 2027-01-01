<?php
/**
 * Matchup page inside the same masthead and content grid as the archetypes catalogue.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/links.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** A bounded window of opponent columns on desktop, one ranked list on mobile. */
final class HS_Matchups_Render extends HS_Archetypes_Render_Parts {

	/** Head picture of the page by format. */
	public const LIST_ART = array(
		'standard' => 'matchups',
		'wild'     => 'matchups-wild',
	);
	/**
	 * All links and data are usable before scripts load.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Filters.
	 * @param array<string,mixed>  $view Projection.
	 */
	public static function page( string $format, array $args, array $view ): string {
		$title = 'wild' === $format ? 'Матчапы Вольного формата' : 'Матчапы Стандарта';
		$facts = $view ? array( HS_Section_Masthead::updated( (int) $view['fetched'] ) ) : array();
		$head  = self::masthead( $title, HS_Matchups_Seo::trail( $format ), self::list_art( $format ), '', '', $facts );
		if ( $view ) {
			$args['row_group'] = self::window( $args['row_group'], count( $view['own'] ), HS_Matchups_Data::ROWS );
			$args['group']     = self::window( $args['group'], count( $view['items'] ), HS_Matchups_Data::COLUMNS );
		}
		$html = self::controls( $format, $args, $view );
		if ( ! $view ) {
			$html .= '<div class="mu-empty">Нет данных для этой выборки</div>';
		} elseif ( ! $view['own'] ) {
			$html .= '<div class="mu-empty" role="status">Архетип не найден. <a data-hs-soft href="' . esc_url( HS_Matchups_Page::url( $format, array( 'rank' => $args['rank'] ) ) ) . '">Показать все</a></div>';
		} else {
			$html .= self::matrix( $format, $args, $view ) . self::mobile( $format, $view );
		}
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-matchups">' . $html . '</main>'
			. HS_Section_Links::html( 'Ещё по мете', array( array( '/meta/', 'Мета' ), array( '/archetypes/', 'Архетипы' ), array( '/hearthstone-top-decks/', 'Лента колод' ), array( '/library/', 'Библиотека карт' ) ) ) . '</div></div></div></div>';
		return HS_Soft_Nav::region( 'matchups', $head . $frame );
	}

	/**
	 * A window number inside the list.
	 *
	 * @param string $page  Requested number.
	 * @param int    $count Items.
	 * @param int    $size  Items in one window.
	 */
	private static function window( string $page, int $count, int $size ): string {
		return (string) max( 1, min( (int) $page, (int) ceil( $count / $size ) ) );
	}

	/**
	 * The filter panel. A different format resets the rank and the chosen archetype. The search and the windows belong
	 * to the desktop matrix; phones pick their archetype from a list instead.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Filters.
	 * @param array<string,mixed>  $view Projection or an empty array.
	 */
	private static function controls( string $format, array $args, array $view ): string {
		$start = array(
			'deck'      => '',
			'group'     => '1',
			'row_group' => '1',
		);
		$modes = array();
		foreach ( array( 'standard', 'wild' ) as $mode ) {
			$modes[ $mode ] = HS_Matchups_Page::url( $mode, $mode === $format ? $args : array( 'rank' => 'legend' ) + $start + $args );
		}
		$ranks = array();
		foreach ( 'wild' === $format ? array( 'legend' => 'Легенда' ) : HS_Matchups_Data::RANKS as $value => $label ) {
			$ranks[ $value ] = array( $label, HS_Matchups_Page::url( $format, (string) $value === $args['rank'] ? $args : array( 'rank' => (string) $value ) + $start + $args ) );
		}
		$classes = array();
		foreach ( array( '' => 'Все' ) + HS_Archetypes_Data::CLASSES as $value => $label ) {
			$next = array(
				'class'     => (string) $value,
				'deck'      => '',
				'row_group' => '1',
			);

			$classes[ $value ] = array( $label, HS_Matchups_Page::url( $format, $next + $args ), '' === $value ? '' : self::crest_url( $value ) );
		}
		return HS_Tool_Controls::bar(
			HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $modes, $format, false, 'true' ) )
				. HS_Tool_Controls::filter( 'rank', 'Ранг матчапов', $ranks, $args['rank'], 'true' ),
			HS_Matchups_Page::path( $format ),
			$view ? self::fields( $args, $view ) : '',
			HS_Tool_Controls::crests( $classes, $args['class'], 'page' )
		);
	}

	/**
	 * Search, both windows of the matrix and the phone list.
	 *
	 * @param array<string,string> $args Filters.
	 * @param array<string,mixed>  $view Projection.
	 */
	private static function fields( array $args, array $view ): string {
		$wide = static fn( string $field, string $row = '' ): string => str_replace( 'class="', 'class="hs-bar__wide ' . $row, $field );
		// A search from the address narrows the phone list too, so the phone shows it and can clear it.
		$field = HS_Card_Library_Render::search_field( $args['q'], 'Найти свой архетип' );
		$html  = '' === $args['q'] ? $wide( $field ) : $field;
		foreach ( array(
			'row_group' => array( 'Ваш архетип', count( $view['own'] ), HS_Matchups_Data::ROWS ),
			'group'     => array( 'Соперники', count( $view['items'] ), HS_Matchups_Data::COLUMNS ),
		) as $key => list( $label, $count, $size ) ) {
			$options = array();
			for ( $page = 1; ( $page - 1 ) * $size < $count; ++$page ) {
				$options[ 1 === $page ? '' : (string) $page ] = $label . ' ' . ( ( $page - 1 ) * $size + 1 ) . '–' . min( $count, $page * $size ) . ' из ' . $count;
			}
			if ( count( $options ) > 1 ) {
				$html .= $wide( HS_Card_Library_Render::select( $key, $label, $options, '1' === $args[ $key ] ? '' : $args[ $key ] ), 'hs-bar__second ' );
			}
		}
		$decks = array();
		foreach ( $view['own'] as $slug => $item ) {
			$decks[ array() === $decks ? '' : $slug ] = $item['name'];
		}
		if ( $decks ) {
			$html .= str_replace( 'class="', 'class="hs-bar__phone ', HS_Card_Library_Render::select( 'deck', 'Ваш архетип', $decks, isset( $decks[ $view['selected'] ] ) ? $view['selected'] : '' ) );
		}
		return $html . HS_Card_Library_Render::hidden(
			array(
				'rank'  => 'legend' === $args['rank'] ? '' : $args['rank'],
				'class' => $args['class'],
			)
		);
	}

	/**
	 * Linked archetype with its portrait.
	 *
	 * @param string              $format Format.
	 * @param array<string,mixed> $item Catalogue item.
	 * @param bool                $column Heading of a narrow column: above the fold, the longest class name may be hyphenated.
	 */
	private static function link( string $format, array $item, bool $column = false ): string {
		$class = isset( HS_Archetypes_Data::CLASSES[ $item['class'] ?? '' ] ) ? $item['class'] : '';
		return '<a href="' . esc_url( HS_Archetypes_Page::detail_path( $format, $item['slug'] ) ) . '">'
			. self::thumb( $format, $item['slug'], $class, $column ) . esc_html( $column ? str_replace( 'Чернокнижник', "Черно\u{AD}книжник", $item['name'] ) : $item['name'] ) . '</a>';
	}

	/**
	 * One element per cell, never a button or tooltip per matchup.
	 *
	 * @param float|null $rate Row against column.
	 * @param string     $tag  Cell or mobile value.
	 * @param bool       $first Entry point for arrow-key navigation.
	 */
	private static function cell( ?float $rate, string $tag, bool $first = false ): string {
		$level = null === $rate ? '' : ' class="mu-t' . max( 0, min( 6, 3 + (int) round( ( $rate - 50 ) / 5 ) ) ) . '"';
		$text  = null === $rate ? '—' : number_format( $rate, 1, ',', '' ) . '%';
		return '<' . $tag . $level . ( $first ? ' tabindex="0"' : '' ) . '>' . esc_html( $text ) . '</' . $tag . '>';
	}

	/**
	 * Render one rectangular window of the matrix.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Filters.
	 * @param array<string,mixed>  $view Projection.
	 */
	private static function matrix( string $format, array $args, array $view ): string {
		$rows    = array_slice( $view['own'], ( (int) $args['row_group'] - 1 ) * HS_Matchups_Data::ROWS, HS_Matchups_Data::ROWS, true );
		$columns = array_slice( $view['items'], ( (int) $args['group'] - 1 ) * HS_Matchups_Data::COLUMNS, HS_Matchups_Data::COLUMNS, true );
		$html    = '<div class="mu-wide"><table><caption>Винрейт архетипа в строке против соперника в столбце. Прочерк означает отсутствие данных</caption>'
			. '<colgroup><col class="mu-axis">' . str_repeat( '<col>', count( $columns ) ) . '</colgroup>'
			. '<thead><tr><th scope="col">Ваш архетип<small>популярность · винрейт</small></th>';
		foreach ( $columns as $slug => $item ) {
			$html .= '<th scope="col">' . self::link( $format, $item, true ) . '<small><span class="mu-sr">Популярность </span>' . esc_html( self::pct( $view['pop'][ $slug ] ) ) . '</small></th>';
		}
		$html .= '</tr></thead><tbody>';
		$first = true;
		foreach ( $rows as $slug => $item ) {
			$html .= '<tr><th scope="row">' . self::link( $format, $item ) . '<small>' . esc_html( self::pct( $view['pop'][ $slug ] ) . ' · ' . self::pct( $view['totals'][ $slug ] ) ) . '</small></th>';
			foreach ( $columns as $opponent => $other ) {
				$html .= self::cell( $view['rows'][ $slug ][ $opponent ] ?? null, 'td', $first );
				$first = false;
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * All known opponents in descending winrate order, independent of the desktop window.
	 *
	 * @param string              $format Format.
	 * @param array<string,mixed> $view Projection.
	 */
	private static function mobile( string $format, array $view ): string {
		$selected = $view['selected'];
		$html     = '<div class="mu-mobile"><div class="mu-own">' . self::link( $format, $view['items'][ $selected ], true ) . '<small>' . esc_html( 'Популярность ' . self::pct( $view['pop'][ $selected ] ) . ' · Винрейт ' . self::pct( $view['totals'][ $selected ] ) ) . '</small></div>';
		$rates    = $view['rows'][ $selected ];
		arsort( $rates, SORT_NUMERIC );
		if ( ! $rates ) {
			return $html . '<div class="mu-empty">Нет матчапов</div></div>';
		}
		$count = count( $rates );
		$label = 'Винрейт по матчапам, ' . $count . ' ' . self::plural( $count, 'соперник', 'соперника', 'соперников' );
		$html .= '<ol aria-label="' . esc_attr( $label ) . '">';
		foreach ( $rates as $slug => $rate ) {
			$html .= '<li>' . self::link( $format, $view['items'][ $slug ] ) . self::cell( $rate, 'span' ) . '</li>';
		}
		return $html . '</ol></div>';
	}
}
