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
		$html  = self::controls( $format, $args );
		if ( $view ) {
			$html .= self::matrix( $format, $args, $view ) . self::mobile( $format, $args, $view );
		} else {
			$html .= '<div class="mu-empty">Нет данных для этой выборки</div>';
		}
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-matchups">' . $html . '</main>'
			. HS_Section_Links::html( 'Ещё по мете', array( array( '/meta/', 'Мета' ), array( '/archetypes/', 'Архетипы' ), array( '/hearthstone-top-decks/', 'Лента колод' ), array( '/library/', 'Библиотека карт' ) ) ) . '</div></div></div></div>';
		return HS_Soft_Nav::region( 'matchups', $head . $frame );
	}

	/**
	 * Render linked choices. A different format resets the rank and the selected deck.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Filters.
	 */
	private static function controls( string $format, array $args ): string {
		$links = array();
		foreach ( array( 'standard', 'wild' ) as $target ) {
			$next = $args;
			if ( $target !== $format ) {
				$next['group']     = '1';
				$next['row_group'] = '1';
				$next['rank']      = 'legend';
				$next['deck']      = '';
			}
			$links[ $target ] = HS_Matchups_Page::url( $target, $next );
		}
		$ranks   = 'wild' === $format ? array( 'legend' => 'Легенда' ) : HS_Matchups_Data::RANKS;
		$options = array();
		foreach ( $ranks as $value => $label ) {
			$next = $args;
			if ( (string) $value !== $args['rank'] ) {
				$next['group']     = '1';
				$next['row_group'] = '1';
				$next['rank']      = (string) $value;
			}
			$options[ $value ] = array( $label, HS_Matchups_Page::url( $format, $next ) );
		}
		return '<div class="mu-filters" data-hs-swap-scale>'
			. HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $links, $format, false, 'true' ) )
			. HS_Tool_Controls::filter( 'rank', 'Ранг матчапов', $options, $args['rank'], 'true' ) . '</div>';
	}

	/**
	 * Linked archetype with its class crest.
	 *
	 * @param string              $format Format.
	 * @param array<string,mixed> $item Catalogue item.
	 */
	private static function link( string $format, array $item ): string {
		// Keep WP Rocket from rewriting the backgrounds compared during a soft swap.
		$class = $item['class'] ?? '';
		$crest = is_string( $class ) && isset( HS_Archetypes_Data::CLASSES[ $class ] )
			? '<span class="hs-arch-crest" aria-hidden="true" data-no-lazy="1" style="background-image:url(&quot;' . esc_attr( self::crest_url( $class ) ) . '&quot;)"></span>'
			: '<span class="hs-arch-crest hs-arch-crest--none" data-initial="' . esc_attr( mb_substr( trim( $item['name'] ), 0, 1 ) ) . '" aria-hidden="true" data-no-lazy="1"></span>';
		return '<a href="' . esc_url( HS_Archetypes_Page::detail_path( $format, $item['slug'] ) ) . '">'
			. $crest . esc_html( $item['name'] ) . '</a>';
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
	 * Independent server links on both axes keep every pair reachable without a large DOM.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Filters.
	 * @param int                  $count Number of archetypes.
	 */
	private static function ranges( string $format, array $args, int $count ): string {
		$html = '';
		foreach ( array(
			'row_group' => array( 'Ваш архетип · строки', HS_Matchups_Data::ROWS ),
			'group'     => array( 'Соперник · столбцы', HS_Matchups_Data::COLUMNS ),
		) as $key => list( $label, $size ) ) {
			if ( $count <= $size ) {
				continue;
			}
			$page  = (int) $args[ $key ];
			$end   = $page * $size;
			$range = ( $end - $size + 1 ) . '–' . min( $count, $end ) . ' из ' . $count;
			$html .= '<nav class="mu-pages" aria-label="' . esc_attr( $label ) . '" data-hs-swap-nav="' . esc_attr( $key ) . '"><strong>' . esc_html( $label ) . '</strong>';
			foreach ( array(
				-1 => 'Назад',
				0  => $range,
				1  => 'Далее',
			) as $step => $text ) {
				if ( $page + $step < 1 || ( 1 === $step && $end >= $count ) ) {
					$html .= '<span aria-disabled="true">' . esc_html( $text ) . '</span>';
					continue;
				}
				$next         = $args;
				$next[ $key ] = (string) ( $page + $step );
				$state        = 0 === $step ? ' aria-current="page"' : ' aria-label="' . esc_attr( $text . ' · ' . $label ) . '"';
				$html        .= '<a href="' . esc_url( HS_Matchups_Page::url( $format, $next ) ) . '"' . $state . '>' . esc_html( $text ) . '</a>';
			}
			$html .= '</nav>';
		}
		return '<div class="mu-ranges" data-hs-swap-scale>' . $html . '</div>';
	}

	/**
	 * Render one rectangular window of the matrix.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Filters.
	 * @param array<string,mixed>  $view Projection.
	 */
	private static function matrix( string $format, array $args, array $view ): string {
		$count             = count( $view['items'] );
		$args['row_group'] = (string) min( (int) $args['row_group'], (int) ceil( $count / HS_Matchups_Data::ROWS ) );
		$args['group']     = (string) min( (int) $args['group'], (int) ceil( $count / HS_Matchups_Data::COLUMNS ) );
		$rows              = array_slice( $view['items'], ( (int) $args['row_group'] - 1 ) * HS_Matchups_Data::ROWS, HS_Matchups_Data::ROWS, true );
		$columns           = array_slice( $view['items'], ( (int) $args['group'] - 1 ) * HS_Matchups_Data::COLUMNS, HS_Matchups_Data::COLUMNS, true );
		$html              = '<div class="mu-wide">' . self::ranges( $format, $args, $count );
		$html             .= '<div class="mu-scroll" role="region" aria-label="Матрица матчапов" tabindex="0"><table><caption>Винрейт архетипа в строке против соперника в столбце</caption>'
			. '<colgroup><col class="mu-axis">' . str_repeat( '<col>', count( $columns ) ) . '</colgroup>'
			. '<thead><tr><th scope="col">Ваш архетип<small>Популярность · винрейт</small><small>Прочерк означает отсутствие данных</small></th>';
		foreach ( $columns as $slug => $item ) {
			$html .= '<th scope="col">' . self::link( $format, $item ) . '<small><span class="mu-sr">Популярность </span>' . esc_html( self::pct( $view['pop'][ $slug ] ) ) . '</small></th>';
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
		return $html . '</tbody></table></div></div>';
	}

	/**
	 * All known opponents in descending winrate order, independent of the desktop window.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args Filters.
	 * @param array<string,mixed>  $view Projection.
	 */
	private static function mobile( string $format, array $args, array $view ): string {
		$selected = $view['selected'];
		$item     = $view['items'][ $selected ];
		$html     = '<div class="mu-mobile"><details><summary>Выбрать архетип</summary><div>';
		foreach ( $view['items'] as $slug => $choice ) {
			$args['deck'] = $slug;
			$html        .= '<a data-hs-soft href="' . esc_url( HS_Matchups_Page::url( $format, $args ) ) . '"' . ( $slug === $selected ? ' aria-current="true"' : '' ) . '>' . esc_html( $choice['name'] ) . '</a>';
		}
		$html .= '</div></details><div class="mu-own">' . self::link( $format, $item ) . '<small>' . esc_html( 'Популярность ' . self::pct( $view['pop'][ $selected ] ) . ' · Винрейт ' . self::pct( $view['totals'][ $selected ] ) ) . '</small><strong>Ваш винрейт против соперника</strong></div>';
		$rates = $view['rows'][ $selected ];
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
