<?php
/**
 * Integration fixture: the real hourly job and the real Data API client against a copy of the view.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress. The Data API is answered
 * by pre_http_request, so the client's path rules, JSON checks and caching are the real ones.
 *
 * @package HSManacost
 */

$body     = (string) file_get_contents( '/var/www/html/.integration/arena-card-tiers/view.json' );
$requests = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $body, &$requests ) {
		$requests[] = $url;
		if ( 'https://api.kolodahearthstone.com/demo/view/hsreplay_arena_cards_advanced' === $url ) {
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => $body,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		return new WP_Error( 'http_request_blocked', 'No network in the integration fixture.' );
	},
	10,
	3
);

delete_option( HS_Arena_Card_Tiers_Page::DISABLE_OPTION );
delete_option( HS_Arena_Card_Tiers_Sync::OPTION );
$stats  = HS_Arena_Card_Tiers_Sync::run();
$stored = HS_Arena_Card_Tiers_Sync::stored();
$counts = array();
foreach ( array_merge( array( 'all' ), array_keys( HS_Arena_Card_Tiers_Data::CLASSES ) ) as $key ) {
	$counts[ $key ] = count( HS_Arena_Card_Tiers_Data::for_page( $stored['cards'], $key ) );
}

echo wp_json_encode(
	array(
		'stats'    => $stats,
		'counts'   => $counts,
		'fetched'  => $stored['fetched_at'],
		'requests' => $requests,
		'url'      => HS_Arena_Card_Tiers_Page::url(),
	),
	JSON_UNESCAPED_UNICODE
);
