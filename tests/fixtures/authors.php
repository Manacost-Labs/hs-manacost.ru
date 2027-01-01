<?php
// Author card validation and page markup; only WordPress and shared tool boundaries are substituted.
define( 'ABSPATH', '/' );
define( 'HOUR_IN_SECONDS', 3600 );
function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_textarea_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_parse_url( $v, $part = -1 ) { return parse_url( $v, $part ); }
function esc_url_raw( $v, $protocols = null ) { return $v; }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function wp_attachment_is_image( $id ) { return 7 === $id; }
function get_term_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ] ?? ''; }
function wp_date( $format, $time = null ) { return gmdate( $format, $time ?? time() ); }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
final class HS_Category_Archive { public static function shared_art( $key, $base ) { return array( 'src' => $base . $key . '.webp' ); } }
final class HS_Card_Image { public static function avatar( $url, $name, $size ) { return '<span class="hs-avatar">' . esc_url( $url ) . '</span>'; } }
final class HS_Tool_Controls {
	public static function cover( $image, $text, $href, $fallback, $eager ) { return '<a class="hs-cover" href="' . esc_url( $href ) . '" data-eager="' . (int) $eager . '">' . $text . '</a>'; }
	public static function section( $title ) { return '<h2>' . esc_html( $title ) . '</h2>'; }
}
final class HS_Archetypes_Render {
	public static function category_base() { return 'https://example.test/art/'; }
	public static function section_head( $title, ...$rest ) { return '<h1>' . esc_html( $title ) . '</h1>'; }
	public static function number( $n ) { return (string) $n; }
	public static function plural( $n, $one, $few, $many ) { return 1 === $n ? $one : ( $n < 5 ? $few : $many ); }
}
final class HS_Authors_Seo { public const TRAIL = array(); }
$mu = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/';
require $mu . 'hs-author-profile/class-hs-author-profile-url.php';
require $mu . 'hs-author-profile/class-hs-author-profile-store.php';
require $mu . 'hs-authors/profile.php';
require $mu . 'hs-authors/render.php';

// A tag without a card, and stored rubbish, is not an author.
check( false === HS_Authors_Profile::get( 1 )['enabled'], 'A tag without a card is not an author' );
$GLOBALS['meta'][2] = array( 'enabled' => array(), 'avatar_id' => array( 7 ), 'title' => array( 'x' ), 'links' => 'x', 'art' => 5 );
check( array( 'enabled' => false, 'avatar_id' => 0, 'title' => '', 'bio' => '', 'art' => '', 'links' => array() ) === HS_Authors_Profile::get( 2 ), 'Rubbish becomes an empty card' );

$result = HS_Authors_Profile::validate( array( 'enabled' => '1', 'avatar_id' => '9', 'title' => ' Стример ', 'art' => '../../secret', 'links' => array( 'telegram' => 'https://t.me/one', 'twitch' => 'http://twitch.tv/one', 'vk' => 'javascript:alert(1)', 'other' => 'https://t.me/x' ) ) );
check( array( 'avatar_id', 'link_twitch', 'link_vk' ) === array_keys( $result['errors'] ), 'Wrong fields are named: ' . implode( ', ', array_keys( $result['errors'] ) ) );
check( array( 'telegram' => 'https://t.me/one' ) === $result['card']['links'] && 0 === $result['card']['avatar_id'] && '' === $result['card']['art'], 'Refused values never reach the card' );
check( 'reno' === HS_Authors_Profile::art( 'reno', 5 ) && HS_Authors_Profile::art( '', 5 ) === HS_Authors_Profile::art( 'nope', 5 ), 'A tag without art always gets the same one' );
foreach ( array_keys( HS_Authors_Profile::ARTS ) as $key ) {
	$files = array( $key . '.webp', $key . '-700.webp', $key . '-820.webp' );
	check( array() !== array_filter( $files, static fn( $file ) => is_file( $mu . 'hs-manacost-category-archive/art/' . $file ) ), 'Art exists: ' . $key );
}

$evil  = '"><script>alert(1)</script>';
$post  = array( 'id' => 1, 'title' => $evil, 'url' => 'https://example.test/a/', 'image' => '', 'time' => gmmktime( 0, 0, 0, 3, 5, 2020 ) );
$guest = array( 'name' => $evil, 'url' => 'https://example.test/tag/one/', 'total' => 1, 'photo' => '', 'title' => $evil, 'bio' => $evil, 'art' => 'reno', 'links' => array( 'telegram' => 'https://t.me/one', 'unknown' => 'https://x.test/' ), 'post' => $post );
$html  = HS_Authors_Render::page( array( 'guests' => array( $guest, array( 'total' => 3, 'bio' => '', 'links' => array() ) + $guest ), 'staff' => array( array( 'name' => $evil, 'url' => 'https://example.test/author/a/', 'total' => 12, 'photo' => '', 'title' => '', 'post' => $post ) ) ) );
check( ! str_contains( $html, '<script' ), 'Everything stored is escaped' );
check( str_contains( $html, '>1 статья</a>' ) && str_contains( $html, '>Все 3 статьи</a>' ) && str_contains( $html, '<small>12 статей</small>' ), 'Counts are in words' );
check( 1 === substr_count( $html, 'class="hs-au-bio"' ) && 1 === substr_count( $html, 'target="_blank" rel="nofollow noopener"' ), 'Empty parts are left out' );
check( str_contains( $html, 'datetime="2020-03-05">5 March 2020<' ), 'An old article shows its year' );
check( str_contains( HS_Authors_Render::page( array( 'guests' => array(), 'staff' => array() ) ), 'Авторов пока нет' ), 'An empty page says so' );
echo "PASS\n";
