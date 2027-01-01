<?php
// Run the real rebuild, cron callbacks and vocabulary cache with failures at the WordPress boundary.
define( 'ABSPATH', '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
$dir = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-search';
foreach ( array( 'text', 'index', 'engine', 'sync' ) as $file ) {
	require $dir . '/' . $file . '.php';
}
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
function wp_cache_flush_runtime() {}
function wp_cache_set_last_changed( $key ) {}
function wp_using_ext_object_cache() { return true; }
function wp_cache_get( $key, $group ) {
	$entry = $GLOBALS['cache'][ $key ] ?? null;
	return $entry && $entry[1] > $GLOBALS['clock'] ? $entry[0] : false;
}
function wp_cache_set( $key, $value, $group, $ttl ) {
	$GLOBALS['cache'][ $key ] = array( $value, $GLOBALS['clock'] + $ttl );
	return true;
}
function wp_cache_add( $key, $value, $group, $ttl ) {
	return false === wp_cache_get( $key, $group ) && wp_cache_set( $key, $value, $group, $ttl );
}
function get_option( $key, $default = false ) {
	global $error, $wpdb;
	if ( 'cursor_read' === $error && 'hs_search_cursor' === $key ) {
		$error = '';
		$wpdb->last_error = 'read failed';
		return $default;
	}
	return $GLOBALS['options'][ $key ] ?? $default;
}
function update_option( $key, $value, $autoload ) {
	if ( get_option( $key ) === $value || $GLOBALS['error'] === $key ) { return false; }
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function wp_next_scheduled( $hook, $args = array() ) {
	return isset( $GLOBALS['events'][ serialize( array( $hook, $args ) ) ] ) ? 1 : false;
}
function wp_schedule_single_event( $ts, $hook, $args = array() ) {
	if ( wp_next_scheduled( $hook, $args ) ) { return false; }
	$GLOBALS['events'][ serialize( array( $hook, $args ) ) ] = array( $hook, $args );
	return true;
}
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['events'][ serialize( array( $hook, array() ) ) ] ); }
function tick() {
	global $events, $hooks;
	check( 1 === count( $events ), 'Expected one pending cron job' );
	list( $hook, $args ) = array_shift( $events );
	$hooks[ $hook ]( ...$args );
}
class WP_Post {
	public $post_type = 'hs_deck', $post_status = 'publish', $post_title = 'Друид', $post_date = '2026-01-01 11:00:00';
	public function __construct( public int $ID, public string $post_password ) {}
}
class WP_Term {
	public $term_id = 9, $count = 1, $parent = 0, $name = 'Новая метка';
}
class WP_Error {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_is_post_revision() { return false; }
function wp_is_post_autosave() { return false; }
function get_post( $id ) {
    if ( isset( $GLOBALS['cached_post'] ) ) { return $GLOBALS['cached_post']; }
	global $error, $wpdb;
	if ( 'post' === $error ) { ++$wpdb->num_queries; $wpdb->last_error = 'read failed'; return null; }
	return new WP_Post( $id, 'delete' === $error ? 'protected' : '' );
}
function get_terms() { return 'terms' === $GLOBALS['error'] ? new WP_Error() : array( new WP_Term() ); }
function get_term_link() { return '/category/'; }
function get_objects_in_term() { return $GLOBALS['objects']; }
function get_the_terms() { return array( new WP_Term() ); }
function taxonomy_exists( $tax ) { return 'deck_class' === $tax; }
function get_post_meta() { return ''; }
function apply_filters( $name, $value ) { return $value; }
function get_the_post_thumbnail_url() { return false; }
function get_permalink() { return '/deck/'; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }

$wpdb = new class {
	public $num_queries = 0, $prefix = 'wp_', $posts = 'wp_posts', $term_relationships = 'wp_term_relationships', $last_error = '';
	public $rows = array(), $prunes = 0, $scans = 0, $attempts = 0;
	public function prepare( $query, ...$args ) { return vsprintf( $query, $args ); }
	public function get_col( $sql ) {
		global $objects, $error;
		$this->last_error = '';
		if ( str_contains( $sql, 'CONCAT' ) ) {
			++$this->scans;
			if ( 'vocab' !== $error ) { return array( ' друид маг ' ); }
		} elseif ( 'read' !== $error ) {
			if ( str_contains( $sql, $this->term_relationships ) ) {
				check( str_contains( $sql, 'term_taxonomy_id = 17' ), 'Wrong taxonomy relationship' );
			}
			check( preg_match( '/> (\d+) ORDER BY \w+ ASC LIMIT (\d+)/', $sql, $m ), 'Unbounded cursor query' );
			check( $m[2] <= 301, 'Too many IDs requested' );
			return array_slice( array_filter( $objects, fn( $id ) => $id > $m[1] ), 0, (int) $m[2] );
		}
		$this->last_error = 'read failed';
		return array();
	}
	public function replace( $table, $row ) {
		global $error;
		++$this->attempts;
		if ( ( 'replace' === $error && in_array( $row['object_id'], array( 105, 305 ), true ) ) || ( 'category' === $error && 'term' === $row['kind'] ) ) { return false; }
		$this->rows[ $row['object_id'] ] = $row['label'];
		return 1;
	}
	public function delete( $table, $where ) {
        if ( 'delete' === $GLOBALS['error'] ) { return false; }
        unset( $this->rows[ $where['object_id'] ] );
        return 1;
    }
	public function query( $sql ) {
		++$this->prunes;
		return 'prune' === $GLOBALS['error'] ? false : 0;
	}
};
$events = array();
$clock = 0;
$error = $argv[1];
$objects = array( 303, 305 );
HS_Search_Sync::register();

if ( 'cached' === $error ) {
    $cached_post = new WP_Post( 71, '' );
    $cached_post->post_status = 'draft';
    $wpdb->rows[71] = 'old';
    $wpdb->last_error = 'unrelated earlier failure';
    HS_Search_Sync::on_save( 71, $cached_post );
    HS_Search_Sync::flush_queue();
    check( ! isset( $wpdb->rows[71] ), 'Cached draft stayed in search' );
    $cached_post->post_status = 'publish';
    $cached_post->post_password = 'protected';
    $wpdb->rows[71] = 'old';
    $error = 'delete';
    HS_Search_Sync::on_save( 71, $cached_post );
    HS_Search_Sync::flush_queue();
    $error = '';
    tick();
    check( ! isset( $wpdb->rows[71] ) && ! $events, 'Protected post was not removed on retry' );
} elseif ( 'rename' === $error ) {
	$objects = range( 1, (int) $argv[2] );
	HS_Search_Sync::on_term_edit( 9, 17, 'deck_class' );
	HS_Search_Sync::on_term_edit( 9, 17, 'deck_class' );
	HS_Search_Sync::flush_queue();
	if ( count( $objects ) > 300 ) {
		check( ! $wpdb->attempts && 1 === count( $events ), 'Large rename must defer one bounded chain' );
		foreach ( array( 'read', 'replace', '' ) as $error ) { tick(); }
		for ( $i = 0; $events && $i < 15; ++$i ) {
			$before = $wpdb->attempts;
			tick();
			check( $wpdb->attempts - $before <= 300, 'Unbounded term refresh' );
		}
	}
	check( ! $events && $wpdb->rows === array_fill_keys( $objects, 'Новая метка' ), 'Missing renamed labels' );
} elseif ( 'vocabulary' === $error ) {
	$options['hs_search_ready'] = '1';
	$memo = new ReflectionProperty( HS_Search_Engine::class, 'vocab' );
	$read = static function () use ( $memo ) { $memo->setValue( null, null ); return HS_Search_Engine::vocabulary(); };
	$read();
	$read();
	check( 0 === $wpdb->scans, 'Request performed a full dictionary scan' );
	tick();
	// A second worker seeing the same cron event cannot start a second scan.
	HS_Search_Engine::refresh_vocabulary();
	$words = $read();
	check( 1 === $wpdb->scans && 1 === $words['друид'], 'Cold cache was not warmed exactly once' );
	$clock += HOUR_IN_SECONDS + 1;
	check( $read() === $words && $read() === $words, 'Stale vocabulary must remain usable during refresh' );
	$error = 'vocab';
	tick();
	check( 2 === $wpdb->scans && $read() === $words, 'Failed builder lost last good vocabulary' );
} else {
	$cursor = array( 'type' => 'hs_deck', 'last' => 300 );
	if ( 'hs_search_cursor' === $error ) {
		$cursor = array( 'type' => 'post', 'last' => 305 );
	}
	$options['hs_search_cursor'] = $cursor;
	HS_Search_Sync::rebuild_step();
	check( ! HS_Search_Index::ready(), 'Failed rebuild marked ready' );
	check( $cursor === get_option( 'hs_search_cursor' ), 'Failed batch advanced or lost its cursor' );
	if ( in_array( $error, array( 'read', 'replace', 'delete', 'post' ), true ) ) {
		check( 0 === $wpdb->prunes, 'Pruned after a failed batch' );
	}
	$error = $wpdb->last_error = '';
	tick();
	check( HS_Search_Index::ready() && ! get_option( 'hs_search_cursor' ) && ! $events, 'Retry did not finish' );
	check( array( 303, 305, 9 ) === array_keys( $wpdb->rows ), 'Retry skipped rows' );
}
echo "PASS\n";
