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
			$stats               = HS_Card_Library_Snapshot::stats( $format, (string) $selection['rank'], $selection['period'] );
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
		$path = 'wild' === $format ? HS_Card_Library_Page::WILD_PATH : HS_Card_Library_Page::PATH;
		// The snapshot is already partitioned by format. Only the displayed list needs sorting.
		$all   = HS_Card_Library_Snapshot::cards( $format );
		$stats = HS_Card_Library_Snapshot::stats( $format, $selection['rank'], $selection['period'] );
		$total = count( $all );
		$facts = array( HS_Card_Library_Data::FORMATS[ $format ][0] );
		if ( $total > 0 ) {
			$facts[] = HS_Card_Library_Render::count( $total ) . ' ' . HS_Card_Library_Render::plural( $total, 'карта', 'карты', 'карт' );
		}
		if ( null !== $stats ) {
			$facts[] = 'статистика: ' . mb_strtolower( HS_Card_Library_Data::RANKS[ $selection['rank'] ][0] ) . ', ' . mb_strtolower( HS_Card_Library_Filters::PERIODS[ $selection['period'] ] );
			$facts[] = 'обновлено ' . HS_Card_Library_Render::date( (int) $stats['fetched'] );
		}
		$title  = 'wild' === $format ? 'Карты Вольного формата' : 'Библиотека карт Hearthstone';
		$header = HS_Card_Library_Render::banner( $title, HS_Card_Library_Meta::trail(), HS_Card_Library_Render::band( 'wild' === $format ? HS_Card_Library_Render::WILD_BANNER : HS_Card_Library_Render::BANNER ), $facts );
		$html   = HS_Card_Library_Render::modes( $format );
		if ( 0 === $total ) {
			$html .= '<p class="hscl-empty">Библиотека карт обновляется. Загляните через несколько минут.</p>';
			return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Другие разделы', HS_Card_Library_Render::constructed_related() ) );
		}
		$list  = self::found( $format, $selection );
		$page  = HS_Card_Library_Filters::paginate( $list, (int) $selection['page'] );
		$html .= self::constructed_form( $path, $format, $selection, $all, null !== $stats );
		$found = self::summary( count( $list ), $path, $selection, null !== $stats );
		if ( array() === $list ) {
			$found .= '<p class="hscl-empty">Таких карт нет. <a href="' . esc_url( home_url( $path ) ) . '">Сбросить фильтры</a></p>';
		} elseif ( 'table' === $selection['view'] ) {
			$found .= self::table( $page['items'], $format, null !== $stats, $path, $selection );
		} else {
			$found .= self::grid( $page['items'], $selection['sort'] );
		}
		$html .= HS_Card_Library_Render::results( $found . HS_Card_Library_Render::pages( $path, $selection, $page['page'], $page['pages'] ) );
		return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Другие разделы', HS_Card_Library_Render::constructed_related() ) );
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
	 * @param string                           $path      Clean path.
	 * @param string                           $format    Public format.
	 * @param array<string, mixed>             $selection Selection.
	 * @param array<int, array<string, mixed>> $all       Every card of the format.
	 * @param bool                             $has_stats Whether statistics exist.
	 */
	private static function constructed_form( string $path, string $format, array $selection, array $all, bool $has_stats ): string {
		$types = self::labels( HS_Card_Library_Data::TYPES, 2, 'Любой' );
		$sorts = array();
		foreach ( HS_Card_Library_Filters::SORTS as $key => $info ) {
			if ( $has_stats || ! $info[1] ) {
				$sorts[ $key ] = $info[0];
			}
		}
		$ranks = array();
		foreach ( HS_Card_Library_Data::RANKS as $key => $info ) {
			$ranks[ $key ] = $info[0];
		}
		$html  = '<form class="hscl-filters hscl-constructed" method="get" action="' . esc_url( home_url( $path ) ) . '" role="search" aria-label="Фильтры карт">';
		$html .= '<div class="hscl-filters__row">' . HS_Card_Library_Render::search_field( (string) $selection['q'], 'Название или текст карты' )
			. HS_Card_Library_Controls::filter_toggle( $selection )
			. HS_Card_Library_Render::select( 'type', 'Тип', $types, (string) $selection['type'] )
			. HS_Card_Library_Render::select( 'sort', 'Сортировка', $sorts, (string) $selection['sort'], 'popular' )
			. HS_Card_Library_Render::select( 'rank', 'Статистика', $ranks, (string) $selection['rank'], HS_Card_Library_Data::DEFAULT_RANK )
			. HS_Card_Library_Render::select( 'period', 'Период', HS_Card_Library_Filters::PERIODS, (string) $selection['period'], (string) $selection['window'] )
			. HS_Card_Library_Render::hidden(
				array(
					'class'   => (string) $selection['class'],
					'cost'    => (string) $selection['cost'],
					'rarity'  => (string) $selection['rarity'],
					'set'     => (string) $selection['set'],
					'reverse' => (string) $selection['reverse'],
					'view'    => 'table' === $selection['view'] ? 'table' : '',
				)
			)
			. '<button type="submit" class="hscl-button">Показать</button></div>';
		$html .= '</form>';
		return $html . self::picture_filters( $path, $selection, $all );
	}

	/**
	 * Picture filters of a constructed list: class crests, mana crystals, rarity gems, set logos.
	 *
	 * @param string                           $path      Clean path.
	 * @param array<string, mixed>             $selection Selection.
	 * @param array<int, array<string, mixed>> $all       Every card of the format (the sets it has).
	 */
	private static function picture_filters( string $path, array $selection, array $all ): string {
		$icons   = plugin_dir_url( __FILE__ ) . 'icons/';
		$classes = array( '' => array( 'Все', '' ) );
		foreach ( HS_Card_Library_Data::CLASSES as $slug => $info ) {
			$classes[ $slug ] = array( 'neutral' === $slug ? 'Нейтральные' : $info[1], self::crest_url( $slug ) );
		}
		$costs = array( '' => array( 'Все', '' ) );
		foreach ( HS_Card_Library_Filters::COSTS as $cost ) {
			$costs[ $cost ] = array( 'Мана ' . ( '7' === $cost ? '7 и больше' : $cost ), $icons . 'mana.webp', '7' === $cost ? '7+' : $cost );
		}
		$rarities = array( '' => array( 'Все', '' ) );
		foreach ( HS_Card_Library_Data::RARITIES as $slug => $info ) {
			$rarities[ $slug ] = array( $info[1], 'free' === $slug ? '' : $icons . 'rarity-' . $slug . '.webp', $info[1] );
		}
		$present = array_count_values( array_column( $all, 'set' ) );
		$sets    = array( '' => array( 'Все наборы', '' ) );
		foreach ( HS_Card_Library_Data::SETS as $code => $info ) {
			if ( isset( $present[ $code ] ) ) {
				$logo                        = 'icons/sets/' . strtolower( $code ) . '.webp';
				$sets[ strtolower( $code ) ] = array( $info[0], is_file( __DIR__ . '/' . $logo ) ? plugin_dir_url( __FILE__ ) . $logo : '' );
			}
		}
		return HS_Card_Library_Render::icon_links( 'Класс', $path, $selection, 'class', $classes )
			. HS_Card_Library_Render::icon_links( 'Мана', $path, $selection, 'cost', $costs )
			. '<div class="hscl-links hscl-filters__pair">' . HS_Card_Library_Render::icon_links( 'Редкость', $path, $selection, 'rarity', $rarities )
			. HS_Card_Library_Render::set_picker( $path, $selection, $sets ) . '</div>';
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
		$html = '<div class="hscl-summary">' . HS_Card_Library_Controls::summary( $found, $path, $selection );
		if ( 'grid' === $selection['view'] ) {
			$html .= HS_Card_Library_Controls::density();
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
			// The picture opens full size in the site lightbox; the name leads to the card page.
			$pair  = HS_Card_Library_Art::card( $card );
			$html .= '<li class="hscl-card" data-rarity="' . esc_attr( $card['rarity'] ?? '' ) . '" data-type="' . esc_attr( $card['type'] ?? '' ) . '"><a class="hscl-card__zoom"' . HS_Card_Library_Render::zoom_backups( (string) $card['id'], $pair[1] ) . ' href="' . esc_url( HS_Card_Library_Art::full( $card ) ) . '" rel="nofollow" data-hs-lightbox data-caption="' . esc_attr( $card['name'] ) . '">'
				. HS_Card_Library_Render::image( (string) $card['img'], (string) $card['name'], 256, 388, $index < HS_Card_Library_Render::EAGER, '', $pair, 0 === $index )
				. '</a><a class="hscl-card__link" href="' . esc_url( $url ) . '"><span class="hscl-card__name">' . esc_html( $card['name'] ) . '</span>'
				. ( '' === $meta ? '' : '<span class="hscl-card__stats">' . $meta . '</span>' ) . '</a></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Sort the entire filtered list before pagination, including with JS off.
	 *
	 * @param list<array<string, mixed>> $cards     Cards on the page.
	 * @param string                     $format    Format slug.
	 * @param bool                       $has_stats Whether statistics exist.
	 * @param string                     $path      Format URL path.
	 * @param array<string, mixed>       $selection Current filters.
	 */
	private static function table( array $cards, string $format, bool $has_stats, string $path, array $selection ): string {
		$columns = array( 'name' => array( 'Карта', 'Название карты по алфавиту.' ) );
		if ( $has_stats ) {
			$columns += array(
				'popular' => array( 'В колодах', 'Доля колод с этой картой.' ),
				'copies'  => array( 'Копий', 'Среднее число копий в колодах с этой картой.' ),
				'winrate' => array( 'Винрейт колод', 'Доля побед колод с этой картой.' ),
				'played'  => array( 'Сыграна', 'Сколько раз карту разыграли.' ),
				'play'    => array( 'Винрейт розыгрыша', 'Доля побед в партиях, где карту разыграли.' ),
			);
		}
		$html  = '<div class="hscl-table-wrap" tabindex="0" role="region" aria-label="Таблица карт"><table class="hscl-table hscl-table--cards"><caption>Карты формата «' . esc_html( HS_Card_Library_Data::FORMATS[ $format ][0] ) . '»</caption><thead><tr>';
		$html .= self::headings( $columns, $path, $selection );
		$html .= '</tr></thead><tbody>';
		foreach ( $cards as $index => $card ) {
			$stats = $card['stats'] ?? null;
			// The row leads to the card page (the grid and the card page open the picture full size).
			$html .= '<tr' . HS_Card_Library_Render::preview( $card ) . '><th scope="row">' . HS_Card_Tile::html(
				(string) $card['id'],
				(string) $card['name'],
				null === $card['cost'] ? null : (int) $card['cost'],
				(string) ( $card['rarity'] ?? '' ),
				1,
				array(
					'href'     => home_url( HS_Card_Library_Page::card_path( $card ) ),
					'lightbox' => false,
					...self::row_art( $card ),
					'eager'    => $index < HS_Card_Library_Render::EAGER,
				)
			) . '</th>';
			if ( $has_stats ) {
				$html .= '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::percent( $stats['pop'] ) : '—' ) . '</td>'
					. '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::decimal( $stats['copies'], 1 ) : '—' ) . '</td>'
					. self::win_cell( $stats['deck'] ?? null )
					. '<td>' . esc_html( is_array( $stats ) ? HS_Card_Library_Render::count( (int) $stats['played'] ) : '—' ) . '</td>'
					. self::win_cell( $stats['play'] ?? null );
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * Use the portrait visible in the card preview instead of an already trimmed strip.
	 *
	 * @param array<string, mixed> $card Card row.
	 * @return array<string, string>
	 */
	private static function row_art( array $card ): array {
		$strip = HS_Card_Library_Art::tile( (string) $card['id'] )[0];
		if ( 'MINION' === $card['type'] && class_exists( 'HS_Card_Renders' ) ) {
			$portrait = HS_Card_Renders::url( (string) $card['id'] );
			if ( '' !== $portrait ) {
				return array(
					'art'      => $portrait,
					'fallback' => $strip,
				);
			}
		}
		return array( 'art' => $strip );
	}

	/**
	 * Accessible sort controls for the current result set.
	 *
	 * @param array<string, string[]> $columns   Titles and hints.
	 * @param string                  $path      List path.
	 * @param array<string, string>   $selection Selected filters.
	 */
	private static function headings( array $columns, string $path, array $selection ): string {
		$html = '';
		foreach ( $columns as $key => $labels ) {
			$current = $selection['sort'] === $key;
			$reverse = '1' === $selection['reverse'];
			$asc     = ( 'name' === $key ) !== $reverse;
			$url     = HS_Card_Library_Filters::url(
				$path,
				$selection,
				array(
					'sort'    => $key,
					'reverse' => $current && ! $reverse ? '1' : '',
				)
			);
			$html   .= '<th scope="col"' . ( $current ? ' aria-sort="' . ( $asc ? 'ascending' : 'descending' ) . '"' : '' ) . '>'
				. '<a class="hscl-order" rel="nofollow" href="' . esc_url( $url ) . '">' . esc_html( $labels[0] ) . '</a>'
				. '<button type="button" class="hscl-help" popovertarget="hscl-tip-' . esc_attr( $key ) . '" aria-label="Пояснение: ' . esc_attr( $labels[0] ) . '">?</button>'
				. '<span popover id="hscl-tip-' . esc_attr( $key ) . '">' . esc_html( $labels[1] ) . '</span></th>';
		}
		return $html;
	}

	/**
	 * Color the rounded value shown to the reader.
	 *
	 * @param float|null $rate Win percentage.
	 */
	private static function win_cell( ?float $rate ): string {
		if ( null === $rate ) {
			return '<td>—</td>';
		}
		$rate  = round( $rate, 1 );
		$class = $rate > 50 ? 'hscl-up' : ( $rate < 50 ? 'hscl-down' : '' );
		return '<td class="' . esc_attr( $class ) . '">' . esc_html( HS_Card_Library_Render::percent( $rate ) ) . '</td>';
	}

	/**
	 * Class crest of a table row: the site's class pictures, a Murloc for neutral cards; the class
	 * name is the picture's text for screen readers and its tooltip.
	 *
	 * @param string $hero_class Provider class.
	 */
	public static function crest( string $hero_class ): string {
		$slug = HS_Card_Library_Data::class_slug( $hero_class );
		$name = HS_Card_Library_Data::CLASSES[ $slug ][1];
		$url  = self::crest_url( $slug );
		if ( '' === $url ) {
			return esc_html( $name );
		}
		return '<img class="hscl-crest" src="' . esc_url( $url ) . '" width="28" height="28" alt="' . esc_attr( $name ) . '" title="' . esc_attr( $name ) . '" loading="lazy" decoding="async">';
	}

	/**
	 * The site's class picture (a Murloc for neutral cards), or '' when the file is missing.
	 *
	 * @param string $slug Class slug.
	 */
	public static function crest_url( string $slug ): string {
		$file = 'neutral' === $slug ? '/hs-arena-card-tiers/neutral.webp' : '/hs-arena-legendaries/classes/' . $slug . '.webp';
		return is_file( dirname( __DIR__ ) . $file ) ? content_url( 'mu-plugins' . $file ) : '';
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
