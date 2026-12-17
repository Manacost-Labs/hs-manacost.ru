<?php
/**
 * Integration provider: answers the card library's provider requests from the sample documents through the
 * WordPress HTTP API, so the shared client, its size limits and the import job run unchanged.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once WP_PLUGIN_DIR . '/hs-tooltip/hs-smart-tooltip.php';
require_once ABSPATH . '.integration/card-library-sample.php';
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( str_starts_with( (string) $url, 'https://api.hs-manacost.ru/v1/cards?' ) ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '{"data":[{"collectible":false}],"pagination":{"page":1,"total":1,"per_page":200,"total_pages":1}}',
			);
		}
		if ( ! str_starts_with( (string) $url, 'https://api.kolodahearthstone.com/' ) ) {
			return $pre;
		}
		$GLOBALS['card_library_provider_calls'] = ( $GLOBALS['card_library_provider_calls'] ?? 0 ) + 1;
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$payload = card_library_sample( (string) wp_parse_url( $url, PHP_URL_PATH ), $query );
		if ( null === $payload ) {
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => '{"error":"not_found"}',
				'response' => array( 'code' => 404 ),
			);
		}
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $payload ),
			'response' => array( 'code' => 200 ),
		);
	},
	99,
	3
);
