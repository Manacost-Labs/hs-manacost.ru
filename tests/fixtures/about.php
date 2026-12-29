<?php
// About page [hs_about]: live numbers, author threshold, links and cache reset; only WordPress boundaries are substituted.
define( 'ABSPATH', '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'YEAR_IN_SECONDS', 31536000 );
$GLOBALS['hooks']      = array();
$GLOBALS['transients'] = array();
$GLOBALS['queries']    = array();
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][] = $hook; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][] = $hook; }
function add_shortcode( $tag, $cb ) { $GLOBALS['hooks'][] = 'shortcode:' . $tag; }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
function wp_count_posts( $type ) { return (object) array( 'publish' => 'post' === $type ? 8219 : 5535 ); }
function get_userdata( $id ) { return in_array( $id, array( 1, 48 ), true ) ? new WP_User( $id ) : false; }
function get_author_posts_url( $id ) { return 'https://example.test/author/u' . $id . '/'; }
function count_user_posts( $id ) { return 48 === $id ? 4858 : 3358; }
class WP_User { public $ID; public $display_name; public function __construct( $id ) { $this->ID = $id; $this->display_name = 48 === $id ? 'Alexey' : '<b>Zulutan</b>'; } }
class WP_Post { public $post_type; public function __construct( $t ) { $this->post_type = $t; } }
class HS_Ad_Rates_Model { public static function get() { return array( 'settings' => array( 'vk_subscribers' => '107 000' ) ); } }
class FakeDb {
	public $posts = 'wp_posts';
	public function prepare( $sql, ...$args ) { $GLOBALS['queries'][] = array( $sql, $args ); return $sql; }
	public function get_var( $sql ) { return '417'; }
	public function get_results( $sql ) { return array( (object) array( 'id' => '48', 'n' => '239' ), (object) array( 'id' => '1', 'n' => '175' ), (object) array( 'id' => '99', 'n' => '7' ) ); }
}
$GLOBALS['wpdb'] = new FakeDb();
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-about.php';

check( in_array( 'shortcode:hs_about', $GLOBALS['hooks'], true ) && in_array( 'transition_post_status', $GLOBALS['hooks'], true ), 'Hooks registered' );

$html = HS_About_Render::shortcode();
$nb   = "\u{00A0}";
$facts = HS_About_Render::facts();
check( in_array( "8{$nb}219 статей", $facts, true ), 'Article count' );
check( in_array( "5{$nb}535 колод в ленте", $facts, true ), 'Deck count' );
check( in_array( '417 материалов за последний год', $facts, true ), 'Articles in the last year' );
check( in_array( "107{$nb}тыс. подписчиков ВКонтакте", $facts, true ), 'VK subscribers from ad settings' );
$years = (int) gmdate( 'Y' ) - 2014;
check( in_array( $years . ' ' . HS_About_Render::plural( $years, 'год', 'года', 'лет' ) . ' пишем о Hearthstone', $facts, true ), 'Years since 2014' );
check( str_contains( $html, '&lt;b&gt;Zulutan&lt;/b&gt;' ) && ! str_contains( $html, '<b><b>Zulutan' ), 'Author names are escaped' );
check( str_contains( $html, '239 материалов за год' ) && str_contains( $html, '175 материалов за год' ), 'Author yearly counts' );
check( str_contains( $html, 'href="https://example.test/avtory/">Все авторы и их каналы</a>' ), 'Link to all authors' );
check( 2 === substr_count( $html, 'class="hsab-avatar"' ), 'Missing users are skipped' );
check( str_contains( $html, 'HAVING n >= %d' ) === false && str_contains( $GLOBALS['queries'][1][0], 'HAVING n >= %d' ) && 5 === $GLOBALS['queries'][1][1][1], 'Authors need at least five articles a year' );
check( 5 === substr_count( $html, '<h2 class="hs-article-component hs-v-section"' ) && ! str_contains( $html, '<h1' ), 'Five sections, the title is in the masthead' );
check( ! str_contains( $html, 'gmail.com' ) && ! str_contains( $html, 'docs.google.com' ), 'Old contacts and form are gone' );
preg_match_all( '/href="([^"]+)"/', $html, $m );
foreach ( $m[1] as $url ) {
	check( (bool) preg_match( '~^(https://example\.test/|https://(t\.me|vk\.com|www\.twitch\.tv|boosty\.to|www\.patreon\.com|github\.com)/|mailto:ad@hs-manacost\.ru$)~', $url ), 'Unexpected link: ' . $url );
}
preg_match_all( '/<a [^>]*target="_blank"[^>]*>/', $html, $blank );
foreach ( $blank[0] as $tag ) {
	check( str_contains( $tag, 'rel="noopener"' ), 'External links use noopener' );
}

check( isset( $GLOBALS['transients'][ HS_About_Stats::TRANSIENT ] ), 'Stats are cached' );
HS_About_Stats::forget_on_publish( 'draft', 'draft', new WP_Post( 'post' ) );
check( isset( $GLOBALS['transients'][ HS_About_Stats::TRANSIENT ] ), 'Draft saves keep the cache' );
HS_About_Stats::forget_on_publish( 'publish', 'future', new WP_Post( 'page' ) );
check( isset( $GLOBALS['transients'][ HS_About_Stats::TRANSIENT ] ), 'Pages keep the cache' );
HS_About_Stats::forget_on_publish( 'publish', 'draft', new WP_Post( 'hs_deck' ) );
check( ! isset( $GLOBALS['transients'][ HS_About_Stats::TRANSIENT ] ), 'Published deck drops the cache' );

check( 'год' === HS_About_Render::plural( 21, 'год', 'года', 'лет' ) && 'лет' === HS_About_Render::plural( 12, 'год', 'года', 'лет' ) && 'года' === HS_About_Render::plural( 23, 'год', 'года', 'лет' ) && 'лет' === HS_About_Render::plural( 111, 'год', 'года', 'лет' ), 'Russian plurals' );
echo "PASS\n";
