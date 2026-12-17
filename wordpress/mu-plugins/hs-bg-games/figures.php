<?php
/**
 * Battlegrounds games: key figures of one game and the hero choice.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stat tiles above the charts and the heroes offered at the start of the game.
 */
final class HS_BG_Games_Figures {

	/**
	 * Stat tiles: rating change, final board strength, purchases, rerolls, best streak.
	 *
	 * @param array<string, mixed> $series Stored series.
	 * @param array<int, int>      $stats  Board strength per turn.
	 */
	public static function figures( array $series, array $stats ): string {
		$tiles = '';
		$mmr   = HS_BG_Games_Charts::ints( $series['mmr'] ?? null );
		if ( 2 === count( $mmr ) ) {
			$delta  = $mmr[1] - $mmr[0];
			$tiles .= self::tile( 'Рейтинг после игры', HS_BG_Games_Charts::number( $mmr[1] ), ( $delta >= 0 ? '+' : '−' ) . HS_BG_Games_Charts::number( abs( $delta ) ) . ' за игру', $delta >= 0 ? 'up' : 'down' );
		}
		$tiles .= self::tile( 'Сила итогового стола', HS_BG_Games_Charts::number( (int) end( $stats ) ), 'атака и здоровье всех существ', '' );
		$tiles .= self::tile( 'Куплено существ', HS_BG_Games_Charts::number( array_sum( HS_BG_Games_Charts::ints( $series['bought'] ?? null ) ) ), 'за всю игру', '' );
		$tiles .= self::tile( 'Обновлений таверны', HS_BG_Games_Charts::number( array_sum( HS_BG_Games_Charts::ints( $series['rerolls'] ?? null ) ) ), 'рероллов за игру', '' );
		$streak = (int) ( $series['streak'] ?? 0 );
		if ( $streak > 0 ) {
			$tiles .= self::tile( 'Лучшая серия побед', (string) $streak, 'боёв подряд', '' );
		}
		$tiles .= self::play_tiles( $series );
		return '<dl class="hs-bgg-figures">' . $tiles . '</dl>';
	}

	/**
	 * Triples, enemy minions killed and tavern freezes, when the game has them.
	 *
	 * @param array<string, mixed> $series Stored series.
	 */
	private static function play_tiles( array $series ): string {
		$tiles   = '';
		$triples = is_array( $series['triples'] ?? null ) ? array_column( $series['triples'], 0 ) : array();
		if ( array() !== $triples ) {
			$tiles .= self::tile( 'Тройки', (string) count( $triples ), ( count( $triples ) > 1 ? 'на ходах ' : 'на ходу ' ) . implode( ', ', array_unique( array_map( 'intval', $triples ) ) ), '' );
		}
		$kills = (int) ( $series['kills'] ?? 0 );
		if ( $kills > 0 ) {
			$tiles .= self::tile( 'Убито существ соперников', HS_BG_Games_Charts::number( $kills ), 'за все бои', '' );
		}
		$freezes = array_sum( HS_BG_Games_Charts::ints( $series['freezes'] ?? null ) );
		if ( $freezes > 0 ) {
			$tiles .= self::tile( 'Заморозок таверны', (string) $freezes, 'за всю игру', '' );
		}
		return $tiles;
	}

	/**
	 * Heroes offered at the start, the chosen one marked.
	 *
	 * @param array<string, mixed> $series Stored series.
	 * @param string               $hero   Hero of the game (may carry a skin suffix).
	 */
	public static function offered( array $series, string $hero ): string {
		$heroes = array_values( array_filter( is_array( $series['offered'] ?? null ) ? $series['offered'] : array(), 'is_string' ) );
		if ( count( $heroes ) < 2 ) {
			return '';
		}
		$chosen = HS_BG_Games_Filters::hero_of( array( 'hero' => $hero ) );
		$items  = '';
		foreach ( $heroes as $offer ) {
			$base   = HS_BG_Games_Filters::hero_of( array( 'hero' => $offer ) );
			$name   = HS_BG_Games_Render::hero_name( array( 'hero' => $offer ) );
			$picked = $base === $chosen;
			$items .= '<li class="hs-bgg-offer' . ( $picked ? ' is-chosen' : '' ) . '" data-card="' . esc_attr( $base ) . '"' . HS_BG_Games_Render::hq( $base ) . ' tabindex="0"><span class="hs-bgg-crop hs-bgg-offer__art"><img src="' . esc_url( HS_BG_Games_Render::art( $base ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>'
				. '<span class="hs-bgg-offer__name">' . esc_html( $name ) . '</span>' . ( $picked ? '<span class="hs-bgg-offer__mark">выбран</span>' : '' ) . '</li>';
		}
		return '<div class="hs-bgg-offered"><h3 class="hs-bgg-label">Выбор героя в начале партии</h3><ul>' . $items . '</ul></div>';
	}

	/**
	 * «1 раз», «3 раза», «25 раз».
	 *
	 * @param int $count Count.
	 */
	public static function times( int $count ): string {
		return $count . ' ' . self::plural( $count, 'раз', 'раза', 'раз' );
	}

	/**
	 * Russian plural form of a count.
	 *
	 * @param int    $count Count.
	 * @param string $one   «ход».
	 * @param string $few   «хода».
	 * @param string $many  «ходов».
	 */
	public static function plural( int $count, string $one, string $few, string $many ): string {
		$last = $count % 10;
		$teen = $count % 100 >= 11 && $count % 100 <= 14;
		if ( 1 === $last && ! $teen ) {
			return $one;
		}
		return $last >= 2 && $last <= 4 && ! $teen ? $few : $many;
	}

	/**
	 * One stat tile.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $note  Secondary line.
	 * @param string $trend up|down|''.
	 */
	private static function tile( string $label, string $value, string $note, string $trend ): string {
		return '<div class="hs-bgg-figure"><dt>' . esc_html( $label ) . '</dt><dd><span class="hs-bgg-figure__value">' . esc_html( $value ) . '</span>'
			. '<span class="hs-bgg-figure__note' . ( '' !== $trend ? ' is-' . esc_attr( $trend ) : '' ) . '">' . esc_html( $note ) . '</span></dd></div>';
	}
}
