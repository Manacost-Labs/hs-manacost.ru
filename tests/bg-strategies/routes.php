<?php
define( 'ABSPATH', __DIR__ );
function add_filter( ...$args ) {}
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
