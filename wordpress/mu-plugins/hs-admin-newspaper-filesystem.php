<?php
/**
 * Plugin Name: HS Admin Newspaper Filesystem
 * Description: Lets Newspaper read plugin versions in wp-admin when deployed code is read-only.
 * Version: 1.0.0
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Use the PHP process's own permissions for Newspaper's credential-free bootstrap.
 *
 * The theme reads plugin files even if its WP_Filesystem() call cannot connect to
 * FTP. Keep explicit transports and later installer requests unchanged.
 *
 * @param string|false $method  Transport selected by core.
 * @param mixed        $args    Connection details passed by the caller.
 * @param string       $context Directory tested by core, with trailing slash.
 * @return string|false
 */
function hs_admin_newspaper_filesystem_method( string|false $method, mixed $args, string $context ): string|false {
	if ( ! in_array( $method, array( 'ftpext', 'ftpsockets' ), true ) || defined( 'FS_METHOD' ) || ! empty( $args ) ) {
		return $method;
	}

	if ( ! is_admin() || ! did_action( 'setup_theme' ) || did_action( 'after_setup_theme' ) ) {
		return $method;
	}

	if ( 'Newspaper_new' !== get_template() || ! class_exists( 'tagdiv_theme_plugins_setup', false ) || trailingslashit( WP_CONTENT_DIR ) !== $context ) {
		return $method;
	}

	return 'direct';
}

add_filter( 'filesystem_method', 'hs_admin_newspaper_filesystem_method', 10, 3 );
