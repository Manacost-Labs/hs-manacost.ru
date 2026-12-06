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
// The import writes the chronum prices next to the snapshot for article tooltips ([hs_bg]).
$hs_costs = get_option( HS_BG_Timewarp_Tooltip::OPTION );
$hs_cards = HS_BG_Timewarp_Data::snapshot()['cards'];
if ( ! is_array( $hs_costs ) || array() === $hs_costs || count( $hs_costs ) !== count( array_filter( $hs_cards, static fn( $card ) => is_int( $card['cost'] ?? null ) ) ) ) {
	$fail( 'The import stores the chronum price of every timewarp card' );
}
$hs_autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", HS_BG_Timewarp_Tooltip::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( ! in_array( $hs_autoload, array( 'no', 'off' ), true ) ) {
	$fail( 'The chronum prices must not be autoloaded' );
}
$hs_id     = (string) array_key_first( $hs_costs );
$hs_marker = HS_BG_Timewarp_Tooltip::marker( null, $hs_id, array(), '' );
if ( ! is_array( $hs_marker ) || 'chronum' !== $hs_marker['kind'] || ! str_contains( $hs_marker['src'], '/assets/chronum-' . $hs_costs[ $hs_id ] . '.webp' ) ) {
	$fail( 'A timewarp card gets its chronum price as the tooltip marker' );
}
if ( HS_BG_Timewarp_Tooltip::marker( null, $hs_id, array(), 'hero' ) !== null || HS_BG_Timewarp_Tooltip::marker( null, 'BG19_010', array(), '' ) !== null ) {
	$fail( 'Another kind or another card keeps its own marker' );
}
if ( HS_BG_Timewarp_Tooltip::cost( $hs_id . '_G' ) !== $hs_costs[ $hs_id ] ) {
	$fail( 'A golden copy costs the same chronum' );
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
