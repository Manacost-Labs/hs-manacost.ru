<?php
define( 'ABSPATH', '/' );
function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function sanitize_text_field( $s ) { return $s; }
function wp_unslash( $s ) { return $s; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function esc_html( $s ) { return htmlspecialchars( $s ); }
function esc_attr( $s ) { return htmlspecialchars( $s ); }
function esc_url( $s ) { return htmlspecialchars( $s ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function do_action( $hook, ...$args ) { echo 'hs_render_section_head' === $hook ? '<h1>' . esc_html( $args[0] ) . '</h1><p>' . esc_html( $args[3] ) . '</p>' : ''; }
function get_header() { echo '<header></header>'; }
function get_footer() { echo '<footer></footer>'; }
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-assets.php';
foreach ( array( '/assets', '/assets/?test=1', '/assets/', '/assets/other/', '/?hs_assets=1' ) as $uri ) {
    $_SERVER['REQUEST_URI'] = $uri;
    $result = HS_Assets::request( array( 'hs_assets' => 1, 'p' => 3 ) );
    $expected = in_array( $uri, array( '/assets', '/assets/?test=1', '/assets/' ), true ) ? array( 'hs_assets' => 1 ) : array( 'p' => 3 );
    if ( $result !== $expected ) {
        throw new RuntimeException( $uri );
    }
}
parse_str( $argv[1] ?? '', $_GET );
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-assets/template.php';
