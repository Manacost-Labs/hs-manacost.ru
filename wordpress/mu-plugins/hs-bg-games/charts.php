<?php
/**
 * Battlegrounds games: key figures and per-turn charts of one game.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server-rendered charts: marks in a stretched SVG (non-scaling 2px lines), axis text in
 * HTML so it never scales with the plot. Every chart has a table view; hover adds a
 * per-turn tooltip (games.js). Colors are the validated categorical slots 1–3 (games.css).
 */
final class HS_BG_Games_Charts {

	/**
	 * Key figures and the chart grid, or an empty string for games stored before the series existed.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function section( array $game ): string {
		$series = is_array( $game['series'] ?? null ) ? $game['series'] : array();
		$stats  = self::ints( $series['stats'] ?? null );
		if ( array() === $stats || max( $stats ) < 1 ) {
			return '';
		}
		$charts = self::power( $stats, is_array( $game['tiers'] ) ? $game['tiers'] : array() )
			. self::health( $series, HS_BG_Games_Render::hero_name( $game ) )
			. self::powers( $series, is_string( $game['power'] ?? null ) ? $game['power'] : '' )
			. self::economy( $series )
			. self::damage( $series );
		return '<section class="hs-bgg-section" id="stats"><h2 class="hs-bgg-section__title">Статистика партии</h2>'
			. HS_BG_Games_Figures::figures( $series, $stats ) . HS_BG_Games_Figures::offered( $series, (string) $game['hero'] ) . '<div class="hs-bgg-charts">' . $charts . '</div></section>';
	}

	/**
	 * Board strength by turn on a logarithmic axis, with the tavern upgrades marked.
	 *
	 * @param array<int, int>   $stats Strength per turn.
	 * @param array<int, mixed> $tiers Stored tiers.
	 * @phpstan-param non-empty-list<int> $stats
	 */
	private static function power( array $stats, array $tiers ): string {
		$turns = count( $stats );
		$top   = (int) ceil( log10( max( 10, max( $stats ) ) ) );
		$y     = static fn( int $value ): float => log10( max( 1, $value ) ) / $top * 100;
		$ticks = array();
		for ( $power = 0; $power <= $top; $power++ ) {
			$ticks[ (int) ( 10 ** $power ) ] = $power / $top * 100;
		}
		$marks = '';
		foreach ( $tiers as $tier ) {
			if ( ! is_array( $tier ) ) {
				continue;
			}
			$from = (int) $tier['from'];
			if ( (int) $tier['tier'] >= 2 && $from >= 1 && $from <= $turns && (int) $tier['to'] >= $from ) {
				$marks .= '<span class="hs-bgg-plot__mark" style="left:' . self::pct( self::x( $from, $turns ) ) . '%">'
					. '<img src="' . esc_url( HS_BG_Games_Page::asset( 'tier' . (int) $tier['tier'] . '.webp' ) ) . '" alt="" width="17" height="18" decoding="async"></span>';
			}
		}
		$points = array();
		foreach ( $stats as $index => $value ) {
			$points[] = array( self::x( $index + 1, $turns ), $y( $value ) );
		}
		$last = array( self::x( $turns, $turns ), $y( $stats[ $turns - 1 ] ) );
		$plot = '<svg viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
			. self::grid( $ticks ) . '<path class="hs-bgg-plot__fill" d="' . esc_attr( self::path( $points, true ) ) . '"/>'
			. '<path class="hs-bgg-plot__line hs-bgg-s1" d="' . esc_attr( self::path( $points, false ) ) . '"/></svg>'
			. $marks . '<span class="hs-bgg-plot__dot hs-bgg-s1" style="left:' . self::pct( $last[0] ) . '%;bottom:' . self::pct( $last[1] ) . '%"></span>'
			. self::line_hits( $turns, static fn( int $turn ): string => "Ход {$turn}\nСила стола: " . self::number( $stats[ $turn - 1 ] ) );
		$rows = array();
		foreach ( $stats as $index => $value ) {
			$rows[] = array( (string) ( $index + 1 ), self::number( $value ) );
		}
		return self::frame(
			'Сила стола',
			'Сумма атаки и здоровья существ в конце хода, логарифмическая шкала. Щиты — повышения таверны.',
			self::plot( $plot, self::axis_labels( $ticks, true ), $turns, true ),
			'',
			self::table( array( 'Ход', 'Сила стола' ), $rows ),
			'wide'
		);
	}

	/**
	 * Health (with armor) of the hero and the seven rivals by turn.
	 *
	 * @param array<string, mixed> $series Stored series.
	 * @param string               $hero   Hero name.
	 */
	private static function health( array $series, string $hero ): string {
		$mine   = self::ints( $series['hp'] ?? null );
		$rivals = array_map( array( self::class, 'ints' ), is_array( $series['rivals'] ?? null ) ? $series['rivals'] : array() );
		$turns  = count( $mine );
		if ( $turns < 2 ) {
			return '';
		}
		$top   = (int) ( ceil( max( 10, max( $mine ), ...array_map( static fn( array $row ): int => array() === $row ? 0 : max( $row ), $rivals ) ) / 10 ) * 10 );
		$y     = static fn( int $value ): float => min( 100, $value / $top * 100 );
		$ticks = array();
		for ( $value = 0; $value <= $top; $value += $top > 60 ? 20 : 10 ) {
			$ticks[ $value ] = $value / $top * 100;
		}
		$paths = '';
		foreach ( $rivals as $row ) {
			$points = array();
			foreach ( array_slice( $row, 0, $turns ) as $index => $value ) {
				$points[] = array( self::x( $index + 1, $turns ), $y( $value ) );
			}
			$paths .= '<path class="hs-bgg-plot__line hs-bgg-plot__line--muted" d="' . esc_attr( self::path( $points, false ) ) . '"/>';
		}
		$points = array();
		foreach ( $mine as $index => $value ) {
			$points[] = array( self::x( $index + 1, $turns ), $y( $value ) );
		}
		$last   = array( self::x( $turns, $turns ), $y( $mine[ $turns - 1 ] ) );
		$plot   = '<svg viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">' . self::grid( $ticks ) . $paths
			. '<path class="hs-bgg-plot__line hs-bgg-s1" d="' . esc_attr( self::path( $points, false ) ) . '"/></svg>'
			. '<span class="hs-bgg-plot__dot hs-bgg-s1" style="left:' . self::pct( $last[0] ) . '%;bottom:' . self::pct( $last[1] ) . '%"></span>'
			. self::line_hits(
				$turns,
				static function ( int $turn ) use ( $mine, $rivals, $hero ): string {
					$alive = array_filter( array_map( static fn( array $row ): int => $row[ $turn - 1 ] ?? 0, $rivals ) );
					return "Ход {$turn}\n{$hero}: " . $mine[ $turn - 1 ] . ( array() === $alive ? '' : "\nСоперники: " . min( $alive ) . '–' . max( $alive ) );
				}
			);
		$legend = '<ul class="hs-bgg-legend"><li><span class="hs-bgg-key hs-bgg-key--line hs-bgg-s1"></span>' . esc_html( $hero ) . '</li>'
			. '<li><span class="hs-bgg-key hs-bgg-key--line hs-bgg-key--muted"></span>Соперники</li></ul>';
		$rows   = array();
		foreach ( $mine as $index => $value ) {
			$rows[] = array( (string) ( $index + 1 ), (string) $value );
		}
		return self::frame( 'Здоровье и броня', 'Герой партии и семь соперников по ходам.', self::plot( $plot, self::axis_labels( $ticks, false ), $turns, true ), $legend, self::table( array( 'Ход', $hero ), $rows ), '' );
	}

	/**
	 * Purchases, sales and rerolls per turn as grouped columns.
	 *
	 * @param array<string, mixed> $series Stored series.
	 */
	private static function economy( array $series ): string {
		return self::columns(
			$series,
			array(
				'bought'  => 'Куплено',
				'sold'    => 'Продано',
				'rerolls' => 'Рероллы',
			),
			array( 'Покупки, продажи и рероллы', 'Сколько существ куплено и продано и сколько раз обновлена таверна на каждом ходу.' ),
			''
		);
	}

	/**
	 * Hero power uses per turn, with the hero power card above the plot.
	 *
	 * @param array<string, mixed> $series Stored series.
	 * @param string               $power  Most used hero power card, or ''.
	 */
	private static function powers( array $series, string $power ): string {
		$uses = self::ints( $series['powers'] ?? null );
		if ( array() === $uses || array_sum( $uses ) < 1 ) {
			return '';
		}
		$total = array_sum( $uses );
		$turns = count( array_filter( $uses ) );
		$card  = '';
		if ( '' !== $power ) {
			$name = HS_BG_Games_Catalog::name( $power );
			$name = '' === $name ? 'Сила героя' : $name;
			$card = '<p class="hs-bgg-power" data-card="' . esc_attr( $power ) . '"' . HS_BG_Games_Render::hq( $power ) . ' tabindex="0"><span class="hs-bgg-crop hs-bgg-power__art"><img src="' . esc_url( HS_BG_Games_Render::art( $power ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>'
				. '<span class="hs-bgg-power__name">' . esc_html( $name ) . '</span></p>';
		}
		return self::columns(
			$series,
			array( 'powers' => 'Сила героя' ),
			array( 'Сила героя по ходам', 'Нажата ' . HS_BG_Games_Figures::times( $total ) . ' за ' . $turns . ' ' . HS_BG_Games_Figures::plural( $turns, 'ход', 'хода', 'ходов' ) . ': сколько раз за каждый ход.' ),
			$card
		);
	}

	/**
	 * Per-turn columns of one or more series; several series are grouped and get a legend.
	 *
	 * @param array<string, mixed>        $series Stored series.
	 * @param array<string, string>       $names  Series key => name, in color slot order.
	 * @param array{0: string, 1: string} $text Title and note.
	 * @param string                      $head   Markup above the plot.
	 */
	private static function columns( array $series, array $names, array $text, string $head ): string {
		$values = array_map( static fn( string $key ): array => self::ints( $series[ $key ] ?? null ), array_combine( array_keys( $names ), array_keys( $names ) ) );
		$first  = reset( $values );
		$turns  = false === $first ? 0 : count( $first );
		$top    = max( 1, ...array_values( array_map( static fn( array $row ): int => array() === $row ? 0 : max( $row ), $values ) ) );
		$step   = $top > 5 ? max( 5, (int) ( ceil( $top / 4 / 5 ) * 5 ) ) : 1;
		$top    = (int) ( ceil( $top / $step ) * $step );
		if ( $turns < 2 ) {
			return '';
		}
		$ticks = array();
		for ( $value = 0; $value <= $top; $value += $step ) {
			$ticks[ $value ] = $value / $top * 100;
		}
		$columns = '';
		$rows    = array();
		for ( $turn = 1; $turn <= $turns; $turn++ ) {
			$bars = '';
			$tip  = "Ход {$turn}";
			$row  = array( (string) $turn );
			$slot = 1;
			foreach ( $names as $key => $name ) {
				$value = $values[ $key ][ $turn - 1 ] ?? 0;
				$bars .= '<span class="hs-bgg-bar hs-bgg-s' . $slot . '" style="height:' . self::pct( $value / $top * 100 ) . '%"></span>';
				$tip  .= "\n{$name}: {$value}";
				$row[] = (string) $value;
				++$slot;
			}
			$columns .= '<li data-tip="' . esc_attr( $tip ) . '">' . $bars . '</li>';
			$rows[]   = $row;
		}
		$plot   = '<svg viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-hidden="true" focusable="false">' . self::grid( $ticks ) . '</svg>'
			. '<ol class="hs-bgg-cols" style="--hs-bgg-turns:' . $turns . '">' . $columns . '</ol>';
		$legend = '';
		if ( count( $names ) > 1 ) {
			$slot = 1;
			foreach ( $names as $name ) {
				$legend .= '<li><span class="hs-bgg-key hs-bgg-s' . $slot . '"></span>' . esc_html( $name ) . '</li>';
				++$slot;
			}
			$legend = '<ul class="hs-bgg-legend">' . $legend . '</ul>';
		}
		return self::frame( $text[0], $text[1], self::plot( $plot, self::axis_labels( $ticks, false ), $turns, false ), $head . $legend, self::table( array_merge( array( 'Ход' ), array_values( $names ) ), $rows ), '' );
	}

	/**
	 * Minions that dealt the most damage in combat.
	 *
	 * @param array<string, mixed> $series Stored series.
	 */
	private static function damage( array $series ): string {
		$rows = array();
		foreach ( is_array( $series['damage'] ?? null ) ? $series['damage'] : array() as $row ) {
			if ( is_array( $row ) && is_string( $row[0] ?? null ) && is_int( $row[1] ?? null ) && $row[1] > 0 ) {
				$rows[] = array( $row[0], $row[1] );
			}
		}
		if ( array() === $rows ) {
			return '';
		}
		$top   = $rows[0][1];
		$items = '';
		$table = array();
		foreach ( array_slice( $rows, 0, 6 ) as list( $card, $value ) ) {
			$name    = HS_BG_Games_Catalog::name( $card );
			$name    = '' === $name ? 'Существо' : $name;
			$items  .= '<li data-card="' . esc_attr( HS_BG_Games_Render::preview( $card ) ) . '"' . HS_BG_Games_Render::hq( HS_BG_Games_Render::preview( $card ) ) . '><span class="hs-bgg-crop hs-bgg-hbar__art"><img src="' . esc_url( HS_BG_Games_Render::art( $card ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>'
				. '<span class="hs-bgg-hbar__name">' . esc_html( $name ) . '</span>'
				. '<span class="hs-bgg-hbar__track"><span class="hs-bgg-hbar__bar hs-bgg-s1" style="width:' . self::pct( max( 1.5, $value / $top * 100 ) ) . '%"></span><span class="hs-bgg-hbar__value">' . esc_html( self::number( $value ) ) . '</span></span></li>';
			$table[] = array( $name, self::number( $value ) );
		}
		return self::frame( 'Больше всего урона', 'Урон существ в боях за всю игру; золотые копии считаются вместе с обычными.', '<ol class="hs-bgg-hbars">' . $items . '</ol>', '', self::table( array( 'Существо', 'Урон' ), $table ), '' );
	}

	/**
	 * Chart card: title, note, plot, legend and the table view.
	 *
	 * @param string $title  Title.
	 * @param string $note   Subtitle.
	 * @param string $plot   Plot markup.
	 * @param string $legend Legend markup.
	 * @param string $table  Table markup.
	 * @param string $size   wide|''.
	 */
	private static function frame( string $title, string $note, string $plot, string $legend, string $table, string $size ): string {
		return '<figure class="hs-bgg-chart' . ( '' !== $size ? ' hs-bgg-chart--' . esc_attr( $size ) : '' ) . '"><figcaption><span class="hs-bgg-chart__title">' . esc_html( $title ) . '</span>'
			. '<span class="hs-bgg-chart__note">' . esc_html( $note ) . '</span></figcaption>' . $legend . $plot
			. '<details class="hs-bgg-chart__table"><summary>Таблица</summary>' . $table . '</details></figure>';
	}

	/**
	 * Plot frame: y labels, the marks and turn labels.
	 *
	 * @param string $marks  Marks markup.
	 * @param string $y      Y labels markup.
	 * @param int    $turns  Turn count.
	 * @param bool   $points Whether turns are points (lines) or bands (columns).
	 */
	private static function plot( string $marks, string $y, int $turns, bool $points ): string {
		$labels = '';
		$step   = $turns > 16 ? 3 : ( $turns > 9 ? 2 : 1 );
		for ( $turn = 1; $turn <= $turns; $turn += $step ) {
			$left    = $points ? self::x( $turn, $turns ) : ( $turn - 0.5 ) / $turns * 100;
			$labels .= '<span style="left:' . self::pct( $left ) . '%">' . $turn . '</span>';
		}
		return '<div class="hs-bgg-plot"><div class="hs-bgg-plot__y" aria-hidden="true">' . $y . '</div>'
			. '<div class="hs-bgg-plot__area">' . $marks . '<span class="hs-bgg-plot__cross" hidden></span></div>'
			. '<div class="hs-bgg-plot__x" aria-hidden="true">' . $labels . '<span class="hs-bgg-plot__unit">ход</span></div></div>';
	}

	/**
	 * Transparent per-turn hover bands for line charts.
	 *
	 * @param int      $turns Turn count.
	 * @param callable $tip   Tooltip text of a turn.
	 */
	private static function line_hits( int $turns, callable $tip ): string {
		$html = '<span class="hs-bgg-plot__hits">';
		for ( $turn = 1; $turn <= $turns; $turn++ ) {
			$center = self::x( $turn, $turns );
			$width  = 100 / max( 1, $turns - 1 );
			$html  .= '<span data-tip="' . esc_attr( (string) $tip( $turn ) ) . '" data-x="' . self::pct( $center ) . '" style="left:' . self::pct( max( 0, $center - $width / 2 ) ) . '%;width:' . self::pct( $width ) . '%"></span>';
		}
		return $html . '</span>';
	}

	/**
	 * Hairline grid at the ticks.
	 *
	 * @param array<int, float> $ticks Value => height percent.
	 */
	private static function grid( array $ticks ): string {
		$html = '<g class="hs-bgg-plot__grid">';
		foreach ( $ticks as $height ) {
			$y     = self::pct( 1000 - $height * 10 );
			$html .= '<line x1="0" x2="1000" y1="' . $y . '" y2="' . $y . '"/>';
		}
		return $html . '</g>';
	}

	/**
	 * Y labels at the ticks.
	 *
	 * @param array<int, float> $ticks   Value => height percent.
	 * @param bool              $compact Whether thousands are shortened (1k, 10k).
	 */
	private static function axis_labels( array $ticks, bool $compact ): string {
		$html = '';
		foreach ( $ticks as $value => $height ) {
			$text  = $compact && $value >= 1000 ? ( $value / 1000 ) . 'k' : self::number( $value );
			$html .= '<span style="bottom:' . self::pct( $height ) . '%">' . esc_html( $text ) . '</span>';
		}
		return $html;
	}

	/**
	 * SVG path through points given in percent; an area closes to the baseline.
	 *
	 * @param list<array{0: float, 1: float}> $points Points (x %, y %).
	 * @param bool                            $area   Close to the baseline.
	 */
	private static function path( array $points, bool $area ): string {
		$path = '';
		foreach ( $points as $index => list( $x, $y ) ) {
			$path .= ( 0 === $index ? 'M' : 'L' ) . self::pct( $x * 10 ) . ' ' . self::pct( 1000 - $y * 10 );
		}
		if ( $area && array() !== $points ) {
			$path .= 'L' . self::pct( end( $points )[0] * 10 ) . ' 1000L' . self::pct( $points[0][0] * 10 ) . ' 1000Z';
		}
		return $path;
	}

	/**
	 * Data table of a chart.
	 *
	 * @param array<int, string>             $head Column names.
	 * @param array<int, array<int, string>> $rows Rows.
	 */
	private static function table( array $head, array $rows ): string {
		$html = '<div class="hs-bgg-chart__scroll"><table><thead><tr>';
		foreach ( $head as $cell ) {
			$html .= '<th scope="col">' . esc_html( $cell ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$html .= '<tr>';
			foreach ( $row as $index => $cell ) {
				$html .= 0 === $index ? '<th scope="row">' . esc_html( $cell ) . '</th>' : '<td>' . esc_html( $cell ) . '</td>';
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * X position of a turn on a point axis, percent.
	 *
	 * @param int $turn  Turn.
	 * @param int $turns Turn count.
	 */
	private static function x( int $turn, int $turns ): float {
		return $turns > 1 ? ( $turn - 1 ) / ( $turns - 1 ) * 100 : 50;
	}

	/**
	 * Percent with two decimals for inline styles and paths.
	 *
	 * @param float $value Value.
	 */
	private static function pct( float $value ): string {
		$text = rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
		return '' === $text || '-0' === $text ? '0' : $text;
	}

	/**
	 * «22 209».
	 *
	 * @param int $value Number.
	 */
	public static function number( int $value ): string {
		return number_format( $value, 0, ',', "\u{00A0}" );
	}

	/**
	 * Non-negative integers of a stored list.
	 *
	 * @param mixed $values Stored list.
	 * @return list<int>
	 */
	public static function ints( $values ): array {
		$list = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			$list[] = is_int( $value ) ? max( 0, $value ) : 0;
		}
		return $list;
	}
}
