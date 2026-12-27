<?php
/**
 * Legend rank by day and results by class, drawn from the saved decks of a streamer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Two side sections of a profile. A section without confirmed data is left out. */
final class HS_Streamers_Charts extends HS_Archetypes_Render_Parts {

	/** Fewer games say nothing about a result. */
	public const MIN_GAMES = 5;

	/**
	 * Both sections for the selected decks.
	 *
	 * @param list<array<string,mixed>> $decks    Selected decks.
	 * @param bool                      $by_class List classes, or archetypes when one class is selected.
	 */
	public static function render( array $decks, bool $by_class ): string {
		return self::rank( $decks ) . self::breakdown( $decks, $by_class );
	}

	/**
	 * Best rank of every day. The scale is logarithmic: 20 to 10 matters as much as 2,000 to 1,000.
	 *
	 * @param list<array<string,mixed>> $decks Selected decks.
	 */
	private static function rank( array $decks ): string {
		$by_day = array();
		foreach ( $decks as $deck ) {
			$ranks = array_filter( array( $deck['peak'] ?? null, $deck['latest'] ?? null ), static fn( $rank ): bool => is_int( $rank ) && $rank >= 1 );
			if ( $ranks ) {
				$day            = gmdate( 'Y-m-d', (int) $deck['played'] );
				$by_day[ $day ] = min( array( $by_day[ $day ] ?? PHP_INT_MAX, ...$ranks ) );
			}
		}
		if ( ! $by_day ) {
			return '';
		}
		ksort( $by_day );
		$days = array_map( 'strval', array_keys( $by_day ) );
		$best = min( $by_day );
		$last = $days[ count( $days ) - 1 ];
		$html = '<section data-chart="rank">' . HS_Tool_Controls::section( 'Место в легенде', 'лучшее #' . self::number( $best ) );
		if ( count( $days ) < 2 ) {
			return $html . '<p class="hs-stream-day">#' . esc_html( self::number( $best ) . ' · ' . self::short_day( $last ) ) . '</p></section>';
		}
		$low   = log( $best );
		$high  = log( max( max( $by_day ), $best + 1 ) );
		$line  = array();
		$dots  = '';
		$index = 0;
		foreach ( $by_day as $day => $rank ) {
			$x      = self::day_share( $days, $index );
			$y      = self::share( log( $rank ), $low, $high );
			$line[] = self::coord( $x * 10 ) . ',' . self::coord( $y * 10 );
			$dots  .= '<i' . ( (string) $day === $last ? ' class="is-last"' : '' ) . ' style="left:' . self::coord( $x ) . '%;top:' . self::coord( $y ) . '%" title="' . esc_attr( self::short_day( (string) $day ) . ' · #' . self::number( $rank ) ) . '"></i>';
			++$index;
		}
		$first = $days[0];
		$text  = 'Место в легенде: с #' . $by_day[ $first ] . ' (' . self::short_day( $first ) . ') до #' . $by_day[ $last ] . ' (' . self::short_day( $last ) . '), лучшее #' . $best . '.';
		return $html . '<div class="hs-stream-plot"><svg viewBox="0 0 1000 1000" preserveAspectRatio="none" role="img" aria-label="' . esc_attr( $text ) . '">'
			. '<polyline points="' . esc_attr( implode( ' ', $line ) ) . '" vector-effect="non-scaling-stroke"/></svg>' . $dots . '</div>'
			. '<p class="hs-stream-days"><span>' . esc_html( self::short_day( $first ) . ' · #' . self::number( $by_day[ $first ] ) ) . '</span><span>' . esc_html( self::short_day( $last ) . ' · #' . self::number( $by_day[ $last ] ) ) . '</span></p></section>';
	}

	/**
	 * Results by class, or by archetype inside one class.
	 *
	 * @param list<array<string,mixed>> $decks    Selected decks.
	 * @param bool                      $by_class Group by class.
	 */
	private static function breakdown( array $decks, bool $by_class ): string {
		if ( ! $decks ) {
			return '';
		}
		$list = '';
		foreach ( array_slice( self::groups( $decks, $by_class ), 0, 11 ) as $row ) {
			$games = $row['wins'] + $row['losses'];
			$fact  = $games > 0
				? self::number( $games ) . ' ' . self::plural( $games, 'игра', 'игры', 'игр' )
				: self::number( $row['decks'] ) . ' ' . self::plural( $row['decks'], 'колода', 'колоды', 'колод' );
			$list .= '<li>' . ( $by_class ? self::crest( $row['class'], 28 ) : '' ) . '<b>' . esc_html( $row['label'] ) . '<small>' . esc_html( $fact ) . '</small></b>'
				. HS_Streamers_Parts::result( $row, 1 ) . '</li>';
		}
		return '<section data-chart="' . ( $by_class ? 'classes' : 'archetypes' ) . '">' . HS_Tool_Controls::section( $by_class ? 'Классы' : 'Архетипы' )
			. '<ul class="hs-stream-classes">' . $list . '</ul></section>';
	}

	/**
	 * Group decks by class or archetype and sort by games, then by decks.
	 *
	 * @param list<array<string,mixed>> $decks    Streamer decks.
	 * @param bool                      $by_class Group by class when true, else archetype.
	 * @return array<string,array{class:string,label:string,decks:int,wins:int,losses:int}>
	 */
	private static function groups( array $decks, bool $by_class ): array {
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
				return array( $b['wins'] + $b['losses'], $b['decks'] ) <=> array( $a['wins'] + $a['losses'], $a['decks'] );
			}
		);
		return $groups;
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
