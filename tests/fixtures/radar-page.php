<?php
/** Render the actual radar template and the site's shared controls without a database. */
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'OBJECT', 'OBJECT' );
class WP_Post {
	public $post_content = '[hs_vs_radar_index]';
	public $post_password = '';
	public $post_status = 'publish';
	public $post_title = 'Радар <VS>';
	public $path = 'vs-radar';
}
function plugin_dir_url( $file ) { return '/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function has_action( $hook, $callback = null ) { return $callback ? in_array( $callback, $GLOBALS['hooks'][ $hook ] ?? array(), true ) : ! empty( $GLOBALS['hooks'][ $hook ] ); }
function has_filter( $hook ) { return isset( $GLOBALS['filters'][ $hook ] ); }
function apply_filters( $hook, ...$args ) { return $GLOBALS['filters'][ $hook ]( ...$args ); }
function add_filter( $hook, $callback ) { $GLOBALS['filters'][ $hook ] = $callback; }
function wp_enqueue_style( $name ) { $GLOBALS['styles'][] = $name; }
function wp_register_style( $name, $url, $deps, $version ) { $GLOBALS['assets'][ $name ] = array( $url, $version ); }
function wp_register_script( $name, $url, $deps, $version ) { $GLOBALS['assets'][ $name ] = array( $url, $version ); }
function do_action( $hook, ...$args ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $callback ) $callback( ...$args ); }
function is_page() { return true; }
function is_preview() { return $GLOBALS['preview'] ?? false; }
function get_queried_object() { return $GLOBALS['page']; }
function get_page_by_path() { return get_queried_object(); }
function get_page_uri( $post ) { return $post->path; }
function has_shortcode( $body, $tag ) { return str_contains( $body, '[' . $tag ); }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $url ) { return esc_html( $url ); }
function esc_attr__( $text ) { return esc_attr( $text ); }
function __( $text ) { return $text; }
function home_url( $path ) { return 'https://example.test' . $path; }
function get_header() { echo '<header></header>'; }
function get_footer() { echo '<footer></footer>'; }
function get_sidebar() { echo '<aside>Sidebar</aside>'; }
function get_the_title() { return get_queried_object()->post_title; }
function have_posts() { return $GLOBALS['remaining']; }
function the_post() { $GLOBALS['remaining'] = false; }
function the_content() { echo 'RADAR_CONTENT'; }
class td_util {
	public static function get_option( $key ) { return 'show_comments'; }
}
function comments_template() { echo 'COMMENTS'; }
function check( $condition, $why ) { if ( ! $condition ) throw new RuntimeException( $why ); }
$wp = dirname( __DIR__, 2 ) . '/wordpress/';
require $wp . 'mu-plugins/hs-archetypes.php';
require $wp . 'mu-plugins/hs-manacost-category-archive/archive.php';
require $wp . 'mu-plugins/hs-soft-nav.php';
require $wp . 'plugins/hs-parses-graphs-wp/hs-parses-graphs-wp.php';
$page = new WP_Post();
check( has_action( 'wp_enqueue_scripts', 'hs_parses_graphs_register_assets' ), 'Register radar assets on the frontend' );
hs_parses_graphs_register_assets();
foreach ( array( 'hs-parses-graphs-style' => 'assets/css/graphs.css', 'hs-parses-vs-radar' => 'assets/js/vs-radar.js' ) as $handle => $asset ) {
	check( $assets[ $handle ] === array( HS_PARSES_GRAPHS_URL . $asset, (string) filemtime( HS_PARSES_GRAPHS_DIR . $asset ) ), 'Version the registered asset from its file' );
}
check( empty( $styles ) && ! has_action( 'wp_enqueue_scripts', 'hs_parses_radar_page_assets' ), 'Do not style other pages' );
$template = $filters['template_include'] ?? static fn( $old ) => $old;
$render = static function () use ( $template ) {
	$GLOBALS['remaining'] = true;
	$file = $template( 'original' );
	check( 'original' !== $file, 'Dedicated radar heading was not selected' );
	ob_start();
	require $file;
	$html = ob_get_clean();
	check( substr_count( $html, '<h1' ) === 1 && str_contains( $html, 'Радар &lt;VS&gt;</h1>' ), 'One escaped title' );
	check( str_contains( $html, 'hs-cat-head__art' ) && str_contains( $html, 'aria-current="page"' ), 'Shared art and breadcrumbs' );
	check( substr_count( $html, 'RADAR_CONTENT' ) === 1 && str_contains( $html, 'COMMENTS' ), 'Keep page content and comments' );
	return $html;
};
check( ! str_contains( $render(), 'Sidebar' ), 'Full-width radar index' );
check( has_action( 'wp_enqueue_scripts', 'hs_parses_radar_page_assets' ), 'Load controls on a radar page' );
hs_parses_radar_page_assets();
check( array( 'hs-category-archive', 'hs-parses-graphs-style', 'hs-tool-controls' ) === $styles, 'Load the shared header and class controls with the radar style' );
$page->post_content = '[hs_vs_radar_chart class="Mage" lock_class="yes"]';
$page->path = 'vs-radar/mage';
$html = $render();
check( str_contains( $html, 'Sidebar' ) && str_contains( $html, 'href="https://example.test/vs-radar/"' ), 'Keep the sidebar and link back to classes' );
$nav = hs_parses_graphs_class_nav( 'mage' );
check( str_contains( $nav, 'data-hs-swap-nav=' ) && str_contains( $nav, '/vs-radar/mage/" aria-current="page"' ), 'The class remains selected on the shared control' );
check( 1 === substr_count( $nav, 'aria-current=' ) && str_contains( $nav, '/vs-radar/death-knight/' ), 'Class URLs and unique selection' );
unset( $GLOBALS['filters']['hs_tool_class_list'] );
$fallback = hs_parses_graphs_class_nav( 'mage' );
check( str_contains( $fallback, '<nav class="hs-vs-class-nav"' ) && str_contains( $fallback, '/vs-radar/mage/" aria-current="page"' ), 'The shortcode keeps plain links without the shared navigation' );
$preview = true;
check( 'original' === $template( 'original' ), 'Keep preview' );
$preview = false;
$page->post_password = 'protected';
check( 'original' === $template( 'original' ), 'Keep protected pages' );
$page->post_password = '';
$page->path = 'other/mage';
check( 'original' === $template( 'original' ), 'Embedded radars do not take over a page' );
$page->path = 'vs-radar/mage';
$page->post_content = 'New article';
check( 'original' === $template( 'original' ), 'Keep replacement content' );
echo "PASS\n";
