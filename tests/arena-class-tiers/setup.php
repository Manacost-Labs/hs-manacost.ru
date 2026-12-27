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

// Use the feed's real table schema and a disposable, offline dataset.
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$activation = activate_plugin( 'manacost-arena-feed/manacost-arena-feed.php' );
if ( is_wp_error( $activation ) ) {
	throw new RuntimeException( $activation->get_error_message() );
}
// The last, oldest run is an annotated sheet from the local collection, so its card shows the mana curve.
foreach ( array( 'mage', 'deathknight', 'deathknight', 'deathknight', 'deathknight', 'mage', 'hunter', 'warrior' ) as $index => $slug ) {
	$wpdb->replace(
		$wpdb->prefix . 'manacost_arena_images',
		array(
			'hash'         => md5( 'arena-' . $index ),
			'title'        => 'Arena',
			'player'       => 'Игрок ' . $index . ' <проба>',
			'class_slug'   => $slug,
			'record_label' => 5 === $index ? '11 - 2' : '12 - 2',
			'created_at'   => time() - $index * 100,
			'image_url'    => array( 6 => 'javascript:alert(1)', 7 => 'https://api.kolodahs.ru/output/c65e5be83d4e969125debc7834582a5a.jpg' )[ $index ] ?? 'https://api.kolodahs.ru/output/deck' . $index . '.jpg',
			'synced_at'    => current_time( 'mysql' ),
		)
	);
}
$term = term_exists( 'arena-hearthstone', 'category' ) ?: wp_insert_term( 'Арена', 'category', array( 'slug' => 'arena-hearthstone' ) );
foreach ( array( 'publish', 'draft' ) as $state ) {
	if ( ! get_page_by_path( 'arena-guide-' . $state, OBJECT, 'post' ) ) {
		wp_insert_post(
			array(
				'post_title'    => 'Обзор Арены ' . $state,
				'post_name'     => 'arena-guide-' . $state,
				'post_status'   => $state,
				'post_category' => array( $term['term_id'] ),
			)
		);
	}
}

// Keep the three daily readings around the 10 December release and its next-day news report.
$dir      = '/var/www/html/.integration/arena-class-tiers/';
$reading  = json_decode( file_get_contents( $dir . 'classes.json' ), true, 512, JSON_THROW_ON_ERROR );
$reading['meta']['fetched_at'] = '2026-12-11T17:00:05+00:00';
$answers  = array(
	'https://api.kolodahearthstone.com/v1/arena/classes?limit=20&source_id=hsreplay_arena' => wp_json_encode( $reading ),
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
// A fifth choice outside the overview, including tied, missing and zero rates.
foreach ( array( 'BE_004' => 50.56, 'WW_417' => null, 'BE_287' => 40.0 ) as $id => $wins ) {
	$index = array_search( $id, array_column( $groups['groups'], 'id' ), true );
	$groups['groups'][ $index ]['stats']['warrior'] = array( $wins, 75.0, null, null );
}
update_option( HS_Arena_Legendaries_Sync::OPTION, $groups, false );
delete_option( HS_Arena_Class_Tiers_Page::DISABLE_OPTION );
// Patches come from the site's «Обновление …» articles: one before the stored days, one inside them.
foreach ( array( 'Обновление 37.0.2: баланс Арены' => '2026-11-03 18:30:00', 'Обновление 37.2.2: изменения баланса' => '2026-12-11 01:03:35' ) as $title => $date ) {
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
		$history = HS_Arena_Class_Tiers_Sync::record( $history, $day['classes'], $day['fetched_at'] + 6 * DAY_IN_SECONDS );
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
