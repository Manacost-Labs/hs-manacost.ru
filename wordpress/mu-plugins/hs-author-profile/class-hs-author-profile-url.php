<?php
/**
 * Strict HTTPS URL allowlist and social network detection for HS Author Profile.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates author social links and personal HTTPS URLs.
 */
final class HS_Author_Profile_Url {

	public const MAX_URL_LENGTH = 300;

	/**
	 * Allowed HTTPS hosts per social network.
	 *
	 * @var array<string, list<string>>
	 */
	private const NETWORK_HOSTS = array(
		'telegram' => array( 't.me', 'telegram.me' ),
		'youtube'  => array( 'youtube.com', 'www.youtube.com', 'youtu.be' ),
		'twitch'   => array( 'twitch.tv', 'www.twitch.tv' ),
		'vk'       => array( 'vk.com', 'www.vk.com', 'vk.ru', 'www.vk.ru' ),
		'x'        => array( 'x.com', 'www.x.com', 'twitter.com', 'www.twitter.com' ),
		'boosty'   => array( 'boosty.to', 'www.boosty.to' ),
		'discord'  => array( 'discord.gg', 'discord.com', 'www.discord.com' ),
	);

	/**
	 * Validates an HTTPS URL against the allowlist for a primary or extra social link.
	 *
	 * @param string $raw     Raw URL string.
	 * @param string $network Network key (`primary`, `telegram`, `youtube`, `twitch`, `vk`).
	 * @return string|null Valid normalized HTTPS URL, or null when invalid.
	 */
	public static function validate( string $raw, string $network = 'primary' ): ?string {
		$url = trim( $raw );
		if ( '' === $url || strlen( $url ) > self::MAX_URL_LENGTH || preg_match( '/[\x00-\x20\x7F]/', $url ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return null;
		}

		$host = strtolower( trim( (string) ( $parts['host'] ?? '' ), '.' ) );
		if ( '' === $host || ! self::is_allowed_host( $host, $network ) ) {
			return null;
		}

		$sanitized = esc_url_raw( $url, array( 'https' ) );
		return '' !== $sanitized ? $sanitized : null;
	}

	/**
	 * Detects the social network identifier from an HTTPS URL.
	 *
	 * @param string $url Validated HTTPS URL.
	 */
	public static function detect_network( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		foreach ( self::NETWORK_HOSTS as $network => $hosts ) {
			if ( in_array( $host, $hosts, true ) ) {
				return $network;
			}
		}
		return 'website';
	}

	/**
	 * Checks whether a host is permitted for the given network type.
	 *
	 * @param string $host    Lowercase hostname.
	 * @param string $network Network identifier.
	 */
	private static function is_allowed_host( string $host, string $network ): bool {
		if ( 'primary' !== $network ) {
			$allowed = self::NETWORK_HOSTS[ $network ] ?? array();
			return in_array( $host, $allowed, true );
		}

		foreach ( self::NETWORK_HOSTS as $hosts ) {
			if ( in_array( $host, $hosts, true ) ) {
				return true;
			}
		}

		return self::is_public_domain( $host );
	}

	/**
	 * Checks whether a hostname is a valid public domain (not localhost, internal, or IP).
	 *
	 * @param string $host Lowercase hostname.
	 */
	private static function is_public_domain( string $host ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( 'localhost' === $host || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) || str_ends_with( $host, '.localhost' ) ) {
			return false;
		}
		return 1 === preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $host );
	}
}
