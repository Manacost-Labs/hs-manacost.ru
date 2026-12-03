<?php
/**
 * Advertising slots: small SVG charts for the admin screens.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One series per chart, one hue, bars from a single baseline with a rounded
 * data end, a recessive grid and a tooltip for every day.
 */
final class HS_Ad_Slots_Admin_Chart {

	/** Bar chart canvas in viewBox units. */
	private const WIDTH  = 720;
	private const HEIGHT = 200;
	private const LEFT   = 44;
	private const BOTTOM = 24;
	private const TOP    = 10;

	/**
	 * Column chart of one measure by day, oldest day on the left.
	 *
	 * @param string                               $title Chart name, also its accessible name.
	 * @param list<array{day: string, value: int}> $days  Values by day, oldest first.
	 * @param string                               $unit  Word after the number in the tooltip.
	 */
	public static function bars( string $title, array $days, string $unit ): string {
		$count  = max( 1, count( $days ) );
		$max    = self::nice_max( array() === $days ? 0 : max( array_map( static fn( array $d ): int => $d['value'], $days ) ) );
		$plot_w = self::WIDTH - self::LEFT - 8;
		$plot_h = self::HEIGHT - self::BOTTOM - self::TOP;
		$band   = $plot_w / $count;
		$bar    = min( 24.0, max( 2.0, $band - 2 ) );
		$base   = self::TOP + $plot_h;
		$svg    = '';
		foreach ( array( 0, 0.5, 1 ) as $step ) {
			$y    = $base - $plot_h * $step;
			$svg .= '<line class="hs-ad-chart__grid" x1="' . self::LEFT . '" x2="' . ( self::WIDTH - 8 ) . '" y1="' . round( $y, 1 ) . '" y2="' . round( $y, 1 ) . '"/>'
				. '<text class="hs-ad-chart__axis" x="' . ( self::LEFT - 6 ) . '" y="' . round( $y + 4, 1 ) . '" text-anchor="end">' . esc_html( number_format_i18n( (int) round( $max * $step ) ) ) . '</text>';
		}
		foreach ( $days as $i => $day ) {
			$x     = self::LEFT + $band * $i + ( $band - $bar ) / 2;
			$h     = $max > 0 ? $plot_h * $day['value'] / $max : 0;
			$label = self::day_label( $day['day'] ) . ': ' . number_format_i18n( $day['value'] ) . ' ' . $unit;
			$svg  .= '<g class="hs-ad-chart__day" data-tip="' . esc_attr( $label ) . '"><title>' . esc_html( $label ) . '</title>'
				. '<rect class="hs-ad-chart__hit" x="' . round( self::LEFT + $band * $i, 1 ) . '" y="' . self::TOP . '" width="' . round( $band, 1 ) . '" height="' . round( $plot_h, 1 ) . '"/>';
			if ( $h > 0 ) {
				$svg .= '<path class="hs-ad-chart__bar" d="' . esc_attr( self::column( $x, $base, $bar, max( 1.5, $h ) ) ) . '"/>';
			}
			$svg .= '</g>';
			if ( self::show_tick( $i, $count ) ) {
				$svg .= '<text class="hs-ad-chart__axis" x="' . round( $x + $bar / 2, 1 ) . '" y="' . ( self::HEIGHT - 6 ) . '" text-anchor="middle">' . esc_html( self::day_label( $day['day'] ) ) . '</text>';
			}
		}
		$svg .= '<line class="hs-ad-chart__base" x1="' . self::LEFT . '" x2="' . ( self::WIDTH - 8 ) . '" y1="' . $base . '" y2="' . $base . '"/>';
		return '<figure class="hs-ad-chart"><figcaption>' . esc_html( $title ) . '</figcaption>'
			. '<div class="hs-ad-chart__box"><svg viewBox="0 0 ' . self::WIDTH . ' ' . self::HEIGHT . '" role="img" aria-label="' . esc_attr( $title ) . '">' . $svg . '</svg>'
			. '<div class="hs-ad-chart__tip" hidden></div></div></figure>';
	}

	/**
	 * Tiny trend line for a list row; nothing for an all-zero series.
	 *
	 * @param int[] $values Values, oldest first.
	 */
	public static function sparkline( array $values ): string {
		$max = array() === $values ? 0 : max( $values );
		if ( $max < 1 || count( $values ) < 2 ) {
			return '<span class="hs-ad-spark is-empty" aria-hidden="true"></span>';
		}
		$w      = 96;
		$h      = 24;
		$step   = $w / ( count( $values ) - 1 );
		$points = array();
		foreach ( $values as $i => $value ) {
			$points[] = round( $i * $step, 1 ) . ',' . round( $h - 2 - ( $h - 4 ) * $value / $max, 1 );
		}
		$last = explode( ',', (string) end( $points ) );
		return '<svg class="hs-ad-spark" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" aria-hidden="true" focusable="false">'
			. '<polyline points="' . esc_attr( implode( ' ', $points ) ) . '"/><circle cx="' . esc_attr( $last[0] ) . '" cy="' . esc_attr( $last[1] ) . '" r="2.5"/></svg>';
	}

	/**
	 * Rounded top end, square at the baseline.
	 *
	 * @param float $x    Left edge.
	 * @param float $base Baseline.
	 * @param float $w    Width.
	 * @param float $h    Height.
	 */
	private static function column( float $x, float $base, float $w, float $h ): string {
		$r = min( 4.0, $w / 2, $h );
		$t = $base - $h;
		return sprintf(
			'M%1$.1f %2$.1fV%3$.1fQ%1$.1f %4$.1f %5$.1f %4$.1fH%6$.1fQ%7$.1f %4$.1f %7$.1f %3$.1fV%2$.1fZ',
			$x,
			$base,
			$t + $r,
			$t,
			$x + $r,
			$x + $w - $r,
			$x + $w
		);
	}

	/**
	 * Round axis maximum: 1, 2 or 5 times a power of ten.
	 *
	 * @param int $max Largest value.
	 */
	private static function nice_max( int $max ): int {
		if ( $max <= 4 ) {
			return 4;
		}
		$power = 10 ** (int) floor( log10( $max ) );
		foreach ( array( 1, 2, 5, 10 ) as $factor ) {
			if ( $max <= $factor * $power ) {
				return $factor * $power;
			}
		}
		return 10 * $power;
	}

	/**
	 * About six date labels whatever the period, always the last day.
	 *
	 * @param int $i     Day index.
	 * @param int $count Number of days.
	 */
	private static function show_tick( int $i, int $count ): bool {
		$every = max( 1, (int) ceil( $count / 6 ) );
		return $i === $count - 1 || ( 0 === ( $count - 1 - $i ) % $every && $count - 1 - $i >= $every / 2 );
	}

	/**
	 * «3 дек» for a Y-m-d day.
	 *
	 * @param string $day Day.
	 */
	public static function day_label( string $day ): string {
		return (string) wp_date( 'j M', (int) strtotime( $day . ' 12:00:00' ) );
	}
}
