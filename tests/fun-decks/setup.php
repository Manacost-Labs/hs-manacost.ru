<?php
/** Disposable WordPress only, with the real Data API client and feed. */
if ( 'local' !== wp_get_environment_type() || '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'Requires local WordPress' );
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$activation = activate_plugin( 'wp-manacost-decks_old/unified-hs-plugins.php' );
if ( is_wp_error( $activation ) ) {
	throw new RuntimeException( $activation->get_error_message() );
}
// The isolated WordPress has no dependency on the current provider catalogue.
HS_Archetypes_Data::save_cards(
	array(
		6 => array( 'TEST_006', 'Защитница', 1, 'COMMON' ),
		7 => array( 'TEST_007', 'Огненный шар', 4, 'COMMON' ),
	) + HS_Archetypes_Data::cards()
);
$rows = array(
	array(
		'title'     => 'Mill Paladin',
		'class'     => 'Paladin',
		'format'    => 'Standard',
		'deck_code' => base64_encode( "\0\1\2\1\4\1\6\0\0" ),
		'games'     => 52,
		'win_rate'  => 36.5,
		'fun_score' => 95,
	),
	array(
		'title'     => 'Imbue Mage',
		'class'     => 'Mage',
		'format'    => 'Standard',
		'deck_code' => base64_encode( "\0\1\2\1\4\2\6\7\0\0" ),
		'games'     => 120,
		'win_rate'  => 54.2,
		'fun_score' => 80,
	),
	array(
		'title'     => 'Splendiferous Whizbang',
		'class'     => 'Death Knight',
		'format'    => 'Wild',
		'deck_code' => base64_encode( "\0\1\1\1\4\1\6\0\0" ),
		'games'     => 61,
		'win_rate'  => 70.5,
		'fun_score' => 90,
	),
	array(
		'title'     => 'Splendiferous Whizbang',
		'class'     => 'Mage',
		'format'    => 'Wild',
		'deck_code' => base64_encode( "\0\1\1\1\4\2\6\7\0\0" ),
		'games'     => 50,
		'win_rate'  => 60.0,
		'fun_score' => 85,
	),
	array(
		'title'     => 'DMH Warrior',
		'class'     => 'Warrior',
		'format'    => 'Wild',
		'deck_code' => base64_encode( "\0\1\1\1\4\3\6\7\10\0\0" ),
		'games'     => 70,
		'win_rate'  => 50.0,
		'fun_score' => 75,
	),
);
$data = array(
	'state'      => 'ok',
	'fetched_at' => gmdate( 'c' ),
	'data'       => array( 'structured' => array( 'rows' => $rows ) ),
);
add_filter(
	'pre_http_request',
	static function ( $result, $args, $url ) use ( $data ) {
		if ( 'https://api.kolodahearthstone.com/datasets/hsguru_fun_decks' !== $url ) {
			return $result;
		}
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $data ),
		);
	},
	999,
	3
);
delete_option( 'hs_fun_decks_snapshot' );
delete_transient( 'hs_koloda_' . hash( 'sha256', 'https://api.kolodahearthstone.com/datasets/hsguru_fun_decks' ) );
do_action( 'hs_fun_decks_sync' );
if ( ! HS_Fun_Decks_Data::rows( 'wild', 'mage' ) || ! wp_next_scheduled( 'hs_fun_decks_sync' ) ) {
	WP_CLI::error( 'No scheduled catalogue' );
}
