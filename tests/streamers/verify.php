<?php
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
require __DIR__ . '/provider.php';
function check( $ok, $message ) { if ( ! $ok ) { fwrite( STDERR, $message . PHP_EOL ); exit( 1 ); } }
function add_filter( $hook, $fn, $priority = 10 ) { $GLOBALS['hooks'][ $hook ][ $priority ] = $fn; }
function add_action( ...$args ) { add_filter( ...$args ); }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) {
	check( false === $autoload, 'Snapshots must not autoload' );
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function wp_parse_url( $url, $part ) { return parse_url( $url, $part ); }
function wp_unslash( $s ) { return $s; }
function get_transient( $key ) { return false; }
function set_transient( ...$args ) {}
function delete_transient( ...$args ) {}
function do_action( ...$args ) {}
function wp_clear_scheduled_hook( $hook ) {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function apply_filters( $key, $value ) { return $value; }
class WP_Error {}
class Manacost_Koloda_API {
	public static string $mode = '';
	public static int $calls = 0;
	public static function get( $path, $query ) {
		++self::$calls;
		$data = streamers_response( $path );
		if ( 'paged' === self::$mode && str_ends_with( $path, '/decks' ) ) {
			$data['meta']['count'] = 201;
			$data['data'] = array_fill( 0, $query['offset'] === 0 ? 200 : 1, $data['data'][0] );
			if ( $query['offset'] === 200 ) {
				$data['data'][0]['deck_code'] = 'AAECAf0EAA8BAgMEBQYHCAkKCwwNDg8A';
				$data['data'][0]['format'] = 'wild';
			}
		}
		switch ( self::$mode ) {
			case 'error': return new WP_Error();
			case 'empty': $data['data'] = array(); break;
			case 'old': $data['meta']['fetched_at'] = $data['meta']['observed_at'] = '2000-01-01T00:00:00Z'; break;
			case 'short': $data['meta']['count'] = 4; break;
		}
		return array( 'data' => $data, 'stale' => false );
	}
}
$mu = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/';
require $mu . 'hs-archetypes/values.php';
require $mu . 'hs-archetypes/parse.php';
require $mu . 'hs-archetypes/data.php';
require $mu . 'hs-archetypes/render-parts.php';
if ( is_file( $mu . 'hs-streamers.php' ) ) { require $mu . 'hs-streamers.php'; }
check( isset( $hooks['pre_handle_404'][20] ), 'No streamers route after Newspaper 404 handling' );
function route( $url ) {
	$_SERVER['REQUEST_URI'] = $url;
	return HS_Streamers_Page::request( array( 'other' => 1 ) );
}
check( isset( route( '/else/' )['other'] ), 'Foreign route intercepted' );
check( isset( route( '/streamers/' )['hs_streamers'] ), 'Missing catalogue' );
check( isset( route( '/streamers/foo/bar/' )['error'] ), 'Invalid subpath accepted' );
HS_Streamers_Sync::run();
check( isset( route( '/streamers/snow_ice/' )['hs_streamers'] ), 'Missing profile' );
check( isset( route( '/streamers/unknown/' )['error'] ), 'Unknown profile accepted' );
$snapshot = get_option( 'hs_streamers_index' );
check( isset( $snapshot['players']['snow_ice'] ), 'Provider row missing' );
check( ! str_contains( serialize( $snapshot ), 'invalid.example' ), 'Foreign avatar accepted' );
foreach ( array( 'empty', 'error', 'old', 'short' ) as $mode ) {
	Manacost_Koloda_API::$mode = $mode;
	HS_Streamers_Sync::run();
	check( get_option( 'hs_streamers_index' ) === $snapshot, "Replaced good data with $mode" );
}
$calls = Manacost_Koloda_API::$calls;
$view = HS_Streamers_Data::view( '', array( 'q' => 'snow', 'language' => 'ru', 'live' => '1' ) );
check( count( $view['rows'] ) === 1, 'Fresh live channel missing' );
$options['hs_streamers_live']['observed'] = 1;
check( ! HS_Streamers_Data::view( '', array( 'live' => '1' ) )['rows'], 'Expired live observation shown' );
check( ! HS_Streamers_Data::view( 'snow_ice', array( 'format' => 'wild' ) )['rows'], 'Wrong format' );
$profile = HS_Streamers_Data::view( 'snow_ice', array( 'class' => 'deathknight' ) );
check( 9 === $profile['rows'][0]['wins'], 'Profile deck missing' );
check( 9 === $profile['week']['wins'], 'Week summary missing' );
check( $calls === Manacost_Koloda_API::$calls, 'Rendering made network requests' );
Manacost_Koloda_API::$mode = 'paged';
HS_Streamers_Sync::run();
check( 1 === HS_Streamers_Data::view( 'snow_ice', array( 'format' => 'wild' ) )['total'], 'Missing deck beyond first 200' );
check( 1 === HS_Streamers_Data::view( '', array( 'format' => 'wild' ) )['total'], 'Directory lost active decks outside recent preview' );
$calls = Manacost_Koloda_API::$calls;
$options['hs_streamers_disabled'] = true;
check( isset( route( '/streamers/' )['error'] ), 'Switch ignored' );
HS_Streamers_Sync::run();
check( $calls === Manacost_Koloda_API::$calls, 'Render or disabled cron made network requests' );
echo "PASS\n";
