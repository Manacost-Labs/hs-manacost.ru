<?php
/**
 * Arena class tier list: charts built on the server.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bars are HTML, lines are an SVG stretched to the box (1–3px through non-scaling strokes) with HTML
 * labels, so text never scales with the chart.
 */
final class HS_Arena_Class_Tiers_Charts {

	/** Named days that fit under a chart; a phone hides every second one. */
	private const DAY_LABELS = 6;

	/**
	 * Shared scale of the win rate bars: whole percents around every class and 50%.
	 *
	 * @param array<string, list<float>> $classes Classes.
	 * @return array{0: float, 1: float}
	 */
	public static function axis( array $classes ): array {
		$values = array( 50.0, ...array_column( $classes, 0 ) );
		return array( floor( min( $values ) ) - 0.5, ceil( max( $values ) ) + 0.5 );
	}

	/**
	 * Win rate as a bar left or right of 50%.
	 *
	 * @param float                     $winrate Win rate.
	 * @param array{0: float, 1: float} $axis    Scale from axis().
	 */
	public static function track( float $winrate, array $axis ): string {
		$middle = self::share( 50, $axis[0], $axis[1] );
		$end    = self::share( $winrate, $axis[0], $axis[1] );
		return '<span class="hs-act-track" style="--mid:' . self::coord( $middle ) . '%"><i class="' . ( $end >= $middle ? 'is-up' : 'is-down' ) . '" style="left:' . self::coord( min( $middle, $end ) ) . '%;width:' . self::coord( abs( $end - $middle ) ) . '%"></i></span>';
	}

	/**
	 * Win rate line of one class for its row. Each row has its own scale, at least six points high, so a
	 * day-to-day wobble of a few tenths stays flat.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 * @param string                                    $key     Class.
	 */
	public static function spark( array $history, string $key ): string {
		$values = self::values( $history, $key );
		if ( count( $values ) < 2 ) {
			return '';
		}
		$mean = array_sum( $values ) / count( $values );
		$low  = min( min( $values ), $mean - 3 ) - 0.5;
		$high = max( max( $values ), $mean + 3 ) + 0.5;
		return '<span class="hs-act-spark" aria-hidden="true"><svg viewBox="0 0 1000 1000" preserveAspectRatio="none" focusable="false"><polyline points="'
			. esc_attr( self::points( array_keys( $history ), $values, $low, $high ) ) . '"/></svg></span>';
	}

	/**
	 * Win rate lines of every class, printed once. The charts of trends() draw them by reference: eleven
	 * charts with eleven lines each would make the page several times heavier. Looks that a reference does
	 * not pass on stay in the attributes.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 */
	public static function lines( array $history ): string {
		if ( count( $history ) < 2 ) {
			return '';
		}
		$scale = self::scale( $history );
		$lines = '';
		foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
			$values = self::values( $history, $key );
			if ( count( $values ) > 1 ) {
				$lines .= '<polyline id="hs-act-line-' . esc_attr( $key ) . '" points="' . esc_attr( self::points( array_keys( $history ), $values, $scale[0], $scale[1] ) ) . '" fill="none" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>';
			}
		}
		return '<svg class="hs-act-lines" width="0" height="0" aria-hidden="true" focusable="false"><defs><g id="hs-act-lines">' . $lines . '</g></defs></svg>';
	}

	/**
	 * Win rate by day, a chart per class: its line in colour over the grey lines of the others.
	 *
	 * @param array<string, array<string, list<float>>>          $history Days, oldest first.
	 * @param list<array{version: string, at: int, url: string}> $patches Patches, newest first.
	 * @return array<string, string> Charts by class; none for a class without two days.
	 */
	public static function trends( array $history, array $patches ): array {
		if ( count( $history ) < 2 ) {
			return array();
		}
		$days   = array_keys( $history );
		$scale  = self::scale( $history );
		$marks  = self::patch_marks( $days, $patches );
		$grid   = '';
		$labels = '';
		foreach ( self::ticks( $scale[0], $scale[1] ) as $tick ) {
			$top     = 100 - self::share( $tick, $scale[0], $scale[1] );
			$grid   .= '<line x1="0" x2="1000" y1="' . self::coord( $top * 10 ) . '" y2="' . self::coord( $top * 10 ) . '"' . ( 50.0 === $tick ? ' class="is-mid"' : '' ) . '/>';
			$labels .= '<span class="hs-act-trend__y" style="top:' . self::coord( $top ) . '%">' . esc_html( HS_Arena_Class_Tiers_Format::percent( $tick, 0 ) ) . '</span>';
		}
		$spare = false;
		foreach ( array_reverse( self::day_ticks( $days ), true ) as $index => $day ) {
			$labels .= '<span class="hs-act-trend__x' . ( $spare ? ' is-spare' : '' ) . '" style="left:' . self::coord( self::day_share( $days, $index ) ) . '%">' . esc_html( HS_Arena_Class_Tiers_Format::short_day( $day ) ) . '</span>';
			$spare   = ! $spare;
		}
		$span   = ' с ' . HS_Arena_Class_Tiers_Format::long_day( $days[0] ) . ' по ' . HS_Arena_Class_Tiers_Format::long_day( (string) end( $days ) );
		$charts = array();
		foreach ( array_keys( HS_Arena_Class_Tiers_Data::CLASSES ) as $key ) {
			$values = self::values( $history, $key );
			if ( count( $values ) < 2 ) {
				continue;
			}
			$words          = HS_Arena_Class_Tiers_Data::name( $key ) . ': процент побед по дням' . $span . ', от ' . HS_Arena_Class_Tiers_Format::percent( min( $values ) ) . ' до ' . HS_Arena_Class_Tiers_Format::percent( max( $values ) ) . $marks[2];
			$charts[ $key ] = '<figure class="hs-act-trend" role="img" aria-label="' . esc_attr( $words ) . '">' . $marks[1]
				. '<div class="hs-act-trend__plot"><svg viewBox="0 0 1000 1000" preserveAspectRatio="none" focusable="false">' . $grid . $marks[0]
				. '<use href="#hs-act-lines"/><use class="is-active" href="#hs-act-line-' . esc_attr( $key ) . '"/></svg>' . $labels . '</div></figure>';
		}
		return $charts;
	}

	/**
	 * Win rates of a class by the position of the day.
	 *
	 * @param array<string, array<string, list<float>>> $history Days, oldest first.
	 * @param string                                    $key     Class.
	 * @return array<int, float>
	 */
	private static function values( array $history, string $key ): array {
		$values = array();
		foreach ( array_values( $history ) as $index => $rows ) {
			if ( isset( $rows[ $key ] ) ) {
				$values[ $index ] = $rows[ $key ][0];
			}
		}
		return $values;
	}

	/**
	 * Vertical lines and labels of the patches released inside the shown days.
	 *
	 * @param string[]                                           $days    Days.
	 * @param list<array{version: string, at: int, url: string}> $patches Patches.
	 * @return array{0: string, 1: string, 2: string} SVG lines, HTML labels, the same in words.
	 */
	private static function patch_marks( array $days, array $patches ): array {
		$lines  = '';
		$labels = '';
		$words  = '';
		$first  = strtotime( $days[0] . ' 00:00:00 UTC' );
		$last   = strtotime( (string) end( $days ) . ' 00:00:00 UTC' );
		foreach ( $patches as $patch ) {
			$date = (string) wp_date( 'Y-m-d', $patch['at'] );
			$day  = strtotime( $date . ' 00:00:00 UTC' );
			if ( false === $day || false === $first || false === $last || $day <= $first || $day > $last ) {
				continue;
			}
			$x       = self::share( (float) $day, (float) $first, (float) $last );
			$lines  .= '<line class="is-mid" x1="' . self::coord( $x * 10 ) . '" x2="' . self::coord( $x * 10 ) . '" y1="0" y2="1000"/>';
			$labels .= '<span class="hs-act-patch" style="--x:' . self::coord( $x ) . '%">Патч ' . esc_html( $patch['version'] ) . '</span>';
			$words  .= ', патч ' . $patch['version'] . ' от ' . HS_Arena_Class_Tiers_Format::long_day( $date );
		}
		return array( $lines, $labels, $words );
	}

	/**
	 * Win rate range of every class over the days, with 50% inside.
	 *
	 * @param array<string, array<string, list<float>>> $history Days.
	 * @return array{0: float, 1: float}
	 */
	private static function scale( array $history ): array {
		$values = array( 50.0 );
		foreach ( $history as $rows ) {
			array_push( $values, ...array_column( $rows, 0 ) );
		}
		$step = self::step( max( $values ) - min( $values ) );
		return array( max( 0.0, floor( min( $values ) / $step ) * $step ), min( 100.0, ceil( ( max( $values ) + 0.5 ) / $step ) * $step ) );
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
	 * Days that get a label, evenly from the last one back.
	 *
	 * @param string[] $days Days.
	 * @return array<int, string>
	 */
	private static function day_ticks( array $days ): array {
		$count = count( $days );
		$every = (int) ceil( $count / self::DAY_LABELS );
		return array_filter( $days, static fn( int $index ): bool => 0 === ( $count - 1 - $index ) % $every, ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Position of a day along the axis, by date, so a missed day leaves a gap.
	 *
	 * @param string[] $days  Days.
	 * @param int      $index Day index.
	 */
	private static function day_share( array $days, int $index ): float {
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
	 * SVG points of a line in a 1000×1000 box.
	 *
	 * @param string[]          $days   Days.
	 * @param array<int, float> $values Values by the position of the day.
	 * @param float             $low    Lower edge.
	 * @param float             $high   Upper edge.
	 */
	private static function points( array $days, array $values, float $low, float $high ): string {
		$points = array();
		foreach ( $values as $index => $value ) {
			$points[] = self::coord( self::day_share( $days, $index ) * 10 ) . ',' . self::coord( 1000 - self::share( $value, $low, $high ) * 10 );
		}
		return implode( ' ', $points );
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
