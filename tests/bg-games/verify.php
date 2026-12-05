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
if ( ! has_filter( 'rocket_use_native_lazyload_images', array( HS_BG_Games_Page::class, 'native_lazyload' ) ) ) {
	$fail( 'Native lazy-loading filter must be registered for WP Rocket' );
}
if ( ! has_filter( 'robots_txt', array( HS_BG_Games_Sitemap::class, 'robots' ) ) ) {
	$fail( 'Sitemap robots_txt filter must be registered' );
}
$robots = (string) apply_filters( 'robots_txt', "User-agent: *\nDisallow: /wp-admin/\n", true );
if ( false === strpos( $robots, 'Sitemap: ' . HS_BG_Games_Sitemap::url() ) ) {
	$fail( 'Public robots_txt must advertise /sitemap-bg-games.xml' );
}
$fake_queue = new class() {
	/** @var list<string> */
	public array $urls = array();
	public function add( string $url ): void {
		$this->urls[] = $url;
	}
};
$fake_notifier = new class( $fake_queue ) {
	public function __construct( private object $queue ) {}
	public function enabled(): bool {
		return true;
	}
	public function queue(): object {
		return $this->queue;
	}
};
if ( HS_BG_Games_Sitemap::notify( HS_BG_Games_Sync::feed()['games'], $fake_notifier ) < 1 ) {
	$fail( 'IndexNow notify must queue landing URLs on public WordPress' );
}
$indexnow_autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", HS_BG_Games_Sitemap::INDEXNOW_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
if ( ! in_array( $indexnow_autoload, array( 'no', 'off' ), true ) ) {
	$fail( HS_BG_Games_Sitemap::INDEXNOW_OPTION . ' must not be autoloaded' );
}
delete_option( HS_BG_Games_Sitemap::INDEXNOW_OPTION );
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
