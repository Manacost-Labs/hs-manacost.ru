<?php
// Shared media favourites: prints JSON with the hook results for tests/test_media_favorites.py.
define( 'ABSPATH', '/' );

final class WP_Post {
	public function __construct( public int $ID, public string $post_type ) {}
}
final class Json_Response extends Exception {
	public function __construct( public bool $ok, public $data, public ?int $status ) {
		parent::__construct( 'json' );
	}
}

$meta    = array( 11 => array( '_hs_media_favorite' => '1' ) );
$posts   = array(
	11 => new WP_Post( 11, 'attachment' ),
	12 => new WP_Post( 12, 'attachment' ),
	13 => new WP_Post( 13, 'post' ),
);
$caps    = array( 'upload_files' => true );
$nonce   = true;
$enqueue = array();
$menus   = array();

function add_filter( ...$args ) {
	return true;
}
function add_action( ...$args ) {
	return true;
}
function add_media_page( $page_title, $menu_title, $capability, $menu_slug, $callback ) {
	$GLOBALS['menus'][] = array( $page_title, $menu_title, $capability, $menu_slug );
	return 'media_page_' . $menu_slug;
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function __( $text, $domain = null ) {
	return $text;
}
function wp_unslash( $value ) {
	return $value;
}
function sanitize_text_field( $value ) {
	return trim( (string) $value );
}
function absint( $value ) {
	return abs( (int) $value );
}
function get_post_meta( $id, $key, $single ) {
	return $GLOBALS['meta'][ $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['meta'][ $id ][ $key ] = $value;
	return true;
}
function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['meta'][ $id ][ $key ] );
	return true;
}
function get_post( $id ) {
	return $GLOBALS['posts'][ $id ] ?? null;
}
function current_user_can( $cap ) {
	return ! empty( $GLOBALS['caps'][ $cap ] );
}
function check_ajax_referer( $action, $field ) {
	if ( ! $GLOBALS['nonce'] ) {
		throw new Json_Response( false, 'bad nonce', 403 );
	}
	return 1;
}
function wp_send_json_success( $data = null, $status = null ) {
	throw new Json_Response( true, $data, $status );
}
function wp_send_json_error( $data = null, $status = null ) {
	throw new Json_Response( false, $data, $status );
}
function plugins_url( $path, $plugin ) {
	return 'https://example.test/wp-content/mu-plugins/' . $path;
}
function wp_enqueue_style( $handle, $src, $deps, $ver ) {
	$GLOBALS['enqueue'][] = array( 'style', $handle, $deps );
}
function wp_enqueue_script( $handle, $src, $deps, $ver, $footer ) {
	$GLOBALS['enqueue'][] = array( 'script', $handle, $deps, $footer );
}
function wp_localize_script( $handle, $name, $data ) {
	$GLOBALS['enqueue'][] = array( 'data', $name, array_keys( $data ), $data['labels']['tab'] ?? ( $data['labels']['copied'] ?? '' ) );
}
function wp_create_nonce( $action ) {
	return 'nonce-' . $action;
}

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-media-favorites.php';

$ajax = static function ( array $post ): array {
	$_POST = $post;
	try {
		HS_Media_Favorites::ajax();
	} catch ( Json_Response $response ) {
		return array(
			'ok'     => $response->ok,
			'data'   => $response->data,
			'status' => $response->status,
		);
	}
	return array( 'ok' => null );
};

$out = array(
	'prepare'     => array(
		HS_Media_Favorites::prepare( array( 'id' => 11 ), $posts[11] ),
		HS_Media_Favorites::prepare( array( 'id' => 12 ), $posts[12] ),
		HS_Media_Favorites::prepare( false, $posts[12] ),
	),
	'query_plain' => HS_Media_Favorites::query( array( 'post_type' => 'attachment' ) ),
);
$_REQUEST       = array( 'query' => array( 'hsFavorite' => 'true' ) );
$out['query_favorite'] = HS_Media_Favorites::query(
	array(
		'post_type'  => 'attachment',
		'meta_query' => array( array( 'key' => 'other' ) ),
	)
);
$_REQUEST       = array( 'query' => array( 'hsFavorite' => 'false' ) );
$out['query_false']    = HS_Media_Favorites::query( array( 'post_type' => 'attachment' ) );
$_REQUEST       = array();

$out['add']       = $ajax( array( 'id' => '12', 'favorite' => '1' ) );
$out['meta_12']   = $meta[12] ?? array();
$out['remove']    = $ajax( array( 'id' => '11', 'favorite' => '0' ) );
$out['meta_11']   = $meta[11] ?? array();
$out['not_media'] = $ajax( array( 'id' => '13', 'favorite' => '1' ) );
$out['missing']   = $ajax( array( 'id' => '99', 'favorite' => '1' ) );
$caps             = array();
$out['no_cap']    = $ajax( array( 'id' => '12', 'favorite' => '0' ) );
$out['meta_12b']  = $meta[12] ?? array();
HS_Media_Favorites::enqueue();
$out['enqueue_no_cap'] = $enqueue;
$caps                  = array( 'upload_files' => true );
$nonce                 = false;
$out['bad_nonce']      = $ajax( array( 'id' => '12', 'favorite' => '0' ) );
HS_Media_Favorites::enqueue();
$out['enqueue'] = $enqueue;

$enqueue = array();
HS_Media_Favorites::register_menu();
$out['menu'] = $menus;
HS_Media_Favorites::enqueue_page( 'upload.php' );
$out['enqueue_page_other'] = $enqueue;
HS_Media_Favorites::enqueue_page( HS_Media_Favorites_Page::SCREEN_HOOK );
$out['enqueue_page'] = $enqueue;
$caps                = array();
$enqueue             = array();
HS_Media_Favorites::enqueue_page( HS_Media_Favorites_Page::SCREEN_HOOK );
$out['enqueue_page_no_cap'] = $enqueue;

$out['page_query_default'] = HS_Media_Favorites_Page::query_args( '', 'all', 0 );
$out['page_query_image']   = HS_Media_Favorites_Page::query_args( 'cover', 'image', 2 );
$out['page_query_other']   = HS_Media_Favorites_Page::query_args( '', 'other', 1 );
$out['page_query_bad']     = HS_Media_Favorites_Page::query_args( '', 'invalid-mime', 1 );

echo json_encode( $out, JSON_UNESCAPED_UNICODE );
