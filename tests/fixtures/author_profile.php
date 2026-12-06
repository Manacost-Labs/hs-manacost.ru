<?php
/**
 * Behavioral unit fixture for HS Author Profile.
 *
 * @package HS_Manacost
 */

define( 'ABSPATH', __DIR__ . '/' );

final class WP_User {
	public int $ID;
	public string $display_name;
	public string $user_login;
	public string $user_nicename;

	public function __construct( int $id, string $display_name, string $login = '', string $nicename = '' ) {
		$this->ID            = $id;
		$this->display_name  = $display_name;
		$this->user_login    = '' !== $login ? $login : strtolower( $display_name );
		$this->user_nicename = '' !== $nicename ? $nicename : $this->user_login;
	}
}

final class WP_Post {
	public int $ID;
	public string $post_status;
	public string $post_author;

	public function __construct( int $id, string $status, int $author_id ) {
		$this->ID          = $id;
		$this->post_status = $status;
		$this->post_author = (string) $author_id;
	}
}

$GLOBALS['users']        = array();
$GLOBALS['user_meta']    = array();
$GLOBALS['user_caps']    = array();
$GLOBALS['attachments']  = array();
$GLOBALS['enqueued_css'] = array();
$GLOBALS['state']        = array(
	'is_admin'       => false,
	'is_feed'        => false,
	'is_preview'     => false,
	'doing_ajax'     => false,
	'is_json'        => false,
	'is_singular'    => true,
	'in_the_loop'    => true,
	'is_main_query'  => true,
	'post_id'        => 0,
	'queried_object' => null,
);

function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function add_shortcode( ...$args ) {}
function is_admin() { return (bool) $GLOBALS['state']['is_admin']; }
function is_feed() { return (bool) $GLOBALS['state']['is_feed']; }
function is_preview() { return (bool) $GLOBALS['state']['is_preview']; }
function wp_doing_ajax() { return (bool) $GLOBALS['state']['doing_ajax']; }
function wp_is_json_request() { return (bool) $GLOBALS['state']['is_json']; }
function is_singular( $type = '' ) { return (bool) $GLOBALS['state']['is_singular']; }
function in_the_loop() { return (bool) $GLOBALS['state']['in_the_loop']; }
function is_main_query() { return (bool) $GLOBALS['state']['is_main_query']; }
function get_the_ID() { return (int) $GLOBALS['state']['post_id']; }
function get_queried_object_id() {
	$obj = $GLOBALS['state']['queried_object'];
	return $obj instanceof WP_Post ? $obj->ID : 0;
}
function get_queried_object() { return $GLOBALS['state']['queried_object']; }
function get_post_field( $field, $post_id ) {
	$obj = $GLOBALS['state']['queried_object'];
	if ( 'post_author' === $field && $obj instanceof WP_Post && $obj->ID === (int) $post_id ) {
		return $obj->post_author;
	}
	return '';
}
function get_userdata( $id ) { return $GLOBALS['users'][ (int) $id ] ?? false; }
function get_user_by( $field, $value ) {
	foreach ( $GLOBALS['users'] as $user ) {
		if ( 'login' === $field && $user->user_login === $value ) {
			return $user;
		}
		if ( 'slug' === $field && $user->user_nicename === $value ) {
			return $user;
		}
	}
	return false;
}
function user_can( $user_id, $cap, ...$args ) {
	$caps = $GLOBALS['user_caps'][ (int) $user_id ] ?? array();
	return ! empty( $caps[ $cap ] );
}
function get_user_meta( $user_id, $key = '', $single = false ) {
	$val = $GLOBALS['user_meta'][ (int) $user_id ][ $key ] ?? '';
	return $single ? $val : array( $val );
}
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['user_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}
function delete_user_meta( $user_id, $key ) {
	unset( $GLOBALS['user_meta'][ (int) $user_id ][ $key ] );
	return true;
}
function wp_attachment_is_image( $id ) { return ! empty( $GLOBALS['attachments'][ (int) $id ]['is_image'] ); }
function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) { return $GLOBALS['attachments'][ (int) $id ]['url'] ?? false; }
function get_avatar_url( $user_id, $args = array() ) { return 'https://gravatar.example/avatar/' . (int) $user_id; }
function absint( $val ) { return abs( (int) $val ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function esc_url_raw( $url, $protocols = null ) { return filter_var( $url, FILTER_VALIDATE_URL ) ? $url : ''; }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function sanitize_text_field( $str ) { return trim( preg_replace( '/[\r\n\t]+/', ' ', strip_tags( (string) $str ) ) ); }
function sanitize_textarea_field( $str ) { return trim( strip_tags( (string) $str ) ); }
function plugins_url( $path = '', $plugin = '' ) { return 'https://test.hs-manacost.ru/wp-content/mu-plugins/hs-author-profile/' . ltrim( (string) $path, '/' ); }
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) { $GLOBALS['enqueued_css'][ $handle ] = $src; }
function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	$out = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require_once __DIR__ . '/../../wordpress/mu-plugins/hs-author-profile/class-hs-author-profile-url.php';
require_once __DIR__ . '/../../wordpress/mu-plugins/hs-author-profile/class-hs-author-profile-store.php';
require_once __DIR__ . '/../../wordpress/mu-plugins/hs-author-profile/class-hs-author-profile-render.php';

// Users & capabilities.
$GLOBALS['users'][1] = new WP_User( 1, 'AdminUser', 'admin' );
$GLOBALS['users'][2] = new WP_User( 2, 'TrueBench', 'truebench', 'truebench-slug' );
$GLOBALS['users'][3] = new WP_User( 3, 'ReaderOnly', 'reader' );

$GLOBALS['user_caps'][1] = array( 'edit_posts' => true, 'edit_users' => true, 'edit_user' => true );
$GLOBALS['user_caps'][2] = array( 'edit_posts' => true, 'edit_user' => true );
// In real WordPress core every logged-in user (even a subscriber) has meta cap `edit_user` on self.
$GLOBALS['user_caps'][3] = array( 'read' => true, 'edit_user' => true );

$GLOBALS['attachments'][50] = array( 'is_image' => true, 'url' => 'https://cdn.hs-manacost.ru/uploads/truebench.webp' );
$GLOBALS['attachments'][51] = array( 'is_image' => false, 'url' => 'https://cdn.hs-manacost.ru/uploads/doc.pdf' );

// 1. Access control checks.
check( HS_Author_Profile_Store::can_edit_user( 2, 2 ), 'Author with edit_posts can edit own profile' );
check( ! HS_Author_Profile_Store::can_edit_user( 2, 1 ), 'Author cannot edit another user profile' );
check( HS_Author_Profile_Store::can_edit_user( 1, 2 ), 'Admin with edit_users can edit another user profile' );
check( ! HS_Author_Profile_Store::can_edit_user( 3, 3 ), 'Subscriber without edit_posts cannot edit profile' );
check( ! HS_Author_Profile_Store::can_edit_user( 0, 2 ), 'Guest cannot edit profile' );

// 2. Strict URL validation.
check( 'https://t.me/truebench' === HS_Author_Profile_Store::validate_url( 'https://t.me/truebench', 'primary' ), 'Telegram HTTPS accepted' );
check( 'https://www.twitch.tv/truebench' === HS_Author_Profile_Store::validate_url( 'https://www.twitch.tv/truebench', 'twitch' ), 'Twitch HTTPS accepted' );
check( 'https://truebench.gg/stream' === HS_Author_Profile_Store::validate_url( 'https://truebench.gg/stream', 'primary' ), 'Personal HTTPS site accepted for primary' );
check( null === HS_Author_Profile_Store::validate_url( 'http://t.me/truebench', 'primary' ), 'HTTP rejected' );
check( null === HS_Author_Profile_Store::validate_url( 'javascript:alert(1)', 'primary' ), 'javascript: rejected' );
check( null === HS_Author_Profile_Store::validate_url( 'https://localhost/profile', 'primary' ), 'localhost rejected' );
check( null === HS_Author_Profile_Store::validate_url( 'https://127.0.0.1/profile', 'primary' ), 'IP literal rejected' );
check( null === HS_Author_Profile_Store::validate_url( 'https://user:pass@t.me/foo', 'primary' ), 'Credentials in URL rejected' );
check( null === HS_Author_Profile_Store::validate_url( 'https://evil.example/chan', 'telegram' ), 'Wrong host rejected for telegram extra link' );
check( null === HS_Author_Profile_Store::validate_url( 'https://evil.example/chan', 'youtube' ), 'Wrong host rejected for youtube extra link' );

// 3. Empty profile is NOT visible and does NOT enqueue CSS or append to content.
$GLOBALS['state']['post_id']        = 100;
$GLOBALS['state']['queried_object'] = new WP_Post( 100, 'publish', 2 );
$empty_profile                      = HS_Author_Profile_Store::get( 2 );
check( ! $empty_profile['has_content'], 'Unconfigured author has_content=false' );
check( ! $empty_profile['is_visible'], 'Unconfigured author is_visible=false' );
HS_Author_Profile_Render::maybe_enqueue_singular_style();
check( empty( $GLOBALS['enqueued_css'] ), 'No CSS enqueued when author profile is empty' );
check( '<p>Article</p>' === HS_Author_Profile_Render::append_to_content( '<p>Article</p>' ), 'Content untouched when profile is empty' );

// 4. Validation catches bad inputs (non-image avatar, overlong fields, invalid links).
$bad = HS_Author_Profile_Store::sanitize_and_validate(
	array(
		'custom_name'  => str_repeat( 'A', 90 ),
		'avatar_id'    => 51,
		'title'        => str_repeat( 'Б', 85 ),
		'bio'          => str_repeat( 'В', 610 ),
		'social_url'   => 'http://insecure.example',
		'social_label' => str_repeat( 'Г', 45 ),
		'links'        => array(
			'telegram' => 'https://not-telegram.example/x',
			'vk'       => 'https://vk.com/truebench',
		),
		'enabled'      => true,
	)
);
foreach ( array( 'custom_name', 'avatar_id', 'title', 'bio', 'social_url', 'social_label', 'link_telegram' ) as $err_key ) {
	check( isset( $bad['errors'][ $err_key ] ), 'Expected validation error for ' . $err_key );
}
check( ! isset( $bad['errors']['link_vk'] ), 'Valid VK link should not error' );

// 5. Valid save + render roundtrip (matching TrueBench reference + XSS escaping + dedup).
$good = HS_Author_Profile_Store::sanitize_and_validate(
	array(
		'custom_name'  => 'TrueBench',
		'avatar_id'    => 50,
		'title'        => 'Стример, игрок',
		'bio'          => "В 2022 году участвовал в турнирах Hearthstone.\nЛюбимый режим — Стандарт.",
		'social_url'   => 'https://t.me/truebench',
		'social_label' => '',
		'links'        => array(
			'telegram' => 'https://t.me/truebench/',
			'twitch'   => 'https://www.twitch.tv/truebench',
		),
		'enabled'      => true,
	)
);
check( empty( $good['errors'] ), 'Valid input must have zero errors' );
HS_Author_Profile_Store::save( 2, $good['data'] );

$loaded = HS_Author_Profile_Store::get( 2 );
check( $loaded['is_visible'], 'Configured & enabled profile is_visible=true' );
check( 'Подписаться' === $loaded['social_label'], 'Empty button label defaults to Подписаться' );
check( 'https://cdn.hs-manacost.ru/uploads/truebench.webp' === $loaded['avatar_url'], 'Custom attachment avatar URL resolved' );

HS_Author_Profile_Render::maybe_enqueue_singular_style();
check( isset( $GLOBALS['enqueued_css'][ HS_Author_Profile_Render::STYLE_HANDLE ] ), 'Card CSS enqueued on singular post with visible author card' );

$rendered = HS_Author_Profile_Render::append_to_content( '<p>Article body</p>' );
check( str_contains( $rendered, '<aside class="hs-author-card" aria-label="Об авторе">' ), 'Accessible aside wrapper rendered' );
check( str_contains( $rendered, 'TrueBench' ), 'Display name rendered' );
check( str_contains( $rendered, 'Стример, игрок' ), 'Subtitle rendered' );
check( str_contains( $rendered, 'rel="noopener noreferrer"' ), 'External social links use noopener noreferrer' );
check( str_contains( $rendered, '>Подписаться</a>' ), 'Primary CTA rendered' );
check( str_contains( $rendered, 'https://www.twitch.tv/truebench' ), 'Extra Twitch link rendered' );
check( ! str_contains( $rendered, 'hs-author-card__social--telegram' ), 'Duplicate primary Telegram URL deduplicated from extras' );

// Calling append_to_content again must not duplicate the card.
check( $rendered === HS_Author_Profile_Render::append_to_content( $rendered ), 'append_to_content is idempotent' );

// Feed/preview/unpublished must NOT append card.
$GLOBALS['state']['is_feed'] = true;
check( '<p>Feed</p>' === HS_Author_Profile_Render::append_to_content( '<p>Feed</p>' ), 'Does not append on RSS feeds' );
$GLOBALS['state']['is_feed'] = false;

$GLOBALS['state']['queried_object'] = new WP_Post( 100, 'draft', 2 );
check( '<p>Draft</p>' === HS_Author_Profile_Render::append_to_content( '<p>Draft</p>' ), 'Does not append on unpublished posts' );
$GLOBALS['state']['queried_object'] = new WP_Post( 100, 'publish', 2 );

// Shortcode resolves default author, numeric ID, login and slug.
check( str_contains( HS_Author_Profile_Render::shortcode( array() ), 'TrueBench' ), 'Shortcode defaults to current post author' );
check( str_contains( HS_Author_Profile_Render::shortcode( array( 'user' => '2' ) ), 'TrueBench' ), 'Shortcode resolves numeric user ID' );
check( str_contains( HS_Author_Profile_Render::shortcode( array( 'user' => 'truebench' ) ), 'TrueBench' ), 'Shortcode resolves user login' );
check( str_contains( HS_Author_Profile_Render::shortcode( array( 'user' => 'truebench-slug' ) ), 'TrueBench' ), 'Shortcode resolves user slug' );
check( '' === HS_Author_Profile_Render::shortcode( array( 'user' => '999' ) ), 'Shortcode returns empty for missing user' );

// Disabling card hides both the_content and shortcode output.
$good['data']['enabled'] = false;
HS_Author_Profile_Store::save( 2, $good['data'] );
$disabled = HS_Author_Profile_Store::get( 2 );
check( ! $disabled['is_visible'], 'Disabled profile is_visible=false' );
check( '<p>Body</p>' === HS_Author_Profile_Render::append_to_content( '<p>Body</p>' ), 'Disabled profile not appended to content' );
check( '' === HS_Author_Profile_Render::shortcode( array( 'user' => '2' ) ), 'Disabled profile not rendered by shortcode' );

echo "PASS\n";
