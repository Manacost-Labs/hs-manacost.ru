<?php

declare(strict_types=1);

$plugin   = $argv[1];
$scenario = $argv[2];

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['fixture_filters'][ $hook ][] = array( $callback, $accepted_args );
}

function is_admin() {
	return 'frontend' !== $GLOBALS['scenario'];
}

function get_template() {
	return 'other-theme' === $GLOBALS['scenario'] ? 'other' : 'Newspaper_new';
}

function did_action( $hook ) {
	return (int) ( 'setup_theme' === $hook && 'before-theme-load' !== $GLOBALS['scenario']
		|| 'after_setup_theme' === $hook && 'after-theme-load' === $GLOBALS['scenario'] );
}

function trailingslashit( $path ) {
	return rtrim( $path, '/\\' ) . '/';
}

if ( 'no-tagdiv' !== $scenario ) {
	class tagdiv_theme_plugins_setup {}
}

if ( 'explicit-config' === $scenario ) {
	define( 'FS_METHOD', 'ftpext' );
}

$initial = match ( $scenario ) {
	'socket-fallback' => 'ftpsockets',
	'ssh'             => 'ssh2',
	'direct'          => 'direct',
	'unavailable'     => false,
	default           => 'ftpext',
};
$expected = match ( $scenario ) {
	'ftp-fallback', 'socket-fallback', 'direct' => 'direct',
	'ssh'                                     => 'ssh2',
	'unavailable'                             => false,
	default                                   => 'ftpext',
};
$args    = 'explicit-credentials' === $scenario ? array( 'hostname' => 'example.test' ) : false;
$context = 'other-context' === $scenario ? ABSPATH : WP_CONTENT_DIR . '/';

if ( is_file( $plugin ) ) {
	require $plugin;
}

$actual = $initial;
foreach ( $GLOBALS['fixture_filters']['filesystem_method'] ?? array() as list( $callback, $accepted_args ) ) {
	$actual = $callback( ...array_slice( array( $actual, $args, $context, false ), 0, $accepted_args ) );
}

if ( $actual !== $expected ) {
	fprintf( STDERR, "%s selected %s, expected %s\n", $scenario, var_export( $actual, true ), var_export( $expected, true ) );
	exit( 1 );
}

echo "PASS\n";
