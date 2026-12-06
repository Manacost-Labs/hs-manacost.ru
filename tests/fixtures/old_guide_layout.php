<?php
// Archive guide layout & [hs_deck_copy]: validation, escaping, image/fallback rendering, scoped enqueue and delay-JS exclusions.
define( 'ABSPATH', '/' );
$GLOBALS['hooks']     = array();
$GLOBALS['enqueued']  = array();
$GLOBALS['singular']  = true;
$GLOBALS['post_obj']  = null;
$GLOBALS['img_urls']  = array( 42 => 'https://example.test/wp-content/uploads/2024/12/old-koloda-kod.jpg' );

function add_shortcode( $tag, $cb ) { $GLOBALS['hooks'][] = 'shortcode:' . $tag; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][] = 'action:' . $hook; }
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][] = 'filter:' . $hook; }
function is_singular() { return $GLOBALS['singular']; }
function get_queried_object() { return $GLOBALS['post_obj']; }
function has_shortcode( $content, $tag ) { return str_contains( (string) $content, '[' . $tag ); }
function plugin_dir_url( $file ) { return 'https://example.test/wp-content/mu-plugins/hs-old-guide-layout/'; }
function wp_enqueue_style( $h, $src, $deps = array(), $ver = false ) { $GLOBALS['enqueued'][] = 'style:' . $h . ':' . $src; }
function wp_enqueue_script( $h, $src, $deps = array(), $ver = false, $footer = false ) { $GLOBALS['enqueued'][] = 'script:' . $h . ':' . $src; }
function wp_script_add_data( $h, $k, $v ) { $GLOBALS['enqueued'][] = 'data:' . $h . ':' . $k . '=' . $v; }
function shortcode_atts( $pairs, $atts, $shortcode = '' ) { return array_merge( $pairs, is_array( $atts ) ? $atts : array() ); }
function absint( $v ) { return abs( (int) $v ); }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function wp_get_attachment_image_url( $id, $size = 'full' ) { return $GLOBALS['img_urls'][ (int) $id ] ?? false; }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
class WP_Post {
	public $post_content;
	public function __construct( $c ) { $this->post_content = $c; }
}
function check( $ok, $msg ) { if ( ! $ok ) { throw new RuntimeException( $msg ); } }

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-old-guide-layout.php';

check( in_array( 'shortcode:hs_deck_copy', $GLOBALS['hooks'], true ), 'Shortcode registered' );
check( in_array( 'filter:wp_resource_hints', $GLOBALS['hooks'], true ), 'Resource hints filter registered' );
check( in_array( 'filter:rocket_delay_js_exclusions', $GLOBALS['hooks'], true ), 'Rocket exclusion registered' );
check( in_array( 'filter:perfmatters_delay_js_exclusions', $GLOBALS['hooks'], true ), 'Perfmatters exclusion registered' );
check( in_array( 'filter:rocket_lazyload_excluded_attributes', $GLOBALS['hooks'], true ), 'Rocket lazyload exclusion registered' );

// Invalid deck codes return empty output.
check( '' === HS_Old_Guide_Layout::shortcode( array( 'code' => 'short' ) ), 'Short code rejected' );
check( '' === HS_Old_Guide_Layout::shortcode( array( 'code' => '<script>alert(1)</script>' ) ), 'XSS code rejected' );

$valid_code = 'AAECAaoIBvboBY31BcekBvzABrrOBqXTBgzl5AW5/gWQgwazjQbDjwaopwbrqQacuAakwAbWwAbR0Abk6gYAAQPzswbHpAb2swbHpAbu3gbHpAYAAA==';

// Image button rendering.
$img_html = HS_Old_Guide_Layout::shortcode(
	array(
		'code'     => "  {$valid_code}\n",
		'image_id' => 42,
		'width'    => 180,
		'label'    => 'Скопировать <b>код</b>',
	)
);
check( str_contains( $img_html, 'class="hsog-copy-btn hsog-copy-btn--img"' ), 'Image button class' );
check( str_contains( $img_html, 'data-hsog-code="' . $valid_code . '"' ), 'Normalized deck code' );
check( str_contains( $img_html, 'aria-label="Скопировать код"' ), 'Stripped label in aria-label' );
check( str_contains( $img_html, 'src="https://example.test/wp-content/uploads/2024/12/old-koloda-kod.jpg"' ), 'Resolved attachment image URL' );
check( str_contains( $img_html, 'width="180"' ), 'Custom width respected' );
check( ! str_contains( $img_html, 'onclick=' ), 'No inline JS handlers' );

// Text fallback when image_id missing.
$txt_html = HS_Old_Guide_Layout::shortcode( array( 'code' => $valid_code, 'image_id' => 999 ) );
check( str_contains( $txt_html, 'class="hsog-copy-btn hsog-copy-btn--text"' ), 'Fallback text button class' );
check( str_contains( $txt_html, 'Скопировать код колоды' ), 'Default fallback label' );

// Assets do NOT enqueue on unrelated posts.
$GLOBALS['post_obj'] = new WP_Post( '<p>Обычная статья без архива</p>' );
HS_Old_Guide_Layout::enqueue();
check( array() === $GLOBALS['enqueued'], 'Unrelated post skips enqueue' );

// Assets DO enqueue when hsog marker or shortcode is present.
$GLOBALS['post_obj'] = new WP_Post( '<div class="hsog">[hs_deck_copy code="' . $valid_code . '"]</div>' );
HS_Old_Guide_Layout::enqueue();
check( count( $GLOBALS['enqueued'] ) === 3, 'Guide post enqueues CSS, JS and defer strategy' );

// Delay JS exclusion is idempotent.
$ex = HS_Old_Guide_Layout::exclude_from_delay_js( array( 'foo.js' ) );
$ex = HS_Old_Guide_Layout::exclude_from_delay_js( $ex );
check( count( $ex ) === 2 && in_array( 'hs-old-guide-layout/copy.js', $ex, true ), 'Delay JS exclusion added once' );

// Preconnect resource hint added only when guide references archive media origin.
$GLOBALS['post_obj'] = new WP_Post( '<div class="hsog"><p>No external media</p></div>' );
check( array() === HS_Old_Guide_Layout::resource_hints( array(), 'preconnect' ), 'No preconnect without archive media' );
$GLOBALS['post_obj'] = new WP_Post( '<div class="hsog"><img src="https://old.kolodahearthstone.ru/design/user/Garrosh.png" /></div>' );
$hints = HS_Old_Guide_Layout::resource_hints( array(), 'preconnect' );
$hints = HS_Old_Guide_Layout::resource_hints( $hints, 'preconnect' );
check( array( 'https://old.kolodahearthstone.ru' ) === $hints, 'Preconnect added once for archive media' );
check( array() === HS_Old_Guide_Layout::resource_hints( array(), 'preload' ), 'Non-preconnect relation untouched' );

// Rocket lazyload attribute exclusion is idempotent.
$ll = HS_Old_Guide_Layout::exclude_from_rocket_lazyload( array( 'skip-lazy' ) );
$ll = HS_Old_Guide_Layout::exclude_from_rocket_lazyload( $ll );
check( array( 'skip-lazy', 'hsog-' ) === $ll, 'Rocket lazyload exclusion added once' );

echo "PASS\n";
