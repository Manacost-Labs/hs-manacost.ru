<?php
/**
 * Reuse verified attachment IDs during frontend header rendering.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Avoid scanning attachment metadata in the theme header on every page. */
final class Manacost_Theme_Background {
	private const GROUP = 'manacost_theme_background';

	/**
	 * Accept the configured wallpaper or a local uploads URL without query parameters.
	 *
	 * @param string $url Attachment URL.
	 */
	private static function matches( string $url ): bool {
		if ( ! doing_action( 'wp_head' ) || is_admin() || '' === $url ) {
			return false;
		}

		$base = wp_get_upload_dir()['baseurl'];
		if ( '' !== $base && str_starts_with( $url, $base . '/' ) && ! strpbrk( $url, '?#' ) ) {
			return true;
		}

		$theme = get_option( 'td_011' );
		return is_array( $theme ) && ( $theme['tds_site_background_image'] ?? null ) === $url;
	}

	/**
	 * Preserve earlier resolutions, including explicit misses. Check for moved
	 * or deleted media before skipping the reverse lookup in WordPress core.
	 *
	 * @param int|null $prior A previous filter's decision.
	 * @param string   $url   Attachment URL.
	 */
	public static function lookup( ?int $prior, string $url ): ?int {
		if ( null !== $prior || ! self::matches( $url ) ) {
			return $prior;
		}

		// Redis preserves integer types inside a serialized array, including a zero miss.
		$cached = wp_cache_get( self::key( $url ), self::GROUP );
		$id     = is_array( $cached ) ? ( $cached['id'] ?? null ) : null;
		if ( ! is_int( $id ) || $id < 0 ) {
			return null;
		}

		if ( $id > 0 && wp_get_attachment_url( $id ) !== $url ) {
			// Free this URL so remember() can add the replacement without waiting for expiry.
			wp_cache_delete( self::key( $url ), self::GROUP );
			return null;
		}

		// Core skips its final filter when the pre-filter supplies an ID.
		return (int) apply_filters( 'attachment_url_to_postid', $id ? $id : null, $url );
	}

	/**
	 * Hosts share Redis but WordPress strips a different uploads base on each.
	 *
	 * @param string $url Attachment URL.
	 */
	private static function key( string $url ): string {
		return md5( wp_get_upload_dir()['baseurl'] . "\n" . $url );
	}

	/**
	 * Reuse a miss briefly only for cross-domain artwork on the mirror.
	 * Local misses are retried immediately, including newly uploaded media.
	 *
	 * @param mixed  $id  Core may supply a numeric string or null.
	 * @param string $url Attachment URL.
	 * @return mixed
	 */
	public static function remember( $id, string $url ) {
		if ( ! self::matches( $url ) ) {
			return $id;
		}

		if ( is_numeric( $id ) && (int) $id > 0 ) {
			wp_cache_add( self::key( $url ), array( 'id' => (int) $id ), self::GROUP, HOUR_IN_SECONDS );
		} elseif ( null === $id && ! str_starts_with( $url, wp_get_upload_dir()['baseurl'] . '/' ) ) {
			wp_cache_add( self::key( $url ), array( 'id' => 0 ), self::GROUP, 30 );
		}

		return $id;
	}
}

add_filter( 'pre_attachment_url_to_postid', array( Manacost_Theme_Background::class, 'lookup' ), PHP_INT_MAX, 2 );
add_filter( 'attachment_url_to_postid', array( Manacost_Theme_Background::class, 'remember' ), 1, 2 );
