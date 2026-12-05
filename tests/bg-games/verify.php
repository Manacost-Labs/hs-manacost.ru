<?php
/**
 * Integration checks inside WordPress: cron booking, option autoload and the disable switch.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

HS_BG_Games_Sync::schedule();
if ( false === wp_next_scheduled( HS_BG_Games_Sync::HOOK ) ) {
	$fail( 'The import job is scheduled' );
}
$schedules = wp_get_schedules();
if ( 900 !== (int) ( $schedules[ HS_BG_Games_Sync::SCHEDULE ]['interval'] ?? 0 ) ) {
	$fail( 'Quarter-hour schedule is registered' );
}
global $wpdb;
foreach ( array( HS_BG_Games_Sync::OPTION, HS_BG_Games_Catalog::OPTION, HS_BG_Games_Embed::OPTION ) as $option ) {
	$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
	if ( ! in_array( $autoload, array( 'no', 'off' ), true ) ) {
		$fail( $option . ' must not be autoloaded' );
	}
}
update_option( HS_BG_Games_Page::DISABLE_OPTION, 1 );
HS_BG_Games_Sync::schedule();
if ( false !== wp_next_scheduled( HS_BG_Games_Sync::HOOK ) ) {
	$fail( 'Disabling the page unschedules the import' );
}
$stats = HS_BG_Games_Sync::run( 1, 0 );
if ( 'disabled' !== $stats['skipped'] ) {
	$fail( 'Disabled import does nothing' );
}
delete_option( HS_BG_Games_Page::DISABLE_OPTION );
echo "bg-games verify: PASS\n";
