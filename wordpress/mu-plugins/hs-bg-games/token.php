<?php
/**
 * Battlegrounds games: a board of minion tokens drawn like the in-game ones.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * A minion is layered like the in-game token (see Zulut30/buildbgframe): taunt shield,
 * oval portrait, stone or golden frame, legendary dragon, divine shield, keyword icon
 * and the attack/health numbers on the frame. Every value is escaped where it is printed.
 */
final class HS_BG_Games_Token {

	/** Spoken keywords of a minion, by stored flag. */
	private const KEYWORDS = array(
		'g' => 'золотое',
		't' => 'провокация',
		's' => 'божественный щит',
		'd' => 'предсмертный хрип',
		'v' => 'яд',
		'r' => 'перерождение',
		'w' => 'неистовство ветра',
		'm' => 'ранено',
	);

	/**
	 * A board of minion tokens on a transparent background.
	 *
	 * @param array<int, mixed> $minions Stored minions.
	 * @param string            $size    final|tier.
	 */
	public static function table( array $minions, string $size ): string {
		$html = '<div class="hs-bgg-table hs-bgg-table--' . esc_attr( $size ) . '"><ul class="hs-bgg-board">';
		foreach ( $minions as $minion ) {
			if ( is_array( $minion ) ) {
				$html .= self::minion( $minion );
			}
		}
		return $html . '</ul></div>';
	}

	/**
	 * One minion token; a transparent button on top shows the card.
	 *
	 * @param array<string, mixed> $minion Stored minion.
	 */
	public static function minion( array $minion ): string {
		$card    = (string) $minion['id'];
		$attack  = (int) $minion['a'];
		$health  = (int) $minion['h'];
		$flags   = (string) $minion['f'];
		$name    = HS_BG_Games_Catalog::name( $card );
		$name    = '' === $name ? 'Существо' : $name;
		$base    = HS_BG_Games_Catalog::stats( $card );
		$classes = array( 'hs-bgg-m' );
		foreach ( str_split( $flags ) as $flag ) {
			if ( false !== strpos( 'gtslr', $flag ) ) {
				$classes[] = 'is-' . $flag;
			}
		}
		$icon = '';
		foreach ( array( 'd', 'v', 'x' ) as $flag ) {
			if ( false !== strpos( $flags, $flag ) ) {
				$icon = $flag;
				break;
			}
		}
		$spoken = array( $name, $attack . ' атаки, ' . $health . ' здоровья' );
		foreach ( self::KEYWORDS as $flag => $word ) {
			if ( false !== strpos( $flags, $flag ) ) {
				$spoken[] = $word;
			}
		}
		$attack_text  = self::stat( $attack );
		$health_text  = self::stat( $health );
		$attack_state = ( null !== $base && $attack > $base[0] ? ' is-up' : '' ) . ( strlen( $attack_text ) > 3 ? ' is-long' : '' );
		$health_state = ( false !== strpos( $flags, 'm' ) ? ' is-down' : ( null !== $base && $health > $base[1] ? ' is-up' : '' ) ) . ( strlen( $health_text ) > 3 ? ' is-long' : '' );

		return '<li class="' . esc_attr( implode( ' ', $classes ) ) . '">'
			. '<span class="hs-bgg-m__art"><img src="' . esc_url( HS_BG_Games_Render::art( $card ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>'
			. '<span class="hs-bgg-m__frame" aria-hidden="true"></span>'
			. ( '' !== $icon ? '<span class="hs-bgg-m__icon hs-bgg-m__icon--' . esc_attr( $icon ) . '" aria-hidden="true"></span>' : '' )
			. '<span class="hs-bgg-m__stat hs-bgg-m__stat--atk' . $attack_state . '" aria-hidden="true">' . esc_html( $attack_text ) . '</span>'
			. '<span class="hs-bgg-m__stat hs-bgg-m__stat--hp' . $health_state . '" aria-hidden="true">' . esc_html( $health_text ) . '</span>'
			. self::hit( $card, implode( ', ', $spoken ), 'hs-bgg-m__hit' )
			. '</li>';
	}

	/**
	 * Transparent button over a card picture: hover, focus or tap shows the rendered card.
	 *
	 * @param string $card   Card id.
	 * @param string $label  Spoken label.
	 * @param string $styles Button class.
	 */
	public static function hit( string $card, string $label, string $styles ): string {
		return '<button type="button" class="' . esc_attr( $styles ) . '" data-card="' . esc_attr( HS_BG_Games_Catalog::preview_id( $card ) ) . '" aria-label="' . esc_attr( $label ) . '"></button>';
	}

	/**
	 * Stat as shown on the frame: 1047 → 1k, 1234 → 1,2k.
	 *
	 * @param int $value Stat.
	 */
	public static function stat( int $value ): string {
		if ( $value < 1000 ) {
			return (string) $value;
		}
		$short = round( $value / 1000, $value < 10000 ? 1 : 0 );
		return str_replace( '.', ',', rtrim( rtrim( number_format( $short, 1, '.', '' ), '0' ), '.' ) ) . 'k';
	}
}
