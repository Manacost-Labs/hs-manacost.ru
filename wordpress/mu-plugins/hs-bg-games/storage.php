<?php
/**
 * Compact history for the Battlegrounds feed.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Keep list fields searchable and expand turn data only for a single game. */
final class HS_BG_Games_Storage {

	private const MAX_BYTES = 262144;

	/**
	 * Pack completed records once. Legacy boards may still need tiers for showable().
	 *
	 * @param array<string, mixed> $game Game record.
	 * @return array<string, mixed>
	 */
	public static function pack( array $game ): array {
		if ( isset( $game['details'] ) || ! isset( $game['final_turn'], $game['series']['v'] ) || ! is_array( $game['tiers'] ?? null ) ) {
			return $game;
		}
		$json = wp_json_encode( array( $game['tiers'], $game['series'] ) );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES || ! function_exists( 'gzcompress' ) || ! function_exists( 'sodium_bin2base64' ) ) {
			return $game;
		}
		$bytes = gzcompress( $json, 3 );
		if ( false === $bytes ) {
			return $game;
		}
		// The WordPress option is text. Check the envelope before passing it to zlib.
		$data            = sodium_bin2base64( $bytes, SODIUM_BASE64_VARIANT_ORIGINAL );
		$game['details'] = hash( 'crc32b', $data ) . $data;
		$game['bought']  = array_values( array_unique( self::bought_ids( $game ) ) );
		$game['tiers']   = array();
		$game['series']  = array( 'v' => $game['series']['v'] );
		return $game;
	}

	/**
	 * A damaged payload must not hide a valid final board.
	 *
	 * @param array<string, mixed> $game Feed, archive or article record.
	 * @return array<string, mixed>
	 */
	public static function expand( array $game ): array {
		$data = $game['details'] ?? null;
		if ( ! is_string( $data ) || strlen( $data ) > 2 * self::MAX_BYTES || ! function_exists( 'gzuncompress' ) || ! function_exists( 'sodium_base642bin' ) ) {
			return $game;
		}
		$payload = substr( $data, 8 );
		if ( hash( 'crc32b', $payload ) !== substr( $data, 0, 8 ) ) {
			return $game;
		}
		try {
			$bytes = sodium_base642bin( $payload, SODIUM_BASE64_VARIANT_ORIGINAL );
		} catch ( Exception $error ) {
			return $game;
		}
		$json  = gzuncompress( $bytes, self::MAX_BYTES );
		$parts = is_string( $json ) ? json_decode( $json, true, 32 ) : null;
		if ( is_array( $parts[0] ?? null ) && is_array( $parts[1] ?? null ) ) {
			$game['tiers']  = $parts[0];
			$game['series'] = $parts[1];
			unset( $game['details'], $game['bought'] );
		}
		return $game;
	}

	/**
	 * Card ids bought over a game.
	 *
	 * @param array<string, mixed> $game Stored game.
	 * @return array<int, mixed>
	 */
	public static function bought_ids( array $game ): array {
		if ( is_array( $game['bought'] ?? null ) ) {
			return $game['bought'];
		}
		$ids = array();
		foreach ( is_array( $game['tiers'] ?? null ) ? $game['tiers'] : array() as $tier ) {
			foreach ( array( 'minions', 'spells' ) as $kind ) {
				$ids = array_merge( $ids, array_column( is_array( $tier[ $kind ] ?? null ) ? $tier[ $kind ] : array(), 0 ) );
			}
		}
		return $ids;
	}
}
