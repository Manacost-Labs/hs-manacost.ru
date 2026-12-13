<?php
/**
 * Integration fixture: the real hourly job and the real Data API client against copies of the answers.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress. The Data API is answered
 * by pre_http_request, so the client's path rules, JSON checks and caching are the real ones. Three
 * earlier days are put in the history first, as the job would have collected them.
 *
 * @package HSManacost
 */

$dir      = '/var/www/html/.integration/arena-class-tiers/';
$answers  = array(
	'https://api.kolodahearthstone.com/v1/arena/classes?limit=20&source_id=hsreplay_arena' => (string) file_get_contents( $dir . 'classes.json' ),
);
$requests = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $answers, &$requests ) {
		$requests[] = $url;
		if ( isset( $answers[ $url ] ) ) {
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => $answers[ $url ],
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

delete_option( HS_Arena_Legendaries_Page::DISABLE_OPTION );
$groups = HS_Arena_Legendaries_Data::normalize( json_decode( (string) file_get_contents( $dir . 'dataset.json' ), true ) );
update_option( HS_Arena_Legendaries_Sync::OPTION, $groups, false );
delete_option( HS_Arena_Class_Tiers_Page::DISABLE_OPTION );
// Patches come from the site's «Обновление …» articles: one before the stored days, one inside them.
foreach ( array( 'Обновление 37.0.2: баланс Арены' => '2026-11-03 18:30:00', 'Обновление 37.2 уже в игре: новые карты' => '2026-12-04 12:00:00' ) as $title => $date ) {
	if ( ! get_page_by_path( sanitize_title( $title ), OBJECT, 'post' ) ) {
		wp_insert_post(
			array(
				'post_title'    => $title,
				'post_name'     => sanitize_title( $title ),
				'post_status'   => 'publish',
				'post_date'     => $date,
				'post_date_gmt' => $date,
				'post_content'  => 'Integration fixture.',
			)
		);
	}
}
$history = array();
foreach ( (array) json_decode( (string) file_get_contents( $dir . 'earlier.json' ), true ) as $body ) {
	$day = HS_Arena_Class_Tiers_Data::normalize( $body );
	if ( null !== $day ) {
		$history = HS_Arena_Class_Tiers_Sync::record( $history, $day['classes'], $day['fetched_at'] );
	}
}
// The last earlier reading is the day of the current one: drop it, so the run adds the day itself.
array_pop( $history );
update_option( HS_Arena_Class_Tiers_Sync::OPTION, array( 'history' => $history ), false );
$stats  = HS_Arena_Class_Tiers_Sync::run();
$stored = HS_Arena_Class_Tiers_Sync::stored();

echo wp_json_encode(
	array(
		'stats'    => $stats,
		'classes'  => array_keys( $stored['classes'] ),
		'days'     => array_keys( $stored['history'] ),
		'patches'  => array_column( $stored['patches'], 'version' ),
		'requests' => $requests,
		'url'      => HS_Arena_Class_Tiers_Page::url(),
	),
	JSON_UNESCAPED_UNICODE
);
