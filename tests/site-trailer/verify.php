<?php
/**
 * Offline check of the trailer's server side: when it is printed, what the strip and the inline script hold.
 *
 * @package HSManacost
 */

define( 'ABSPATH', '/' );
$folder  = sys_get_temp_dir() . '/hs-site-trailer-' . getmypid();
$site    = (object) array(
	'hooks'   => array(),
	'options' => array(),
	'ends'    => time() + 60,
	'is'      => array(),
	'scripts' => array(),
	'purges'  => 0,
);
$module  = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/';
foreach ( array( 'is_admin', 'is_feed', 'is_preview', 'is_customize_preview', 'is_embed', 'is_robots' ) as $name ) {
	eval( "function $name() { return in_array( '$name', \$GLOBALS['site']->is, true ); }" );
}
function is_page( $page ) {
	return in_array( 'page:' . $page, $GLOBALS['site']->is, true );
}
function add_action( $hook, $callback, $priority = 10 ) {
	$GLOBALS['site']->hooks[ $hook ][] = $callback;
}
function add_filter( $hook, $callback, $priority = 10 ) {
	$GLOBALS['site']->hooks[ $hook ][] = $callback;
}
function apply_filters( $hook, $value ) {
	return 'hs_site_trailer_ends' === $hook ? $GLOBALS['site']->ends ?? $value : $value;
}
function get_option( $name, $fallback = false ) {
	return $GLOBALS['site']->options[ $name ] ?? $fallback;
}
function wp_get_upload_dir() {
	return array(
		'basedir' => $GLOBALS['folder'],
		'baseurl' => 'https://example.test/wp-content/uploads',
	);
}
function wp_make_link_relative( $url ) {
	return preg_replace( '|^https?://[^/]+|', '', $url );
}
function plugin_dir_url( $file ) {
	return 'https://example.test/wp-content/mu-plugins/' . basename( dirname( $file ) ) . '/';
}
function esc_attr( $text ) {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function esc_html( $text ) {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function esc_url( $url ) {
	return htmlspecialchars( $url, ENT_QUOTES );
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function wp_enqueue_script( $handle, $src, $deps, $version, $args ) {
	$GLOBALS['site']->scripts[ $handle ] = array( $src, $version, $args );
}
final class Manacost_Cache_Purge {
	public static function purge_after_ad_slots_change() {
		++$GLOBALS['site']->purges;
	}
}

$check = static function ( bool $ok, string $name ): void {
	if ( ! $ok ) {
		echo "FAIL: $name\n";
		exit( 1 );
	}
};
$head  = static function (): string {
	ob_start();
	HS_Site_Trailer::head();
	return (string) ob_get_clean();
};

require $module . 'hs-site-trailer.php';
$check( array( array( 'HS_Site_Trailer', 'head' ) ) === $site->hooks['wp_head'], 'The loader registers the module' );
$check( '' === HS_Site_Trailer::strip() && '' === $head(), 'Nothing is printed before the videos are uploaded' );

mkdir( "$folder/" . HS_Site_Trailer::FOLDER, 0700, true );
$files = array_merge( ...array_values( array_map( 'array_values', HS_Site_Trailer::FILES ) ) );
foreach ( $files as $index => $file ) {
	$check( ! HS_Site_Trailer::active(), "Nothing is printed with $index of 4 videos" );
	touch( "$folder/" . HS_Site_Trailer::FOLDER . "/$file" );
}
register_shutdown_function(
	static function () use ( $folder, $files ): void {
		foreach ( $files as $file ) {
			unlink( "$folder/" . HS_Site_Trailer::FOLDER . "/$file" );
		}
		rmdir( "$folder/" . HS_Site_Trailer::FOLDER );
		rmdir( $folder );
	}
);
$check( HS_Site_Trailer::active(), 'All four videos switch the trailer on' );

$strip = HS_Site_Trailer::strip();
$check( str_contains( $strip, 'href="/wp-content/uploads/hs-site-trailer/' . HS_Site_Trailer::FILES['film']['wide'] . '"' ), 'The strip links to the film on the same host' );
$check( 1 === substr_count( $strip, 'data-hs-trailer="open"' ) && 1 === substr_count( $strip, 'data-hs-trailer="hide"' ), 'The strip opens and hides' );
$printed = $head();
$check( ! preg_match( '/__[A-Z]+__/', $printed ), 'All placeholders are filled' );
$check( 1 === preg_match( '/<script id="hs-site-trailer-state" data-cfasync="false" data-no-minify="1">.*\}\(window, document, (\{.*\})\)\);<\/script>/s', $printed, $found ), 'The inline script carries its settings' );
$config = json_decode( $found[1], true );
$check( HS_Site_Trailer::KEY === $config['key'] && $site->ends * 1000 === $config['until'] && false === $config['quiet'], 'Key, end and window' );
foreach ( HS_Site_Trailer::FILES as $kind => $shapes ) {
	foreach ( $shapes as $shape => $file ) {
		$check( str_ends_with( $config[ $kind ][ $shape ]['src'], "/$file" ), "$kind $shape" );
		$check( is_file( $module . 'hs-site-trailer/img/' . basename( $config[ $kind ][ $shape ]['poster'] ) ), "Still picture of $kind $shape" );
	}
}
HS_Site_Trailer::enqueue();
$check( 'defer' === $site->scripts['hs-site-trailer'][2]['strategy'], 'The player does not hold the page' );
$check( array( 'other', HS_Site_Trailer::KEY ) === HS_Site_Trailer::keep( array( 'other' ) ) && null === HS_Site_Trailer::keep( null ), 'Optimizers leave the scripts alone' );

$site->is = array( 'page:account' );
$check( str_contains( $head(), '"quiet":true' ), 'No window on the account page' );
foreach ( array( 'is_admin', 'is_feed', 'is_preview', 'is_customize_preview', 'is_embed', 'is_robots' ) as $name ) {
	$site->is = array( $name );
	$check( ! HS_Site_Trailer::active(), "Off when $name" );
}
$site->is          = array();
$_GET['td_action'] = 'tdc';
$check( ! HS_Site_Trailer::active(), 'Off in the page builder' );
unset( $_GET['td_action'] );

$site->options[ HS_Site_Trailer::DISABLE_OPTION ] = '1';
$check( '' === HS_Site_Trailer::strip() && '' === $head(), 'The option takes everything away' );
$site->options = array();
foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
	array_map( 'call_user_func', $site->hooks[ $prefix . HS_Site_Trailer::DISABLE_OPTION ] );
}
$check( 3 === $site->purges, 'Every change of the option clears the cached pages' );

$site->ends = time();
$check( '' === HS_Site_Trailer::strip() && '' === $head(), 'Nothing is printed after the end' );
$site->ends = null;
$check( strtotime( '2027-01-13 21:00:00 UTC' ) > time() === HS_Site_Trailer::active(), 'The trailer runs through 13 January, Moscow time' );
$site->ends = time() + 60;

// The strip stands right after the Telegram one, wherever that one goes.
require $module . 'manacost-boosty-icon.php';
foreach ( array( '<div class="td-header-wrap"></div><div class="td-main-content-wrap"></div>', '<div class="td-main-content-wrap"></div>' ) as $page ) {
	$html = manacost_insert_telegram_news_strip( $page );
	$check( str_contains( $html, manacost_telegram_news_strip_markup() . HS_Site_Trailer::strip() ), 'Both strips side by side' );
	$check( manacost_insert_telegram_news_strip( $html ) === $html, 'Only once' );
}
$site->options[ HS_Site_Trailer::DISABLE_OPTION ] = '1';
$check( ! str_contains( manacost_insert_telegram_news_strip( $page ), 'hs-trailer' ), 'Only the Telegram strip with the trailer off' );
echo "PASS\n";
