<?php
/**
 * PHP-FPM drops its compiled copies of the files a release has changed.
 *
 * The deploy helper runs the installed copy through the socket of each pool, with the rights of that pool.
 * It lies outside the site, so no web request reaches it. The body is a list of absolute paths, each followed
 * by a zero byte.
 *
 * @package ManacostDeploy
 */

// Without OPcache there are no copies to drop.
$hs_caches = extension_loaded( 'Zend OPcache' ) && ini_get( 'opcache.enable' );
// PHP refuses a file that is gone and was never compiled, which is fine. It also refuses every file when this
// script may not drop anything, which is not.
$hs_allowed = ! $hs_caches || opcache_invalidate( __FILE__, true );
$hs_dropped = 0;
foreach ( explode( "\0", (string) file_get_contents( 'php://input' ), -1 ) as $hs_path ) {
	$hs_dropped += (int) ( ! $hs_caches || opcache_invalidate( $hs_path, true ) || ( $hs_allowed && ! file_exists( $hs_path ) ) );
}
echo 'dropped ', (int) $hs_dropped;
