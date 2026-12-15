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
$GLOBALS['post_meta']    = array();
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
$GLOBALS['http_requests'] = array();
$GLOBALS['http_responses'] = array();
$GLOBALS['dns_overrides'] = array();
$GLOBALS['uploads']      = array();
$GLOBALS['deleted_files'] = array();
$GLOBALS['generated_metadata'] = array();
$GLOBALS['next_attachment_id'] = 100;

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
	public $post_status;
	public $post_title;
	public function __construct( $id, $type, $mime, $status = 'inherit', $title = '' ) {
		$this->ID             = $id;
		$this->post_type      = $type;
		$this->post_mime_type = $mime;
		$this->post_status    = $status;
		$this->post_title     = '' !== $title ? $title : 'Image ' . $id;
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
function apply_filters( $hook, $value, ...$args ) {
	if ( 'spqi_resolve_host_ips' === $hook ) {
		$host = isset( $args[0] ) ? (string) $args[0] : '';
		if ( array_key_exists( $host, $GLOBALS['dns_overrides'] ) ) {
			return $GLOBALS['dns_overrides'][ $host ];
		}
		return array( '93.184.216.34' );
	}
	return $value;
}
function register_rest_route( $ns, $route, $args ) { $GLOBALS['routes'][ $ns . $route ] = $args; }
function rest_ensure_response( $data ) { return new WP_REST_Response( $data ); }
function wp_get_attachment_url( $id ) { return 'https://hs-manacost.ru/wp-content/uploads/' . array_search( $id, $GLOBALS['attached'], true ); }
function wp_get_attachment_image_url( $id, $size ) { return wp_get_attachment_url( $id ); }
function get_post_meta( $id, $key, $single = false ) {
	$val = isset( $GLOBALS['post_meta'][ $id ][ $key ] ) ? $GLOBALS['post_meta'][ $id ][ $key ] : '';
	return $single ? $val : ( '' === $val ? array() : array( $val ) );
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['post_meta'][ $id ][ $key ] = $value;
	return true;
}
function get_the_title( $id ) {
	return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ]->post_title : 'Image ' . $id;
}
function get_posts( array $args = array() ) {
	$matched = array();
	foreach ( $GLOBALS['posts'] as $id => $post ) {
		if ( ! empty( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) {
			continue;
		}
		if ( ! empty( $args['post_status'] ) && $post->post_status !== $args['post_status'] ) {
			continue;
		}
		if ( isset( $args['meta_key'] ) && isset( $args['meta_value'] ) ) {
			$meta = isset( $GLOBALS['post_meta'][ $id ][ $args['meta_key'] ] ) ? $GLOBALS['post_meta'][ $id ][ $args['meta_key'] ] : null;
			if ( $meta !== $args['meta_value'] ) {
				continue;
			}
		}
		$matched[] = 'ids' === ( $args['fields'] ?? '' ) ? (int) $id : $post;
	}
	if ( isset( $args['posts_per_page'] ) && $args['posts_per_page'] > 0 ) {
		$matched = array_slice( $matched, 0, (int) $args['posts_per_page'] );
	}
	return $matched;
}
function wp_basename( $path ) {
	$parts = explode( '/', rtrim( (string) $path, '/' ) );
	return (string) end( $parts );
}
function sanitize_file_name( $filename ) {
	$filename = preg_replace( '/[^\p{L}\p{N}._-]+/u', '-', (string) $filename );
	$filename = preg_replace( '/-+/', '-', (string) $filename );
	return trim( (string) $filename, '.-' );
}
function wp_safe_remote_get( $url, array $args = array() ) {
	$GLOBALS['http_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( array_key_exists( $url, $GLOBALS['http_responses'] ) ) {
		return $GLOBALS['http_responses'][ $url ];
	}
	return new WP_Error( 'http_request_failed', 'Stubbed network failure' );
}
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}
function wp_remote_retrieve_header( $response, $header ) {
	if ( ! is_array( $response ) || empty( $response['headers'] ) || ! is_array( $response['headers'] ) ) {
		return '';
	}
	$needle = strtolower( (string) $header );
	foreach ( $response['headers'] as $key => $val ) {
		if ( strtolower( (string) $key ) === $needle ) {
			return $val;
		}
	}
	return '';
}
function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
}
function wp_upload_bits( $name, $deprecated, $bits ) {
	$relative = '2026/12/' . $name;
	$file     = '/fixture/uploads/' . $relative;
	$url      = 'https://hs-manacost.ru/wp-content/uploads/' . $relative;
	$GLOBALS['uploads'][] = array(
		'name' => $name,
		'size' => strlen( (string) $bits ),
		'file' => $file,
		'url'  => $url,
	);
	return array(
		'file'  => $file,
		'url'   => $url,
		'error' => false,
	);
}
function wp_insert_attachment( array $args, $file = '', $parent = 0, $wp_error = false ) {
	$id = ++$GLOBALS['next_attachment_id'];
	$GLOBALS['posts'][ $id ] = new WP_Post(
		$id,
		'attachment',
		isset( $args['post_mime_type'] ) ? (string) $args['post_mime_type'] : '',
		isset( $args['post_status'] ) ? (string) $args['post_status'] : 'inherit',
		isset( $args['post_title'] ) ? (string) $args['post_title'] : ''
	);
	$relative = preg_replace( '#^/fixture/uploads/#', '', (string) $file );
	$GLOBALS['attached'][ $relative ] = $id;
	return $id;
}
function wp_generate_attachment_metadata( $id, $file ) {
	return array(
		'file'   => preg_replace( '#^/fixture/uploads/#', '', (string) $file ),
		'width'  => 16,
		'height' => 16,
	);
}
function wp_update_attachment_metadata( $id, $meta ) {
	$GLOBALS['generated_metadata'][ $id ] = $meta;
	return true;
}
function wp_delete_file( $file ) {
	$GLOBALS['deleted_files'][] = $file;
}
function check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

define( 'SPQI_URL', 'https://fixture.invalid/wp-content/plugins/separator-placeholder-quick-insert/' );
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

// ---------- External legacy image: GET /sections, import once, deduplicate, reject bad inputs ----------
function fixture_image_bytes( $format ) {
	$img = imagecreatetruecolor( 16, 12 );
	imagefill( $img, 0, 0, imagecolorallocate( $img, 30, 80, 120 ) );
	ob_start();
	if ( 'png' === $format ) {
		imagepng( $img );
	} elseif ( 'jpg' === $format ) {
		imagejpeg( $img );
	} elseif ( 'gif' === $format ) {
		imagegif( $img );
	} elseif ( 'webp' === $format ) {
		imagewebp( $img );
	}
	$bytes = (string) ob_get_clean();
	imagedestroy( $img );
	return $bytes;
}

$legacy_url = 'https://old.kolodahearthstone.ru/design/user/Classes/Rogue/%D1%81%D0%B1%D0%BE%D1%80%D0%BA%D0%B8%20%D1%80%D0%BE%D0%B3%D0%B0.png';
$png_bytes  = fixture_image_bytes( 'png' );
$jpg_bytes  = fixture_image_bytes( 'jpg' );
$gif_bytes  = fixture_image_bytes( 'gif' );
$webp_bytes = fixture_image_bytes( 'webp' );

$GLOBALS['http_responses'][ $legacy_url ] = array(
	'response' => array( 'code' => 200 ),
	'headers'  => array(
		'content-type'   => 'application/octet-stream',
		'content-length' => (string) strlen( $png_bytes ),
	),
	'body'     => $png_bytes,
);

// GET /sections with unimported external URL returns sections cleanly and performs zero outbound fetches.
$GLOBALS['http_requests'] = array();
$ext_listing = $rest->get_sections( new WP_REST_Request( array( 'attachment_id' => 0, 'url' => $legacy_url ) ) );
check( 0 === $ext_listing->data['attachment_id'], 'Unimported external URL has attachment_id 0 on GET /sections' );
check( 5 === count( $ext_listing->data['sections'] ), 'GET /sections returns all sections for unimported external URL' );
check( array() === array_filter( array_column( $ext_listing->data['sections'], 'contains' ) ), 'None of the sections contain unimported URL yet' );
check( 0 === count( $GLOBALS['http_requests'] ), 'GET /sections never fetches remote URLs' );

// POST /sections/separators/items imports the external image once and adds it to the section.
$uploads_before = count( $GLOBALS['uploads'] );
$imported_add   = $rest->add_item( new WP_REST_Request( array( 'key' => 'separators', 'attachment_id' => 0, 'url' => $legacy_url ) ) );
check( ! is_wp_error( $imported_add ) && 201 === $imported_add->status && 'added' === $imported_add->data['status'], 'External image imported and added' );
$imported_id = $imported_add->data['attachment_id'];
check( $imported_id > 100 && SPQI_Store::is_image_attachment( $imported_id ), 'New attachment ID returned and valid image' );
check( 1 === count( $GLOBALS['http_requests'] ), 'Exactly one outbound HTTP fetch performed' );
check( 15 === $GLOBALS['http_requests'][0]['args']['timeout'], 'Fetch timeout is 15s' );
check( 0 === $GLOBALS['http_requests'][0]['args']['redirection'], 'Automatic redirects are disabled so every hop is SSRF-validated' );
check( true === $GLOBALS['http_requests'][0]['args']['reject_unsafe_urls'], 'Unsafe URLs rejected by wp_safe_remote_get' );
check( SPQI_Store::MAX_IMPORT_BYTES + 1 === $GLOBALS['http_requests'][0]['args']['limit_response_size'], 'Response size capped at 5 MiB + 1' );
check( count( $GLOBALS['uploads'] ) === $uploads_before + 1, 'Uploaded once into uploads' );
check( 'сборки-рога.png' === $GLOBALS['uploads'][ $uploads_before ]['name'], 'Uploaded filename keeps decoded basename with verified extension' );
check( 'сборки рога' === get_the_title( $imported_id ), 'Attachment title decoded from filename' );
check( $legacy_url === get_post_meta( $imported_id, SPQI_Store::META_SOURCE_URL, true ), '_spqi_source_url meta saved' );
check( isset( $GLOBALS['generated_metadata'][ $imported_id ] ), 'Attachment metadata generated' );
check( in_array( $imported_id, SPQI_Store::get_ids( 'separators' ), true ), 'Imported attachment added to separators' );

// GET /sections after import resolves the attachment by _spqi_source_url (case-insensitive host, ignoring fragment).
$after_listing  = $rest->get_sections( new WP_REST_Request( array( 'attachment_id' => 0, 'url' => 'HTTPS://OLD.KOLODAHEARTHSTONE.RU/design/user/Classes/Rogue/%D1%81%D0%B1%D0%BE%D1%80%D0%BA%D0%B8%20%D1%80%D0%BE%D0%B3%D0%B0.png#view' ) ) );
$after_contains = array_column( $after_listing->data['sections'], 'contains', 'key' );
check( $imported_id === $after_listing->data['attachment_id'], 'GET /sections resolves previously imported external image via _spqi_source_url' );
check( true === $after_contains['separators'] && false === $after_contains['misc'], 'Membership reflects imported attachment' );
check( 1 === count( $GLOBALS['http_requests'] ), 'No extra HTTP fetch on GET /sections after import' );

// POST to another section with attachment_id=0 and the same external URL deduplicates without re-downloading.
$dedup_add = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $legacy_url ) ) );
check( ! is_wp_error( $dedup_add ) && 201 === $dedup_add->status && $imported_id === $dedup_add->data['attachment_id'], 'Second section reuses imported attachment' );
check( 1 === count( $GLOBALS['http_requests'] ), 'Deduplication avoids a second HTTP fetch' );
check( count( $GLOBALS['uploads'] ) === $uploads_before + 1, 'Deduplication avoids duplicate Media Library upload' );
$dedup_repeat = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $legacy_url ) ) );
check( 200 === $dedup_repeat->status && 'exists' === $dedup_repeat->data['status'] && $imported_id === $dedup_repeat->data['attachment_id'], 'Repeated external add is idempotent' );

// JPEG, WebP, and GIF import cleanly and force the verified extension rather than trusting the URL extension.
$format_cases = array(
	array( 'url' => 'https://cdn.example.com/photo.php?id=7', 'bytes' => $jpg_bytes, 'mime' => 'image/jpeg', 'ext' => '.jpg' ),
	array( 'url' => 'https://cdn.example.com/banner.svg', 'bytes' => $webp_bytes, 'mime' => 'image/webp', 'ext' => '.webp' ),
	array( 'url' => 'https://cdn.example.com/anim.bin', 'bytes' => $gif_bytes, 'mime' => 'image/gif', 'ext' => '.gif' ),
);
foreach ( $format_cases as $fc ) {
	$GLOBALS['http_responses'][ $fc['url'] ] = array(
		'response' => array( 'code' => 200 ),
		'headers'  => array( 'content-type' => 'text/plain' ),
		'body'     => $fc['bytes'],
	);
	$res = $rest->add_item( new WP_REST_Request( array( 'key' => 'preview', 'attachment_id' => 0, 'url' => $fc['url'] ) ) );
	check( ! is_wp_error( $res ) && 201 === $res->status, 'Valid image imported regardless of Content-Type: ' . $fc['url'] );
	$new_id = $res->data['attachment_id'];
	check( $fc['mime'] === $GLOBALS['posts'][ $new_id ]->post_mime_type, 'Verified MIME stored: ' . $fc['mime'] );
	$last_upload = end( $GLOBALS['uploads'] );
	check( substr( $last_upload['name'], -strlen( $fc['ext'] ) ) === $fc['ext'], 'Verified extension enforced: ' . $fc['ext'] );
}

// Non-image payloads (SVG, HTML, fake PNG magic) rejected even when Content-Type lies.
$uploads_snapshot = count( $GLOBALS['uploads'] );
$bad_payloads = array(
	'https://cdn.example.com/evil.svg'   => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>',
	'https://cdn.example.com/page.html'  => '<!DOCTYPE html><html><body>Not an image</body></html>',
	'https://cdn.example.com/fake.png'   => "\x89PNG\r\n\x1a\n<script>alert(1)</script>",
	'https://cdn.example.com/empty.png'  => '',
);
foreach ( $bad_payloads as $bad_url => $bad_body ) {
	$GLOBALS['http_responses'][ $bad_url ] = array(
		'response' => array( 'code' => 200 ),
		'headers'  => array( 'content-type' => 'image/png' ),
		'body'     => $bad_body,
	);
	$err = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $bad_url ) ) );
	check( is_wp_error( $err ) && 'spqi_invalid_image' === $err->get_error_code(), 'Non-image payload rejected: ' . $bad_url );
}
check( count( $GLOBALS['uploads'] ) === $uploads_snapshot, 'Rejected payloads never touch uploads' );

// Unsafe URLs (private/loopback/link-local/CGNAT/IPv4-mapped/non-http/credentials/non-standard ports) rejected BEFORE any HTTP call.
$http_before = count( $GLOBALS['http_requests'] );
$unsafe_urls = array(
	'http://127.0.0.1/secret.png',
	'http://localhost/secret.png',
	'http://sub.localhost/secret.png',
	'http://10.0.0.1/secret.png',
	'http://192.168.1.10/secret.png',
	'http://172.16.0.5/secret.png',
	'http://169.254.169.254/latest/meta-data/',
	'http://[::1]/secret.png',
	'http://[fe80::1]/secret.png',
	'http://[fe80::1%25lo.0]/secret.png',
	'http://[::ffff:127.0.0.1]/secret.png',
	'http://[::127.0.0.1]/secret.png',
	'http://[64:ff9b::127.0.0.1]/secret.png',
	'http://[ff02::1]/secret.png',
	'http://100.64.0.1/secret.png',
	'http://0177.0.0.1/secret.png',
	'http://2130706433/secret.png',
	'http://redis/secret.png',
	'https://user:pass@old.kolodahearthstone.ru/a.png',
	'https://old.kolodahearthstone.ru:6379/a.png',
	'https://old.kolodahearthstone.ru:8080/a.png',
	'file:///etc/passwd',
	'javascript:alert(1)',
	'data:image/png;base64,iVBORw0KGgo=',
);
foreach ( $unsafe_urls as $unsafe ) {
	$err = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $unsafe ) ) );
	check( is_wp_error( $err ) && 'spqi_unsafe_url' === $err->get_error_code(), 'Unsafe URL rejected: ' . $unsafe );
}
check( count( $GLOBALS['http_requests'] ) === $http_before, 'Unsafe URLs never trigger an HTTP request' );

// Dual-stack DNS SSRF: public A record + private/loopback/CGNAT AAAA or A record is rejected before HTTP.
$GLOBALS['dns_overrides']['dualstack-v6.example.com']  = array( '93.184.216.34', '::1' );
$GLOBALS['dns_overrides']['dualstack-ula.example.com'] = array( '93.184.216.34', 'fc00::1' );
$GLOBALS['dns_overrides']['cgnat-dns.example.com']     = array( '100.64.0.1' );
$GLOBALS['dns_overrides']['nxdomain.example.com']      = array();
foreach ( array( 'dualstack-v6.example.com', 'dualstack-ula.example.com', 'cgnat-dns.example.com', 'nxdomain.example.com' ) as $bad_host ) {
	$err = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => 'https://' . $bad_host . '/a.png' ) ) );
	check( is_wp_error( $err ) && 'spqi_unsafe_url' === $err->get_error_code(), 'Unsafe DNS host rejected before HTTP: ' . $bad_host );
}
check( count( $GLOBALS['http_requests'] ) === $http_before, 'DNS-rejected hosts never trigger an HTTP request' );

// Redirect SSRF: every redirect hop is re-validated (CGNAT, port 8080, loopback, file://, >3 hops).
$redirect_traps = array(
	'https://cdn.example.com/redir-cgnat.png'    => 'http://100.64.0.1/secret.png',
	'https://cdn.example.com/redir-8080.png'     => 'http://cdn.example.com:8080/secret.png',
	'https://cdn.example.com/redir-loopback.png' => 'http://127.0.0.1/secret.png',
	'https://cdn.example.com/redir-file.png'     => 'file:///etc/passwd',
	'https://cdn.example.com/redir-v6.png'       => 'https://dualstack-v6.example.com/secret.png',
);
foreach ( $redirect_traps as $src => $dest ) {
	$GLOBALS['http_responses'][ $src ] = array(
		'response' => array( 'code' => 302 ),
		'headers'  => array( 'location' => $dest ),
		'body'     => '',
	);
	$req_before = count( $GLOBALS['http_requests'] );
	$err        = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $src ) ) );
	check( is_wp_error( $err ) && 'spqi_unsafe_url' === $err->get_error_code(), 'Unsafe redirect rejected: ' . $dest );
	check( count( $GLOBALS['http_requests'] ) === $req_before + 1, 'Unsafe redirect target is never fetched: ' . $dest );
	check( 0 === $GLOBALS['http_requests'][ $req_before ]['args']['redirection'], 'Outward fetch disables automatic redirects' );
}

// Redirect chain > 3 hops is rejected.
for ( $hop = 1; $hop <= 4; $hop++ ) {
	$GLOBALS['http_responses'][ 'https://cdn.example.com/hop-' . $hop . '.png' ] = array(
		'response' => array( 'code' => 302 ),
		'headers'  => array( 'location' => '/hop-' . ( $hop + 1 ) . '.png' ),
		'body'     => '',
	);
}
$err_hops = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => 'https://cdn.example.com/hop-1.png' ) ) );
check( is_wp_error( $err_hops ) && 'spqi_import_failed' === $err_hops->get_error_code(), 'Redirect chain exceeding 3 hops is rejected' );

// Safe relative 302 redirect succeeds.
$GLOBALS['http_responses']['https://cdn.example.com/safe-redir.png'] = array(
	'response' => array( 'code' => 302 ),
	'headers'  => array( 'location' => '/final/banner.png' ),
	'body'     => '',
);
$GLOBALS['http_responses']['https://cdn.example.com/final/banner.png'] = array(
	'response' => array( 'code' => 200 ),
	'headers'  => array( 'content-type' => 'image/png' ),
	'body'     => $png_bytes,
);
$redir_ok = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => 'https://cdn.example.com/safe-redir.png' ) ) );
check( ! is_wp_error( $redir_ok ) && 201 === $redir_ok->status && $redir_ok->data['attachment_id'] > 100, 'Safe relative 302 redirect imports cleanly' );
$uploads_snapshot = count( $GLOBALS['uploads'] );

// Oversize payloads (> 5 MiB by body or Content-Length header) rejected cleanly.
$oversize_body_url = 'https://cdn.example.com/huge-body.png';
$GLOBALS['http_responses'][ $oversize_body_url ] = array(
	'response' => array( 'code' => 200 ),
	'headers'  => array( 'content-type' => 'image/png' ),
	'body'     => $png_bytes . str_repeat( "\0", SPQI_Store::MAX_IMPORT_BYTES ),
);
$err_big_body = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $oversize_body_url ) ) );
check( is_wp_error( $err_big_body ) && 'spqi_image_too_large' === $err_big_body->get_error_code() && 413 === $err_big_body->data['status'], 'Oversize body rejected with 413' );

$oversize_hdr_url = 'https://cdn.example.com/huge-header.png';
$GLOBALS['http_responses'][ $oversize_hdr_url ] = array(
	'response' => array( 'code' => 200 ),
	'headers'  => array( 'content-length' => (string) ( SPQI_Store::MAX_IMPORT_BYTES + 10 ) ),
	'body'     => $png_bytes,
);
$err_big_hdr = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $oversize_hdr_url ) ) );
check( is_wp_error( $err_big_hdr ) && 'spqi_image_too_large' === $err_big_hdr->get_error_code() && 413 === $err_big_hdr->data['status'], 'Oversize Content-Length rejected with 413' );

// Non-200 remote response rejected cleanly.
$missing_url = 'https://cdn.example.com/missing.png';
$GLOBALS['http_responses'][ $missing_url ] = array(
	'response' => array( 'code' => 404 ),
	'headers'  => array(),
	'body'     => 'Not Found',
);
$err_404 = $rest->add_item( new WP_REST_Request( array( 'key' => 'misc', 'attachment_id' => 0, 'url' => $missing_url ) ) );
check( is_wp_error( $err_404 ) && 'spqi_import_failed' === $err_404->get_error_code(), 'Remote 404 rejected cleanly' );
check( count( $GLOBALS['uploads'] ) === $uploads_snapshot, 'Failed/oversize imports never touch uploads' );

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
