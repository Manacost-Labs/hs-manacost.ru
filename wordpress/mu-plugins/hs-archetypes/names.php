<?php
/**
 * Archetypes: Russian card names from the site card dictionary.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The site tooltip dictionary names cards in Russian where the card library has only English.
 */
final class HS_Archetypes_Names {

	/**
	 * Card of the site tooltip dictionary: id, Russian name, rarity; null when unknown.
	 *
	 * @param int    $dbf Card dbf id.
	 * @param string $id  Card id, tried when the dbf is unknown.
	 * @return array{0: string, 1: string, 2: null, 3: string}|null
	 */
	public static function site_card( int $dbf, string $id = '' ): ?array {
		if ( ! function_exists( 'hs_smart_tooltip_get_dictionary' ) ) {
			return null;
		}
		$by_id = (array) ( hs_smart_tooltip_get_dictionary( false )['by_id'] ?? array() );
		$entry = $by_id[ (string) $dbf ] ?? ( '' !== $id ? ( $by_id[ $id ] ?? null ) : null );
		if ( ! is_array( $entry ) || ! is_string( $entry['name'] ?? null ) || ! self::russian( $entry['name'] ) ) {
			return null;
		}
		$card = '' !== $id ? $id : (string) preg_replace( '/\.\w+$/', '', basename( (string) wp_parse_url( (string) ( $entry['img'] ?? '' ), PHP_URL_PATH ) ) );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $card ) ) {
			return null;
		}
		$rarity = is_string( $entry['rarity'] ?? null ) && in_array( $entry['rarity'], array( 'common', 'rare', 'epic', 'legendary' ), true ) ? $entry['rarity'] : '';
		return array( $card, HS_Archetypes_Data::name( $entry['name'] ), null, $rarity );
	}

	/**
	 * Mana cost of a card from the deck feed's card database; null when unknown.
	 *
	 * @param int $dbf Card dbf id.
	 */
	public static function mana( int $dbf ): ?int {
		static $map = null;
		if ( null === $map ) {
			$map = (array) apply_filters( 'hs_decks_card_mana', array() );
		}
		return isset( $map[ $dbf ] ) && is_int( $map[ $dbf ] ) ? $map[ $dbf ] : null;
	}

	/**
	 * Whether a name has Cyrillic letters.
	 *
	 * @param string $name Card name.
	 */
	public static function russian( string $name ): bool {
		return 1 === preg_match( '/\p{Cyrillic}/u', $name );
	}

	/**
	 * Card dictionary entries completed from the site dictionary: missing cards and English-only names.
	 *
	 * @param array<int, array<int, mixed>> $cards Card dictionary keyed by dbf.
	 * @param int[]                         $dbfs  Cards the pages need.
	 * @return array<int, array<int, mixed>>
	 */
	public static function russian_names( array $cards, array $dbfs ): array {
		foreach ( $dbfs as $dbf ) {
			$known = $cards[ $dbf ] ?? null;
			if ( is_array( $known ) && self::russian( (string) $known[1] ) ) {
				continue;
			}
			$site = self::site_card( (int) $dbf, is_array( $known ) ? (string) $known[0] : '' );
			if ( null !== $site ) {
				$cards[ $dbf ] = is_array( $known ) ? array( $known[0], $site[1], $known[2], '' !== (string) $known[3] ? $known[3] : $site[3] ) : $site;
			}
		}
		return $cards;
	}

	/**
	 * Refresh cached costs after balance changes, during sync only.
	 *
	 * @param array<int, array<int, mixed>> $cards Card dictionary.
	 * @param int[]                         $dbfs Cards in use.
	 * @return array<int, array<int, mixed>>
	 */
	public static function refresh_costs( array $cards, array $dbfs ): array {
		$ids = array();
		foreach ( $dbfs as $dbf ) {
			if ( isset( $cards[ $dbf ] ) ) {
				$ids[ $dbf ] = $cards[ $dbf ][0];
			}
		}
		// Ask once per sync, without reading individual card partitions in a loop.
		$costs = apply_filters( 'hs_deck_card_costs', array(), $ids );
		foreach ( $ids as $dbf => $id ) {
			$cost = $costs[ $dbf ] ?? null;
			if ( is_int( $cost ) && $cost >= 0 ) {
				$cards[ $dbf ][2] = $cost;
			} elseif ( null === $cards[ $dbf ][2] ) {
				$cards[ $dbf ][2] = self::mana( $dbf );
			}
		}
		return $cards;
	}

	/**
	 * A card of the mulligan statistics for its tile: id, Russian name, cost and rarity.
	 *
	 * @param array<string, mixed> $stat Mulligan row.
	 * @return array{id: string, name: string, cost: int|null, rarity: string}
	 */
	public static function stat_card( array $stat ): array {
		$known = HS_Archetypes_Data::cards()[ $stat['dbf'] ] ?? null;
		$site  = is_array( $known ) && '' !== (string) $known[3] ? null : self::site_card( (int) $stat['dbf'], (string) ( $stat['id'] ?? '' ) );
		return array(
			'id'     => is_array( $known ) ? (string) $known[0] : (string) ( $stat['id'] ?? ( null !== $site ? $site[0] : '' ) ),
			'name'   => HS_Archetypes_Data::card_name( $stat ),
			'cost'   => is_array( $known ) && is_int( $known[2] ) ? $known[2] : ( is_numeric( $stat['cost'] ?? null ) ? (int) $stat['cost'] : self::mana( (int) $stat['dbf'] ) ),
			'rarity' => is_array( $known ) && '' !== (string) $known[3] ? (string) $known[3] : ( null !== $site ? $site[3] : '' ),
		);
	}
}
