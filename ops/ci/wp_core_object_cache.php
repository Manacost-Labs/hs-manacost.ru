<?php
/** Unprivileged CLI worker for the pinned, single-site core upgrade. */
// The deployed PHP build does not provide ext-posix. Verify the kernel effective UID.
$identity = file_get_contents( '/proc/self/status' );
if ( PHP_SAPI !== 'cli' || $argc !== 5 || ! preg_match( '/^Uid:\s*[0-9]+[ \t]+([0-9]+)/m', $identity, $uid ) || (int) $uid[1] === 0 ) {
    exit( 1 );
}
[ , $operation, $site, $host, $expected_scope ] = $argv;
if ( ! in_array( $operation, [ 'purge', 'verify' ], true ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected_scope ) ) {
    exit( 1 );
}
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTPS'] = 'on';
define( 'SHORTINIT', true );
define( 'WP_INSTALLING', true ); // Bypass maintenance for this CLI bootstrap only.
$GLOBALS['wp_filter']['enable_loading_advanced_cache_dropin'][0][] = [ 'function' => static fn() => false, 'accepted_args' => 0 ];
require $site . '/wp-load.php';
wp_installing( false ); // get_option() must now take its regular persistent-cache path.
global $wp_object_cache, $wpdb;
if ( is_multisite() || ! wp_using_ext_object_cache() || ! method_exists( $wp_object_cache, 'redis_status' ) || ! $wp_object_cache->redis_status() ) {
    exit( 2 );
}
$redis = $wp_object_cache->redis_instance();
if ( ! $redis instanceof Redis || (string) $redis->getOption( Redis::OPT_PREFIX ) !== '' ) {
    exit( 2 );
}
$alloptions = $wp_object_cache->build_key( 'alloptions', 'options' );
$usermeta = $wp_object_cache->build_key( '1', 'user_meta' );
$css_transient = $wp_object_cache->build_key( 'wp_core_block_css_files', 'transient' );
$scope = hash( 'sha256', implode( "\n", [ $redis->getDBNum(), $alloptions, $usermeta, $css_transient ] ) );
if ( ! hash_equals( $expected_scope, $scope ) ) {
    exit( 3 );
}
if ( $operation === 'verify' ) {
    $stored = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name='db_version'" );
    $cached = get_option( 'db_version' );
    if ( (string) $stored !== '61833' || ! ctype_digit( (string) $cached ) || $wpdb->last_error || ! $wp_object_cache->redis_status() ) {
        exit( 2 );
    }
    if ( (string) $cached !== '61833' ) {
        echo "HS_CORE_CACHE_STALE\n";
        exit( 4 );
    }
} else {
    // These are the affected persistent groups for the pinned single-site migration.
    // Build the physical keys with the active drop-in. Never use a flush API that can
    // fall back to flushing a shared database. rawCommand does not transform key names.
    foreach ( [ [ $alloptions, 'alloptions' ], [ $usermeta, '1' ] ] as [ $key, $suffix ] ) {
        if ( ! str_ends_with( $key, ':' . $suffix ) ) {
            exit( 3 );
        }
        $prefix = substr( $key, 0, -strlen( $suffix ) );
        $pattern = strtr( $prefix, [ '\\' => '\\\\', '*' => '\\*', '?' => '\\?', '[' => '\\[', ']' => '\\]' ] ) . '*';
        $cursor = '0';
        do {
            $page = $redis->rawCommand( 'SCAN', $cursor, 'MATCH', $pattern, 'COUNT', '256' );
            if ( ! is_array( $page ) || count( $page ) !== 2 || ! ctype_digit( (string) $page[0] ) || ! is_array( $page[1] ) ) {
                exit( 5 );
            }
            $cursor = (string) $page[0];
            foreach ( $page[1] as $entry ) {
                if ( ! str_starts_with( $entry, $prefix ) ) {
                    exit( 5 );
                }
            }
            if ( $page[1] && ! is_int( $redis->rawCommand( 'UNLINK', ...$page[1] ) ) ) {
                exit( 5 );
            }
        } while ( $cursor !== '0' );
    }
    if ( ! is_int( $redis->rawCommand( 'UNLINK', $css_transient ) ) ) {
        exit( 5 );
    }
}
echo "HS_CORE_CACHE_OK\n";
