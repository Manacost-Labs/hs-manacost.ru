<?php
/**
 * WordPress stubs for tests/test_link_only_posts.py.
 *
 * Usage: php link-only-posts.php '<json scenario>'
 * The scenario sets request state, stored data and one step to run; the script prints JSON.
 */

// phpcs:ignoreFile -- Test fixture with minimal WordPress stubs.

define( 'ABSPATH', '/fixture/' );

$scenario = json_decode( $argv[1], true );
$GLOBALS['s']        = $scenario + array(
	'admin'     => false,
	'ajax'      => false,
	'cron'      => false,
	'rest'      => false,
	'can_edit'  => true,
	'nonce_ok'  => true,
	'autosave'  => false,
	'revision'  => false,
	'post_type' => 'post',
	'singular'  => false,
	'queried'   => 0,
);
$GLOBALS['actions']  = array();
$GLOBALS['filters']  = array();
$GLOBALS['options']  = array_key_exists( 'option', $scenario ) && null !== $scenario['option'] ? array( 'hs_link_only_ids' => $scenario['option'] ) : array();
$GLOBALS['meta']     = $scenario['meta'] ?? array();
$GLOBALS['db_reads'] = 0;
$_POST               = $scenario['post'] ?? array();

if ( $GLOBALS['s']['rest'] ) {
	define( 'REST_REQUEST', true );
}

class WP_Post {
	public int $ID;
	public string $post_type = 'post';
	public function __construct( int $id ) {
		$this->ID = $id;
	}
}

class WP_Query {
	public array $vars;
	public function __construct( array $vars = array() ) {
		$this->vars = $vars;
	}
	public function get( $key ) {
		return $this->vars[ $key ] ?? '';
	}
	public function set( $key, $value ): void {
		$this->vars[ $key ] = $value;
	}
}

class Fixture_Wpdb {
	public string $postmeta = 'wp_postmeta';
	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
	}
	public function get_col( $sql ) {
		++$GLOBALS['db_reads'];
		$ids = array();
		foreach ( $GLOBALS['meta'] as $id => $values ) {
			if ( '1' === ( $values['_hs_link_only'] ?? '' ) ) {
				$ids[] = (string) $id;
			}
		}
		return $ids;
	}
}
$GLOBALS['wpdb'] = new Fixture_Wpdb();

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['actions'][ $hook ][] = array( $callback[1], $priority );
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['filters'][ $hook ][] = array( $callback[1], $priority );
}
function add_meta_box( ...$args ) {}
function get_current_screen() {
	return null;
}
function wp_nonce_field( $action, $name ) {
	echo '<input type="hidden" name="' . $name . '" value="' . $action . '">';
}
function esc_attr( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES );
}
function checked( $a, $b, $echo ) {
	return $a === $b ? 'checked="checked"' : '';
}
function wp_verify_nonce( $nonce, $action ) {
	return $GLOBALS['s']['nonce_ok'] && 'hs_link_only_save_77' === $action;
}
function wp_unslash( $value ) {
	return $value;
}
function sanitize_text_field( $value ) {
	return trim( (string) $value );
}
function current_user_can( $cap, ...$args ) {
	return $GLOBALS['s']['can_edit'];
}
function get_post_type( $id ) {
	return $GLOBALS['s']['post_type'];
}
function wp_is_post_autosave( $id ) {
	return $GLOBALS['s']['autosave'];
}
function wp_is_post_revision( $id ) {
	return $GLOBALS['s']['revision'];
}
function get_post_meta( $id, $key, $single ) {
	return $GLOBALS['meta'][ $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['meta'][ $id ][ $key ] = $value;
}
function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['meta'][ $id ][ $key ] );
}
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default;
}
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['options'][ $key ]   = $value;
	$GLOBALS['autoload'][ $key ] = $autoload;
}
function wp_doing_ajax() {
	return $GLOBALS['s']['ajax'];
}
function wp_doing_cron() {
	return $GLOBALS['s']['cron'];
}
function is_admin() {
	return $GLOBALS['s']['admin'] || $GLOBALS['s']['ajax'];
}
function is_singular( $type = '' ) {
	return $GLOBALS['s']['singular'];
}
function get_queried_object_id() {
	return $GLOBALS['s']['queried'];
}

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-link-only-posts.php';

$out  = array();
$step = $scenario['step'];
if ( 'hooks' === $step ) {
	$out = array(
		'actions' => $GLOBALS['actions'],
		'filters' => $GLOBALS['filters'],
	);
} elseif ( 'render' === $step ) {
	ob_start();
	HS_Link_Only_Posts::render_control( new WP_Post( 77 ) );
	$out['html'] = ob_get_clean();
} elseif ( 'save' === $step ) {
	HS_Link_Only_Posts::save_from_editor( 77 );
} elseif ( 'delete' === $step ) {
	HS_Link_Only_Posts::forget( 77 );
} elseif ( 'query' === $step ) {
	$query = new WP_Query( $scenario['vars'] ?? array() );
	HS_Link_Only_Posts::exclude_from_query( $query );
	$out['vars'] = $query->vars;
} elseif ( 'adjacent' === $step ) {
	$out['where'] = HS_Link_Only_Posts::exclude_from_adjacent( "WHERE p.post_date < '2026-12-01'" );
} elseif ( 'indexpilot' === $step ) {
	$context      = (object) $scenario['context'];
	$out['robots'] = HS_Link_Only_Posts::indexpilot_robots( $scenario['robots'], $context );
} elseif ( 'wp_robots' === $step ) {
	$out['robots'] = HS_Link_Only_Posts::wp_robots( array( 'index' => true, 'follow' => true, 'max-image-preview' => 'large' ) );
} elseif ( 'search' === $step ) {
	$out['excluded'] = array(
		77 => HS_Link_Only_Posts::exclude_from_search_index( false, new WP_Post( 77 ) ),
		12 => HS_Link_Only_Posts::exclude_from_search_index( false, new WP_Post( 12 ) ),
	);
} elseif ( 'states' === $step ) {
	$out['states'] = HS_Link_Only_Posts::post_states( array(), new WP_Post( 77 ) );
}

$out['meta']     = $GLOBALS['meta'];
$out['options']  = $GLOBALS['options'];
$out['autoload'] = $GLOBALS['autoload'] ?? array();
$out['db_reads'] = $GLOBALS['db_reads'];
echo json_encode( $out );
