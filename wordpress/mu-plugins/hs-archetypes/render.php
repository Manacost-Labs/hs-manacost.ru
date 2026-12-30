<?php
/**
 * Archetypes: page markup of the lists; archetype pages come from HS_Archetypes_Render_Detail.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-soft-nav/controls.php';

/**
 * Every value is escaped while the markup is built. Filters are links, tables are real tables: the pages
 * work without the script, which only sorts tables in place and copies deck codes. A section without data
 * is not printed at all.
 */
final class HS_Archetypes_Render extends HS_Archetypes_Render_Detail {

	// --- Lists ----------------------------------------------------------------------

	/**
	 * A format list with filters, class strip and table.
	 *
	 * @param string                                                                                      $format    Public format value.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters.
	 */
	public static function listing( string $format, array $selection ): string {
		$meta     = HS_Archetypes_Data::format_meta( $format );
		$all_rows = HS_Archetypes_Data::listing_rows( $format, $selection['rank'], $selection['period'] );
		$slice    = HS_Archetypes_Data::slice( $format, $selection['rank'], $selection['period'] );
		$fetched  = null !== $slice ? (int) $slice['fetched'] : $meta['fetched'];
		// The selected rank and period are shown by the switches: the facts do not repeat them.
		$facts = array();
		if ( array() !== $all_rows ) {
			$facts[] = count( $all_rows ) . ' ' . self::plural( count( $all_rows ), 'архетип', 'архетипа', 'архетипов' );
		}
		if ( 'patch' === $selection['period'] && '' !== $meta['patch'] ) {
			$facts[] = self::patch( $meta['patch'] );
		}
		if ( $fetched > 0 ) {
			$facts[] = HS_Section_Masthead::updated( $fetched );
		}
		$title = 'wild' === $format ? 'Архетипы Вольного формата' : 'Архетипы Hearthstone';
		$head  = self::masthead( $title, HS_Archetypes_Seo::trail( $format ), self::list_art( $format ), '', '', $facts );

		// Filter links keep a search; only the «show all» of an empty search drops it.
		$query = self::query();
		$links = '' === $query ? $selection : $selection + array( 'q' => $query );
		// The switches stay in place on a script swap; the view below them is replaced with a cross-fade.
		$nav  = '<div class="hs-arch-tools" data-hs-modes>' . self::format_switch( $format, $links )
			. self::search( $format, $selection, $query ) . '</div>' . self::switcher( $format, $links );
		$html = '';
		if ( array() === HS_Archetypes_Data::items( $format ) ) {
			return $head . self::frame( $nav . self::view( '<p class="hs-arch-note">Статистика архетипов загружается. Загляните через несколько минут.</p>' . self::list_links( $format ) ) );
		}
		if ( array() === $all_rows ) {
			$html .= '<p class="hs-arch-note">Для этой выборки статистики пока нет. <a href="' . esc_url( HS_Archetypes_Page::list_url( $format ) ) . '">Показать все ранги за текущий период</a></p>';
			return $head . self::frame( $nav . self::view( $html . self::list_links( $format ) ) );
		}
		$html .= self::class_strip( $format, $links, $all_rows );
		$rows  = '' === $selection['class'] ? $all_rows : array_values( array_filter( $all_rows, static fn( array $row ): bool => $row['class'] === $selection['class'] ) );
		if ( array() === $rows ) {
			$html .= '<p class="hs-arch-note">У этого класса нет архетипов в выборке. <a href="' . esc_url( HS_Archetypes_Page::list_url( $format, array_merge( $links, array( 'class' => '' ) ) ) ) . '">Показать все классы</a></p>';
		} else {
			// Every row stays in the page: a search only marks the others, so it can be widened in place.
			$found = array_filter( $rows, static fn( array $row ): bool => '' === $query || str_contains( self::haystack( $row ), $query ) );
			$html .= '<p class="hs-arch-note" data-hs-arch-nomatch' . ( array() === $found ? '' : ' hidden' ) . '>Ничего не найдено. <a href="' . esc_url( HS_Archetypes_Page::list_url( $format, $selection ) ) . '">Показать все архетипы</a></p>'
				. self::table( $format, $links, HS_Archetypes_Data::sort( $rows, $selection['sort'], $selection['order'] ), $query );
		}

		if ( $fetched > 0 && time() - $fetched > self::OUTDATED ) {
			$html .= '<p class="hs-arch-note">Статистика давно не обновлялась: данные от ' . esc_html( self::date( $fetched ) ) . '.</p>';
		}
		return $head . self::frame( $nav . self::view( $html . self::list_links( $format ) ) );
	}

	/**
	 * Search text of the request, lower case, at most 60 characters.
	 */
	private static function query(): string {
		$raw = isset( $_GET['q'] ) && is_string( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search of a public list.
		return mb_substr( mb_strtolower( trim( $raw ) ), 0, 60 );
	}

	/**
	 * Text a row is searched by: Russian and English names and the class.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function haystack( array $row ): string {
		return mb_strtolower( $row['name'] . ' ' . ( $row['alias'] ?? '' ) . ' ' . ( $row['en'] ?? '' ) . ' ' . ( HS_Archetypes_Data::CLASSES[ $row['class'] ] ?? '' ) );
	}

	/**
	 * Search form: rows are filtered in place by the script, on the server without it.
	 *
	 * @param string                                                                                      $format    Public format value.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters kept.
	 * @param string                                                                                      $query     Current search.
	 */
	private static function search( string $format, array $selection, string $query ): string {
		$html = '<form class="hs-arch-search" role="search" method="get" action="' . esc_url( HS_Archetypes_Page::list_url( $format ) ) . '">'
			. '<label class="screen-reader-text" for="hs-arch-q">Найти архетип</label><input id="hs-arch-q" name="q" type="search" value="' . esc_attr( $query ) . '" placeholder="Найти архетип" autocomplete="off" spellcheck="false" maxlength="60" data-hs-arch-search>';
		foreach ( array( 'rank', 'period', 'class', 'sort', 'order' ) as $name ) {
			$default = array(
				'rank'   => HS_Archetypes_Data::DEFAULT_RANK,
				'period' => HS_Archetypes_Data::DEFAULT_PERIOD,
				'class'  => '',
				'sort'   => 'popularity',
				'order'  => 'name' === $selection['sort'] ? 'asc' : 'desc',
			)[ $name ];
			if ( $selection[ $name ] !== $default ) {
				$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $selection[ $name ] ) . '">';
			}
		}
		return $html . '<button type="submit" class="hs-arch-search__go">Найти</button></form>';
	}

	/**
	 * The part of a list that changes with the filters.
	 *
	 * @param string $html Markup.
	 */
	private static function view( string $html ): string {
		return '<div class="hs-arch-view">' . $html . '</div>';
	}

	/**
	 * Links to the two formats.
	 *
	 * @param string                                                                                      $format    Current format.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters kept across formats.
	 */
	private static function format_switch( string $format, array $selection ): string {
		$links = array();
		foreach ( array_keys( HS_Archetypes_Data::FORMATS ) as $value ) {
			$links[ $value ] = $value === $format ? '' : HS_Archetypes_Page::list_url( $value, $selection );
		}
		return '<nav class="hs-arch-formats" aria-label="Формат"><ul>' . HS_Tool_Controls::modes( $links, $format ) . '</ul></nav>';
	}

	/**
	 * Rank and period links; options without data are left out.
	 *
	 * @param string                                                                                      $format    Public format value.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters.
	 */
	private static function switcher( string $format, array $selection ): string {
		$groups = array(
			'rank'   => array( 'Ранг', HS_Archetypes_Data::RANKS ),
			'period' => array( 'Период', HS_Archetypes_Data::PERIODS ),
		);
		$html   = '<nav class="hs-arch-switch" aria-label="Выборка статистики">';
		foreach ( $groups as $name => $group ) {
			$items = '';
			foreach ( $group[1] as $value => $option ) {
				$rank   = 'rank' === $name ? (string) $value : $selection['rank'];
				$period = 'period' === $name ? (string) $value : $selection['period'];
				$label  = esc_html( $option[1] );
				if ( $value === $selection[ $name ] ) {
					$items .= '<li><span aria-current="true">' . $label . '</span></li>';
					continue;
				}
				if ( ! HS_Archetypes_Data::has_rows( $format, $rank, $period ) ) {
					continue;
				}
				$items .= '<li><a href="' . esc_url( HS_Archetypes_Page::list_url( $format, array_merge( $selection, compact( 'rank', 'period' ) ) ) ) . '" rel="nofollow">' . $label . '</a></li>';
			}
			$html .= '<div class="hs-arch-switch__group" role="group" aria-label="' . esc_attr( $group[0] ) . '"><ul>' . $items . '</ul></div>';
		}
		return $html . '</nav>';
	}

	/**
	 * Class filter with each class's share of games in the slice.
	 *
	 * @param string                                                                                      $format    Public format value.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters.
	 * @param list<array<string, mixed>>                                                                  $rows      Rows of the slice.
	 */
	private static function class_strip( string $format, array $selection, array $rows ): string {
		$totals = HS_Archetypes_Data::class_totals( $rows );
		if ( array() === $totals ) {
			return '';
		}
		$html  = '<nav class="hs-arch-classes" aria-label="Класс"><ul>';
		$all   = '' === $selection['class'];
		$html .= '<li><a href="' . esc_url( HS_Archetypes_Page::list_url( $format, array_merge( $selection, array( 'class' => '' ) ) ) ) . '" title="Все классы"' . ( $all ? ' aria-current="true"' : '' ) . '>'
			. '<span class="hs-arch-classes__all" aria-hidden="true">Все</span><span class="hs-arch-classes__name screen-reader-text">Все классы</span></a></li>';
		foreach ( $totals as $class => $total ) {
			$current = $class === $selection['class'];
			$html   .= '<li><a href="' . esc_url( HS_Archetypes_Page::list_url( $format, array_merge( $selection, array( 'class' => $class ) ) ) ) . '" rel="nofollow" title="' . esc_attr( HS_Archetypes_Data::CLASSES[ $class ] . ': ' . self::pct( $total['share'] ) . ' игр' ) . '"' . ( $current ? ' aria-current="true"' : '' ) . '>'
				. self::crest( $class, 40 )
				. '<span class="hs-arch-classes__name screen-reader-text">' . esc_html( HS_Archetypes_Data::CLASSES[ $class ] ) . '</span></a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * The archetype table: links in the header sort on the server, the script sorts in place.
	 *
	 * @param string                                                                                      $format    Public format value.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters.
	 * @param list<array<string, mixed>>                                                                  $rows      Sorted rows.
	 * @param string                                                                                      $query     Search: other rows are marked unmatched.
	 */
	private static function table( string $format, array $selection, array $rows, string $query = '' ): string {
		$shares   = array_map( static fn( array $row ): float => (float) ( $row['pop'] ?? 0 ), $rows );
		$max      = max( 0.0, ...$shares );
		$caption  = self::caption( $format, $selection );
		$html     = '<div class="hs-arch-scroll" tabindex="0" role="region" aria-label="' . esc_attr( $caption ) . '"><table class="hs-arch-table" data-hs-arch-sortable' . ( '' === $selection['class'] ? ' data-hs-arch-all' : '' ) . '><caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead><tr><th scope="col" class="hs-arch-table__n">#</th>'
			. self::head_cells( $format, $selection );
		$html    .= '</tr></thead><tbody>';
		$position = 0;
		foreach ( $rows as $index => $row ) {
			$share   = $max > 0 && null !== $row['pop'] ? max( 2, (int) round( 100 * $row['pop'] / $max ) ) : 0;
			$text    = self::haystack( $row );
			$matched = '' === $query || str_contains( $text, $query );
			$html   .= '<tr data-class="' . esc_attr( (string) $row['class'] ) . '" data-search="' . esc_attr( $text ) . '"' . ( $matched ? '' : ' class="is-unmatched"' ) . '><td class="hs-arch-table__n">' . ( $matched ? ++$position : $position ) . '</td>'
				. '<th scope="row" class="hs-arch-table__text" data-value="' . esc_attr( mb_strtolower( (string) $row['name'] ) ) . '"><a class="hs-arch-name" href="' . esc_url( HS_Archetypes_Page::detail_url( $format, (string) $row['slug'] ) ) . '">'
				. self::thumb( $format, (string) $row['slug'], (string) $row['class'], $index < 8 ) . '<span>' . esc_html( (string) $row['name'] ) . '</span></a>' . self::phone_metrics( $row ) . '</th>'
				. '<td class="hs-arch-table__num ' . self::tone( $row['wr'] ) . '" data-value="' . esc_attr( (string) ( $row['wr'] ?? -1 ) ) . '">' . esc_html( self::pct( $row['wr'] ) ) . '</td>'
				. '<td class="hs-arch-table__num" data-value="' . esc_attr( (string) ( $row['pop'] ?? -1 ) ) . '"><span class="hs-arch-pop">' . esc_html( self::pct( $row['pop'] ) ) . '<span class="hs-arch-pop__bar" style="width:' . $share . '%" aria-hidden="true"></span></span></td>'
				. '<td class="hs-arch-table__num" data-value="' . (int) $row['games'] . '">' . esc_html( self::number( (int) $row['games'] ) ) . '</td>'
				. '<td class="hs-arch-table__num">' . esc_html( self::decimal( $row['turns'] ?? null ) ) . '</td>'
				. '<td class="hs-arch-table__num">' . esc_html( null === ( $row['mins'] ?? null ) ? '—' : self::decimal( $row['mins'] ) . ' мин' ) . '</td></tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * The columns a phone has no room for, in one line under the name. Wider screens hide the line.
	 *
	 * @param array<string, mixed> $row Row of the slice.
	 */
	private static function phone_metrics( array $row ): string {
		$parts = array( self::number( (int) $row['games'] ) . ' ' . self::plural( (int) $row['games'], 'игра', 'игры', 'игр' ) );
		if ( null !== ( $row['turns'] ?? null ) ) {
			$parts[] = self::decimal( $row['turns'] ) . ' хода';
		}
		if ( null !== ( $row['mins'] ?? null ) ) {
			$parts[] = self::decimal( $row['mins'] ) . ' мин';
		}
		return '<small class="hs-arch-phone">' . esc_html( implode( ' · ', str_replace( ' ', "\u{A0}", $parts ) ) ) . '</small>';
	}

	/**
	 * Column headers of the archetype table: links sort on the server, the script sorts in place.
	 *
	 * @param string                                                                                      $format    Public format value.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters.
	 */
	private static function head_cells( string $format, array $selection ): string {
		$columns = array(
			array( 'name', 'Архетип', 'text' ),
			array( 'winrate', 'Винрейт', 'num' ),
			array( 'popularity', 'Популярность', 'num' ),
			array( 'games', 'Игры', 'num' ),
			array( '', 'Ходы', 'num' ),
			array( '', 'Длительность', 'num' ),
		);
		$html    = '';
		foreach ( $columns as list( $key, $label, $type ) ) {
			$sorted = $key === $selection['sort'];
			$next   = $sorted ? ( 'asc' === $selection['order'] ? 'desc' : 'asc' ) : ( 'name' === $key ? 'asc' : 'desc' );
			$aria   = $sorted ? ' aria-sort="' . ( 'asc' === $selection['order'] ? 'ascending' : 'descending' ) . '"' : '';
			$cell   = '' === $key
				? esc_html( $label )
				: '<a href="' . esc_url(
					HS_Archetypes_Page::list_url(
						$format,
						array_merge(
							$selection,
							array(
								'sort'  => $key,
								'order' => $next,
							)
						)
					)
				) . '" rel="nofollow" data-hs-arch-sort="' . esc_attr( $type ) . '">' . esc_html( $label ) . '</a>';
			$html  .= '<th scope="col" class="hs-arch-table__' . esc_attr( $type ) . '"' . $aria . '>' . $cell . '</th>';
		}
		return $html;
	}

	/**
	 * Caption of the archetype table: format, rank, period and class.
	 *
	 * @param string                                                                                      $format    Public format value.
	 * @param array{rank: string, period: string, class: string, sort: string, order: string, q?: string} $selection Filters.
	 */
	private static function caption( string $format, array $selection ): string {
		return 'Архетипы ' . ( 'wild' === $format ? 'Вольного формата' : 'Стандарта' ) . ': ' . mb_strtolower( HS_Archetypes_Data::RANKS[ $selection['rank'] ][1] ) . ', ' . mb_strtolower( HS_Archetypes_Data::PERIODS[ $selection['period'] ][1] )
			. ( '' !== $selection['class'] ? ', ' . mb_strtolower( HS_Archetypes_Data::CLASSES[ $selection['class'] ] ) : '' );
	}

	/**
	 * Related sections under a list.
	 *
	 * @param string $format Public format value.
	 */
	private static function list_links( string $format ): string {
		$links = array(
			array( 'wild' === $format ? HS_Archetypes_Page::list_path( 'standard' ) : HS_Archetypes_Page::list_path( 'wild' ), 'wild' === $format ? 'Архетипы Стандарта' : 'Архетипы Вольного формата' ),
			array( '/vs-radar/', 'VS Радар' ),
		);
		if ( ! class_exists( 'HS_Assemble_Page' ) || ! HS_Assemble_Page::disabled() ) {
			$links[] = array( '/standard/assemble/', 'Сборка колоды' );
		}
		return self::links( 'Ещё по колодам', $links );
	}
}
