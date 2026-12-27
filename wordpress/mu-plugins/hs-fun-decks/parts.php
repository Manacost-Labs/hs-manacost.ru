<?php
/**
 * Toolbar, result line and short deck cards of /fun-decks/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** Visible parts of the catalogue around the shared deck feed. */
final class HS_Fun_Decks_Parts extends HS_Archetypes_Render_Parts {

	/** Cards named on a short deck card. */
	private const KEY_CARDS = 4;

	/** A card found in more decks of the format does not tell one deck from another. */
	private const COMMON = 4;

	/**
	 * Format, search, order, classes and the view switch in one toolbar.
	 *
	 * @param string             $mode   Active format.
	 * @param string             $hero   Active class key or ''.
	 * @param string             $sort   Active sort key.
	 * @param array<string, int> $counts Deck counts by class in the active format.
	 * @param bool               $filled The selection has decks.
	 */
	public static function controls( string $mode, string $hero, string $sort, array $counts, bool $filled ): string {
		$modes  = array(
			'standard' => HS_Fun_Decks_Page::url( 'standard', $hero, $sort ),
			'wild'     => HS_Fun_Decks_Page::url( 'wild', $hero, $sort ),
		);
		$heroes = array( '' => array( 'Все', HS_Fun_Decks_Page::url( $mode, '', $sort ), '' ) );
		foreach ( HS_Archetypes_Values::CLASSES as $key => $name ) {
			$count          = (int) ( $counts[ $key ] ?? 0 );
			$note           = 0 === $count ? 'нет колод' : $count . ' ' . self::plural( $count, 'колода', 'колоды', 'колод' );
			$heroes[ $key ] = array( $name, HS_Fun_Decks_Page::url( $mode, $key, $sort ), self::crest_url( $key ), $name . ' — ' . $note, 0 === $count );
		}
		$fields = '';
		if ( $filled && class_exists( 'HS_Card_Library_Render' ) ) {
			// The search works on the printed decks, so it waits for the script and never reaches the address.
			$fields = str_replace(
				array( '<label ', ' name="q"' ),
				array( '<label hidden data-hs-fun-search="' . esc_attr( $mode . '-' . $hero ) . '" ', '' ),
				HS_Card_Library_Render::search_field( '', 'Колода или карта' )
			)
				. HS_Card_Library_Render::select( 'sort', 'Сортировка', HS_Fun_Decks_Page::SORTS, $sort, 'score' )
				. HS_Card_Library_Render::hidden(
					array(
						'format' => 'standard' === $mode ? '' : $mode,
						'hero'   => $hero,
					)
				);
		}
		return HS_Tool_Controls::bar(
			HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $modes, $mode ) ),
			HS_Fun_Decks_Page::PATH,
			$fields,
			HS_Tool_Controls::crests( $heroes, $hero, 'page' ) . ( $filled ? hs_deck_view_switch( true, true ) : '' )
		);
	}

	/**
	 * What the filters or the search left on the page. Hidden while everything is shown.
	 *
	 * @param string $hero  Active class key or ''.
	 * @param string $sort  Active sort key.
	 * @param int    $count Number of decks shown.
	 */
	public static function summary( string $hero, string $sort, int $count ): string {
		$text     = ( '' !== $hero ? HS_Archetypes_Values::CLASSES[ $hero ] . ' · ' : '' ) . $count . ' ' . self::plural( $count, 'колода', 'колоды', 'колод' );
		$filtered = '' !== $hero || 'score' !== $sort;
		return '<p class="hs-fun-summary"' . ( $filtered ? '' : ' hidden' ) . '><span>' . esc_html( $text ) . '</span><span role="status" hidden></span>'
			. ( $filtered ? ' <a data-hs-soft href="' . esc_url( HS_Fun_Decks_Page::PATH ) . '">Сбросить</a>' : '' ) . '</p>';
	}

	/**
	 * Short deck card: art of the most telling card, the name, key cards and results.
	 *
	 * @param array<string, mixed>       $row    Prepared build.
	 * @param list<array<string, mixed>> $cards  Main deck cards.
	 * @param array<string, int>         $played Number of decks of the format with the card.
	 */
	public static function card( array $row, array $cards, array $played ): string {
		$key   = self::key_cards( $cards, $played );
		$hero  = (string) $row['class'];
		$image = $key ? 'https://art.hearthstonejson.com/v1/512x/' . rawurlencode( (string) $key[0]['id'] ) . '.webp' : '';
		$text  = '<h3>' . esc_html( (string) $row['title'] ) . '</h3><small>' . self::crest( $hero, 22 ) . esc_html( HS_Archetypes_Values::CLASSES[ $hero ] ?? '' ) . '</small>';
		$html  = HS_Tool_Controls::cover( $image, $text, (string) $row['permalink'], self::category_base() . 'art/class-' . $hero . '.webp' )
			. hs_deck_tiles( $key, (string) $row['title'] );
		$facts = '';
		if ( isset( $row['winrate'] ) && is_numeric( $row['winrate'] ) ) {
			$facts .= '<span><b class="' . ( (float) $row['winrate'] >= 50 ? 'is-up' : 'is-down' ) . '">' . esc_html( self::pct( (float) $row['winrate'] ) ) . '</b> побед</span>';
		}
		$games = (int) ( $row['games'] ?? 0 );
		if ( $games > 0 ) {
			$facts .= '<span>' . esc_html( self::number( $games ) . ' ' . self::plural( $games, 'игра', 'игры', 'игр' ) ) . '</span>';
		}
		return $html . '<p class="hs-fun-facts">' . $facts . '</p>';
	}

	/**
	 * Legendary cards first, then epic ones, without the cards every other deck plays.
	 *
	 * @param list<array<string, mixed>> $cards  Main deck cards.
	 * @param array<string, int>         $played Number of decks of the format with the card.
	 * @return list<array<string, mixed>>
	 */
	private static function key_cards( array $cards, array $played ): array {
		$weight = array(
			'legendary' => 0,
			'epic'      => 1,
		);
		usort(
			$cards,
			static function ( array $a, array $b ) use ( $weight, $played ): int {
				$rank = static fn( array $card ): array => array(
					( $played[ $card['id'] ] ?? 0 ) > self::COMMON ? 1 : 0,
					$weight[ strtolower( (string) $card['rarity'] ) ] ?? 2,
				);
				return $rank( $a ) <=> $rank( $b );
			}
		);
		return array_slice( $cards, 0, self::KEY_CARDS );
	}
}
