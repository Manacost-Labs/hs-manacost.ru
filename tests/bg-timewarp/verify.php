<?php
/**
 * Integration checks inside WordPress: hourly job, non-autoloaded snapshot and the disable switch.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

HS_BG_Timewarp_Sync::schedule();
$event = wp_get_scheduled_event( HS_BG_Timewarp_Sync::HOOK );
if ( false === $event || 'hourly' !== $event->schedule ) {
	$fail( 'The import job is scheduled hourly' );
}
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", HS_BG_Timewarp_Data::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( ! in_array( $autoload, array( 'no', 'off' ), true ) ) {
	$fail( 'The snapshot must not be autoloaded' );
}
update_option( HS_BG_Timewarp_Page::DISABLE_OPTION, 1 );
HS_BG_Timewarp_Sync::schedule();
if ( false !== wp_next_scheduled( HS_BG_Timewarp_Sync::HOOK ) ) {
	$fail( 'Disabling the page unschedules the import' );
}
if ( 'disabled' !== HS_BG_Timewarp_Sync::run()['skipped'] ) {
	$fail( 'Disabled import does nothing' );
}
delete_option( HS_BG_Timewarp_Page::DISABLE_OPTION );
echo "bg-timewarp verify: PASS\n";
