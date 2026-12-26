<?php
/**
 * Routes for tools with one fixed path and its optional trailing slash.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/query.php';

/** The page supplies PATH, QUERY_VAR and its disable switch. */
trait HS_Virtual_Page_Route {
	use HS_Virtual_Page_Query;

	/**
	 * Accept either spelling of this path, without subpaths or extra slashes.
	 *
	 * @param string $path Request path without the query string.
	 */
	public static function matches( string $path ): bool {
		return self::PATH === $path || rtrim( self::PATH, '/' ) === $path;
	}

	/**
	 * Check the path before reading options, including on wp-admin requests.
	 *
	 * @param mixed $query_vars Parsed request.
	 * @return mixed
	 */
	public static function request( $query_vars ) {
		if ( self::matches( self::request_path() ) && ! self::disabled() ) {
			return array( self::QUERY_VAR => 1 );
		}
		if ( is_array( $query_vars ) ) {
			unset( $query_vars[ self::QUERY_VAR ] );
		}
		return $query_vars;
	}

	/** Whether the main query is the active page. */
	public static function current(): bool {
		global $wp_query;
		return $wp_query instanceof WP_Query && $wp_query->is_main_query() && ! $wp_query->is_404() && (bool) $wp_query->get( self::QUERY_VAR ) && ! self::disabled();
	}

	/**
	 * Preserve campaign tags and filters on the way to the canonical path.
	 *
	 * @param string $path Fixed local path chosen by the page.
	 */
	private static function redirect_to_path( string $path ): void {
		if ( self::request_path() === $path ) {
			return;
		}
		$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- preserved on a same-site redirect.
		wp_safe_redirect( $path . ( '' === $query ? '' : '?' . $query ), 301 );
		exit;
	}
}
