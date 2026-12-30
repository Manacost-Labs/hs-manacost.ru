<?php
/**
 * Hourly, atomic refresh of public Morph labels.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only the scheduled catalogue pass asks GitHub for a revision. */
final class HS_Archetypes_Morph_Sync {
	private const HEAD_URL = 'https://api.github.com/repos/Manacost-Labs/Morph/commits/main';
	private const RAW_URL  = 'https://raw.githubusercontent.com/Manacost-Labs/Morph/';
	private const LIMIT    = 262144;

	/** Return true only if published labels changed. */
	public static function refresh(): bool {
		if ( get_option( 'hs_archetypes_morph_disabled' ) || get_transient( 'hs_archetypes_morph_wait' ) ) {
			return false;
		}
		$old = get_option( HS_Archetypes_Morph::OPTION, array() );
		$sha = trim( self::read( self::HEAD_URL, 'application/vnd.github.sha' ) );
		if ( ! preg_match( '/^[0-9a-f]{40}$/D', $sha ) ) {
			do_action( 'hs_archetypes_morph_result', 'revision_failed' );
			return false;
		}
		if ( ( $old['sha'] ?? '' ) === $sha ) {
			do_action( 'hs_archetypes_morph_result', 'unchanged' );
			return false;
		}
		$previous = $old['sets'] ?? HS_Archetypes_Morph::bundled();
		$sets     = array();
		foreach ( array( 'standard', 'wild' ) as $format ) {
			$body  = self::read( self::RAW_URL . $sha . '/data/names/' . $format . '.json', 'application/json' );
			$names = self::parse( $body );
			if ( ! $names || count( $names ) < 0.9 * count( $previous[ $format ] ) ) {
				do_action( 'hs_archetypes_morph_result', $format . '_failed' );
				return false;
			}
			$sets[ $format ] = $names;
		}
		$value = array(
			'sha'     => $sha,
			'sets'    => $sets,
			'updated' => time(),
		);
		if ( ! update_option( HS_Archetypes_Morph::OPTION, $value, false ) ) {
			do_action( 'hs_archetypes_morph_result', 'write_failed' );
			return false;
		}
		HS_Archetypes_Morph::forget();
		HS_Archetypes_Data::forget();
		do_action( 'hs_archetypes_morph_result', 'published' );
		return $sets !== $previous;
	}

	/**
	 * Reject the entire file if an entry cannot be used as a plain display label.
	 *
	 * @param string $body Raw JSON.
	 * @return array<string,string>
	 */
	private static function parse( string $body ): array {
		$data  = json_decode( $body, true, 6 );
		$names = array();
		if ( ! is_array( $data ) ) {
			return array();
		}
		foreach ( $data as $key => $row ) {
			$label = $row['ru'] ?? null;
			if ( ! is_string( $key ) || ! is_string( $label ) || ! preg_match( '/[a-z]/i', $key )
				|| ! preg_match( '/[а-яё]/iu', $label ) || preg_match( '/[<>\p{C}]/u', $key . $label )
				|| mb_strlen( $key ) > 72 || mb_strlen( $label ) > 80 ) {
				return array();
			}
			$names[ $key ] = trim( $label );
		}
		return $names;
	}

	/**
	 * No credentials, redirects or immediate retries.
	 *
	 * @param string $url Fixed GitHub endpoint.
	 * @param string $accept Response type.
	 */
	private static function read( string $url, string $accept ): string {
		$response = wp_safe_remote_get(
			$url,
			array(
				'headers'             => array( 'Accept' => $accept ),
				'user-agent'          => 'HS-Manacost-Morph',
				'timeout'             => 3,
				'redirection'         => 0,
				'limit_response_size' => self::LIMIT + 1,
			)
		);
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $status || 403 === $status ) {
			$delay = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			set_transient( 'hs_archetypes_morph_wait', 1, max( HOUR_IN_SECONDS, min( DAY_IN_SECONDS, $delay ) ) );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		return 200 === $status && strlen( $body ) <= self::LIMIT ? $body : '';
	}
}
