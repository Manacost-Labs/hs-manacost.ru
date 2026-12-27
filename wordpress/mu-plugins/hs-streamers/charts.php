<?php
/**
 * Server-rendered date-based and breakdown charts for standalone streamer profiles.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Pure SVG and HTML charts derived strictly from confirmed streamer deck data. */
final class HS_Streamers_Charts {

	/**
	 * Render the streamer charts section for the active deck slice.
	 *
	 * @param list<array<string,mixed>> $decks   Filtered streamer decks.
	 * @param array<string,string>      $args    Active profile filters.
	 * @param array<string,mixed>       $context Optional sample context (stored, total).
	 */
	public static function render( array $decks, array $args, array $context = array() ): string {
		$scope = self::scope_label( $decks, $args, $context );
		$cards = self::rank_chart( $decks )
			. self::winrate_chart( $decks )
			. self::breakdown_chart( $decks, $args['class'] ?? '' );
		return '<section class="hs-stream-charts" id="hs-stream-charts" aria-labelledby="hs-stream-charts-h">'
			. '<div class="hs-stream-sec-head"><h2 id="hs-stream-charts-h">Графики стримера</h2>'
			. '<p class="hs-stream-sec-note">' . esc_html( $scope ) . '</p></div>'
			. '<div class="hs-stream-charts__grid">' . $cards . '</div></section>';
	}

	/**
	 * Describe which decks and date window the charts currently reflect.
	 *
	 * @param list<array<string,mixed>> $decks   Active deck slice.
	 * @param array<string,string>      $args    Active filters.
	 * @param array<string,mixed>       $context Optional sample context.
	 */
	private static function scope_label( array $decks, array $args, array $context ): string {
		$parts = array();
		if ( ! empty( $args['format'] ) && isset( HS_Streamers_Data::FORMATS[ $args['format'] ] ) ) {
			$parts[] = HS_Streamers_Data::FORMATS[ $args['format'] ];
		}
		if ( ! empty( $args['class'] ) && isset( HS_Archetypes_Data::CLASSES[ $args['class'] ] ) ) {
			$parts[] = HS_Archetypes_Data::CLASSES[ $args['class'] ];
		}
		$span  = self::date_span( $decks );
		$count = count( $decks );
		if ( $parts ) {
			$text = 'По выборке: ' . implode( ' · ', $parts ) . ' · ' . HS_Archetypes_Render_Parts::number( $count ) . ' ' . HS_Archetypes_Render_Parts::plural( $count, 'колода', 'колоды', 'колод' );
			return '' !== $span ? $text . ' · ' . $span : $text;
		}
		$stored = (int) ( $context['stored'] ?? $count );
		$total  = (int) ( $context['total'] ?? 0 );
		if ( $total > 0 && $stored < $total ) {
			$text = 'По ' . HS_Archetypes_Render_Parts::number( $stored ) . ' из ' . HS_Archetypes_Render_Parts::number( $total ) . ' сохранённых колод';
		} elseif ( $stored > 0 ) {
			$text = 'По ' . HS_Archetypes_Render_Parts::number( $stored ) . ' ' . HS_Archetypes_Render_Parts::plural( $stored, 'сохранённой колоде', 'сохранённым колодам', 'сохранённым колодам' );
		} else {
			$text = 'По всем сохранённым колодам стримера';
		}
		return '' !== $span ? $text . ' · ' . $span : $text;
	}

	/**
	 * Human date range for the rendered deck slice.
	 *
	 * @param list<array<string,mixed>> $decks Target decks.
	 */
	private static function date_span( array $decks ): string {
		$first = 0;
		$last  = 0;
		foreach ( $decks as $deck ) {
			$played = (int) ( $deck['played'] ?? 0 );
			if ( $played > 0 ) {
				$first = 0 === $first ? $played : min( $first, $played );
				$last  = max( $last, $played );
			}
		}
		if ( 0 === $first ) {
			return '';
		}
		$from = gmdate( 'd.m.Y', $first );
		$to   = gmdate( 'd.m.Y', $last );
		return $from === $to ? $to : $from . '–' . $to;
	}

	/**
	 * Legend rank progression by calendar date (lower rank number = higher on the chart).
	 *
	 * @param list<array<string,mixed>> $decks Streamer decks.
	 */
	private static function rank_chart( array $decks ): string {
		$by_day = array();
		foreach ( $decks as $deck ) {
			$day   = gmdate( 'Y-m-d', (int) $deck['played'] );
			$ranks = array_filter(
				array( $deck['peak'] ?? null, $deck['latest'] ?? null ),
				static fn( $v ): bool => is_int( $v ) && $v >= 1
			);
			if ( ! $ranks ) {
				continue;
			}
			$best           = min( $ranks );
			$by_day[ $day ] = isset( $by_day[ $day ] ) ? min( $by_day[ $day ], $best ) : $best;
		}
		ksort( $by_day );
		$title = 'Ранг в Легенде по датам';
		if ( ! $decks ) {
			return self::empty_card( 'rank', $title, 'В выбранной выборке нет колод.' );
		}
		if ( ! $by_day ) {
			return self::empty_card( 'rank', $title, 'В сохранённых колодах нет данных о рангах в Легенде.' );
		}
		$days = array_keys( $by_day );
		if ( count( $days ) < 2 ) {
			$only = $days[0];
			$msg  = 'Зафиксирован один день с рангом Легенды: #' . $by_day[ $only ] . ' (' . self::full_day( $only ) . '). Для графика динамики нужно минимум два дня.';
			return self::empty_card( 'rank', $title, $msg, '#' . $by_day[ $only ] );
		}
		$values = array_values( $by_day );
		$best   = min( $values );
		$worst  = max( $values );
		$low    = $best;
		$high   = $worst === $best ? $best + 10 : $worst;
		$points = array();
		foreach ( $days as $index => $day ) {
			$x        = self::day_share( $days, $index );
			$y        = self::share( (float) $by_day[ $day ], (float) $low, (float) $high );
			$points[] = array( $x, $y );
		}
		$grid    = '<line x1="0" x2="1000" y1="0" y2="0"/><line x1="0" x2="1000" y1="500" y2="500"/><line x1="0" x2="1000" y1="1000" y2="1000"/>';
		$mid     = (int) round( ( $low + $high ) / 2 );
		$y_ticks = '<span class="hs-stream-plot__y" style="top:0%">#' . $low . '</span>'
			. ( $mid > $low && $mid < $high ? '<span class="hs-stream-plot__y" style="top:50%">#' . $mid . '</span>' : '' )
			. '<span class="hs-stream-plot__y" style="top:100%">#' . $high . '</span>';
		$first   = $days[0];
		$last    = $days[ count( $days ) - 1 ];
		$summary = 'Ранг в Легенде: лучший #' . $best . ', с #' . $by_day[ $first ] . ' (' . self::short_day( $first ) . ') до #' . $by_day[ $last ] . ' (' . self::short_day( $last ) . '), дней: ' . count( $days ) . '.';
		$meta    = 'Лучший #' . $best . ' · ' . count( $days ) . ' ' . HS_Archetypes_Render_Parts::plural( count( $days ), 'день', 'дня', 'дней' ) . ' · выше — лучше';
		return self::line_card( 'rank', $title, '#' . $by_day[ $last ], $meta, $summary, $grid, $points, $y_ticks, $days );
	}

	/**
	 * Daily winrate across decks grouped by their last_played_at calendar date.
	 *
	 * @param list<array<string,mixed>> $decks Streamer decks.
	 */
	private static function winrate_chart( array $decks ): string {
		$by_day       = array();
		$total_wins   = 0;
		$total_losses = 0;
		foreach ( $decks as $deck ) {
			if ( null === ( $deck['wins'] ?? null ) || null === ( $deck['losses'] ?? null ) ) {
				continue;
			}
			$wins   = (int) $deck['wins'];
			$losses = (int) $deck['losses'];
			if ( $wins + $losses < 1 ) {
				continue;
			}
			$day                  = gmdate( 'Y-m-d', (int) $deck['played'] );
			$by_day[ $day ]     ??= array(
				'w' => 0,
				'l' => 0,
			);
			$by_day[ $day ]['w'] += $wins;
			$by_day[ $day ]['l'] += $losses;
			$total_wins          += $wins;
			$total_losses        += $losses;
		}
		ksort( $by_day );
		$title = 'Винрейт по датам';
		if ( ! $decks ) {
			return self::empty_card( 'winrate', $title, 'В выбранной выборке нет колод.' );
		}
		if ( ! $by_day ) {
			return self::empty_card( 'winrate', $title, 'Нет данных о победах и поражениях в этой выборке.' );
		}
		$days        = array_keys( $by_day );
		$total_games = $total_wins + $total_losses;
		$overall_wr  = round( 100 * $total_wins / $total_games, 1 );
		if ( count( $days ) < 2 ) {
			$only = $days[0];
			$msg  = 'Данные только за один день (' . self::full_day( $only ) . '): ' . $by_day[ $only ]['w'] . '–' . $by_day[ $only ]['l'] . ' (' . HS_Archetypes_Render_Parts::pct( $overall_wr ) . '). Для графика по датам нужно минимум два дня.';
			return self::empty_card( 'winrate', $title, $msg, HS_Archetypes_Render_Parts::pct( $overall_wr ) );
		}
		$rates = array();
		foreach ( $by_day as $day => $row ) {
			$rates[ $day ] = round( 100 * $row['w'] / ( $row['w'] + $row['l'] ), 1 );
		}
		$min_val = min( 50.0, min( $rates ) );
		$max_val = max( 50.0, max( $rates ) );
		$low     = max( 0.0, floor( ( $min_val - 2 ) / 10 ) * 10 );
		$high    = min( 100.0, ceil( ( $max_val + 2 ) / 10 ) * 10 );
		if ( $high <= $low ) {
			$low  = 0.0;
			$high = 100.0;
		}
		$points = array();
		foreach ( $days as $index => $day ) {
			$points[] = array(
				self::day_share( $days, $index ),
				100.0 - self::share( $rates[ $day ], $low, $high ),
			);
		}
		$mid_top = 100.0 - self::share( 50.0, $low, $high );
		$grid    = '<line x1="0" x2="1000" y1="0" y2="0"/>'
			. '<line class="is-mid" x1="0" x2="1000" y1="' . self::coord( $mid_top * 10 ) . '" y2="' . self::coord( $mid_top * 10 ) . '"/>'
			. '<line x1="0" x2="1000" y1="1000" y2="1000"/>';
		$y_ticks = '<span class="hs-stream-plot__y" style="top:0%">' . (int) $high . '%</span>'
			. ( $mid_top > 12 && $mid_top < 88 ? '<span class="hs-stream-plot__y" style="top:' . self::coord( $mid_top ) . '%">50%</span>' : '' )
			. '<span class="hs-stream-plot__y" style="top:100%">' . (int) $low . '%</span>';
		$first   = $days[0];
		$last    = $days[ count( $days ) - 1 ];
		$summary = 'Винрейт по дате последней игры колоды: общий ' . HS_Archetypes_Render_Parts::pct( $overall_wr ) . ' за ' . $total_games . ' игр, с ' . HS_Archetypes_Render_Parts::pct( $rates[ $first ] ) . ' (' . self::short_day( $first ) . ') до ' . HS_Archetypes_Render_Parts::pct( $rates[ $last ] ) . ' (' . self::short_day( $last ) . ').';
		$meta    = HS_Archetypes_Render_Parts::number( $total_games ) . ' ' . HS_Archetypes_Render_Parts::plural( $total_games, 'игра', 'игры', 'игр' ) . ' · ' . count( $days ) . ' ' . HS_Archetypes_Render_Parts::plural( count( $days ), 'день', 'дня', 'дней' ) . ' · пунктир — 50%';
		return self::line_card( 'winrate', $title, HS_Archetypes_Render_Parts::pct( $overall_wr ), $meta, $summary, $grid, $points, $y_ticks, $days );
	}

	/**
	 * Horizontal bars of streamer's classes (or archetypes when a single class is filtered).
	 *
	 * @param list<array<string,mixed>> $decks          Streamer decks.
	 * @param string                    $selected_class Active class filter or empty.
	 */
	private static function breakdown_chart( array $decks, string $selected_class ): string {
		$by_class = '' === $selected_class;
		$kind     = $by_class ? 'classes' : 'archetypes';
		$title    = $by_class ? 'Классы стримера' : 'Архетипы класса';
		if ( ! $decks ) {
			return self::empty_card( $kind, $title, 'Нет колод для выбранных фильтров.' );
		}
		$groups = self::breakdown_groups( $decks, $by_class );
		$rows   = array_slice( array_values( $groups ), 0, 8 );
		$max    = max( 1, (int) $rows[0]['decks'] );
		$list   = '';
		foreach ( $rows as $row ) {
			$list .= self::breakdown_row( $row, $max, $by_class );
		}
		$total = count( $decks );
		$note  = HS_Archetypes_Render_Parts::number( $total ) . ' ' . HS_Archetypes_Render_Parts::plural( $total, 'колода', 'колоды', 'колод' ) . ' в выборке';
		return '<figure class="hs-stream-chart-card" data-chart="' . esc_attr( $kind ) . '">'
			. '<figcaption><div class="hs-stream-chart-card__top"><h3>' . esc_html( $title ) . '</h3><b>' . esc_html( (string) count( $groups ) ) . '</b></div>'
			. '<p>' . esc_html( $note ) . '</p></figcaption>'
			. '<ol class="hs-stream-bars">' . $list . '</ol></figure>';
	}

	/**
	 * Group decks by class or archetype and sort by count then games.
	 *
	 * @param list<array<string,mixed>> $decks    Streamer decks.
	 * @param bool                      $by_class Group by class when true, else archetype.
	 * @return array<string,array{class:string,label:string,decks:int,wins:int,losses:int}>
	 */
	private static function breakdown_groups( array $decks, bool $by_class ): array {
		$groups = array();
		foreach ( $decks as $deck ) {
			$hero             = (string) $deck['class'];
			$name             = (string) $deck['name'];
			$key              = $by_class ? $hero : ( '' !== $name ? $name : $hero );
			$label            = $by_class
				? ( HS_Archetypes_Data::CLASSES[ $hero ] ?? $hero )
				: ( '' !== $name ? (string) apply_filters( 'hs_archetypes_russian_name', $name, $name ) : ( HS_Archetypes_Data::CLASSES[ $hero ] ?? $hero ) );
			$groups[ $key ] ??= array(
				'class'  => $hero,
				'label'  => $label,
				'decks'  => 0,
				'wins'   => 0,
				'losses' => 0,
			);
			++$groups[ $key ]['decks'];
			if ( is_int( $deck['wins'] ?? null ) && is_int( $deck['losses'] ?? null ) ) {
				$groups[ $key ]['wins']   += $deck['wins'];
				$groups[ $key ]['losses'] += $deck['losses'];
			}
		}
		uasort(
			$groups,
			static function ( array $a, array $b ): int {
				$by_decks = $b['decks'] <=> $a['decks'];
				return 0 !== $by_decks ? $by_decks : ( $b['wins'] + $b['losses'] ) <=> ( $a['wins'] + $a['losses'] );
			}
		);
		return $groups;
	}

	/**
	 * Render one horizontal bar item.
	 *
	 * @param array{class:string,label:string,decks:int,wins:int,losses:int} $row      Group stats.
	 * @param int                                                            $max      Largest deck count.
	 * @param bool                                                           $by_class Include class crest.
	 */
	private static function breakdown_row( array $row, int $max, bool $by_class ): string {
		$games = $row['wins'] + $row['losses'];
		$pct   = $games > 0 ? HS_Archetypes_Render_Parts::pct( 100 * $row['wins'] / $games ) : '';
		$width = self::coord( self::share( (float) $row['decks'], 0.0, (float) $max ) );
		$val   = $row['decks'] . ' кол.' . ( '' !== $pct ? ' · ' . $pct : '' );
		$crest = $by_class
			? '<img class="hs-arch-crest" src="' . esc_url( HS_Archetypes_Render_Parts::crest_url( $row['class'] ) ) . '" width="20" height="20" alt="" loading="lazy" decoding="async">'
			: '';
		return '<li class="hs-stream-bar"><span class="hs-stream-bar__name">' . $crest . '<span>' . esc_html( $row['label'] ) . '</span></span>'
			. '<span class="hs-stream-bar__track"><span class="hs-stream-bar__fill" style="width:' . $width . '%"></span></span>'
			. '<span class="hs-stream-bar__val">' . esc_html( $val ) . '</span></li>';
	}

	/**
	 * Assemble a server-rendered SVG line chart card with real date ticks.
	 *
	 * @param string                       $kind    Chart identifier.
	 * @param string                       $title   Card heading.
	 * @param string                       $value   Headline figure.
	 * @param string                       $meta    Short subtitle.
	 * @param string                       $summary Accessible SVG summary.
	 * @param string                       $grid    SVG gridlines markup.
	 * @param list<array{0:float,1:float}> $points  Percent X,Y points.
	 * @param string                       $y_ticks Escaped HTML Y-axis labels.
	 * @param string[]                     $days    Ordered YYYY-MM-DD dates.
	 */
	private static function line_card(
		string $kind,
		string $title,
		string $value,
		string $meta,
		string $summary,
		string $grid,
		array $points,
		string $y_ticks,
		array $days
	): string {
		$coords  = implode(
			' ',
			array_map(
				static fn( array $pt ): string => self::coord( $pt[0] * 10 ) . ',' . self::coord( $pt[1] * 10 ),
				$points
			)
		);
		$first_x = self::coord( $points[0][0] * 10 );
		$last_x  = self::coord( $points[ count( $points ) - 1 ][0] * 10 );
		$area    = $first_x . ',1000 ' . $coords . ' ' . $last_x . ',1000';
		$dots    = '';
		$total   = count( $points );
		$keep    = array();
		if ( $total > 28 ) {
			$min_i = 0;
			$max_i = 0;
			foreach ( $points as $i => $pt ) {
				if ( $pt[1] < $points[ $min_i ][1] ) {
					$min_i = $i;
				}
				if ( $pt[1] > $points[ $max_i ][1] ) {
					$max_i = $i;
				}
			}
			$keep = array_fill_keys( array( 0, $min_i, $max_i, $total - 1 ), true );
		}
		foreach ( $points as $i => $pt ) {
			if ( $keep && ! isset( $keep[ $i ] ) ) {
				continue;
			}
			$dots .= '<i class="hs-stream-plot__dot" style="left:' . self::coord( $pt[0] ) . '%;top:' . self::coord( $pt[1] ) . '%"></i>';
		}
		$x_ticks = '';
		$ticks   = self::day_ticks( $days );
		$last_i  = count( $days ) - 1;
		foreach ( $ticks as $index => $day ) {
			$align    = 0 === $index ? ' is-start' : ( $index === $last_i ? ' is-end' : '' );
			$x_ticks .= '<span class="hs-stream-plot__x' . $align . '" style="left:' . self::coord( self::day_share( $days, $index ) ) . '%">' . esc_html( self::short_day( $day ) ) . '</span>';
		}
		return '<figure class="hs-stream-chart-card" data-chart="' . esc_attr( $kind ) . '">'
			. '<figcaption><div class="hs-stream-chart-card__top"><h3>' . esc_html( $title ) . '</h3><b>' . esc_html( $value ) . '</b></div>'
			. '<p>' . esc_html( $meta ) . '</p></figcaption>'
			. '<div class="hs-stream-plot">'
			. '<svg viewBox="0 0 1000 1000" preserveAspectRatio="none" role="img" aria-label="' . esc_attr( $summary ) . '">'
			. $grid
			. '<polygon class="hs-stream-plot__area hs-stream-plot__area--' . esc_attr( $kind ) . '" points="' . esc_attr( $area ) . '"/>'
			. '<polyline class="hs-stream-plot__line hs-stream-plot__line--' . esc_attr( $kind ) . '" points="' . esc_attr( $coords ) . '" fill="none" vector-effect="non-scaling-stroke"/>'
			. '</svg>' . $dots . $y_ticks . $x_ticks . '</div></figure>';
	}

	/**
	 * Render an honest empty or single-point state without fabricating a chart line.
	 *
	 * @param string $kind    Chart identifier.
	 * @param string $title   Card heading.
	 * @param string $message Explanation of available/missing data.
	 * @param string $value   Optional confirmed single-point value.
	 */
	private static function empty_card( string $kind, string $title, string $message, string $value = '' ): string {
		return '<figure class="hs-stream-chart-card hs-stream-chart-card--empty" data-chart="' . esc_attr( $kind ) . '">'
			. '<figcaption><div class="hs-stream-chart-card__top"><h3>' . esc_html( $title ) . '</h3>'
			. ( '' !== $value ? '<b>' . esc_html( $value ) . '</b>' : '' ) . '</div></figcaption>'
			. '<p class="hs-stream-chart-empty">' . esc_html( $message ) . '</p></figure>';
	}

	/**
	 * Pick up to three readable calendar date ticks (always including first and last).
	 *
	 * @param string[] $days Ordered YYYY-MM-DD dates.
	 * @return array<int,string>
	 */
	private static function day_ticks( array $days ): array {
		$last  = count( $days ) - 1;
		$ticks = array( 0 => $days[0] );
		// Calendar gaps can place the median observation right beside an endpoint.
		$distance = 15.0;
		$middle   = null;
		if ( $last >= 4 ) {
			for ( $i = 1; $i < $last; ++$i ) {
				$gap = abs( self::day_share( $days, $i ) - 50.0 );
				if ( $gap <= $distance ) {
					$middle   = $i;
					$distance = $gap;
				}
			}
		}
		if ( null !== $middle ) {
			$ticks[ $middle ] = $days[ $middle ];
		}
		$ticks[ $last ] = $days[ $last ];
		return $ticks;
	}

	/**
	 * Real calendar-date position along 0..100 so gaps between active days remain proportional.
	 *
	 * @param string[] $days  Ordered YYYY-MM-DD dates.
	 * @param int      $index Day index.
	 */
	private static function day_share( array $days, int $index ): float {
		$first = strtotime( $days[0] . ' 00:00:00 UTC' );
		$last  = strtotime( $days[ count( $days ) - 1 ] . ' 00:00:00 UTC' );
		$day   = strtotime( $days[ $index ] . ' 00:00:00 UTC' );
		return false === $first || false === $last || false === $day ? 0.0 : self::share( (float) $day, (float) $first, (float) $last );
	}

	/**
	 * Format YYYY-MM-DD as dd.mm.
	 *
	 * @param string $day UTC date string.
	 */
	private static function short_day( string $day ): string {
		$ts = strtotime( $day . ' 00:00:00 UTC' );
		return false === $ts ? $day : gmdate( 'd.m', $ts );
	}

	/**
	 * Format YYYY-MM-DD as dd.mm.YYYY.
	 *
	 * @param string $day UTC date string.
	 */
	private static function full_day( string $day ): string {
		$ts = strtotime( $day . ' 00:00:00 UTC' );
		return false === $ts ? $day : gmdate( 'd.m.Y', $ts );
	}

	/**
	 * Clamp a value into 0..100 percent of [min, max].
	 *
	 * @param float $value Value.
	 * @param float $min   Lower bound.
	 * @param float $max   Upper bound.
	 */
	private static function share( float $value, float $min, float $max ): float {
		return $max <= $min ? 0.0 : max( 0.0, min( 100.0, ( $value - $min ) / ( $max - $min ) * 100.0 ) );
	}

	/**
	 * Format coordinate with dot decimal and up to two decimal places.
	 *
	 * @param float $value Numeric coordinate.
	 */
	private static function coord( float $value ): string {
		$text = rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
		return '-0' === $text ? '0' : $text;
	}
}
