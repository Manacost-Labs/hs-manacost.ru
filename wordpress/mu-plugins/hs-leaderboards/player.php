<?php
/**
 * Page of one ladder player: places by day and by season, decks and neighbours in the table.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-archetypes/render-parts.php';
require_once __DIR__ . '/board.php';
require_once __DIR__ . '/chart.php';
require_once __DIR__ . '/decks.php';

/** The page opens at once with the name and the decks; the career comes from the public Ajax reader. */
final class HS_Leaderboards_Player extends HS_Archetypes_Render_Parts {
	/** Seasons listed before «Ещё». */
	private const SEASONS = 10;
	/** Seasons with a daily chart: their names fit beside the heading. */
	private const CHARTS = 3;

	/**
	 * Masthead, search and decks. The career fills the marked places.
	 *
	 * @param array<string,int|string> $args     Selection.
	 * @param string                   $endpoint Public reader of the career.
	 */
	public static function page( array $args, string $endpoint ): string {
		$name  = (string) $args['player'];
		$rank  = self::local_rank( $args );
		$face  = in_array( $args['mode'], HS_Leaderboards_Decks::MODES, true ) ? HS_Leaderboards_Board::streamer( HS_Leaderboards_Board::faces(), $name, $rank ) : array();
		$trail = HS_Leaderboards_Seo::TRAIL;
		$table = array( 'player' => '' ) + $args;
		array_push( $trail, array( self::region( $args ) . ', ' . mb_strtolower( self::mode( $args ) ), HS_Leaderboards_Board::url( $table ) ), array( $name, '' ) );
		$decks = HS_Leaderboards_Decks::section( $name, (string) $args['mode'], $face );
		$art   = class_exists( 'HS_Category_Archive' ) ? HS_Category_Archive::art( 'leaderboards', self::category_base() ) : self::no_art();
		return self::masthead( $name, $trail, $art, '', self::region( $args ), array(), HS_Card_Image::avatar( (string) ( $face['avatar'] ?? '' ), $name, 72 ), '<div class="lb-facts" data-lb-facts></div>' )
			. '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content"><main class="hs-tools" id="hs-leaderboards">'
			. self::bar( $args, $table )
			. '<div class="lb-player"><div class="lb-career" data-ladder="' . esc_url( $endpoint ) . '"><p role="status"></p><div class="lb-career__in"><div class="lb-wait" aria-hidden="true"></div><noscript>Чтобы увидеть график, включите JavaScript.</noscript></div></div>'
			. $decks . '</div></main></div></div></div></div>';
	}

	/**
	 * Name of the region.
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	private static function region( array $args ): string {
		return HS_Leaderboards_Data::REGIONS[ $args['region'] ] ?? '';
	}

	/**
	 * Name of the mode.
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	private static function mode( array $args ): string {
		return HS_Leaderboards_Data::MODES[ $args['mode'] ] ?? '';
	}

	/**
	 * Way back, search for another player and the remembered nickname.
	 *
	 * @param array<string,int|string> $args  Selection.
	 * @param array<string,int|string> $table Selection without the player.
	 */
	private static function bar( array $args, array $table ): string {
		$fields = HS_Card_Library_Render::hidden(
			array(
				'mode' => 'standard' === $args['mode'] ? '' : (string) $args['mode'],
			)
		) . '<label><span>Ник игрока</span><input type="search" maxlength="32" name="q" placeholder="Найти игрока" autocomplete="off" enterkeyhint="search" value=""></label>';
		if ( '' !== $args['q'] && ! $args['season'] && 1 === (int) $args['page'] ) {
			// The found players of all regions are the wider answer.
			unset( $table['region'] );
		}
		return HS_Tool_Controls::bar(
			HS_Leaderboards_Board::link( $table, '' !== $args['q'] ? 'К результатам' : 'К таблице', 'class="lb-back"' ),
			HS_Leaderboards_Page::PATH,
			$fields,
			'<button class="lb-remember" type="button" data-remember="' . esc_attr( (string) $args['player'] ) . '">Запомнить ник</button>'
		);
	}

	/**
	 * Place on the saved first page, or 0.
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	private static function local_rank( array $args ): int {
		$view = HS_Leaderboards_Data::snapshot()[ $args['mode'] ][ $args['region'] ]['table']['rows'] ?? array();
		foreach ( is_array( $view ) ? $view : array() as $row ) {
			if ( $row['name'] === $args['player'] ) {
				return (int) $row['rank'];
			}
		}
		return 0;
	}

	/**
	 * Validated seasons, newest first.
	 *
	 * @param array<mixed> $profile Career from the public API.
	 * @return array<string,list<array<string,mixed>>> Seasons by mode.
	 */
	public static function seasons( array $profile ): array {
		$modes = array();
		foreach ( is_array( $profile['seasons'] ?? null ) ? $profile['seasons'] : array() as $item ) {
			$mode = is_array( $item ) ? ( $item['mode'] ?? null ) : null;
			if ( ! is_string( $mode ) || ! isset( HS_Leaderboards_Data::MODES[ $mode ] ) || ! is_int( $item['season_id'] ?? null ) || ! is_int( $item['last_rank'] ?? null ) || $item['last_rank'] < 1 ) {
				continue;
			}
			$best             = $item['best_rank'] ?? null;
			$item['best']     = is_int( $best ) && $best > 0 ? min( $best, $item['last_rank'] ) : $item['last_rank'];
			$item['days']     = self::days( $item['series'] ?? null );
			$modes[ $mode ][] = $item;
		}
		foreach ( $modes as $mode => $items ) {
			usort( $items, static fn( array $a, array $b ): int => $b['season_id'] <=> $a['season_id'] );
			$modes[ $mode ] = $items;
		}
		return $modes;
	}

	/**
	 * Published days of one season in calendar order.
	 *
	 * @param mixed $series Daily positions.
	 * @return list<array{time:int,rank:int,rating:float|null}>
	 */
	private static function days( $series ): array {
		$days = array();
		foreach ( is_array( $series ) ? array_slice( $series, -200 ) : array() as $day ) {
			$time = is_string( $day['day'] ?? null ) ? strtotime( $day['day'] . ' 12:00:00 UTC' ) : false;
			if ( $time && is_int( $day['rank'] ?? null ) && $day['rank'] > 0 ) {
				$days[ $time ] = array(
					'time'   => $time,
					'rank'   => $day['rank'],
					'rating' => is_numeric( $day['rating'] ?? null ) ? (float) $day['rating'] : null,
				);
			}
		}
		ksort( $days );
		return array_values( $days );
	}

	/**
	 * Career of a player: facts, charts, seasons and neighbours.
	 *
	 * @param array<string,int|string>                $args   Selection; its mode has seasons whenever the player has any.
	 * @param array<string,list<array<string,mixed>>> $modes  Seasons by mode.
	 * @param array<mixed>                            $hits   The same nickname in all regions.
	 * @param array<string,mixed>                     $nearby Table page around the current place.
	 * @param bool                                    $shared Whether several players use the nickname.
	 */
	public static function career( array $args, array $modes, array $hits, array $nearby, bool $shared ): string {
		$items = $modes[ $args['mode'] ] ?? array();
		if ( ! $items ) {
			$region = self::region( $args );
			return '<div class="lb-charts"><p class="lb-none" role="status">В таблицах региона «' . esc_html( $region ) . '» такого игрока нет.</p>' . self::places( $args, $modes, $hits ) . '</div>';
		}
		$note = $shared ? '<p class="lb-note">Этот ник используют несколько игроков, места могут быть общими.</p>' : '';
		return self::facts( $args, $items ) . '<div class="lb-charts">' . self::places( $args, $modes, $hits ) . $note
			. self::daily( $args, $items ) . self::history( $args, $items ) . '</div>'
			. '<div class="lb-side">' . self::neighbours( $args, $nearby ) . self::season_list( $args, $items ) . '</div>';
	}

	/**
	 * Main numbers of the masthead.
	 *
	 * @param array<string,int|string>            $args  Selection.
	 * @param non-empty-list<array<string,mixed>> $items Seasons of the mode.
	 */
	private static function facts( array $args, array $items ): string {
		$last = $items[0];
		$now  = self::is_current( $last );
		$best = $last['best'];
		foreach ( $items as $item ) {
			$best = min( $best, $item['best'] );
		}
		$facts = array(
			$now ? 'Сейчас' : 'Последнее место' => '№' . self::number( $last['last_rank'] ),
			'Лучшее место'                      => '№' . self::number( $best ),
		);
		if ( is_numeric( $last['last_rating'] ?? null ) ) {
			$facts[ 'arena' === $args['mode'] ? 'Средние победы' : 'Рейтинг' ] = self::rating( (float) $last['last_rating'] );
		}
		$facts['Сезонов'] = self::number( count( $items ) );
		$html             = '';
		foreach ( $facts as $label => $value ) {
			$html .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		return '<dl data-lb-facts>' . $html . '</dl>';
	}

	/**
	 * Whether the player stands in the running table.
	 *
	 * @param array<string,mixed> $item Season.
	 */
	private static function is_current( array $item ): bool {
		return ! empty( $item['is_latest'] ) && ( $item['in_latest_snapshot'] ?? true ) && empty( $item['final'] );
	}

	/**
	 * The same nickname in other regions and modes.
	 *
	 * @param array<string,int|string>                $args  Selection.
	 * @param array<string,list<array<string,mixed>>> $modes Seasons by mode.
	 * @param array<mixed>                            $hits  Search answer of the API.
	 */
	private static function places( array $args, array $modes, array $hits ): string {
		$found = array();
		foreach ( $hits as $hit ) {
			$region = $hit['region'] ?? null;
			if ( ( $hit['name'] ?? null ) === $args['player'] && is_string( $region ) ) {
				$found[ $region ] = 0;
				foreach ( is_array( $hit['current'] ?? null ) ? $hit['current'] : array() as $place ) {
					if ( ( $place['mode'] ?? null ) === $args['mode'] && is_int( $place['rank'] ?? null ) ) {
						$found[ $region ] = $place['rank'];
					}
				}
			}
		}
		$regions = array();
		foreach ( array_intersect_key( HS_Leaderboards_Data::REGIONS, $found ) as $region => $label ) {
			$regions[ $region ] = array( $label, $found[ $region ] );
		}
		$list = array();
		foreach ( array_intersect_key( HS_Leaderboards_Data::MODES, $modes ) as $mode => $label ) {
			$list[ $mode ] = array( $label, self::is_current( $modes[ $mode ][0] ) ? $modes[ $mode ][0]['last_rank'] : 0 );
		}
		$html = self::strip( $args, 'region', 'Регион', $regions )
			. self::strip( $args, 'mode', 'Режим', $list );
		return '' === $html ? '' : '<div class="lb-places">' . $html . '</div>';
	}

	/**
	 * Links between several places of the player.
	 *
	 * @param array<string,int|string>            $args    Selection.
	 * @param string                              $key     Changed parameter.
	 * @param string                              $label   Name of the list.
	 * @param array<string,array{0:string,1:int}> $options Label and current place by value.
	 */
	private static function strip( array $args, string $key, string $label, array $options ): string {
		if ( ! array_diff_key( $options, array( $args[ $key ] => true ) ) ) {
			return '';
		}
		$base  = array_intersect_key( $args, array_flip( array( 'mode', 'region', 'player' ) ) );
		$links = '';
		foreach ( $options as $value => list( $name, $rank ) ) {
			$links .= HS_Leaderboards_Board::link( array( $key => $value ) + $base, $name . ( $rank > 0 ? ' №' . self::number( $rank ) : '' ), $value === $args[ $key ] ? 'aria-current="true"' : '' );
		}
		return '<nav class="lb-strip" aria-label="' . esc_attr( $label ) . '">' . $links . '</nav>';
	}

	/**
	 * Places by day with a switch between the latest seasons.
	 *
	 * @param array<string,int|string>  $args  Selection.
	 * @param list<array<string,mixed>> $items Seasons of the mode.
	 */
	private static function daily( array $args, array $items ): string {
		$shown = array_slice( array_values( array_filter( $items, static fn( array $item ): bool => count( $item['days'] ) > 1 ) ), 0, self::CHARTS );
		if ( ! $shown ) {
			return '';
		}
		$open    = in_array( $args['season'], array_column( $shown, 'season_id' ), true ) ? $args['season'] : $shown[0]['season_id'];
		$rated   = ! array_filter( $shown, static fn( array $item ): bool => empty( $item['rated'] ) || in_array( null, array_column( $item['days'], 'rating' ), true ) );
		$buttons = '';
		$panels  = '';
		foreach ( $shown as $item ) {
			$id       = (int) $item['season_id'];
			$label    = HS_Leaderboards_Board::season( (string) $args['mode'], $id );
			$buttons .= '<button type="button" data-lb-season="' . $id . '" aria-pressed="' . ( $id === $open ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
			$panels  .= '<div data-lb-panel="' . $id . '"' . ( $id === $open ? '' : ' hidden' ) . '>' . self::season_plot( $item, $label, $rated ) . '</div>';
		}
		return '<section class="lb-daily">' . HS_Tool_Controls::section( $rated ? 'Рейтинг по дням' : 'Место по дням', count( $shown ) > 1 ? '' : self::mode( $args ) )
			. ( count( $shown ) > 1 ? '<div class="lb-strip" role="group" aria-label="Сезон">' . $buttons . '</div>' : '' ) . $panels . '</section>';
	}

	/**
	 * Daily chart of one season with the same values as text.
	 *
	 * @param array<string,mixed> $item  Season with at least two days.
	 * @param string              $label Season name.
	 * @param bool                $rated Every day has a rating.
	 */
	private static function season_plot( array $item, string $label, bool $rated ): string {
		$days   = $item['days'];
		$points = array();
		$rows   = '';
		$best   = $days[0];
		foreach ( $days as $day ) {
			$best     = $day['rank'] < $best['rank'] ? $day : $best;
			$text     = self::calendar( $day['time'] ) . ' · №' . self::number( $day['rank'] ) . ( null !== $day['rating'] ? ' · ' . self::rating( $day['rating'] ) : '' );
			$points[] = array(
				'x'     => (float) $day['time'],
				'value' => $rated ? (float) $day['rating'] : (float) $day['rank'],
				'tip'   => $text,
			);
			$rows    .= '<li>' . esc_html( $text ) . '</li>';
		}
		$first = $days[0];
		$last  = $days[ count( $days ) - 1 ];
		$sum   = 'Лучшее место №' . self::number( $best['rank'] ) . ' (' . self::calendar( $best['time'] ) . '), последнее №' . self::number( $last['rank'] );
		return '<p class="lb-sum">' . esc_html( $sum ) . '</p>'
			. HS_Leaderboards_Chart::plot( $points, $rated, $label . ': с №' . $first['rank'] . ' до №' . $last['rank'] . '. ' . $sum . '.', array( self::calendar( $first['time'] ), self::calendar( $last['time'] ) ) )
			. '<details class="lb-days"><summary>Места по дням списком</summary><ul>' . $rows . '</ul></details>';
	}

	/**
	 * Final places of all seasons. A missed season breaks the line.
	 *
	 * @param array<string,int|string>  $args  Selection.
	 * @param list<array<string,mixed>> $items Seasons of the mode, newest first.
	 */
	private static function history( array $args, array $items ): string {
		if ( count( $items ) < 3 ) {
			return '';
		}
		$items  = array_reverse( array_slice( $items, 0, 120 ) );
		$points = array();
		$before = null;
		foreach ( $items as $item ) {
			$id       = (int) $item['season_id'];
			$points[] = array(
				'x'     => (float) $id,
				'value' => (float) $item['last_rank'],
				'tip'   => HS_Leaderboards_Board::season( (string) $args['mode'], $id ) . ' · №' . self::number( $item['last_rank'] ),
				'gap'   => null !== $before && $id - $before > 1,
			);
			$before   = $id;
		}
		$last  = $items[ count( $items ) - 1 ];
		$names = array( HS_Leaderboards_Board::season( (string) $args['mode'], (int) $items[0]['season_id'] ), HS_Leaderboards_Board::season( (string) $args['mode'], (int) $last['season_id'] ) );
		$count = count( $items );
		return '<section class="lb-history">' . HS_Tool_Controls::section( 'Место в конце сезона', $count . ' ' . self::plural( $count, 'сезон', 'сезона', 'сезонов' ) )
			. HS_Leaderboards_Chart::plot( $points, false, 'Места в конце сезонов: ' . $names[0] . ' №' . $items[0]['last_rank'] . ', ' . $names[1] . ' №' . $last['last_rank'] . '.', $names ) . '</section>';
	}

	/**
	 * Two players above and two below.
	 *
	 * @param array<string,int|string> $args   Selection.
	 * @param array<string,mixed>      $nearby Table page.
	 */
	private static function neighbours( array $args, array $nearby ): string {
		$rows = is_array( $nearby['rows'] ?? null ) ? array_values( $nearby['rows'] ) : array();
		$at   = array_search( $args['player'], array_column( $rows, 'name' ), true );
		if ( ! is_int( $at ) || count( $rows ) < 2 ) {
			return '';
		}
		$from           = max( 0, min( $at - 2, count( $rows ) - 5 ) );
		$nearby['rows'] = array_slice( $rows, $from, 5 );
		$table          = array(
			'player' => '',
			'season' => 0,
			'rank'   => (int) $rows[ $at ]['rank'],
			'q'      => '',
		) + $args;
		return '<section class="lb-near">' . HS_Tool_Controls::section( 'Рядом в таблице' ) . HS_Leaderboards_Board::rows( array( 'season' => 0 ) + $args, $nearby, true )
			. HS_Leaderboards_Board::link( $table, 'Открыть это место в таблице', 'class="lb-more"' ) . '</section>';
	}

	/**
	 * Final and best place of every season, linked to the saved table.
	 *
	 * @param array<string,int|string>  $args  Selection.
	 * @param list<array<string,mixed>> $items Seasons of the mode, newest first.
	 */
	private static function season_list( array $args, array $items ): string {
		$mode = (string) $args['mode'];
		$rows = array();
		foreach ( $items as $item ) {
			$id     = (int) $item['season_id'];
			$rank   = (int) $item['last_rank'];
			$label  = HS_Leaderboards_Board::season( $mode, $id );
			$link   = array(
				'mode'   => $mode,
				'region' => $args['region'],
				'season' => $id,
				'rank'   => $rank,
			);
			$open   = $rank <= 50000 && ( $item['in_latest_snapshot'] ?? true ) && HS_Leaderboards_Data::has_season( $mode, (string) $args['region'], $id );
			$rows[] = '<li>' . ( $open ? HS_Leaderboards_Board::link( $link, $label ) : '<span>' . esc_html( $label ) . '</span>' )
				. ( $item['best'] < $rank ? '<small>лучшее №' . esc_html( self::number( $item['best'] ) ) . '</small>' : '' ) . '<b>№' . esc_html( self::number( $rank ) ) . '</b></li>';
		}
		$rest = array_slice( $rows, self::SEASONS );
		return '<section class="lb-seasons">' . HS_Tool_Controls::section( 'Сезоны' ) . '<ul>' . implode( '', array_slice( $rows, 0, self::SEASONS ) ) . '</ul>'
			. ( $rest ? '<details><summary>Ещё ' . count( $rest ) . '</summary><ul>' . implode( '', $rest ) . '</ul></details>' : '' ) . '</section>';
	}

	/**
	 * Calendar day of the table: «29 декабря».
	 *
	 * @param int $time Noon of the day.
	 */
	private static function calendar( int $time ): string {
		return (string) wp_date( 'j F', $time );
	}

	/**
	 * Whole ratings with a space, average wins with a comma.
	 *
	 * @param float $value Rating.
	 */
	private static function rating( float $value ): string {
		return floor( $value ) === $value ? self::number( (int) $value ) : str_replace( '.', ',', (string) round( $value, 2 ) );
	}
}
