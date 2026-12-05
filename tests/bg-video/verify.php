<?php
/**
 * Integration checks inside WordPress: cron booking, option autoload, cover files and the disable switch.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

HS_BG_Video_Sync::schedule();
if ( false === wp_next_scheduled( HS_BG_Video_Sync::HOOK ) ) {
	$fail( 'The import job is scheduled' );
}
$schedules = wp_get_schedules();
if ( 1800 !== (int) ( $schedules[ HS_BG_Video_Sync::SCHEDULE ]['interval'] ?? 0 ) ) {
	$fail( 'Half-hour schedule is registered' );
}
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", HS_BG_Video_Sync::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( ! in_array( $autoload, array( 'no', 'off' ), true ) ) {
	$fail( HS_BG_Video_Sync::OPTION . ' must not be autoloaded' );
}
$uploads = wp_upload_dir( null, false );
foreach ( HS_BG_Video_Sync::feed()['videos'] as $video ) {
	foreach ( $video['thumb']['widths'] as $width ) {
		$file = $uploads['basedir'] . '/' . HS_BG_Video_Thumbs::DIR . '/' . $video['thumb']['name'] . '-' . $width . '.' . $video['thumb']['ext'];
		$size = is_file( $file ) ? getimagesize( $file ) : false;
		if ( false === $size || (int) $size[0] !== (int) $width || (int) $size[1] !== (int) round( $width * 9 / 16 ) ) {
			$fail( 'Cover file ' . basename( $file ) . ' is a 16:9 image of its width' );
		}
	}
}
update_option( HS_BG_Video_Page::DISABLE_OPTION, 1 );
HS_BG_Video_Sync::schedule();
if ( false !== wp_next_scheduled( HS_BG_Video_Sync::HOOK ) ) {
	$fail( 'Disabling the page unschedules the import' );
}
$stats = HS_BG_Video_Sync::run();
if ( 'disabled' !== $stats['skipped'] ) {
	$fail( 'Disabled import does nothing' );
}
delete_option( HS_BG_Video_Page::DISABLE_OPTION );
echo "bg-video verify: PASS\n";
