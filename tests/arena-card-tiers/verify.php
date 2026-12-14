<?php
/**
 * Integration checks inside WordPress: cron booking, option autoload, routing over a colliding
 * attachment slug and the disable switch.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

HS_Arena_Card_Tiers_Sync::schedule();
$event = wp_get_scheduled_event( HS_Arena_Card_Tiers_Sync::HOOK );
if ( false === $event || 'hourly' !== $event->schedule ) {
	$fail( 'The hourly job is scheduled' );
}
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", HS_Arena_Card_Tiers_Sync::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( ! in_array( $autoload, array( 'no', 'off' ), true ) ) {
	$fail( HS_Arena_Card_Tiers_Sync::OPTION . ' must not be autoloaded' );
}
if ( isset( wp_load_alloptions()[ HS_Arena_Card_Tiers_Sync::OPTION ] ) ) {
	$fail( 'The stored list is not in the autoloaded options' );
}
HS_Arena_Card_Tiers_Sync::forget();
if ( 264 !== count( HS_Arena_Card_Tiers_Sync::stored()['cards'] ) ) {
	$fail( 'All cards stay stored after the browser run' );
}
$priority = has_filter( 'pre_handle_404', array( HS_Arena_Card_Tiers_Page::class, 'pre_handle_404' ) );
if ( 20 !== $priority ) {
	$fail( 'pre_handle_404 runs at priority 20, after Newspaper' );
}
global $wpdb;
$queries = $wpdb->num_queries;
HS_Arena_Card_Tiers_Page::disabled();
HS_Arena_Card_Tiers_Sync::schedule();
if ( $queries !== $wpdb->num_queries ) {
	$fail( 'Reading the switch and booking the job cost no query' );
}
update_option( HS_Arena_Card_Tiers_Page::DISABLE_OPTION, 1, false );
wp_cache_delete( 'alloptions', 'options' );
if ( ! isset( wp_load_alloptions()[ HS_Arena_Card_Tiers_Page::DISABLE_OPTION ] ) || ! HS_Arena_Card_Tiers_Page::disabled() ) {
	$fail( 'The switch is kept autoloaded, even when written without autoload' );
}
HS_Arena_Card_Tiers_Sync::schedule();
if ( false !== wp_next_scheduled( HS_Arena_Card_Tiers_Sync::HOOK ) ) {
	$fail( 'Disabling the page unschedules the job' );
}
if ( 'disabled' !== HS_Arena_Card_Tiers_Sync::run()['skipped'] ) {
	$fail( 'Disabled job does nothing' );
}
$nav_tree = include WP_CONTENT_DIR . '/mu-plugins/hs-manacost-site-header/tree.php';
if ( str_contains( (string) wp_json_encode( $nav_tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), '/arena/card-tier-list/' ) ) {
	$fail( 'Disabled page leaves the site menu' );
}
delete_option( HS_Arena_Card_Tiers_Page::DISABLE_OPTION );
$nav_tree = include WP_CONTENT_DIR . '/mu-plugins/hs-manacost-site-header/tree.php';
if ( ! str_contains( (string) wp_json_encode( $nav_tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), '/arena/card-tier-list/' ) ) {
	$fail( 'Enabled page is in the site menu' );
}
echo "arena-card-tiers verify: PASS\n";
