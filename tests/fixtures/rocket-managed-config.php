<?php

define( 'ABSPATH', __DIR__ . '/' );
function add_action( ...$args ) {}
function remove_action( ...$args ) { $GLOBALS['native_removed'] = true; }
function has_action( ...$args ) { return 10; }
function current_user_can( $role ) { return 'rocket_manage_options' === $role; }
function get_rocket_config_file() { return [ $GLOBALS['paths'], 'hs-manacost.ru' ]; }
function trailingslashit( $p ) { return rtrim( $p, '/' ) . '/'; }
function esc_html( $text ) { return htmlspecialchars( $text ); }
function notice() {
	$GLOBALS['native_removed'] = false;
	ob_start();
	hs_rocket_managed_config_notice();
	return ob_get_clean();
}
function wp_is_writable( $path ) { return str_ends_with( $path, '.json' ); }
require $argv[1];

$dir = sys_get_temp_dir() . '/rocket-config-' . bin2hex( random_bytes( 8 ) ) . '/';
mkdir( $dir, 0700 );
define( 'WP_ROCKET_CONFIG_PATH', $dir );
try {
	$record = [];
	foreach ( ['hs-manacost.ru', 'hs-manacost.com'] as $host ) {
		file_put_contents( $dir . $host . '.php', $host );
		$record[ $host ] = hash( 'sha256', $host );
	}
	foreach ( ['dynamic-lists','dynamic-lists-delayjs','dynamic-lists-incompatible-plugins'] as $name ) {
		file_put_contents( $dir . $name . '.json', '{}' );
	}
	$paths = [$dir . 'hs-manacost.ru.php'];
	if ( ! hs_rocket_managed_config_current( $record, $dir, $paths, 'hs-manacost.ru' )
		|| hs_rocket_managed_config_current( $record, $dir, $paths, 'new settings' )
		|| hs_rocket_managed_config_current( $record, $dir, [$dir . 'unknown.php'], 'hs-manacost.ru' ) ) {
		throw new RuntimeException( 'Freshness check failed.' );
	}
	if ( '' !== notice() || $GLOBALS['native_removed'] ) {
		throw new RuntimeException( 'Unmanaged warning suppressed.' );
	}
	file_put_contents( $dir . '.manacost-managed-config', json_encode( $record ) );
	if ( '' !== notice() || ! $GLOBALS['native_removed'] ) {
		throw new RuntimeException( 'Healthy managed state not reported.' );
	}
	file_put_contents( $dir . 'hs-manacost.com.php', 'stale' );
	if ( ! str_contains( notice(), 'notice-error' ) ) {
		throw new RuntimeException( 'Stale mirror did not raise an alert.' );
	}
	unlink( $dir . 'hs-manacost.com.php' );
	if ( ! str_contains( notice(), 'notice-error' ) ) {
		throw new RuntimeException( 'Missing mirror did not raise an alert.' );
	}
	file_put_contents( $dir . '.manacost-managed-config', 'invalid' );
	if ( ! str_contains( notice(), 'notice-error' ) ) {
		throw new RuntimeException( 'Corrupt attestation did not raise an alert.' );
	}
	if ( hs_rocket_managed_config_current( $record, $dir, $paths, 'hs-manacost.ru' ) ) {
		throw new RuntimeException( 'Mirror drift missed.' );
	}
} finally {
	foreach ( glob( $dir . '*' ) as $name ) {
		unlink( $name );
	}
	if ( file_exists( $dir . '.manacost-managed-config' ) ) { unlink( $dir . '.manacost-managed-config' ); }
	rmdir( $dir );
}
