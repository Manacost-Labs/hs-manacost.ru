<?php
/**
 * Per-address hourly limit for the public intake.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rate limiting used by HS_Feedback. The address is kept only as an HMAC.
 */
trait HS_Feedback_Rate {

	/**
	 * Count this attempt against the per-address hourly limit. Admins checking the form are not limited.
	 * With the persistent object cache (Redis in production) the counter is atomic; a fixed one-hour window.
	 */
	private static function over_limit(): bool {
		if ( current_user_can( self::CAP ) ) {
			return false;
		}
		$key = self::client_key();
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'hs_feedback_rate', HOUR_IN_SECONDS );
			$count = wp_cache_incr( $key, 1, 'hs_feedback_rate' );
			// The key expired between add and incr: restart the window so the counter never lives forever.
			if ( false === $count || 1 === $count ) {
				wp_cache_set( $key, 1, 'hs_feedback_rate', HOUR_IN_SECONDS );
				return false;
			}
			return $count > self::RATE_LIMIT;
		}
		$count = (int) get_transient( self::RATE_TRANSIENT . $key ) + 1;
		set_transient( self::RATE_TRANSIENT . $key, $count, HOUR_IN_SECONDS );
		return $count > self::RATE_LIMIT;
	}

	/**
	 * Pseudonymous rate-limit key. REMOTE_ADDR is already the real client: nginx resolves it only from trusted proxies,
	 * while forwarded headers could be forged by anyone.
	 */
	private static function client_key(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash_hmac( 'sha256', self::network( $ip ), wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * IPv4 address as is; IPv6 reduced to its /64, which one subscriber usually controls entirely.
	 *
	 * @param string $ip Client address.
	 */
	public static function network( string $ip ): string {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$packed = inet_pton( $ip );
		return false === $packed ? $ip : bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
	}
}
