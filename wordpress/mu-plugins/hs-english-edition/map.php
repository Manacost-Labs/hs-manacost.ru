<?php
/**
 * English edition: validation and comparison of the list of translations.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The list «post id here → address of its translation on manacost.net». No WordPress state.
 */
final class HS_English_Edition_Map {

	private const VERSION   = 1;
	private const ADDRESS   = '#^https://manacost\.net/articles/[a-z0-9-]+/$#D';
	private const MAX_TITLE = 300;
	private const SMALL     = 4;

	/**
	 * Read the published file. One wrong entry makes the whole file untrustworthy.
	 *
	 * @param string $json File body.
	 * @return array<int, string>|null Addresses by post id, or null for a broken file.
	 */
	public static function parse( string $json ): ?array {
		$data = json_decode( $json, true, 8 );
		if ( ! is_array( $data ) || self::VERSION !== ( $data['version'] ?? null ) || ! is_array( $data['articles'] ?? null ) ) {
			return null;
		}
		$map = array();
		foreach ( $data['articles'] as $id => $entry ) {
			if ( ! is_int( $id ) || $id < 1 || ! is_array( $entry ) || ! self::is_title( $entry['title'] ?? null ) ) {
				return null;
			}
			$url = $entry['url'] ?? null;
			if ( ! self::is_address( $url ) ) {
				return null;
			}
			$map[ $id ] = $url;
		}
		ksort( $map );
		return $map;
	}

	/**
	 * Whether a value is the address of an article on manacost.net.
	 *
	 * @param mixed $value Value from the file or from the database.
	 * @phpstan-assert-if-true string $value
	 */
	public static function is_address( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::ADDRESS, $value );
	}

	/**
	 * Post ids whose translation appeared, disappeared or moved.
	 *
	 * @param array<int, string> $before Known list.
	 * @param array<int, string> $after  New list.
	 * @return list<int>
	 */
	public static function changed( array $before, array $after ): array {
		$ids = array_keys( array_diff_assoc( $before, $after ) + array_diff_assoc( $after, $before ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Whether the new list loses more than half of a list that is not small: more likely a
	 * failure on the other side than a real withdrawal.
	 *
	 * @param array<int, string> $before Known list.
	 * @param array<int, string> $after  New list.
	 */
	public static function shrinks( array $before, array $after ): bool {
		return count( $before ) > self::SMALL && 2 * count( array_diff_key( $before, $after ) ) > count( $before );
	}

	/**
	 * Whether a title is short plain text.
	 *
	 * @param mixed $title Title from the file.
	 */
	private static function is_title( $title ): bool {
		return is_string( $title )
			&& '' !== trim( $title )
			&& mb_strlen( $title ) <= self::MAX_TITLE
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $title )
			&& wp_strip_all_tags( $title ) === trim( $title );
	}
}
