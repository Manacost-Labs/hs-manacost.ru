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
$rows = array();
foreach ( array( 1 => 'Wild', 2 => 'Standard' ) as $format => $name ) {
    $rows[] = array(
        'title' => 'Тест ' . $name,
        'class' => 'Mage',
        'format' => $name,
        'deck_code' => base64_encode( "\0\1" . chr( $format ) . "\1\4\1\6\0\0" ),
        'games' => 28,
        'win_rate' => 52,
    );
}
$data = array( 'state' => 'ok', 'fetched_at' => gmdate( 'c' ), 'data' => array( 'structured' => array( 'rows' => $rows ) ) );
add_filter( 'pre_http_request', static function ( $result, $args, $url ) use ( $data ) {
    if ( 'https://api.kolodahearthstone.com/datasets/hsguru_fun_decks' !== $url ) return $result;
    return array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'application/json' ), 'body' => wp_json_encode( $data ) );
}, 999, 3 );
delete_option( 'hs_fun_decks_snapshot' );
delete_transient( 'hs_koloda_' . hash( 'sha256', 'https://api.kolodahearthstone.com/datasets/hsguru_fun_decks' ) );
do_action( 'hs_fun_decks_sync' );
if ( ! HS_Fun_Decks_Data::rows( 'wild', 'mage' ) || ! wp_next_scheduled( 'hs_fun_decks_sync' ) ) {
    WP_CLI::error( 'No scheduled catalogue' );
}
