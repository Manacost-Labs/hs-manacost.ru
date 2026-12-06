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

HS_Arena_Class_Tiers_Sync::schedule();
$event = wp_get_scheduled_event( HS_Arena_Class_Tiers_Sync::HOOK );
if ( false === $event || 'hourly' !== $event->schedule ) {
	$fail( 'The hourly job is scheduled' );
}
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", HS_Arena_Class_Tiers_Sync::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( ! in_array( $autoload, array( 'no', 'off' ), true ) ) {
	$fail( HS_Arena_Class_Tiers_Sync::OPTION . ' must not be autoloaded' );
}
$stored = HS_Arena_Class_Tiers_Sync::stored();
if ( 11 !== count( $stored['classes'] ) || 3 !== count( $stored['history'] ) ) {
	$fail( 'Eleven classes and three days stay stored after the browser run' );
}
update_option( HS_Arena_Class_Tiers_Page::DISABLE_OPTION, 1 );
if ( 'disabled' !== HS_Arena_Class_Tiers_Sync::run()['skipped'] ) {
	$fail( 'Disabled job does nothing' );
}
if ( false !== wp_next_scheduled( HS_Arena_Class_Tiers_Sync::HOOK ) ) {
	$fail( 'A switched-off job removes itself on its next run' );
}
HS_Arena_Class_Tiers_Sync::schedule();
if ( false !== wp_next_scheduled( HS_Arena_Class_Tiers_Sync::HOOK ) ) {
	$fail( 'A switched-off job is not booked again' );
}
delete_option( HS_Arena_Class_Tiers_Page::DISABLE_OPTION );
echo "arena-class-tiers verify: PASS\n";
