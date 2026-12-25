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

	private const VERSION = 1;
	/** A WordPress slug: lower-case letters, digits, «-» and «_». Percent-encoded slugs are refused. */
	private const ADDRESS = '#^https://manacost\.net/articles/[a-z0-9_-]+/$#D';
	private const SMALL   = 4;

	/**
	 * Read the published file. A wrong entry is skipped and counted, so it cannot stop the others;
	 * a file with a wrong frame or without a single good entry is not trusted at all.
	 *
	 * @param string $json File body.
	 * @return array{articles: array<int, string>, skipped: int}|null Addresses by post id, or null for a broken file.
	 */
	public static function parse( string $json ): ?array {
		$data = json_decode( $json );
		if ( ! $data instanceof stdClass || self::VERSION !== ( $data->version ?? null ) || ! ( $data->articles ?? null ) instanceof stdClass ) {
			return null;
		}
		$entries  = (array) $data->articles;
		$articles = array();
		foreach ( $entries as $id => $entry ) {
			$url = $entry instanceof stdClass ? ( $entry->url ?? null ) : null;
			if ( is_int( $id ) && $id > 0 && self::is_address( $url ) ) {
				$articles[ $id ] = $url;
			}
		}
		if ( array() === $articles && array() !== $entries ) {
			return null;
		}
		ksort( $articles );
		return array(
			'articles' => $articles,
			'skipped'  => count( $entries ) - count( $articles ),
		);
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
}
