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

HS_Arena_Legendaries_Sync::schedule();
$event = wp_get_scheduled_event( HS_Arena_Legendaries_Sync::HOOK );
if ( false === $event || 'hourly' !== $event->schedule ) {
	$fail( 'The hourly job is scheduled' );
}
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", HS_Arena_Legendaries_Sync::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( ! in_array( $autoload, array( 'no', 'off' ), true ) ) {
	$fail( HS_Arena_Legendaries_Sync::OPTION . ' must not be autoloaded' );
}
if ( 7 !== count( HS_Arena_Legendaries_Sync::stored()['groups'] ) ) {
	$fail( 'Seven groups stay stored after the browser run' );
}
update_option( HS_Arena_Legendaries_Page::DISABLE_OPTION, 1 );
HS_Arena_Legendaries_Sync::schedule();
if ( false !== wp_next_scheduled( HS_Arena_Legendaries_Sync::HOOK ) ) {
	$fail( 'Disabling the page unschedules the job' );
}
if ( 'disabled' !== HS_Arena_Legendaries_Sync::run()['skipped'] ) {
	$fail( 'Disabled job does nothing' );
}
delete_option( HS_Arena_Legendaries_Page::DISABLE_OPTION );
echo "arena-legendaries verify: PASS\n";
