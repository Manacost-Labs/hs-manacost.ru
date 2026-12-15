<?php
// Soft navigation helper without WordPress: hooks, the marked part, the script dependency and the optimizer exclusion.
// `php tests/fixtures/soft-nav.php` prints PASS.
define( 'ABSPATH', '/' );
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = array( $callback, $priority ); return true; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { return add_action( $hook, $callback, $priority, $args ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function plugin_dir_url( $file ) { return 'https://fixture.invalid/wp-content/mu-plugins/'; }
function wp_script_is( $handle, $status ) { return 'registered' === $status && isset( $GLOBALS['scripts'][ $handle ] ); }
function wp_register_script( $handle, $src, $deps, $ver, $args ) { $GLOBALS['scripts'][ $handle ] = compact( 'src', 'deps', 'ver', 'args' ); return true; }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

function wp_style_is( $handle, $status ) { return in_array( $handle, $GLOBALS['styles'], true ); }
function wp_enqueue_style( $handle, $src, $deps, $version ) { $GLOBALS['loaded'][] = $handle; }

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-soft-nav.php';

check( array( array( HS_Soft_Nav::class, 'register_script' ), 1 ) === $GLOBALS['hooks']['wp_enqueue_scripts'][0], 'The script is registered before the pages enqueue theirs' );
foreach ( array( 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions' ) as $hook ) {
	check( isset( $GLOBALS['hooks'][ $hook ] ), 'Kept out of delayed scripts: ' . $hook );
}
check( array() === HS_Soft_Nav::dependency(), 'No dependency while the script is not registered (WordPress would drop the page script)' );
HS_Soft_Nav::register_script();
$script = $GLOBALS['scripts']['hs-soft-nav'];
check( 'https://fixture.invalid/wp-content/mu-plugins/hs-soft-nav/soft-nav.js' === $script['src'] && array() === $script['deps'], 'Script address, no dependencies' );
check( array( 'in_footer' => true, 'strategy' => 'defer' ) === $script['args'], 'Deferred in the footer' );
check( 1 === preg_match( '/^1\.0\.0\.\d+$/', $script['ver'] ), 'Version follows the file' );
check( array( 'hs-soft-nav' ) === HS_Soft_Nav::dependency(), 'Pages depend on the registered script' );

check( '<div class="hs-swap" data-hs-swap="bg-heroes"><main>x</main></div><template data-hs-swap-end="bg-heroes"></template>' === HS_Soft_Nav::region( 'bg-heroes', '<main>x</main>' ), 'Marked part and its end' );
check( str_contains( HS_Soft_Nav::region( 'Bad Key"<', '' ), 'data-hs-swap="badkey"' ), 'The part name is a plain key' );

$rules = HS_Soft_Nav::exclude_script( array( 'a.js' ) );
check( array( 'a.js', '/wp-content/mu-plugins/hs-soft-nav/soft-nav.js' ) === $rules && $rules === HS_Soft_Nav::exclude_script( $rules ), 'Exclusion added once' );
check( 'x' === HS_Soft_Nav::exclude_script( 'x' ), 'Foreign values pass through' );
$GLOBALS['styles'] = array( 'unrelated' );
$GLOBALS['loaded'] = array();
HS_Soft_Nav::tool_styles();
check( array() === $GLOBALS['loaded'], 'No tool styles on unrelated pages' );
$GLOBALS['styles'] = array( 'hs-archetypes', 'hs-card-library' );
HS_Soft_Nav::tool_styles();
check( array( 'hs-tool-controls' ) === $GLOBALS['loaded'], 'Shared controls load once' );
echo "PASS\n";
