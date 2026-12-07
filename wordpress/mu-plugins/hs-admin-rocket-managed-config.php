<?php
/**
 * Plugin Name: Manacost managed WP Rocket config status
 * Description: Checks host configs managed by the deployment account.
 *
 * @package HS_Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Check the operator's attestation against both active configs and today's settings.
 *
 * @param array<mixed> $record Managed host hashes.
 * @param string       $dir Protected WP Rocket config directory with a trailing slash.
 * @param array<mixed> $paths Generated config destinations.
 * @param string       $bytes Config produced by this request's WP Rocket generator.
 */
function hs_rocket_managed_config_current( array $record, string $dir, array $paths, string $bytes ): bool {
	$hosts = array( 'hs-manacost.ru', 'hs-manacost.com' );
	$files = array();

	foreach ( $hosts as $host ) {
		$file = $dir . $host . '.php';
		if ( ! isset( $record[ $host ] ) || ! is_string( $record[ $host ] ) ||
			is_link( $file ) || ! is_readable( $file ) || wp_is_writable( $file ) ||
			$record[ $host ] !== hash_file( 'sha256', $file ) ) {
			return false;
		}
		$files[ $file ] = $record[ $host ];
	}

	foreach ( array( 'dynamic-lists', 'dynamic-lists-delayjs', 'dynamic-lists-incompatible-plugins' ) as $list ) {
		$file = $dir . $list . '.json';
		if ( is_link( $file ) || ! is_file( $file ) || ! wp_is_writable( $file ) ) {
			return false;
		}
	}

	return 1 === count( $paths ) && isset( $paths[0] ) && is_string( $paths[0] )
		&& isset( $files[ $paths[0] ] ) && $files[ $paths[0] ] === hash( 'sha256', $bytes );
}

/** Replace the vendor directory probe only for an explicitly managed installation. */
function hs_rocket_managed_config_notice(): void {
	if ( ! defined( 'WP_ROCKET_CONFIG_PATH' ) || ! function_exists( 'get_rocket_config_file' )
		|| false === has_action( 'admin_notices', 'rocket_warning_config_dir_permissions' )
		|| ! current_user_can( 'rocket_manage_options' ) ) {
		return;
	}

	$dir   = trailingslashit( WP_ROCKET_CONFIG_PATH );
	$stamp = $dir . '.manacost-managed-config';
	if ( ! is_file( $stamp ) || is_link( $stamp ) || ! is_readable( $stamp ) || wp_is_writable( $stamp )
		|| wp_is_writable( $dir ) || filesize( $stamp ) > 1024 ) {
		return;
	}

	$record = json_decode( (string) file_get_contents( $stamp ), true );
	list( $paths, $bytes ) = get_rocket_config_file();
	remove_action( 'admin_notices', 'rocket_warning_config_dir_permissions' );
	if ( is_array( $record ) && is_array( $paths ) && is_string( $bytes )
		&& hs_rocket_managed_config_current( $record, $dir, $paths, $bytes ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>' .
		esc_html( 'WP Rocket ожидает обновления конфигурации сервера. Если сообщение сохраняется дольше пяти минут, проверьте службу hs-manacost-rocket-config.' ) .
		'</p></div>';
}
add_action( 'admin_notices', 'hs_rocket_managed_config_notice', 9 );
