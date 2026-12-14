<?php
/**
 * Integration checks inside WordPress: jobs, non-autoloaded snapshots, the 404 hook order, the sitemap and the
 * disable switch.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

HS_Card_Library_Sync::schedule();
$event = wp_get_scheduled_event( HS_Card_Library_Sync::HOOK );
if ( false === $event || 'hourly' !== $event->schedule ) {
	$fail( 'The import job is scheduled hourly' );
}
global $wpdb, $wp_filter;
$options = array( HS_Card_Library_Sync::BUILD_OPTION, HS_Card_Library_Data::CARDS_OPTION, HS_Card_Library_Data::STATS_OPTION, HS_Card_Library_Data::BG_OPTION, HS_Card_Library_Data::SEARCH_OPTION, HS_Card_Library_Data::TEXT_OPTION . '0' );
foreach ( $options as $option ) {
	$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
	if ( ! in_array( $autoload, array( 'no', 'off' ), true ) ) {
		$fail( $option . ' must exist and not be autoloaded: ' . var_export( $autoload, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}
$size = (int) $wpdb->get_var( $wpdb->prepare( "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s", HS_Card_Library_Data::CARDS_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( $size < 100000 ) {
	$fail( 'The card list is stored: ' . $size );
}
$priority = has_filter( 'pre_handle_404', array( 'HS_Card_Library_Page', 'pre_handle_404' ) );
if ( 20 !== $priority ) {
	$fail( 'pre_handle_404 runs at 20, after the theme: ' . var_export( $priority, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
}
if ( false === has_filter( 'rocket_use_native_lazyload_images' ) ) {
	$fail( 'Native lazy loading filter is registered' );
}
$urls = HS_Card_Library_Sitemap::sitemap_urls();
$paths = array_column( $urls, 0 );
if ( count( $urls ) < 1000 || ! in_array( '/library/', $paths, true ) || ! in_array( '/library/battlegrounds/minions/', $paths, true ) ) {
	$fail( 'The sitemap lists the library' );
}
// Disabled: no menu entry, no job, no page.
update_option( HS_Card_Library_Page::DISABLE_OPTION, 1 );
if ( 'disabled' !== HS_Card_Library_Sync::run()['skipped'] ) {
	$fail( 'Disabled import does nothing' );
}
HS_Card_Library_Sync::schedule();
if ( false !== wp_next_scheduled( HS_Card_Library_Sync::HOOK ) || false !== wp_next_scheduled( HS_Card_Library_Sync::CONTINUE_HOOK ) ) {
	$fail( 'A disabled import removes its jobs and is not booked again' );
}
$tree = require WPMU_PLUGIN_DIR . '/hs-manacost-site-header/tree.php';
if ( str_contains( (string) wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ), 'Библиотека карт' ) ) {
	$fail( 'A disabled library leaves the menu' );
}
$_SERVER['REQUEST_URI'] = '/library/';
if ( isset( HS_Card_Library_Page::request( array() )[ 'hs_card_library' ] ) ) {
	$fail( 'A disabled library claims no address' );
}
delete_option( HS_Card_Library_Page::DISABLE_OPTION );
HS_Card_Library_Sync::schedule();
echo "card-library verify: PASS\n";
