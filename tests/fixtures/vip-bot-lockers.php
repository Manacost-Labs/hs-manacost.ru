<?php
// Run the bot's real SQL on disposable posts. The query plan distinguishes
// a table scan from a primary-key lookup even when both return the same rows.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/manacost-domain-bootstrap.php';

$now        = 0;
$transients = array();
$actions    = array();
$title      = 'VIP Post';
$default    = 'DEFAULT';

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['actions'][ $hook ][] = array( $callback, $args );
}
function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['actions'][ $hook ] ?? array() as [ $callback, $accepted ] ) {
		$callback( ...array_slice( $args, 0, $accepted ) );
	}
}
function get_transient( $key ) {
	[ $value, $expires ] = $GLOBALS['transients'][ $key ] ?? array( false, 0 );
	return $GLOBALS['now'] < $expires ? $value : false;
}
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['transients'][ $key ] = array( $value, $GLOBALS['now'] + $ttl );
	return true;
}
function delete_transient( $key ) {
	unset( $GLOBALS['transients'][ $key ] );
	return true;
}
function wp_generate_uuid4() {
	static $generation = 0;
	return 'generation-' . ++$generation;
}
function wp_hash( $data, $scheme, $algo ) { return hash_hmac( $algo, $data, 'fixture-' . $scheme ); }
function home_url( $path ) { return WP_HOME . $path; }
function get_permalink( $id ) { return home_url( "/vip-$id/" ); }
function get_the_title( $id ) {
	if ( isset( $GLOBALS['on_title'] ) ) {
		$callback = $GLOBALS['on_title'];
		unset( $GLOBALS['on_title'] );
		$callback();
	}
	return $GLOBALS['title'] . ' ' . $id;
}
function get_the_post_thumbnail_url( $id ) { return home_url( "/wp-content/uploads/vip-$id.jpg" ); }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function strip_shortcodes( $text ) { return preg_replace( '/\[.*?\]/', '', $text ); }
function svl_opt( $key ) { return $GLOBALS['default'] ?? '12345'; }
function fixture_change_default_code( ?string $value ): void {
	global $default;
	$old     = $default;
	$default = $value;
	// WordPress fires the option-specific actions after updating the option cache.
	if ( null === $value ) {
		do_action( 'delete_option_svl_default_code', 'svl_default_code' );
	} elseif ( null === $old ) {
		do_action( 'add_option_svl_default_code', 'svl_default_code', $value );
	} else {
		do_action( 'update_option_svl_default_code', $old, $value, 'svl_default_code' );
	}
}
function esc_sql( $sql ) { return SQLite3::escapeString( $sql ); }
function get_post_type( $id ) {
	return $GLOBALS['db']->querySingle( 'SELECT post_type FROM wp_posts WHERE ID = ' . (int) $id );
}

$db = new SQLite3( ':memory:' );
$db->enableExceptions( true );
$db->exec( <<<'SQL'
	CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_title TEXT, post_content TEXT, post_date TEXT, post_type TEXT, post_status TEXT);
	WITH RECURSIVE seq(id) AS (SELECT 10 UNION ALL SELECT id+1 FROM seq WHERE id < 8629)
	INSERT INTO wp_posts
	SELECT id, 'VIP Post ' || id,
		CASE id
			WHEN 10 THEN 'Intro [vip_locker code="ALPHA"][vip_locker code="ALPHA"]'
			WHEN 11 THEN '<!-- wp:svl/locker {"code":"BLOCK"} -->'
			ELSE CASE WHEN id <= 90 THEN '[vip_locker]' ELSE 'Ordinary article' END
		END,
		datetime('2026-12-06 12:00:00', '-' || (id-10) || ' minutes'),
		CASE id WHEN 11 THEN 'page' ELSE 'post' END, 'publish'
	FROM seq;
	INSERT INTO wp_posts VALUES (1, '', '[vip_locker]', '2026-12-20', 'revision', 'inherit');
	SQL
);
$wpdb = new class() {
	public $posts      = 'wp_posts';
	public $plans      = array();
	public $last_error = '';
	public $fail       = false;
	public $after_read = null;

	public function prepare( $sql, $ids ) {
		return vsprintf( $sql, $ids );
	}

	public function get_results( $sql ) {
		$this->last_error = '';
		if ( $this->fail ) {
			$this->last_error = 'Fixture database unavailable';
			return array();
		}
		$db            = $GLOBALS['db'];
		$this->plans[] = $db->querySingle( 'EXPLAIN QUERY PLAN ' . $sql, true )['detail'];
		$result        = $db->query( $sql );
		$rows          = array();
		while ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) {
			$rows[] = (object) $row;
		}
		if ( $this->after_read ) {
			$callback         = $this->after_read;
			$this->after_read = null;
			$callback();
		}
		return $rows;
	}
};

require dirname( __DIR__, 2 ) . '/wordpress/plugins/koloda-vip-locker/svl-bot.php';
