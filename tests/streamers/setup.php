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
require '/var/www/html/.integration/streamers-provider.php';
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( 'api.kolodahearthstone.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
		return new WP_Error( 'unexpected_request' );
	}
	return array(
		'headers' => array( 'content-type' => 'application/json' ),
		'body' => wp_json_encode( streamers_response( wp_parse_url( $url, PHP_URL_PATH ) ) ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies' => array(), 'filename' => null,
	);
}, 10, 3 );
delete_option( 'hs_streamers_disabled' );
HS_Streamers_Sync::schedule();
HS_Streamers_Sync::run();
foreach ( array( 'hs_streamers_index', 'hs_streamers_live', 'hs_streamers_decks_snow_ice' ) as $key ) {
	if ( ! get_option( $key ) || isset( wp_load_alloptions()[ $key ] ) ) {
		throw new RuntimeException( 'Missing or autoloaded ' . $key );
	}
}
