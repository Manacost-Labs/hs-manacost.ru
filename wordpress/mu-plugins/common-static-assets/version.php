<?php
/**
 * Content versions for bundled files served with immutable cache headers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keep the same URL on a timestamp-only deploy and a distinct URL after each edit.
 *
 * @param string $path     Absolute path to a bundled asset.
 * @param string $fallback Plugin version if the file is unavailable.
 */
function hs_static_asset_version( string $path, string $fallback ): string {
	$hash = is_readable( $path ) ? hash_file( 'sha256', $path ) : false;
	return false === $hash ? $fallback : substr( $hash, 0, 16 );
}
