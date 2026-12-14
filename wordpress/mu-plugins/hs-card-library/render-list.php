<?php
/**
 * Card library: the Standard and Wild card lists.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Card list of one format: filters, grid or table and pages.
 */
final class HS_Card_Library_Render_List {

	/**
	 * Lists this request already filtered, by format and selection (the schema reuses them).
	 *
	 * @var array<string, list<array<string, mixed>>>
	 */
	private static $found = array();

	/**
	 * Filtered list of a format and selection, computed once per request.
	 *
	 * @param string               $format    Public format.
	 * @param array<string, mixed> $selection Selection.
	 * @return list<array<string, mixed>>
	 */
	public static function found( string $format, array $selection ): array {
		$key = $format . '|' . (string) wp_json_encode( $selection );
		if ( ! isset( self::$found[ $key ] ) ) {
			$stats               = HS_Card_Library_Snapshot::stats( $format, (string) $selection['rank'] );
			self::$found[ $key ] = HS_Card_Library_Filters::constructed( HS_Card_Library_Snapshot::cards( $format ), $format, $selection, null === $stats ? null : $stats['rows'] );
		}
		return self::$found[ $key ];
	}

	/** Forget the lists (tests). */
	public static function forget(): void {
		self::$found = array();
	}

	/**
	 * Standard or Wild list.
	 *
	 * @param string               $format    Public format.
	 * @param array<string, mixed> $selection Selection.
	 */
	public static function list_page( string $format, array $selection ): string {
		$path  = 'wild' === $format ? HS_Card_Library_Page::WILD_PATH : HS_Card_Library_Page::PATH;
		$cards = HS_Card_Library_Snapshot::cards( $format );
		$stats = HS_Card_Library_Snapshot::stats( $format, $selection['rank'] );
		$all   = HS_Card_Library_Filters::constructed(
			$cards,
			$format,
			array_merge(
				$selection,
				array(
					'class'  => '',
					'cost'   => '',
					'rarity' => '',
					'type'   => '',
					'set'    => '',
					'q'      => '',
				)
			),
			null
		);
		$total = count( $all );
		$facts = array( HS_Card_Library_Data::FORMATS[ $format ][0] );
		if ( $total > 0 ) {
			$facts[] = HS_Card_Library_Render::count( $total ) . ' ' . HS_Card_Library_Render::plural( $total, 'карта', 'карты', 'карт' );
		}
		if ( null !== $stats ) {
			$facts[] = 'статистика: ' . mb_strtolower( HS_Card_Library_Data::RANKS[ $selection['rank'] ][0] ) . ', 7 дней';
			$facts[] = 'обновлено ' . HS_Card_Library_Render::date( (int) $stats['fetched'] );
		}
		$title  = 'wild' === $format ? 'Карты Вольного формата' : 'Библиотека карт Hearthstone';
		$header = HS_Card_Library_Render::banner( $title, HS_Card_Library_Meta::trail(), HS_Card_Library_Render::band( 'wild' === $format ? HS_Card_Library_Render::WILD_BANNER : HS_Card_Library_Render::BANNER ), $facts );
		$html   = HS_Card_Library_Render::modes( $format );
		if ( 0 === $total ) {
			$html .= '<p class="hscl-empty">Библиотека карт обновляется. Загляните через несколько минут.</p>';
			return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Ещё по колодам', HS_Card_Library_Render::constructed_related() ) );
		}
		$list  = self::found( $format, $selection );
		$page  = HS_Card_Library_Filters::paginate( $list, (int) $selection['page'] );
		$html .= self::constructed_form( $path, $format, $selection, $all, null !== $stats );
		$found = self::summary( count( $list ), $path, $selection, null !== $stats );
		if ( array() === $list ) {
			$found .= '<p class="hscl-empty">Таких карт нет. <a href="' . esc_url( home_url( $path ) ) . '">Сбросить фильтры</a></p>';
		} elseif ( 'table' === $selection['view'] ) {
			$found .= self::table( $page['items'], $format, null !== $stats );
		} else {
			$found .= self::grid( $page['items'], $selection['sort'] );
		}
		$html .= HS_Card_Library_Render::results( $found . HS_Card_Library_Render::pages( $path, $selection, $page['page'], $page['pages'] ) );
		return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Ещё по колодам', HS_Card_Library_Render::constructed_related() ) );
	}

	/**
	 * Select options from a label table: «all» first, then slug => the label at an index.
	 *
	 * @param array<string, array<int, string>> $table Label table.
	 * @param int                               $index Label index.
	 * @param string                            $all   Label of the empty value.
	 * @return array<string, string>
	 */
	private static function labels( array $table, int $index, string $all ): array {
		return array( '' => $all ) + array_map( static fn( array $info ): string => (string) $info[ $index ], $table );
	}

	/**
	 * Filter form of a constructed list.
	 *
	 * @param string                     $path      Clean path.
	 * @param string                     $format    Public format.
	 * @param array<string, mixed>       $selection Selection.
	 * @param list<array<string, mixed>> $all       Every card of the format.
	 * @param bool                       $has_stats Whether statistics exist.
	 */
	private static function constructed_form( string $path, string $format, array $selection, array $all, bool $has_stats ): string {
		$classes            = self::labels( HS_Card_Library_Data::CLASSES, 1, 'Все классы' );
		$classes['neutral'] = 'Нейтральные';
		$rarities           = self::labels( HS_Card_Library_Data::RARITIES, 1, 'Любая' );
		$types              = self::labels( HS_Card_Library_Data::TYPES, 2, 'Любой' );
		$present            = array_count_values( array_column( $all, 'set' ) );
		$sets               = array( '' => 'Все наборы' );
		foreach ( HS_Card_Library_Data::SETS as $code => $info ) {
			if ( isset( $present[ $code ] ) ) {
				$sets[ strtolower( $code ) ] = $info[0];
			}
		}
		$sorts = array();
		foreach ( HS_Card_Library_Filters::SORTS as $key => $info ) {
			if ( $has_stats || ! $info[1] ) {
				$sorts[ $key ] = $info[0];
			}
		}
		$ranks = array();
		foreach ( HS_Card_Library_Data::RANKS as $key => $info ) {
			if ( null !== HS_Card_Library_Snapshot::stats_info( $format, $key ) ) {
				$ranks[ $key ] = $info[0];
			}
		}
		$costs = array( '' => 'Все' );
		foreach ( HS_Card_Library_Filters::COSTS as $cost ) {
			$costs[ $cost ] = '7' === $cost ? '7+' : $cost;
		}
		$html  = '<form class="hscl-filters" method="get" action="' . esc_url( home_url( $path ) ) . '" role="search" aria-label="Фильтры карт">';
		$html .= '<div class="hscl-filters__row">' . HS_Card_Library_Render::search_field( (string) $selection['q'], 'Название или текст карты' )
			. HS_Card_Library_Render::select( 'class', 'Класс', $classes, (string) $selection['class'] )
			. HS_Card_Library_Render::select( 'type', 'Тип', $types, (string) $selection['type'] )
			. HS_Card_Library_Render::select( 'rarity', 'Редкость', $rarities, (string) $selection['rarity'] )
			. HS_Card_Library_Render::select( 'set', 'Набор', $sets, (string) $selection['set'] )
			. HS_Card_Library_Render::select( 'sort', 'Сортировка', $sorts, (string) $selection['sort'], 'popular' )
			. ( count( $ranks ) > 1 ? HS_Card_Library_Render::select( 'rank', 'Статистика', $ranks, (string) $selection['rank'], HS_Card_Library_Data::DEFAULT_RANK ) : '' )
			. HS_Card_Library_Render::hidden(
				array(
					'cost' => (string) $selection['cost'],
					'view' => 'table' === $selection['view'] ? 'table' : '',
				)
			)
			. '<button type="submit" class="hscl-button">Показать</button></div>';
		$html .= '</form>';
		return $html . HS_Card_Library_Render::links( 'Мана', $path, $selection, 'cost', $costs );
	}

	/**
	 * Count of found cards and the view switch.
	 *
	 * @param int                  $found     Found cards.
	 * @param string               $path      Clean path.
	 * @param array<string, mixed> $selection Selection.
	 * @param bool                 $has_stats Whether statistics exist.
	 */
	private static function summary( int $found, string $path, array $selection, bool $has_stats ): string {
		$html  = '<div class="hscl-summary">';
		$reset = array() !== array_diff_key( HS_Card_Library_Filters::active( $selection ), array_flip( array( 'page', 'sort', 'view', 'rank' ) ) );
		// The banner already counts the whole list; the line appears only for a filtered one.
		if ( $reset ) {
			$html .= '<p role="status">Найдено ' . esc_html( HS_Card_Library_Render::count( $found ) ) . ' ' . HS_Card_Library_Render::plural( $found, 'карта', 'карты', 'карт' )
				. ' · <a href="' . esc_url(
					HS_Card_Library_Filters::url(
						$path,
						$selection,
						array(
							'q'      => '',
							'class'  => '',
							'cost'   => '',
							'rarity' => '',
							'type'   => '',
							'set'    => '',
						)
					)
				) . '">сбросить фильтры</a></p>';
		}
		if ( $has_stats ) {
			$html .= '<ul class="hscl-view" aria-label="Вид списка">';
			foreach ( array(
				'grid'  => 'Карты',
				'table' => 'Таблица',
			) as $view => $label ) {
				$html .= '<li><a href="' . esc_url(
					HS_Card_Library_Filters::url(
						$path,
						$selection,
						array(
							'view' => $view,
							'page' => $selection['page'],
						)
					)
				) . '"' . ( $view === $selection['view'] ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
			}
			$html .= '</ul>';
		}
		return '<div class="hscl-summary">' === $html ? '' : $html . '</div>';
	}

	/**
	 * Card images with their main statistics.
	 *
	 * @param list<array<string, mixed>> $cards Cards of the page.
	 * @param string                     $sort  Sort order (decides the highlighted number).
	 */
	public static function grid( array $cards, string $sort ): string {
		$html = '<ul class="hscl-grid">';
		foreach ( $cards as $index => $card ) {
			$url   = home_url( HS_Card_Library_Page::card_path( $card ) );
			$stats = $card['stats'] ?? null;
			$meta  = '';
			if ( is_array( $stats ) ) {
				$meta = '<span>В колодах <b>' . esc_html( HS_Card_Library_Render::percent( $stats['pop'] ) ) . '</b></span>'
					. ( null !== $stats['deck'] ? '<span>Винрейт <b>' . esc_html( HS_Card_Library_Render::percent( $stats['deck'] ) ) . '</b></span>' : '' )
					. ( 'played' === $sort ? '<span>Сыграна <b>' . esc_html( HS_Card_Library_Render::count( (int) $stats['played'] ) ) . '</b></span>' : '' );
			}
			$html .= '<li class="hscl-card"><a class="hscl-card__link" href="' . esc_url( $url ) . '">'
				. HS_Card_Library_Render::image( (string) $card['img'], (string) $card['name'], 202, 279, $index < HS_Card_Library_Render::EAGER )
				. '<span class="hscl-card__name">' . esc_html( $card['name'] ) . '</span></a>'
				. ( '' === $meta ? '' : '<span class="hscl-card__stats">' . $meta . '</span>' ) . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Dense statistics table.
	 *
	 * @param list<array<string, mixed>> $cards     Cards of the page.
	 * @param string                     $format    Public format.
	 * @param bool                       $has_stats Whether statistics exist.
	 */
	private static function table( array $cards, string $format, bool $has_stats ): string {
		$html = '<div class="hscl-table-wrap" tabindex="0" role="region" aria-label="Таблица карт"><table class="hscl-table"><caption>Карты формата «' . esc_html( HS_Card_Library_Data::FORMATS[ $format ][0] ) . '»</caption><thead><tr>'
			. '<th scope="col">Карта</th><th scope="col">Мана</th><th scope="col">Класс</th>';
		if ( $has_stats ) {
			$html .= '<th scope="col">В колодах</th><th scope="col">Копий</th><th scope="col">Винрейт колод</th><th scope="col">Сыграна</th><th scope="col">Винрейт розыгрыша</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $cards as $card ) {
			$stats = $card['stats'] ?? null;
			$html .= '<tr><th scope="row"><a href="' . esc_url( home_url( HS_Card_Library_Page::card_path( $card ) ) ) . '"><img src="' . esc_url( 'https://art.hearthstonejson.com/v1/tiles/' . rawurlencode( (string) $card['id'] ) . '.webp' ) . '" width="128" height="30" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer"><span>' . esc_html( $card['name'] ) . '</span></a></th>'
				. '<td>' . esc_html( null === $card['cost'] ? '—' : (string) $card['cost'] ) . '</td>'
				. '<td>' . esc_html( self::class_name( (string) $card['class'] ) ) . '</td>';
			if ( $has_stats ) {
				$html .= '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::percent( $stats['pop'] ) : '—' ) . '</td>'
					. '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::decimal( $stats['copies'], 1 ) : '—' ) . '</td>'
					. '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::percent( $stats['deck'] ) : '—' ) . '</td>'
					. '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::count( (int) $stats['played'] ) : '—' ) . '</td>'
					. '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::percent( $stats['play'] ) : '—' ) . '</td>';
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * Russian class name.
	 *
	 * @param string $hero_class Provider class.
	 */
	public static function class_name( string $hero_class ): string {
		return HS_Card_Library_Data::CLASSES[ HS_Card_Library_Data::class_slug( $hero_class ) ][1];
	}
}
