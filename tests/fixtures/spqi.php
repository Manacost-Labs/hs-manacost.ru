<?php
/**
 * Separator & Placeholder Quick Insert: sections, URL → attachment mapping,
 * REST permissions and the admin-only lightbox button against in-memory
 * WordPress boundaries. Prints PASS or throws.
 *
 * @package SPQI
 */

define( 'ABSPATH', '/fixture/' );

$GLOBALS['options']      = array();
$GLOBALS['option_autoload'] = array();
$GLOBALS['posts']        = array();
$GLOBALS['attached']     = array();
$GLOBALS['caps']         = array();
$GLOBALS['logged_in']    = false;
$GLOBALS['is_admin']     = false;
$GLOBALS['enqueued']     = array( 'scripts' => array( 'hs-manacost-lightbox' => true ), 'styles' => array() );
$GLOBALS['localized']    = array();
$GLOBALS['actions']      = array();
$GLOBALS['filters']      = array();
$GLOBALS['routes']       = array();
$GLOBALS['uuid']         = 0;

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
}
class WP_Post {
	public $ID;
	public $post_type;
	public $post_mime_type;
	public function __construct( $id, $type, $mime ) {
		$this->ID             = $id;
		$this->post_type      = $type;
		$this->post_mime_type = $mime;
	}
}
class WP_REST_Server {
	const READABLE  = 'GET';
	const CREATABLE = 'POST';
}
class WP_REST_Request {
	private $params;
	public function __construct( array $params ) {
		$this->params = $params;
	}
	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
}
class WP_REST_Response {
	public $data;
	public $status  = 200;
	public $headers = array();
	public function __construct( $data ) {
		$this->data = $data;
	}
	public function set_status( $status ) {
		$this->status = $status;
	}
	public function header( $key, $value ) {
		$this->headers[ $key ] = $value;
	}
}

function __( $text, $domain = '' ) { return $text; }
function esc_html__( $text, $domain = '' ) { return $text; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_strip_all_tags( $v ) { return strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( $v ) ) ); }
function sanitize_textarea_field( $v ) { return trim( wp_strip_all_tags( $v ) ); }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['options'][ $key ]         = $value;
	$GLOBALS['option_autoload'][ $key ] = $autoload;
	return true;
}
function wp_generate_uuid4() {
	$GLOBALS['uuid']++;
	// The first two calls collide on purpose: key generation must retry.
	$n = $GLOBALS['uuid'] <= 2 ? 1 : $GLOBALS['uuid'];
	return sprintf( '%08x-0000-4000-8000-%012x', $n, $n );
}
function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ] : null; }
function get_post_mime_type( $post ) { return $post->post_mime_type; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function trailingslashit( $v ) { return rtrim( $v, '/' ) . '/'; }
function wp_get_upload_dir() { return array( 'baseurl' => 'https://hs-manacost.ru/wp-content/uploads' ); }
function attachment_url_to_postid( $url ) {
	$GLOBALS['lookups'][] = $url;
	$relative = substr( $url, strlen( 'https://hs-manacost.ru/wp-content/uploads/' ) );
	return isset( $GLOBALS['attached'][ $relative ] ) ? $GLOBALS['attached'][ $relative ] : 0;
}
function current_user_can( $cap ) { return ! empty( $GLOBALS['caps'][ $cap ] ); }
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function is_admin() { return $GLOBALS['is_admin']; }
function wp_script_is( $handle, $list ) { return ! empty( $GLOBALS['enqueued']['scripts'][ $handle ] ); }
function wp_enqueue_script( $handle, $src, $deps = array(), $ver = false, $args = array() ) { $GLOBALS['enqueued']['scripts'][ $handle ] = compact( 'src', 'deps', 'ver', 'args' ); }
function wp_enqueue_style( $handle, $src, $deps = array(), $ver = false ) { $GLOBALS['enqueued']['styles'][ $handle ] = compact( 'src', 'deps', 'ver' ); }
function wp_localize_script( $handle, $name, $data ) { $GLOBALS['localized'][ $handle ] = array( $name, $data ); }
function rest_url( $path = '' ) { return 'https://hs-manacost.ru/wp-json/' . $path; }
function admin_url( $path = '' ) { return 'https://hs-manacost.ru/wp-admin/' . $path; }
function wp_make_link_relative( $url ) { return preg_replace( '#^https?://[^/]+#', '', $url ); }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['actions'][ $hook ][] = array( $cb, $priority ); }
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ][] = array( $cb, $priority ); }
function register_rest_route( $ns, $route, $args ) { $GLOBALS['routes'][ $ns . $route ] = $args; }
function rest_ensure_response( $data ) { return new WP_REST_Response( $data ); }
function wp_get_attachment_url( $id ) { return 'https://hs-manacost.ru/wp-content/uploads/' . array_search( $id, $GLOBALS['attached'], true ); }
function wp_get_attachment_image_url( $id, $size ) { return wp_get_attachment_url( $id ); }
function get_post_meta( $id, $key, $single ) { return ''; }
function get_the_title( $id ) { return 'Image ' . $id; }
function check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

define( 'SPQI_URL', 'https://hs-manacost.ru/wp-content/plugins/separator-placeholder-quick-insert/' );
define( 'SPQI_VERSION', 'test' );
$spqi_dir = dirname( __DIR__, 2 ) . '/wordpress/plugins/separator-placeholder-quick-insert/includes/';
require $spqi_dir . 'class-spqi-store.php';
require $spqi_dir . 'class-spqi-rest.php';
require $spqi_dir . 'class-spqi-admin.php';
require $spqi_dir . 'class-spqi-lightbox.php';

// Media library: images 10–13, a PDF 20, a post 30.
$GLOBALS['posts'] = array(
	10 => new WP_Post( 10, 'attachment', 'image/png' ),
	11 => new WP_Post( 11, 'attachment', 'image/webp' ),
	12 => new WP_Post( 12, 'attachment', 'image/jpeg' ),
	13 => new WP_Post( 13, 'attachment', 'image/jpeg' ),
	20 => new WP_Post( 20, 'attachment', 'application/pdf' ),
	30 => new WP_Post( 30, 'post', '' ),
);
$GLOBALS['attached'] = array(
	'2023/05/bg-separator-3.png'          => 10,
	'2026/12/s15-nezhit.webp'             => 11,
	'2026/11/patch-37-2.jpg'              => 12,
	'2026/10/big-photo-scaled.jpg'        => 13,
	'2026/10/manual.pdf'                  => 20,
);

// ---------- Backward compatibility: built-in sections, no custom option ----------
$GLOBALS['options']['spqi_separators'] = array( 10, '12' );
check( SPQI_Store::types() === array( 'separators', 'placeholders', 'misc', 'preview' ), 'Built-in keys unchanged' );
check( array() === SPQI_Store::custom_sections(), 'A missing spqi_sections option means no custom sections' );
check( 4 === count( SPQI_Store::sections() ), 'Only the four built-in sections without the option' );
check( array( 10, 12 ) === SPQI_Store::get_ids( 'separators' ), 'Built-in IDs read from their own option' );
check( array() === SPQI_Store::get_ids( 'unknown' ), 'Unknown section is empty instead of falling back to separators' );
check( ! SPQI_Store::is_section( 'unknown' ) && SPQI_Store::is_section( 'misc' ), 'Section existence' );

// ---------- Custom sections ----------
$key = SPQI_Store::create_section( "  Баннеры\n<b>статей</b>  " );
check( is_string( $key ) && 1 === preg_match( '/^s[0-9a-f]{10}$/', $key ), 'Generated key is stable and REST-safe' );
check( 'Баннеры статей' === SPQI_Store::section( $key )['label'], 'Label is one clean line' );
check( false === $GLOBALS['option_autoload']['spqi_sections'], 'spqi_sections is not autoloaded' );
$second = SPQI_Store::create_section( 'Обложки' );
check( $second !== $key, 'Key generation retries a collision' );
check( is_wp_error( SPQI_Store::create_section( '   ' ) ), 'Empty name rejected' );
$long = SPQI_Store::create_section( str_repeat( 'Я', 90 ) );
check( SPQI_Store::MAX_LABEL_LENGTH === mb_strlen( SPQI_Store::section( $long )['label'] ), 'Name length bounded' );
SPQI_Store::delete_section( $long );

$order = array_column( SPQI_Store::sections(), 'key' );
check( array( 'separators', 'placeholders', 'misc', 'preview', $key, $second ) === $order, 'Built-ins first, then custom in creation order' );
SPQI_Store::move_section( $second, -1 );
check( array( $second, $key ) === array_slice( array_column( SPQI_Store::sections(), 'key' ), 4 ), 'Move up' );
SPQI_Store::move_section( $second, -1 );
check( array( $second, $key ) === array_slice( array_column( SPQI_Store::sections(), 'key' ), 4 ), 'Moving the first section up is a no-op' );
SPQI_Store::move_section( $second, 1 );
check( array( $key, $second ) === array_slice( array_column( SPQI_Store::sections(), 'key' ), 4 ), 'Move down' );
check( is_wp_error( SPQI_Store::rename_section( 'separators', 'X' ) ), 'Built-in sections cannot be renamed' );
check( true === SPQI_Store::rename_section( $key, 'Баннеры' ) && 'Баннеры' === SPQI_Store::section( $key )['label'], 'Rename keeps the key' );
check( is_wp_error( SPQI_Store::delete_section( 'placeholders' ) ), 'Built-in sections cannot be deleted' );

// Images in a custom section behave like built-ins.
check( array( 11, 12 ) === SPQI_Store::set_ids( $key, array( 11, '12', 12, 20, 30, 999, 0 ) ), 'Only existing image attachments are kept, in order, once' );
SPQI_Store::set_description( $key, "Для шапок\n<script>x</script>" );
check( 'Для шапок' === trim( SPQI_Store::get_description( $key ) ), 'Custom description stored without markup' );
check( 2 === SPQI_Store::section( $key )['count'], 'Count reflects IDs' );
check( array() === SPQI_Store::get_ids( $second ), 'Sections are independent' );

// ---------- Idempotent add ----------
check( 'added' === SPQI_Store::add_id( $key, 13 ), 'New image added' );
check( 'exists' === SPQI_Store::add_id( $key, 13 ), 'Repeating the add changes nothing' );
check( array( 11, 12, 13 ) === SPQI_Store::get_ids( $key ), 'Added at the end exactly once' );
check( 'exists' === SPQI_Store::add_id( 'separators', 10 ), 'Built-in exists' );
check( 'added' === SPQI_Store::add_id( 'placeholders', 10 ) && array( 10 ) === SPQI_Store::get_ids( 'placeholders' ), 'Built-in add writes its legacy option' );
check( 'spqi_not_image' === SPQI_Store::add_id( $key, 20 )->get_error_code(), 'A PDF is rejected' );
check( 'spqi_not_image' === SPQI_Store::add_id( $key, 30 )->get_error_code(), 'A post is rejected' );
check( 'spqi_unknown_section' === SPQI_Store::add_id( 'nope', 10 )->get_error_code(), 'Unknown section rejected' );

// Deleting a section never deletes media.
$before_posts = $GLOBALS['posts'];
check( true === SPQI_Store::delete_section( $key ) && ! SPQI_Store::is_section( $key ), 'Section deleted' );
check( $before_posts === $GLOBALS['posts'], 'Media library untouched' );
check( array( 10, 12 ) === SPQI_Store::get_ids( 'separators' ), 'Other sections untouched' );

// ---------- URL → attachment ----------
$GLOBALS['lookups'] = array();
$cases = array(
	'https://hs-manacost.ru/wp-content/uploads/2023/05/bg-separator-3.png'                                          => 10,
	'https://hs-manacost.com/wp-content/uploads/2023/05/bg-separator-3.png'                                         => 10,
	'https://test.hs-manacost.ru/wp-content/uploads/2023/05/bg-separator-3.png?ver=2'                               => 10,
	'https://hs-manacost-media-3az.s3.eu-west-par.io.cloud.ovh.net/wp-content/uploads/2023/05/bg-separator-3.png'   => 10,
	'https://hs-manacost.ru/wp-content/uploads/2023/05/bg-separator-3-300x39.png'                                   => 10,
	'https://hs-manacost.ru/wp-content/uploads/2023/05/bg-separator-3.png.webp'                                     => 10,
	'https://hs-manacost.ru/wp-content/uploads/2023/05/bg-separator-3.png.avif'                                     => 10,
	'https://hs-manacost.ru/wp-content/uploads-webpc/uploads/2023/05/bg-separator-3.png.webp'                       => 10,
	'https://hs-manacost.ru/wp-content/uploads/2026/12/s15-nezhit.webp'                                             => 11,
	'https://hs-manacost.ru/wp-content/uploads/2026/11/patch-37-2-768x390.jpg'                                      => 12,
	'https://hs-manacost.ru/wp-content/uploads/2026/10/big-photo.jpg'                                               => 13,
	'/wp-content/uploads/2026/10/big-photo-1024x683.jpg'                                                            => 13,
	'https://hs-manacost.ru/wp-content/uploads/2026/10/manual.pdf'                                                  => 0,
	'https://hs-manacost.ru/wp-content/uploads/2023/05/missing.png'                                                 => 0,
	'https://hs-manacost.ru/wp-content/uploads/../../wp-config.php'                                                 => 0,
	'https://hs-manacost.ru/reader-api/v1/comments/1/attachment'                                                    => 0,
	'javascript:alert(1)'                                                                                           => 0,
	''                                                                                                              => 0,
);
foreach ( $cases as $url => $expected ) {
	check( $expected === SPQI_Store::attachment_id_from_url( $url ), 'URL mapping: ' . $url );
}
check( count( $GLOBALS['lookups'] ) <= 3 * count( $cases ), 'At most three lookups per URL' );

// ---------- REST ----------
$rest = new SPQI_REST();
$rest->routes();
$sections_route = $GLOBALS['routes']['spqi/v1/sections'];
$add_route      = $GLOBALS['routes']['spqi/v1/sections/(?P<key>[a-z0-9_-]{1,40})/items'];
check( 'POST' === $add_route['methods'] && 'GET' === $sections_route['methods'], 'Methods' );
$GLOBALS['caps'] = array( 'edit_posts' => true );
check( false === call_user_func( $add_route['permission_callback'] ), 'Editors without manage_options cannot add' );
check( false === call_user_func( $sections_route['permission_callback'] ), 'Editors cannot list sections for the lightbox' );
check( true === call_user_func( $GLOBALS['routes']['spqi/v1/items']['permission_callback'] ), 'Editors still read the picker items' );
$GLOBALS['caps'] = array( 'manage_options' => true, 'edit_posts' => true );
check( true === call_user_func( $add_route['permission_callback'] ), 'Administrators can add' );

$added = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => 'https://hs-manacost.ru/wp-content/uploads/2023/05/bg-separator-3-300x39.png' ) ) );
check( 201 === $added->status && 'added' === $added->data['status'] && 10 === $added->data['attachment_id'], 'REST add by URL' );
check( 'no-store, private' === $added->headers['Cache-Control'], 'REST answers are not cacheable' );
$again = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 10, 'url' => '' ) ) );
check( 200 === $again->status && 'exists' === $again->data['status'] && 'Разное' === $again->data['section']['label'], 'REST add is idempotent' );
check( array( 10 ) === SPQI_Store::get_ids( 'misc' ), 'Stored once' );
// The URL of the shown picture beats a stale class ID; the ID is the fallback.
$by_url = $rest->add_item( new WP_REST_Request( array( 'key' => 'preview', 'attachment_id' => 12, 'url' => 'https://hs-manacost.ru/wp-content/uploads/2026/12/s15-nezhit.webp' ) ) );
check( 11 === $by_url->data['attachment_id'], 'URL resolution wins over the markup ID' );
$by_id = $rest->add_item( new WP_REST_Request( array( 'key' => 'preview', 'attachment_id' => 12, 'url' => 'https://cdn.example/elsewhere.jpg' ) ) );
check( 12 === $by_id->data['attachment_id'], 'Markup ID used when the URL is outside uploads' );
check( is_wp_error( $rest->add_item( new WP_REST_Request( array( 'key' => 'preview', 'attachment_id' => 20, 'url' => '' ) ) ) ), 'A PDF ID is rejected' );
$unknown = $rest->add_item( new WP_REST_Request( array( 'key' => 'gone', 'attachment_id' => 10, 'url' => '' ) ) );
check( is_wp_error( $unknown ) && 404 === $unknown->data['status'], 'Unknown section is 404' );

$listing = $rest->get_sections( new WP_REST_Request( array( 'attachment_id' => 0, 'url' => 'https://hs-manacost.ru/wp-content/uploads/2023/05/bg-separator-3.png' ) ) );
$contains = array_column( $listing->data['sections'], 'contains', 'key' );
check( 10 === $listing->data['attachment_id'] && true === $contains['separators'] && true === $contains['misc'] && false === $contains['preview'], 'Sections report membership' );
$none = $rest->get_sections( new WP_REST_Request( array( 'attachment_id' => 0, 'url' => 'https://hs-manacost.ru/reader-api/v1/comments/1/attachment' ) ) );
check( 0 === $none->data['attachment_id'], 'Images outside the library are reported as such' );

$items = $rest->get_items()->data;
check( isset( $items['separators'], $items['placeholders'], $items['misc'], $items['preview'], $items['descriptions'] ), 'Legacy picker keys kept' );
check( array( 'separators', 'placeholders', 'misc', 'preview', $second ) === array_column( $items['sections'], 'key' ), 'Pickers get every section in order' );

// ---------- Lightbox button: administrators only, no token in the page ----------
$lightbox = new SPQI_Lightbox();
$lightbox->register();
check( PHP_INT_MAX === $GLOBALS['actions']['wp_enqueue_scripts'][0][1], 'Runs after the viewer enqueues itself' );
$scenarios = array(
	'anonymous'       => array( false, array(), false, true, false ),
	'subscriber'      => array( true, array( 'read' => true ), false, true, false ),
	'editor'          => array( true, array( 'edit_posts' => true, 'edit_others_posts' => true ), false, true, false ),
	'admin, no viewer' => array( true, array( 'manage_options' => true ), false, false, false ),
	'admin in wp-admin' => array( true, array( 'manage_options' => true ), true, true, false ),
	'admin'           => array( true, array( 'manage_options' => true ), false, true, true ),
);
foreach ( $scenarios as $name => $s ) {
	list( $GLOBALS['logged_in'], $GLOBALS['caps'], $GLOBALS['is_admin'], $viewer, $expected ) = $s;
	$GLOBALS['enqueued']  = array( 'scripts' => $viewer ? array( 'hs-manacost-lightbox' => true ) : array(), 'styles' => array() );
	$GLOBALS['localized'] = array();
	$lightbox->enqueue();
	check( $expected === isset( $GLOBALS['enqueued']['scripts']['spqi-lightbox-tools'] ), 'Script for ' . $name );
	check( $expected === isset( $GLOBALS['enqueued']['styles']['spqi-lightbox-tools'] ), 'Style for ' . $name );
	check( $expected === isset( $GLOBALS['localized']['spqi-lightbox-tools'] ), 'Settings for ' . $name );
}
$settings = $GLOBALS['localized']['spqi-lightbox-tools'][1];
$printed  = json_encode( $settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
check( ! array_key_exists( 'nonce', $settings ) && ! preg_match( '/"[a-f0-9]{10}"/', $printed ) && false === strpos( $printed, 'wp_rest' ), 'No nonce value is printed into the page' );
check( '/wp-json/spqi/v1/' === $settings['rest'] && '/wp-admin/admin-ajax.php?action=rest-nonce' === $settings['nonceUrl'], 'Same-origin relative endpoints' );
check( array( 'hs-manacost-lightbox' ) === $GLOBALS['enqueued']['scripts']['spqi-lightbox-tools']['deps'], 'Depends on the viewer' );
check( 'defer' === $GLOBALS['enqueued']['scripts']['spqi-lightbox-tools']['args']['strategy'], 'Deferred like the viewer' );
check( in_array( '/separator-placeholder-quick-insert/assets/lightbox-tools.js', $lightbox->exclude_from_delay( array() ), true ), 'Excluded from optimizer delay' );

// ---------- Settings page helpers ----------
check( '1 изображение' === SPQI_Admin::images_label( 1 ) && '3 изображения' === SPQI_Admin::images_label( 3 ) && '11 изображений' === SPQI_Admin::images_label( 11 ) && '22 изображения' === SPQI_Admin::images_label( 22 ) && '141 изображение' === SPQI_Admin::images_label( 141 ), 'Russian plural' );

echo "PASS\n";
