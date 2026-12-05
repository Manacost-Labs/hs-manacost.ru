<?php
/**
 * Battlegrounds heroes: hero power, key minions and best build from the provider row, in plain Russian text.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The parts of a hero row around its statistics: hero power (text reduced to one plain line, with
 * HearthstoneJSON markup, plural forms and number markers resolved), key minions and best build.
 */
final class HS_BG_Heroes_Hero {

	private const MAX_TEXT    = 320;
	private const CARD_ID     = '/^[A-Za-z0-9_]{1,64}$/D';
	private const KEY_MINIONS = 3;

	/**
	 * Hero power: card id, Russian name, plain text and gold cost; null when unknown.
	 *
	 * @param mixed $power Provider object.
	 * @return array{id: string, name: string, text: string, cost: int|null}|null
	 */
	public static function power( $power ): ?array {
		if ( ! is_array( $power ) || ! is_string( $power['id'] ?? null ) || 1 !== preg_match( self::CARD_ID, $power['id'] ) ) {
			return null;
		}
		$name = self::name( $power['name_ru'] ?? null );
		if ( '' === $name ) {
			return null;
		}
		$cost = $power['cost'] ?? null;
		return array(
			'id'   => $power['id'],
			'name' => $name,
			'text' => self::text( $power['text_ru'] ?? null ),
			'cost' => is_int( $cost ) && $cost >= 0 && $cost <= 20 ? $cost : null,
		);
	}

	/**
	 * Valid key minions of a provider row, at most three, in the provider's order.
	 *
	 * @param mixed $entries Provider list.
	 * @return list<array{dbf: int, id: string, name: string, tech: int|null, tribes: list<string>}>
	 */
	public static function key_minions( $entries ): array {
		$found = array();
		foreach ( array_slice( is_array( $entries ) ? $entries : array(), 0, self::KEY_MINIONS ) as $entry ) {
			$minion = is_array( $entry ) ? self::minion( $entry ) : null;
			if ( null !== $minion ) {
				$found[] = $minion;
			}
		}
		return $found;
	}

	/**
	 * Key minion: card id, Russian name, tavern tier and minion types.
	 *
	 * @param array<string, mixed> $entry Provider object.
	 * @return array{dbf: int, id: string, name: string, tech: int|null, tribes: list<string>}|null
	 */
	private static function minion( array $entry ): ?array {
		$id  = $entry['id'] ?? null;
		$dbf = $entry['dbf_id'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::CARD_ID, $id ) || ! is_int( $dbf ) || $dbf < 1 ) {
			return null;
		}
		$name = self::name( $entry['name_ru'] ?? null );
		$name = '' === $name ? self::name( $entry['name_en'] ?? null ) : $name;
		if ( '' === $name ) {
			return null;
		}
		$tech = $entry['tech_level'] ?? null;
		return array(
			'dbf'    => $dbf,
			'id'     => $id,
			'name'   => $name,
			'tech'   => is_int( $tech ) && $tech >= 1 && $tech <= 7 ? $tech : null,
			'tribes' => self::tribes( $entry['races'] ?? null ),
		);
	}

	/**
	 * Best build of the hero: composition id and its minion types.
	 *
	 * @param mixed $build Provider object.
	 * @return array{id: int, tribes: list<string>}|null
	 */
	public static function build( $build ): ?array {
		if ( ! is_array( $build ) || ! is_int( $build['id'] ?? null ) ) {
			return null;
		}
		$tribes = self::tribes( $build['tribes'] ?? null );
		return array() === $tribes ? null : array(
			'id'     => $build['id'],
			'tribes' => $tribes,
		);
	}

	/**
	 * Build whose types come from the key minions: the type most of them share.
	 *
	 * @param mixed                      $build   Provider object (only its id is used).
	 * @param list<array<string, mixed>> $minions Key minions of the hero.
	 * @return array{id: int, tribes: list<string>}|null
	 */
	public static function build_from_minions( $build, array $minions ): ?array {
		$counts = array();
		foreach ( $minions as $minion ) {
			foreach ( $minion['tribes'] as $tribe ) {
				$counts[ $tribe ] = ( $counts[ $tribe ] ?? 0 ) + 1;
			}
		}
		if ( array() === $counts ) {
			return null;
		}
		arsort( $counts );
		return array(
			'id'     => is_array( $build ) && is_int( $build['id'] ?? null ) ? $build['id'] : 0,
			'tribes' => array( (string) array_key_first( $counts ) ),
		);
	}

	/**
	 * Known minion types.
	 *
	 * @param mixed $types Provider list.
	 * @return list<string>
	 */
	private static function tribes( $types ): array {
		if ( ! is_array( $types ) ) {
			return array();
		}
		$tribes = array_map( 'strval', array_filter( $types, 'is_scalar' ) );
		// HearthstoneJSON says MECHANICAL, replays say MECH.
		$tribes = array_map( static fn( string $tribe ): string => 'MECH' === $tribe ? 'MECHANICAL' : strtoupper( $tribe ), $tribes );
		return array_values( array_unique( array_intersect( $tribes, HS_BG_Heroes_Data::TRIBES ) ) );
	}

	/**
	 * Plain single-line name of at most 120 characters.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function name( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
		return mb_substr( $text, 0, 120 );
	}

	/**
	 * One plain line of Russian card text: «Вербуя пирата, вы получаете 1 золотой».
	 *
	 * @param mixed $text HearthstoneJSON ruRU text.
	 */
	public static function text( $text ): string {
		if ( ! is_string( $text ) || '' === $text ) {
			return '';
		}
		// Entity-encoded markup is markup too: decode before the tags are dropped.
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( '[x]', '$', '#', '@' ), '', $text );
		// «3 |4(раз,раза,раз)» takes the form for its number; a bare plural takes the «many» form.
		$text = (string) preg_replace_callback(
			'/(\d+)(\s*)\|4\(([^,()]*),([^,()]*),([^,()]*)\)/u',
			static fn( array $found ): string => $found[1] . ' ' . HS_BG_Heroes_Render::plural( (int) $found[1], $found[3], $found[4], $found[5] ),
			$text
		);
		$text = (string) preg_replace( '/\|4\(([^,()]*),([^,()]*),([^,()]*)\)/u', '$3', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		return mb_strlen( $text ) > self::MAX_TEXT ? rtrim( mb_substr( $text, 0, self::MAX_TEXT - 1 ) ) . '…' : $text;
	}
}
