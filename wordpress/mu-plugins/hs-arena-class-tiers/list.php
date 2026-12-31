<?php
/**
 * Arena class tier list: the list of classes, one row per class.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure HTML builders; every value is escaped where it is printed. A row is a native <details>: the closed
 * row has every figure, the open one the win rate chart and the pages of the class. tiers.js only changes
 * the order of the rows, so the list is complete without it.
 */
final class HS_Arena_Class_Tiers_List {

	/** Class hero art of the category pages, 480×240. */
	private const CLASS_ART = 'hs-manacost-category-archive/art/card-';

	/** The longest period of the change and the charts, in days. */
	private const PERIOD = 30;

	/** Days that may be called a month in the column title. */
	private const MONTH = 27;

	/** Figures the list can be ordered by. The change over the period joins them when there is one. */
	private const ORDERS = array(
		'winrate' => 'Победы',
		'seven'   => '7+ побед',
		'pick'    => 'Выбор',
	);

	/** Win rate range of each tier, printed under its letter. */
	private const RANGES = array(
		'S' => 'от 52%',
		'A' => '50–52%',
		'B' => '48–50%',
		'C' => '45–48%',
		'D' => 'до 45%',
	);

	/**
	 * Classes grouped by tier, best tier first.
	 *
	 * @param array<string, list<float>>                         $classes Classes, best first.
	 * @param array<string, array<string, list<float>>>          $history Days, oldest first.
	 * @param list<array{version: string, at: int, url: string}> $patches Patches, newest first.
	 */
	public static function html( array $classes, array $history, array $patches ): string {
		$daily   = $history;
		$history = self::period( $history );
		$change  = self::change_title( $history );
		$axis    = HS_Arena_Class_Tiers_Charts::axis( $classes );
		$charts  = HS_Arena_Class_Tiers_Charts::trends( $history, $patches );
		$tiers   = array_fill_keys( array_keys( HS_Arena_Class_Tiers_Data::TIERS ), '' );
		foreach ( $classes as $key => $row ) {
			$figures = array(
				'winrate' => $row[0],
				'seven'   => $row[2],
				'pick'    => $row[1],
				'drafts'  => $row[3],
				'month'   => self::change( $history, $key, $row[0] ),
				'day'     => HS_Arena_Class_Tiers_Render::delta( $daily, $key, 0 ),
			);

			$tiers[ HS_Arena_Class_Tiers_Data::tier( $row[0] ) ] .= self::row( $key, $figures, $change, $axis, HS_Arena_Class_Tiers_Charts::spark( $history, $key ), $charts[ $key ] ?? '' );
		}
		$items = '';
		foreach ( array_filter( $tiers ) as $tier => $rows ) {
			$items .= '<li class="hs-act-tier hs-act-tier--' . esc_attr( strtolower( $tier ) ) . '">'
				. '<div class="hs-act-tier__label">' . self::tier_letter( $tier ) . '<span class="screen-reader-text">Тир ' . esc_html( $tier ) . ', </span><span class="hs-act-tier__range">' . esc_html( self::RANGES[ $tier ] ) . '</span></div>'
				. '<div class="hs-act-tier__rows">' . $rows . '</div></li>';
		}
		return '<section class="hs-act-section" id="hs-act-tiers" aria-labelledby="hs-act-tiers-title">'
			. '<h2 class="screen-reader-text" id="hs-act-tiers-title">Тир-лист классов</h2>'
			. self::orders( $change ) . HS_Arena_Class_Tiers_Charts::lines( $history )
			. '<ol class="hs-act-list">' . $items . '</ol></section>';
	}

	/**
	 * The stored days the change and the charts cover.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 * @return array<string, array<string, list<float>>>
	 */
	private static function period( array $history ): array {
		$last = array_key_last( $history );
		if ( null === $last ) {
			return array();
		}
		$from = gmdate( 'Y-m-d', (int) strtotime( $last . ' 00:00:00 UTC' ) - self::PERIOD * DAY_IN_SECONDS );
		return array_filter( $history, static fn( string $day ): bool => $day >= $from, ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Title of the change column; empty while there is one day and nothing to compare.
	 *
	 * @param array<string, array<string, list<float>>> $history Days of the period.
	 */
	private static function change_title( array $history ): string {
		if ( count( $history ) < 2 ) {
			return '';
		}
		$first = (string) array_key_first( $history );
		$days  = ( (int) strtotime( array_key_last( $history ) . ' 00:00:00 UTC' ) - (int) strtotime( $first . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS;
		return $days >= self::MONTH ? 'За месяц' : 'С ' . HS_Arena_Class_Tiers_Format::long_day( $first );
	}

	/**
	 * Change of the win rate since the first day of the period that has the class.
	 *
	 * @param array<string, array<string, list<float>>> $history Days of the period, oldest first.
	 * @param string                                    $key     Class.
	 * @param float                                     $winrate Win rate now.
	 */
	private static function change( array $history, string $key, float $winrate ): ?float {
		array_pop( $history );
		foreach ( $history as $rows ) {
			if ( isset( $rows[ $key ] ) ) {
				return round( $winrate - $rows[ $key ][0], 2 );
			}
		}
		return null;
	}

	/**
	 * Column titles that order the list, and the same choice for a phone, where a row has room for one
	 * figure. The buttons are inert until the script runs.
	 *
	 * @param string $change Title of the change column or an empty string.
	 */
	private static function orders( string $change ): string {
		$orders  = self::ORDERS + ( '' === $change ? array() : array( 'month' => $change ) );
		$buttons = array();
		foreach ( $orders as $key => $title ) {
			$buttons[ $key ] = '<button type="button" data-sort="' . esc_attr( $key ) . '" aria-pressed="' . ( 'winrate' === $key ? 'true' : 'false' ) . '"'
				. ( 'month' === $key ? ' title="Изменение процента побед, в процентных пунктах"' : '' ) . ' disabled>' . esc_html( $title ) . '</button>';
		}
		$month = $buttons['month'] ?? '';
		return '<div class="hs-act-switch" role="group" aria-label="Показатель и порядок классов">' . implode( '', $buttons ) . '</div>'
			. '<div class="hs-act-head" role="group" aria-label="Порядок классов"><span>Класс</span>' . $buttons['winrate'] . $buttons['seven'] . $buttons['pick']
			. '<span class="hs-act-runs">Забегов</span>' . $month . '</div>';
	}

	/**
	 * One class: the row and what opens under it.
	 *
	 * @param string                    $key     Class.
	 * @param array<string, float|null> $figures Figures; the changes are null when there is nothing to compare.
	 * @param string                    $change  Title of the change column or an empty string.
	 * @param array{0: float, 1: float} $axis    Shared scale of the win rate bars.
	 * @param string                    $spark   Win rate line.
	 * @param string                    $chart   Win rate chart.
	 */
	private static function row( string $key, array $figures, string $change, array $axis, string $spark, string $chart ): string {
		$cells = array(
			'winrate' => array( self::ORDERS['winrate'], '<b>' . esc_html( HS_Arena_Class_Tiers_Format::percent( (float) $figures['winrate'] ) ) . '</b>' . HS_Arena_Class_Tiers_Charts::track( (float) $figures['winrate'], $axis ) ),
			'seven'   => array( self::ORDERS['seven'], '<b>' . esc_html( HS_Arena_Class_Tiers_Format::percent( (float) $figures['seven'] ) ) . '</b>' ),
			'pick'    => array( self::ORDERS['pick'], '<b>' . esc_html( HS_Arena_Class_Tiers_Format::percent( (float) $figures['pick'], 0 ) ) . '</b>' ),
			'runs'    => array( 'Забегов', self::drafts( (float) $figures['drafts'] ) ),
		);
		if ( '' !== $change ) {
			$cells['month'] = array( $change, $spark . '<b>' . self::signed( $figures['month'] ) . '</b>' );
		}
		$row  = '';
		$data = '';
		foreach ( $cells as $metric => $cell ) {
			$row .= ' <span class="hs-act-cell hs-act-' . esc_attr( $metric ) . '"><span class="screen-reader-text">' . esc_html( $cell[0] ) . ' </span>' . $cell[1] . '</span>';
			// The figures the script orders by; the runs have no order of their own.
			if ( 'runs' !== $metric ) {
				$data .= ' data-' . esc_attr( $metric ) . '="' . esc_attr( (string) $figures[ $metric ] ) . '"';
			}
		}
		return '<details class="hs-act-class" data-class="' . esc_attr( $key ) . '"' . $data . '><summary><span class="hs-act-row">'
			. '<span class="hs-act-strip">' . self::class_art( $key ) . '<span>' . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</span></span>' . $row
			. ' <svg class="hs-act-chevron" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M16.59 8.59 12 13.17 7.41 8.59 6 10l6 6 6-6z"/></svg></span></summary>'
			. '<div class="hs-act-more">' . self::figures( $figures, $change ) . $chart . self::pages( $key ) . '</div></details>';
	}

	/**
	 * Figures of the open row, for the screens where the row itself shows only some of them.
	 *
	 * @param array<string, float|null> $figures Figures.
	 * @param string                    $change  Title of the change column or an empty string.
	 */
	private static function figures( array $figures, string $change ): string {
		$list = array(
			self::ORDERS['winrate'] => esc_html( HS_Arena_Class_Tiers_Format::percent( (float) $figures['winrate'] ) ),
			self::ORDERS['seven']   => esc_html( HS_Arena_Class_Tiers_Format::percent( (float) $figures['seven'] ) ),
			self::ORDERS['pick']    => esc_html( HS_Arena_Class_Tiers_Format::percent( (float) $figures['pick'] ) ),
			'Забегов'               => self::drafts( (float) $figures['drafts'] ),
			'За сутки'              => self::signed( $figures['day'] ),
		);

		$list[ '' === $change ? 'За месяц' : $change ] = self::signed( $figures['month'] );

		$html = '';
		foreach ( $list as $title => $value ) {
			$html .= '<div><dt>' . esc_html( $title ) . '</dt><dd>' . $value . '</dd></div>';
		}
		return '<dl class="hs-act-figs">' . $html . '</dl>';
	}

	/**
	 * Number of runs, marked when there are too few of them to trust the figures.
	 *
	 * @param float $drafts Runs.
	 */
	private static function drafts( float $drafts ): string {
		$few = $drafts < HS_Arena_Class_Tiers_Data::FEW_DRAFTS ? ' <span class="hs-act-few" title="Меньше ' . esc_attr( (string) HS_Arena_Class_Tiers_Data::FEW_DRAFTS ) . ' забегов за сутки: цифры могут сильно меняться">мало<span class="screen-reader-text"> забегов</span></span>' : '';
		return esc_html( HS_Arena_Class_Tiers_Format::number( $drafts ) ) . $few;
	}

	/**
	 * A change of the win rate in percentage points, coloured by its direction.
	 *
	 * @param float|null $change Change or null.
	 */
	private static function signed( ?float $change ): string {
		if ( null === $change ) {
			return '—';
		}
		$shown = round( $change, 1 );
		$state = $shown > 0 ? 'is-up' : ( $shown < 0 ? 'is-down' : 'is-flat' );
		return '<span class="hs-act-change ' . $state . '">' . esc_html( HS_Arena_Class_Tiers_Format::signed( $change ) ) . '</span>';
	}

	/**
	 * Where a reader goes after choosing the class: its cards, winning decks and legendary groups.
	 *
	 * @param string $key Class.
	 */
	private static function pages( string $key ): string {
		$slug  = HS_Arena_Class_Tiers_Data::slug( $key );
		$pages = array();
		if ( class_exists( HS_Arena_Card_Tiers_Page::class ) && ! HS_Arena_Card_Tiers_Page::disabled() ) {
			$pages['Какие карты брать'] = HS_Arena_Card_Tiers_Page::url( $slug );
		}
		$pages['Колоды на 12 побед'] = home_url( '/arena-decks/?arena_class=' . $key );
		if ( class_exists( HS_Arena_Legendaries_Page::class ) && ! HS_Arena_Legendaries_Page::disabled() ) {
			$pages['Легендарные группы'] = HS_Arena_Legendaries_Page::url() . '#class=' . $slug;
		}
		$links = '';
		foreach ( $pages as $label => $url ) {
			$links .= '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		return '<div class="hs-act-go">' . $links . '</div>';
	}

	/**
	 * Tier emblem, the letters of the site's Battlegrounds tier lists.
	 *
	 * @param string $tier Tier letter.
	 */
	private static function tier_letter( string $tier ): string {
		return '<img class="hs-act-letter" src="' . esc_url( plugin_dir_url( __FILE__ ) . 'tiers/tier-' . strtolower( $tier ) . '.webp' ) . '" alt="" width="80" height="80" decoding="async" data-no-lazy="1">';
	}

	/**
	 * Hero art of a class.
	 *
	 * @param string $key Class.
	 */
	private static function class_art( string $key ): string {
		$file = dirname( __DIR__ ) . '/' . self::CLASS_ART . $key . '.webp';
		return is_file( $file )
			? '<img src="' . esc_url( plugin_dir_url( $file ) . basename( $file ) ) . '" alt="" width="480" height="240" decoding="async" fetchpriority="low" data-no-lazy="1">'
			: '';
	}
}
