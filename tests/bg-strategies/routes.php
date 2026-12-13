<?php
define( 'ABSPATH', __DIR__ );
function add_filter( $hook, $callback, ...$args ) { $GLOBALS['filters'][ $hook ] = $callback; }
function status_header( $code ) {}
class WP_Query {
    public function is_main_query() { return true; }
    public function get( $key ) { return 'hs_bg_strategies' === $key; }
}
function get_option( $name, $default ) { return $default; }
function add_action( ...$args ) {}
function wp_unslash( $value ) { return $value; }
function sanitize_url( $value ) { return $value; }
function wp_json_file_decode( $file, $opts ) { return json_decode( file_get_contents( $file ), $opts["associative"] ); }
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-bg-strategies.php';
$root = '/battleground/strategies/';
foreach ( [ '', 'murloc-hand.html', 'mech-automaton.html?source=fs', 'undead-attack.html' ] as $suffix ) {
    $_SERVER['REQUEST_URI'] = $root . $suffix;
    $result = HS_BG_Strategies::request( [ 'error' => 404 ] );
    if ( empty( $result['hs_bg_strategies'] ) || isset( $result['error'] ) ) {
        throw new RuntimeException( $suffix );
    }
    if ( HS_BG_Strategies::canonical() !== 'https://hs-manacost.ru' . $root . explode( '?', $suffix )[0] ) {
        throw new RuntimeException( 'Wrong canonical' );
    }
}
foreach ( [ 'unknown.html', 'index.php', '../heroes/', 'murloc-hand.html/', 'a%2fb.html' ] as $suffix ) {
    $_SERVER['REQUEST_URI'] = $root . $suffix;
    if ( HS_BG_Strategies::request( [ 'hs_bg_strategies' => 1, 'p' => 42 ] ) !== [ 'p' => 42 ] ) {
        throw new RuntimeException( $suffix );
    }
}

$optimizers = [ 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets' ];
if ( isset( $GLOBALS['filters']['pre_option_manacost_telegram_strip_hidden'] ) ) {
    throw new RuntimeException( 'Telegram must remain under the site-wide setting off this route' );
}
if ( array_intersect( $optimizers, array_keys( $GLOBALS['filters'] ) ) ) {
    throw new RuntimeException( 'Optimizer rules must stay local to the catalog' );
}
$wp_query = new WP_Query();
HS_BG_Strategies::prepare();
foreach ( $optimizers as $hook ) {
    $filter = $GLOBALS['filters'][ $hook ] ?? null;
    if ( ! $filter || [ 'existing', '/wp-content/mu-plugins/hs-bg-strategies/' ] !== $filter( [ 'existing' ] ) ) {
        throw new RuntimeException( 'Catalog filters and dynamic styles need ' . $hook );
    }
}
