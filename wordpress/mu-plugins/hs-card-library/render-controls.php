<?php
/**
 * Card library: shared list controls.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Links retain the validated selection, including the view and order. */
final class HS_Card_Library_Controls {

	/**
	 * Direct visits use the same class or Battlegrounds pool. A list visit replaces the
	 * destinations with its exact filtered order in the browser, keeping card URLs clean.
	 *
	 * @param array<string, mixed> $card Current card.
	 * @param bool                 $bg   Battlegrounds card.
	 */
	public static function neighbours( array $card, bool $bg = false ): string {
		$cards      = $bg
			? array_filter( HS_Card_Library_Snapshot::bg_cards( $card['kind'] ), static fn( array $row ): bool => $row['pool'] === $card['pool'] )
			: HS_Card_Library_Snapshot::class_cards( $card['class'], $card['std'] );
		$cards      = array_values( $cards );
		$index      = array_search( $card['dbf'], array_column( $cards, 'dbf' ), true );
		$directions = array(
			-1 => 'Предыдущая',
			1  => 'Следующая',
		);
		$html       = '<nav class="hscl-neighbours" aria-label="Соседние карты">';
		foreach ( $directions as $step => $label ) {
			$other = false === $index ? null : ( $cards[ $index + $step ] ?? null );
			$path  = $other ? ( $bg ? HS_Card_Library_Page::bg_card_path( $other ) : HS_Card_Library_Page::card_path( $other ) ) : '';
			$html .= '<a rel="' . ( $step < 0 ? 'prev' : 'next' ) . '"' . ( $path ? ' href="' . esc_url( home_url( $path ) ) . '"' : ' hidden' ) . '>' . esc_html( $label ) . '</a>';
		}
		return $html . '</nav>';
	}

	/** The grid preference is local to the browser and never submitted with the search. */
	public static function density(): string {
		return '<label class="hscl-density">Карт в ряду <input type="range" min="3" max="6" step="1" value="6" aria-label="Карт в ряду"><span aria-hidden="true">6</span></label>';
	}

	/**
	 * Search and view stay visible when the mobile filters are collapsed.
	 *
	 * @param array<string, mixed> $selection Validated filters.
	 */
	public static function filter_toggle( array $selection ): string {
		$active = HS_Card_Library_Filters::active( $selection );
		unset( $active['page'], $active['view'], $active['q'] );
		$count = $active ? ' (' . count( $active ) . ')' : '';
		return '<button type="button" class="hscl-filter-toggle" aria-expanded="false">Фильтры' . $count . '</button>';
	}

	/**
	 * Active choices and the result count, once per list.
	 *
	 * @param int                  $count     Number of matches.
	 * @param string               $path      List path.
	 * @param array<string, mixed> $selection Validated filters.
	 */
	public static function summary( int $count, string $path, array $selection ): string {
		$active = HS_Card_Library_Filters::active( $selection );
		unset( $active['page'], $active['view'] );
		if ( array() === $active ) {
			return '';
		}
		$html = '<p role="status">Найдено ' . esc_html( HS_Card_Library_Render::count( $count ) ) . ' ' . HS_Card_Library_Render::plural( $count, 'карта', 'карты', 'карт' ) . '</p>';
		foreach ( $active as $key => $value ) {
			$label = 'reverse' === $key ? 'Обратный порядок' : self::label( $key, (string) $value );
			$url   = HS_Card_Library_Filters::url( $path, $selection, array( $key => '' ) );
			$html .= '<a class="hscl-clear" rel="nofollow" href="' . esc_url( $url ) . '" aria-label="Убрать: ' . esc_attr( $label ) . '">' . esc_html( $label ) . ' <span aria-hidden="true">×</span></a>';
		}
		$reset = HS_Card_Library_Filters::url( $path, array_intersect_key( $selection, array( 'view' => true ) ) );
		return $html . '<a class="hscl-reset" href="' . esc_url( $reset ) . '">сбросить всё</a>';
	}

	/**
	 * Short names for the validated choices.
	 *
	 * @param string $key   Filter key.
	 * @param string $value Active value.
	 */
	private static function label( string $key, string $value ): string {
		$data   = HS_Card_Library_Data::class;
		$groups = array(
			'lesser'  => 'Малые',
			'greater' => 'Большие',
		);
		return match ( $key ) {
			'class'  => $data::CLASSES[ $value ][1],
			'cost'   => 'Мана ' . str_replace( '7', '7+', $value ),
			'rarity' => $data::RARITIES[ $value ][1],
			'type'   => $data::TYPES[ $value ][2],
			'set'    => $data::SETS[ strtoupper( $value ) ][0],
			'tribe'  => $data::TRIBES[ $value ][0],
			'chronum' => 'Хрономы: ' . $value,
			'tier'   => 'Уровень ' . $value,
			'pool'   => 'Архив',
			'group'  => $groups[ $value ],
			'period' => HS_Card_Library_Filters::PERIODS[ $value ],
			'rank'   => $data::RANKS[ $value ][0],
			'sort'   => ( HS_Card_Library_Filters::SORTS + HS_Card_Library_Filters::BG_SORTS )[ $value ][0],
			default  => '«' . $value . '»',
		};
	}

	/**
	 * Tribe buttons use the same local game assets as the timewarp list.
	 *
	 * @param string               $path      List path.
	 * @param array<string, mixed> $selection Validated filters.
	 */
	public static function tribes( string $path, array $selection ): string {
		$tribes = array( '' => array( 'Все', '' ) );
		foreach ( HS_Card_Library_Data::TRIBES as $slug => $labels ) {
			$image           = 'none' === $slug ? '' : content_url( 'mu-plugins/hs-bg-timewarp/assets/tribe-' . $slug . '.webp' );
			$tribes[ $slug ] = array( $labels[0], $image );
		}
		return HS_Card_Library_Render::icon_links( 'Тип существа', $path, $selection, 'tribe', $tribes );
	}
}
