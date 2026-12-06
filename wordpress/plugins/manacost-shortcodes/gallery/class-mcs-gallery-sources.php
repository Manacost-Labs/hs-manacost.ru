<?php
/**
 * Shortcode gallery: which plugin, MU-plugin or theme registered a shortcode.
 *
 * @package Manacost_Shortcodes
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds the owner of a shortcode callback by the file it is declared in.
 */
final class MCS_Gallery_Sources {

	/**
	 * Source key: plugin or MU-plugin folder, `theme:<name>`, `core` or `unknown`.
	 *
	 * @param mixed $callback Shortcode callback from $shortcode_tags.
	 */
	public static function key_of( $callback ): string {
		$file = self::file_of( $callback );
		if ( null === $file ) {
			return 'unknown';
		}
		$file  = wp_normalize_path( $file );
		$roots = array(
			''       => array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR ),
			'theme:' => array( get_theme_root() ),
		);
		foreach ( $roots as $prefix => $dirs ) {
			foreach ( $dirs as $dir ) {
				$dir = trailingslashit( wp_normalize_path( (string) $dir ) );
				if ( 0 === strpos( $file, $dir ) ) {
					$first = explode( '/', substr( $file, strlen( $dir ) ) )[0];
					return $prefix . (string) preg_replace( '/\.php$/', '', $first );
				}
			}
		}
		return 0 === strpos( $file, wp_normalize_path( ABSPATH ) ) ? 'core' : 'unknown';
	}

	/**
	 * Readable name of a source: the catalog label, the plugin header name or the folder.
	 *
	 * @param string              $key   Source key.
	 * @param array<string,mixed> $known Catalog `sources` section.
	 */
	public static function label( string $key, array $known ): string {
		if ( isset( $known[ $key ]['label'] ) && is_string( $known[ $key ]['label'] ) ) {
			return $known[ $key ]['label'];
		}
		if ( function_exists( 'get_plugins' ) ) {
			foreach ( get_plugins() as $file => $plugin ) {
				if ( 0 === strpos( $file, $key . '/' ) && ! empty( $plugin['Name'] ) ) {
					return (string) $plugin['Name'];
				}
			}
		}
		return 'unknown' === $key ? 'Неизвестный источник' : $key;
	}

	/**
	 * File that declares the callback.
	 *
	 * @param mixed $callback Callback.
	 */
	private static function file_of( $callback ): ?string {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) ) {
				$reflection = new ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( $callback instanceof Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
				$reflection = new ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new ReflectionMethod( $callback, '__invoke' );
			} else {
				return null;
			}
		} catch ( ReflectionException $error ) {
			return null;
		}
		$file = $reflection->getFileName();
		return is_string( $file ) ? $file : null;
	}
}
