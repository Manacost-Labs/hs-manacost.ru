<?php
/**
 * Line charts of a ladder player, built on the server.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** The line is an SVG stretched to the box; points, grid and captions are HTML, so text keeps its size. */
final class HS_Leaderboards_Chart {
	/** Places a grid line may stand at. */
	private const PLACES = array( 1, 2, 3, 5, 10, 20, 30, 50, 100, 200, 300, 500, 1000, 2000, 3000, 5000, 10000, 20000, 30000, 50000, 100000 );
	/** Closest grid lines, in percent of the height. */
	private const GAP = 14;

	/**
	 * Plot of places (better is higher, logarithmic: 20 to 10 matters as much as 2,000 to 1,000) or of ratings.
	 *
	 * @param list<array{x:float,value:float,tip:string,gap?:bool}> $points Ordered points; «gap» starts a new line.
	 * @param bool                                                  $rated  Values are ratings.
	 * @param string                                                $text   Description for a screen reader.
	 * @param string[]                                              $ends   Captions of the first and the last point.
	 */
	public static function plot( array $points, bool $rated, string $text, array $ends ): string {
		$values = array_column( $points, 'value' );
		if ( ! $points || ! $values ) {
			return '';
		}
		$scale = $rated ? self::rating_scale( min( $values ), max( $values ) ) : self::place_scale( (int) min( $values ), (int) max( $values ) );
		$first = $points[0]['x'];
		$width = max( 1.0, $points[ count( $points ) - 1 ]['x'] - $first );
		$grid  = '';
		foreach ( $scale['ticks'] as $tick => $top ) {
			$grid .= '<span style="top:' . self::coord( $top ) . '%">' . esc_html( HS_Archetypes_Render_Parts::number( $tick ) ) . '</span>';
		}
		$lines = array( array() );
		$dots  = '';
		foreach ( $points as $point ) {
			$x     = ( $point['x'] - $first ) / $width * 100;
			$y     = ( $scale['top'] )( $point['value'] );
			$dots .= '<i style="left:' . self::coord( $x ) . '%;top:' . self::coord( $y ) . '%" data-tip="' . esc_attr( $point['tip'] ) . '"></i>';
			if ( ! empty( $point['gap'] ) ) {
				$lines[] = array();
			}
			$lines[ count( $lines ) - 1 ][] = array( $x * 10, $y * 10 );
		}
		$svg = '';
		foreach ( $lines as $line ) {
			$svg .= self::line( $line );
		}
		return '<div class="lb-plot"><div class="lb-plot__grid" aria-hidden="true">' . $grid . '</div>'
			. '<div class="lb-plot__box"><svg viewBox="0 0 1000 1000" preserveAspectRatio="none" role="img" aria-label="' . esc_attr( $text ) . '">' . $svg . '</svg>'
			. $dots . '<b class="lb-plot__tip" aria-hidden="true" hidden></b></div>'
			. '<p class="lb-plot__ends" aria-hidden="true"><span>' . esc_html( $ends[0] ) . '</span><span>' . esc_html( $ends[1] ) . '</span></p></div>';
	}

	/**
	 * One continuous line with the area under it.
	 *
	 * @param list<array{0:float,1:float}> $line Points in the units of the picture.
	 */
	private static function line( array $line ): string {
		if ( count( $line ) < 2 ) {
			return '';
		}
		$path = implode( ' ', array_map( static fn( array $point ): string => self::coord( $point[0] ) . ',' . self::coord( $point[1] ), $line ) );
		return '<polygon points="' . esc_attr( self::coord( $line[0][0] ) . ',1000 ' . $path . ' ' . self::coord( $line[ count( $line ) - 1 ][0] ) . ',1000' ) . '"/>'
			. '<polyline points="' . esc_attr( $path ) . '" vector-effect="non-scaling-stroke"/>';
	}

	/**
	 * Logarithmic scale between the nearest round places.
	 *
	 * @param int $best  Smallest place.
	 * @param int $worst Largest place.
	 * @return array{ticks:array<int,float>,top:callable(float):float}
	 */
	private static function place_scale( int $best, int $worst ): array {
		$low  = 1;
		$high = $worst;
		foreach ( self::PLACES as $place ) {
			$low = $place <= $best ? $place : $low;
			if ( $place >= $worst && $place > $low ) {
				$high = $place;
				break;
			}
		}
		$span  = log( max( $high, $low + 1 ) / $low );
		$top   = static fn( float $value ): float => max( 0.0, min( 100.0, log( max( 1.0, $value ) / $low ) / $span * 100 ) );
		$ticks = array( $low => 0.0 );
		$last  = 0.0;
		foreach ( self::PLACES as $place ) {
			$at = $top( $place );
			if ( $place > $low && $place < $high && $at - $last >= self::GAP && 100 - $at >= self::GAP ) {
				$ticks[ $place ] = $at;
				$last            = $at;
			}
		}
		$ticks[ $high ] = 100.0;
		return compact( 'ticks', 'top' );
	}

	/**
	 * Linear scale with round steps.
	 *
	 * @param float $low  Smallest rating.
	 * @param float $high Largest rating.
	 * @return array{ticks:array<int,float>,top:callable(float):float}
	 */
	private static function rating_scale( float $low, float $high ): array {
		$raw   = max( 1.0, ( $high - $low ) / 4 );
		$unit  = 10 ** floor( log10( $raw ) );
		$step  = $unit * ( $raw / $unit <= 1 ? 1 : ( $raw / $unit <= 2 ? 2 : ( $raw / $unit <= 5 ? 5 : 10 ) ) );
		$from  = floor( $low / $step ) * $step;
		$to    = max( $from + $step, ceil( $high / $step ) * $step );
		$top   = static fn( float $value ): float => max( 0.0, min( 100.0, ( $to - $value ) / ( $to - $from ) * 100 ) );
		$ticks = array();
		for ( $value = $to; $value >= $from; $value -= $step ) {
			$ticks[ (int) $value ] = $top( $value );
		}
		return compact( 'ticks', 'top' );
	}

	/**
	 * Coordinate with a dot and at most two decimals.
	 *
	 * @param float $value Number.
	 */
	private static function coord( float $value ): string {
		return (string) round( $value, 2 );
	}
}
