<?php
/**
 * Arena class tier list: charts built on the server.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bars are HTML, plots are an SVG stretched to the box (lines keep 1–2px through
 * non-scaling strokes) with HTML labels, so text never scales with the chart. Every value a chart
 * shows is also in the table below the charts.
 */
final class HS_Arena_Class_Tiers_Charts {

	/** Metrics of the trend chart: key => [figure index, label, unit note]. */
	public const METRICS = array(
		'winrate' => array( 0, 'Процент побед', 'побед' ),
		'seven'   => array( 2, '7+ побед', 'забегов на 7+' ),
		'pick'    => array( 1, 'Частота выбора', 'выбора' ),
	);

	/**
	 * Win rate as a bar left or right of 50%.
	 *
	 * @param array<string, list<float>> $classes Classes, best first.
	 */
	public static function winrate_bars( array $classes ): string {
		$span = 2.0;
		foreach ( $classes as $row ) {
			$span = max( $span, ceil( ( abs( $row[0] - 50 ) + 0.5 ) / 2 ) * 2 );
		}
		$rows = '';
		foreach ( $classes as $key => $row ) {
			$at    = self::share( $row[0], 50 - $span, 50 + $span );
			$left  = min( 50.0, $at );
			$class = $row[0] >= 50 ? 'is-up' : 'is-down';
			$rows .= self::bar_row( $key, $class, $left, abs( $at - 50 ), HS_Arena_Class_Tiers_Format::percent( $row[0] ) );
		}
		$axis = '<span style="left:0">' . esc_html( HS_Arena_Class_Tiers_Format::percent( 50 - $span, 0 ) ) . '</span><span style="left:50%">50%</span><span style="left:100%">' . esc_html( HS_Arena_Class_Tiers_Format::percent( 50 + $span, 0 ) ) . '</span>';
		return self::bar_figure( 'winrate', 'Процент побед', 'Правее середины — класс выигрывает чаще, чем проигрывает.', $rows, $axis, true );
	}

	/**
	 * A figure as bars from zero, largest first.
	 *
	 * @param array<string, list<float>> $classes Classes.
	 * @param string                     $metric  'seven' or 'pick'.
	 */
	public static function bars( array $classes, string $metric ): string {
		$index = self::METRICS[ $metric ][0];
		uasort( $classes, static fn( array $a, array $b ): int => $b[ $index ] <=> $a[ $index ] );
		$top  = max( 1.0, ...array_map( static fn( array $row ): float => $row[ $index ], array_values( $classes ) ) );
		$max  = min( 100.0, ceil( $top / 5 ) * 5 );
		$rows = '';
		foreach ( $classes as $key => $row ) {
			$rows .= self::bar_row( $key, '', 0.0, self::share( $row[ $index ], 0, $max ), HS_Arena_Class_Tiers_Format::percent( $row[ $index ] ) );
		}
		$axis  = '<span style="left:0">0%</span><span style="left:100%">' . esc_html( HS_Arena_Class_Tiers_Format::percent( $max, 0 ) ) . '</span>';
		$notes = array(
			'seven' => 'Доля забегов, которые закончились семью и более победами.',
			'pick'  => 'Как часто игроки берут класс, когда он выпадает на выборе героя.',
		);
		return self::bar_figure( $metric, self::METRICS[ $metric ][1], $notes[ $metric ], $rows, $axis, false );
	}

	/**
	 * Change of a figure from the first to the last stored day, as bars left or right of zero.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first (at least two).
	 * @param string                                    $metric  'winrate' or 'pick'.
	 */
	public static function change_bars( array $history, string $metric ): string {
		$index  = self::METRICS[ $metric ][0];
		$newest = array_pop( $history ) ?? array();
		$first  = array();
		foreach ( $history as $rows ) {
			foreach ( $rows as $key => $row ) {
				// Each class from its own first stored day: a class missing on the first day is not dropped.
				$first[ $key ] = $first[ $key ] ?? $row[ $index ];
			}
		}
		// Only classes of the newest day that also have an earlier day: no stale or uncomparable bars.
		$changes = array();
		foreach ( $newest as $key => $row ) {
			if ( isset( $first[ $key ] ) ) {
				$changes[ $key ] = round( $row[ $index ] - $first[ $key ], 2 );
			}
		}
		arsort( $changes );
		$span = 1.0;
		foreach ( $changes as $change ) {
			$span = max( $span, ceil( abs( $change ) ) );
		}
		$rows = '';
		foreach ( $changes as $key => $change ) {
			// A change that rounds to 0,0 is no change: no bar and no colour, like «за сутки».
			$shown = round( $change, 1 );
			$at    = 0.0 === $shown ? 50.0 : self::share( $change, -$span, $span );
			$state = $shown > 0 ? 'is-up' : ( $shown < 0 ? 'is-down' : 'is-flat' );
			$rows .= self::bar_row( $key, $state, min( 50.0, $at ), abs( $at - 50 ), HS_Arena_Class_Tiers_Format::signed( $change ) . ' п.п.' );
		}
		$axis   = '<span style="left:0">' . esc_html( HS_Arena_Class_Tiers_Format::signed( -$span, 0 ) ) . '</span><span style="left:50%">0</span><span style="left:100%">' . esc_html( HS_Arena_Class_Tiers_Format::signed( $span, 0 ) ) . '</span>';
		$titles = array(
			'winrate' => array( 'Процент побед', 'Правее — класс стал выигрывать чаще, левее — реже.' ),
			'pick'    => array( 'Популярность', 'Правее — класс стали брать чаще, левее — реже (частота выбора).' ),
		);
		return self::bar_figure( 'change-' . $metric, $titles[ $metric ][0], $titles[ $metric ][1], $rows, $axis, true );
	}

	/**
	 * Pick rate across, win rate up: which classes are strong and which are popular.
	 *
	 * @param array<string, list<float>> $classes Classes.
	 */
	public static function scatter( array $classes ): string {
		$picks = array_column( $classes, 1 );
		// 50% and an empty pick rate keep the ranges defined even without classes.
		$wins  = array( 50.0, ...array_column( $classes, 0 ) );
		$y_min = min( 48.0, floor( ( min( $wins ) - 1 ) / 2 ) * 2 );
		$y_max = max( 52.0, ceil( ( max( $wins ) + 1 ) / 2 ) * 2 );
		$x_max = min( 100.0, max( 20.0, ceil( ( max( 0.0, ...$picks ) + 5 ) / 10 ) * 10 ) );
		$mean  = array_sum( $picks ) / max( 1, count( $picks ) );
		$grid  = '';
		$ticks = '';
		foreach ( self::ticks( $y_min, $y_max ) as $tick ) {
			$top    = 100 - self::share( $tick, $y_min, $y_max );
			$grid  .= '<line x1="0" x2="1000" y1="' . self::coord( $top * 10 ) . '" y2="' . self::coord( $top * 10 ) . '"' . ( 50.0 === $tick ? ' class="is-mid"' : '' ) . '/>';
			$ticks .= '<span class="hs-act-plot__y" style="top:' . self::coord( $top ) . '%">' . esc_html( HS_Arena_Class_Tiers_Format::percent( $tick, 0 ) ) . '</span>';
		}
		foreach ( self::ticks( 0, $x_max ) as $tick ) {
			$ticks .= '<span class="hs-act-plot__x" style="left:' . self::coord( self::share( $tick, 0, $x_max ) ) . '%">' . esc_html( HS_Arena_Class_Tiers_Format::percent( $tick, 0 ) ) . '</span>';
		}
		$mean_x = self::share( $mean, 0, $x_max );
		$grid  .= '<line class="is-mid" x1="' . self::coord( $mean_x * 10 ) . '" x2="' . self::coord( $mean_x * 10 ) . '" y1="0" y2="1000"/>';
		$dots   = '';
		foreach ( $classes as $key => $row ) {
			$label = HS_Arena_Class_Tiers_Data::name( $key ) . ': ' . HS_Arena_Class_Tiers_Format::percent( $row[0] ) . ' побед, выбор ' . HS_Arena_Class_Tiers_Format::percent( $row[1] );
			$x     = self::share( $row[1], 0, $x_max );
			$side  = $x > 60 ? ' is-right' : ( $x < 40 ? ' is-left' : '' );
			$dots .= '<span class="hs-act-dot' . $side . '" style="left:' . self::coord( $x ) . '%;top:' . self::coord( 100 - self::share( $row[0], $y_min, $y_max ) ) . '%" tabindex="0" role="img" aria-label="' . esc_attr( $label ) . '">'
				. self::crest( $key, 28 ) . '<span class="hs-act-dot__name" aria-hidden="true">' . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</span>'
				. '<span class="hs-act-dot__tip" aria-hidden="true">' . esc_html( $label ) . '</span></span>';
		}
		$corners = '<span class="hs-act-corner hs-act-corner--tl">Сильные, но редкие</span><span class="hs-act-corner hs-act-corner--tr">Сильные и популярные</span>'
			. '<span class="hs-act-corner hs-act-corner--bl">Слабые и редкие</span><span class="hs-act-corner hs-act-corner--br">Популярные, но слабые</span>';
		return '<figure class="hs-act-card hs-act-scatter" aria-labelledby="hs-act-scatter-title">'
			. '<figcaption><h3 id="hs-act-scatter-title">Сила и популярность</h3><p>Выше — больше побед, правее — чаще берут. Горизонталь — 50% побед, вертикаль — средняя частота выбора (' . esc_html( HS_Arena_Class_Tiers_Format::percent( $mean, 0 ) ) . ').</p></figcaption>'
			. '<div class="hs-act-plot hs-act-plot--scatter"><svg class="hs-act-plot__grid" viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">' . $grid . '</svg>'
			. $corners . $ticks . $dots . '</div>'
			. '<p class="hs-act-axis-note"><span>Частота выбора →</span><span>↑ Процент побед</span></p></figure>';
	}

	/**
	 * Daily trend of every class for each metric; one class is drawn in colour, the rest in grey.
	 *
	 * @param array<string, array<string, list<float>>>          $history Days, oldest first.
	 * @param list<array{version: string, at: int, url: string}> $patches Patches, newest first.
	 * @param string                                             $active  Class drawn in colour.
	 */
	public static function trend( array $history, array $patches, string $active ): string {
		$days   = array_keys( $history );
		$panels = '';
		foreach ( self::METRICS as $metric => $info ) {
			$panels .= self::trend_panel( $history, $patches, $metric, $active, 'winrate' !== $metric );
		}
		$labels = '';
		foreach ( self::day_ticks( $days ) as $index => $day ) {
			$labels .= '<span class="hs-act-plot__x" style="left:' . self::coord( self::day_share( $days, $index ) ) . '%">' . esc_html( HS_Arena_Class_Tiers_Format::short_day( $day ) ) . '</span>';
		}
		return $panels . '<div class="hs-act-trend__days" aria-hidden="true">' . $labels . '</div>';
	}

	/**
	 * Win rate line of one class for its tier card. Each card has its own scale, at least six points
	 * high, so a day-to-day wobble of a few tenths stays flat; the 50% line is drawn when it is inside.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 * @param string                                    $key     Class.
	 */
	public static function spark( array $history, string $key ): string {
		$days   = array_keys( $history );
		$values = array();
		foreach ( $days as $index => $day ) {
			if ( isset( $history[ $day ][ $key ] ) ) {
				$values[ $index ] = $history[ $day ][ $key ][0];
			}
		}
		if ( count( $values ) < 2 ) {
			return '';
		}
		$mean   = array_sum( $values ) / count( $values );
		$min    = min( min( $values ), $mean - 3 ) - 0.5;
		$max    = max( max( $values ), $mean + 3 ) + 0.5;
		$points = array();
		foreach ( $values as $index => $value ) {
			$points[] = array( self::day_share( $days, $index ), 100 - self::share( $value, $min, $max ) );
		}
		$mid  = 50 > $min && 50 < $max ? 100 - self::share( 50, $min, $max ) : null;
		$last = end( $points );
		return '<span class="hs-act-spark" aria-hidden="true"><svg viewBox="0 0 1000 1000" preserveAspectRatio="none" focusable="false">'
			. ( null === $mid ? '' : '<line class="is-mid" x1="0" x2="1000" y1="' . self::coord( $mid * 10 ) . '" y2="' . self::coord( $mid * 10 ) . '"/>' )
			. '<polyline points="' . esc_attr( self::points( $points ) ) . '"/></svg>'
			. '<i style="left:' . self::coord( $last[0] ) . '%;top:' . self::coord( $last[1] ) . '%"></i></span>';
	}

	/**
	 * Address of a local image with its content hash (edges keep an unversioned address for hours after it changes).
	 *
	 * @param string $file Absolute path of the image.
	 */
	private static function versioned( string $file ): string {
		static $versions = array();
		if ( ! isset( $versions[ $file ] ) ) {
			$hash              = is_readable( $file ) ? hash_file( 'crc32b', $file ) : false;
			$versions[ $file ] = false === $hash ? '' : $hash;
		}
		$url = plugin_dir_url( $file ) . basename( $file );
		return '' === $versions[ $file ] ? $url : $url . '?ver=' . $versions[ $file ];
	}

	/**
	 * Crest of a class.
	 *
	 * @param string $key  Class.
	 * @param int    $size Shown size.
	 */
	public static function crest( string $key, int $size ): string {
		return '<img class="hs-act-crest" src="' . esc_url( self::versioned( __DIR__ . '/classes/' . $key . '.webp' ) ) . '" alt="" width="' . $size . '" height="' . $size . '" decoding="async" data-no-lazy="1">';
	}

	/**
	 * Lines of one metric.
	 *
	 * @param array<string, array<string, list<float>>>          $history Days.
	 * @param list<array{version: string, at: int, url: string}> $patches Patches.
	 * @param string                                             $metric  Metric key.
	 * @param string                                             $active  Class drawn in colour.
	 * @param bool                                               $hidden  Shown only after a switch.
	 */
	private static function trend_panel( array $history, array $patches, string $metric, string $active, bool $hidden ): string {
		$index  = self::METRICS[ $metric ][0];
		$days   = array_keys( $history );
		$domain = self::trend_domain( $history, $index, 'winrate' === $metric );
		$grid   = '';
		$ticks  = '';
		foreach ( self::ticks( $domain[0], $domain[1] ) as $tick ) {
			$top    = 100 - self::share( $tick, $domain[0], $domain[1] );
			$grid  .= '<line x1="0" x2="1000" y1="' . self::coord( $top * 10 ) . '" y2="' . self::coord( $top * 10 ) . '"' . ( 'winrate' === $metric && 50.0 === $tick ? ' class="is-mid"' : '' ) . '/>';
			$ticks .= '<span class="hs-act-plot__y" style="top:' . self::coord( $top ) . '%">' . esc_html( HS_Arena_Class_Tiers_Format::percent( $tick, 0 ) ) . '</span>';
		}
		$marks = self::patch_marks( $days, $patches );
		$lines = '';
		$ends  = '';
		foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
			$points = array();
			foreach ( $days as $position => $day ) {
				if ( isset( $history[ $day ][ $key ] ) ) {
					$points[] = array( self::day_share( $days, $position ), 100 - self::share( $history[ $day ][ $key ][ $index ], $domain[0], $domain[1] ) );
				}
			}
			if ( array() === $points ) {
				continue;
			}
			$state = $key === $active ? ' is-active' : '';
			$line  = '<polyline class="hs-act-line' . $state . '" data-class="' . esc_attr( $key ) . '" points="' . esc_attr( self::points( $points ) ) . '"/>';
			// The coloured line is drawn last, above the grey ones.
			$lines = $key === $active ? $lines . $line : $line . $lines;
			$last  = end( $points );
			$ends .= '<span class="hs-act-end' . $state . '" data-class="' . esc_attr( $key ) . '" style="left:' . self::coord( $last[0] ) . '%;top:' . self::coord( $last[1] ) . '%"><i></i>' . self::crest( $key, 20 ) . '</span>';
		}
		return '<div class="hs-act-plot hs-act-plot--trend" data-metric="' . esc_attr( $metric ) . '" data-min="' . esc_attr( (string) $domain[0] ) . '" data-max="' . esc_attr( (string) $domain[1] ) . '"' . ( $hidden ? ' hidden' : '' ) . '>'
			. '<svg class="hs-act-plot__grid" viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">' . $grid . $marks[0] . $lines . '</svg>'
			. $ticks . $marks[1] . $ends . '</div>';
	}

	/**
	 * Vertical lines and labels of the patches released inside the shown days.
	 *
	 * @param string[]                                           $days    Days.
	 * @param list<array{version: string, at: int, url: string}> $patches Patches.
	 * @return array{0: string, 1: string} SVG lines, HTML labels.
	 */
	private static function patch_marks( array $days, array $patches ): array {
		$lines  = '';
		$labels = '';
		$first  = strtotime( $days[0] . ' 00:00:00 UTC' );
		$last   = strtotime( (string) end( $days ) . ' 00:00:00 UTC' );
		foreach ( $patches as $patch ) {
			$day = strtotime( wp_date( 'Y-m-d', $patch['at'] ) . ' 00:00:00 UTC' );
			if ( false === $day || false === $first || false === $last || $day <= $first || $day > $last ) {
				continue;
			}
			$x       = self::share( (float) $day, (float) $first, (float) $last );
			$lines  .= '<line class="is-patch" x1="' . self::coord( $x * 10 ) . '" x2="' . self::coord( $x * 10 ) . '" y1="0" y2="1000"/>';
			$labels .= '<span class="hs-act-patch" style="left:' . self::coord( $x ) . '%">Патч ' . esc_html( $patch['version'] ) . '</span>';
		}
		return array( $lines, $labels );
	}

	/**
	 * Range of a metric over the history.
	 *
	 * @param array<string, array<string, list<float>>> $history Days.
	 * @param int                                       $index   Figure index.
	 * @param bool                                      $around  Keep 50% inside the range (win rate).
	 * @return array{0: float, 1: float}
	 */
	private static function trend_domain( array $history, int $index, bool $around ): array {
		$values = $around ? array( 50.0 ) : array( 0.0 );
		foreach ( $history as $rows ) {
			foreach ( $rows as $row ) {
				$values[] = $row[ $index ];
			}
		}
		$step = self::step( max( $values ) - min( $values ) );
		return array( max( 0.0, floor( min( $values ) / $step ) * $step ), min( 100.0, ceil( ( max( $values ) + 0.5 ) / $step ) * $step ) );
	}

	/**
	 * One bar row.
	 *
	 * @param string $key   Class.
	 * @param string $state Extra class of the row.
	 * @param float  $left  Bar start, percent of the track.
	 * @param float  $width Bar width, percent of the track.
	 * @param string $value Printed value.
	 */
	private static function bar_row( string $key, string $state, float $left, float $width, string $value ): string {
		return '<li class="hs-act-bar' . ( '' === $state ? '' : ' ' . $state ) . '" data-class="' . esc_attr( $key ) . '">'
			. '<span class="hs-act-bar__name">' . self::crest( $key, 20 ) . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</span>'
			. '<span class="hs-act-bar__track"><span class="hs-act-bar__fill" style="left:' . self::coord( $left ) . '%;width:' . self::coord( $width ) . '%"></span></span>'
			. '<span class="hs-act-bar__value">' . esc_html( $value ) . '</span></li>';
	}

	/**
	 * Card of a bar chart.
	 *
	 * @param string $metric  Metric key.
	 * @param string $title   Title.
	 * @param string $note    One line under the title.
	 * @param string $rows    Bar rows.
	 * @param string $axis    Axis labels.
	 * @param bool   $diverge Bars grow from the middle.
	 */
	private static function bar_figure( string $metric, string $title, string $note, string $rows, string $axis, bool $diverge ): string {
		$id = 'hs-act-bars-' . $metric;
		return '<figure class="hs-act-card hs-act-bars-card" aria-labelledby="' . esc_attr( $id ) . '">'
			. '<figcaption><h3 id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h3><p>' . esc_html( $note ) . '</p></figcaption>'
			. '<ol class="hs-act-bars hs-act-bars--' . esc_attr( $metric ) . ( $diverge ? ' hs-act-bars--diverging' : '' ) . '">' . $rows . '</ol>'
			. '<div class="hs-act-bars__axis" aria-hidden="true">' . $axis . '</div></figure>';
	}

	/**
	 * Tick values of a range.
	 *
	 * @param float $min Range start.
	 * @param float $max Range end.
	 * @return list<float>
	 */
	private static function ticks( float $min, float $max ): array {
		$step  = self::step( $max - $min );
		$ticks = array();
		for ( $tick = ceil( $min / $step ) * $step; $tick <= $max + 0.001; $tick += $step ) {
			$ticks[] = round( $tick, 2 );
		}
		return $ticks;
	}

	/**
	 * Round step for about four to six ticks.
	 *
	 * @param float $range Range width.
	 */
	private static function step( float $range ): float {
		foreach ( array( 1.0, 2.0, 5.0, 10.0, 20.0 ) as $step ) {
			if ( $range / $step <= 6 ) {
				return $step;
			}
		}
		return 25.0;
	}

	/**
	 * Days that get a label: all of a short history, about one a week of a long one, and the last.
	 *
	 * @param string[] $days Days.
	 * @return array<int, string>
	 */
	private static function day_ticks( array $days ): array {
		$count = count( $days );
		$every = $count <= 8 ? 1 : (int) ceil( $count / 6 );
		$ticks = array();
		foreach ( $days as $index => $day ) {
			if ( 0 === ( $count - 1 - $index ) % $every ) {
				$ticks[ $index ] = $day;
			}
		}
		return $ticks;
	}

	/**
	 * Position of a day along the axis, by date, so a missed day leaves a gap.
	 *
	 * @param string[] $days  Days.
	 * @param int      $index Day index.
	 */
	public static function day_share( array $days, int $index ): float {
		$first = strtotime( $days[0] . ' 00:00:00 UTC' );
		$last  = strtotime( (string) end( $days ) . ' 00:00:00 UTC' );
		$day   = strtotime( $days[ $index ] . ' 00:00:00 UTC' );
		return false === $first || false === $last || false === $day ? 0.0 : self::share( (float) $day, (float) $first, (float) $last );
	}

	/**
	 * Percent position of a value inside a range, kept inside 0…100.
	 *
	 * @param float $value Value.
	 * @param float $min   Range start.
	 * @param float $max   Range end.
	 */
	private static function share( float $value, float $min, float $max ): float {
		return $max <= $min ? 0.0 : max( 0.0, min( 100.0, ( $value - $min ) / ( $max - $min ) * 100 ) );
	}

	/**
	 * SVG points of percent positions in a 1000×1000 box.
	 *
	 * @param list<array{0: float, 1: float}> $points Points.
	 */
	private static function points( array $points ): string {
		return implode( ' ', array_map( static fn( array $point ): string => self::coord( $point[0] * 10 ) . ',' . self::coord( $point[1] * 10 ), $points ) );
	}

	/**
	 * A coordinate with at most two decimals and a dot.
	 *
	 * @param float $value Coordinate.
	 */
	private static function coord( float $value ): string {
		$text = rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
		return '-0' === $text ? '0' : $text;
	}
}
