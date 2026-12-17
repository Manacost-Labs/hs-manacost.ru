<?php
/**
 * Battlegrounds games: the path to the final board by tavern tier (game page).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tier shields, then per tier: the board at the end of the tier, chronomal picks and purchases.
 */
final class HS_BG_Games_Path {

	private const MAX_BUYS = 40;

	/**
	 * Tier shields linking to each tier of the path.
	 *
	 * @param array<int, mixed> $tiers Stored tiers.
	 */
	public static function steps( array $tiers ): string {
		$html = '<nav class="hs-bgg-steps" aria-label="Уровни таверны"><ol>';
		foreach ( $tiers as $tier ) {
			$number = (int) $tier['tier'];
			$html  .= '<li><a href="#tier-' . $number . '">' . HS_BG_Games_Render::tier_icon( $number, 44 )
				. '<span class="hs-bgg-steps__name">Таверна ' . $number . '</span>'
				. '<span class="hs-bgg-steps__turns">' . esc_html( self::turn_range( $tier ) ) . '</span></a></li>';
		}
		return $html . '</ol></nav>';
	}

	/**
	 * One tavern tier: shield, turns, the board at the end of the tier and what was bought on it.
	 *
	 * @param array<string, mixed>               $tier  Stored tier record.
	 * @param list<array{tier: int, id: string}> $picks Chronomal picks of the game.
	 */
	public static function tier( array $tier, array $picks ): string {
		$number = (int) $tier['tier'];
		$turns  = self::turn_range( $tier );
		$html   = '<li class="hs-bgg-tier" id="tier-' . $number . '">' . HS_BG_Games_Render::tier_icon( $number, 56 )
			. '<div class="hs-bgg-tier__main"><h3 class="hs-bgg-tier__title">Таверна ' . $number
			. ( '' !== $turns ? ' <span class="hs-bgg-tier__turns">' . esc_html( $turns ) . '</span>' : '' ) . '</h3>';

		$html .= self::tier_board( $tier );

		$groups = '';
		$chrono = array_values( array_filter( $picks, static fn( array $pick ): bool => $pick['tier'] === $number ) );
		if ( array() !== $chrono ) {
			$groups .= '<div class="hs-bgg-group hs-bgg-group--chrono"><h4 class="hs-bgg-label">Хрономальная таверна</h4>' . HS_BG_Games_Render::tiles( $chrono, 'tier-' . $number ) . '</div>';
		}
		foreach ( array(
			'Куплены существа'   => $tier['minions'],
			'Куплены заклинания' => $tier['spells'],
		) as $label => $rows ) {
			$icons = self::buys( $rows );
			if ( '' !== $icons ) {
				$groups .= '<div class="hs-bgg-group"><h4 class="hs-bgg-label">' . esc_html( $label ) . '</h4>' . $icons . '</div>';
			}
		}
		return $html . ( '' !== $groups ? '<div class="hs-bgg-tier__groups">' . $groups . '</div>' : '' ) . '</div></li>';
	}

	/**
	 * The board at the end of a tier, or why there is none.
	 *
	 * @param array<string, mixed> $tier Stored tier record.
	 */
	private static function tier_board( array $tier ): string {
		if ( is_array( $tier['board'] ) && array() !== $tier['board'] ) {
			$caption = (int) $tier['turn'] > 0 && (int) $tier['turn'] !== (int) $tier['to'] ? 'Стол на ' . (int) $tier['turn'] . '-м ходу' : '';
			return HS_BG_Games_Token::table( $tier['board'], 'tier' ) . ( '' !== $caption ? '<p class="hs-bgg-tier__note">' . esc_html( $caption ) . '</p>' : '' );
		}
		if ( (int) $tier['from'] > 0 && (int) $tier['to'] < (int) $tier['from'] ) {
			return '<p class="hs-bgg-tier__note">Таверну сразу повысили дальше.</p>';
		}
		return '<p class="hs-bgg-tier__note">Стол на этом уровне не записан.</p>';
	}

	/**
	 * Purchases as round portraits with copies; the card shows on hover, focus or tap.
	 *
	 * @param mixed $rows Stored [card id, copies] list.
	 */
	private static function buys( $rows ): string {
		$rows  = is_array( $rows ) ? array_values( array_filter( $rows, static fn( $row ): bool => is_array( $row ) && is_string( $row[0] ?? null ) && is_int( $row[1] ?? null ) ) ) : array();
		$shown = array_slice( $rows, 0, self::MAX_BUYS );
		if ( array() === $shown ) {
			return '';
		}
		$html = '<ul class="hs-bgg-buys gallery">';
		foreach ( $shown as list( $card, $copies ) ) {
			$name    = HS_BG_Games_Catalog::name( $card );
			$name    = '' === $name ? 'Карта' : $name;
			$label   = $name . ( $copies > 1 ? ', ' . $copies . ' шт.' : '' );
			$preview = HS_BG_Games_Render::preview( $card );
			$html   .= '<li><a class="hs-bgg-buy" ' . HS_BG_Games_Render::source( $preview, 512 ) . ' data-hs-lightbox data-card="' . esc_attr( $preview ) . '"' . HS_BG_Games_Render::hq( $preview ) . ' data-caption="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $name ) . '">'
				. HS_BG_Games_Render::crop( $card, 'hs-bgg-buy__art' )
				. ( $copies > 1 ? '<span class="hs-bgg-buy__count" aria-hidden="true">×' . $copies . '</span>' : '' )
				. '</a></li>';
		}
		$rest = count( $rows ) - count( $shown );
		return $html . ( $rest > 0 ? '<li class="hs-bgg-buys__more">и ещё ' . $rest . '</li>' : '' ) . '</ul>';
	}

	/**
	 * «ход 6», «ходы 8–14» or empty for a tier skipped in one turn.
	 *
	 * @param array<string, mixed> $tier Stored tier record.
	 */
	private static function turn_range( array $tier ): string {
		$from = (int) $tier['from'];
		$to   = (int) $tier['to'];
		if ( $from < 1 || $to < $from ) {
			return '';
		}
		return $from === $to ? 'ход ' . $from : 'ходы ' . $from . '–' . $to;
	}
}
