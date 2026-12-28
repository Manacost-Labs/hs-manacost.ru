<?php
/**
 * Versioned renders. No network or database reads on the request path.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Shared by the library, deck tiles, Battlegrounds, article tooltips and editor search. */
final class HS_Card_Renders {
	/**
	 * Resolve only known public card IDs, never proxy an arbitrary API address.
	 *
	 * @param string $id   Card ID.
	 * @param int    $size WebP width, zero for full size.
	 * @param string $kind normal, golden, signature or diamond.
	 */
	public static function url( string $id, int $size = 256, string $kind = 'normal' ): string {
		if ( 'normal' !== $kind ) {
			return self::finish( $id, $size, $kind );
		}
		static $index = null;
		if ( null === $index ) {
			$file = __DIR__ . '/../hs-card-library/renders.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled local JSON only.
			$index = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		}
		$hash = $index[ $id ] ?? '';
		// The offline index validates both normal thumbnails against the same full-size version.
		$fragment = '';
		if ( is_string( $hash ) && preg_match( '/^([a-f0-9]{12})#frame404$/D', $hash, $match ) ) {
			$hash     = $match[1];
			$fragment = in_array( $size, array( 256, 512 ), true ) ? '#frame404' : '';
		}
		if ( '' === $hash ) {
			static $bg = null;
			if ( null === $bg ) {
				$file = __DIR__ . '/../hs-card-library/bg-renders.json';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled local JSON only.
				$bg = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
			}
			if ( ctype_digit( $id ) && isset( $bg[ $id ] ) && is_string( $bg[ $id ] ) ) {
				$id = $bg[ $id ];
			}
			$hash = $bg[ $id ] ?? '';
		}
		$kind = 'normal';
		if ( is_string( $hash ) && str_starts_with( $hash, 'g' ) ) {
			$kind = 'golden';
			$hash = substr( $hash, 1 );
		}
		if ( ! is_string( $hash ) || ! preg_match( '/^[a-f0-9]{12}$/D', $hash ) || ! preg_match( '/^[a-zA-Z0-9_]{2,40}$/D', $id ) ) {
			return '';
		}
		return 'https://api.hs-manacost.ru/v1/renders/' . $id . '/' . $kind . ( 0 === $size ? '' : '_' . $size ) . '.webp?v=' . $hash . $fragment;
	}

	/**
	 * Golden, signature or diamond version of a constructed card.
	 *
	 * @param string $id   Card ID.
	 * @param int    $size WebP width, zero for full size.
	 * @param string $kind Finish.
	 */
	private static function finish( string $id, int $size, string $kind ): string {
		static $index = null;
		if ( null === $index ) {
			$file = __DIR__ . '/../hs-card-library/finish-renders.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled local JSON only.
			$index = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		}
		$hash = $index[ $kind ][ $id ] ?? '';
		return is_string( $hash ) && 1 === preg_match( '/^[a-f0-9]{12}$/D', $hash )
			? 'https://api.hs-manacost.ru/v1/renders/' . $id . '/' . $kind . ( 0 === $size ? '' : '_' . $size ) . '.webp?v=' . $hash : '';
	}

	/**
	 * The tooltip dictionary also stores numeric aliases pointing to the same image.
	 *
	 * @param string $image Original dictionary URL.
	 */
	public static function from_image( string $image ): string {
		if ( preg_match( '~^https://api\.kolodahearthstone\.com/uploads/constructed-related/([A-Za-z0-9_]+)\.png(?:\?v=[A-Za-z0-9%._-]{1,40})?$~D', $image, $parts ) ) {
			return self::url( $parts[1] );
		}
		return preg_match( '~^https://art\.hearthstonejson\.com/v1/(?:render|bgs)/latest/ruRU/(256|512)x/([A-Za-z0-9_]+)\.png$~D', $image, $parts )
			? self::url( $parts[2], (int) $parts[1] ) : '';
	}
}
