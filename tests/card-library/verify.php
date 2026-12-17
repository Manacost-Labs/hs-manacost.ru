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

$warp = HS_Card_Library_Filters::selection( array( 'view' => 'kind', 'kind' => 'timewarped-minions' ), array( 'chronum' => '2' ) );
$base_card = array( 'pool' => true, 'dbf' => 1, 'name' => 'Test' );
$matches = HS_Card_Library_Filters::battlegrounds( array( $base_card, $base_card + array( 'chronum_cost' => 2 ), $base_card + array( 'chronum_cost' => 3 ) ), $warp, null );
if ( 1 !== count( $matches ) || 2 !== $matches[0]['chronum_cost'] || 'name' !== HS_Card_Library_Filters::default_bg_sort( 'trinket' ) ) {
	$fail( 'Chronum filters exclude unknown prices and trinkets default to name' );
}

HS_Card_Library_Sync::schedule();
$event = wp_get_scheduled_event( HS_Card_Library_Sync::HOOK );
if ( false === $event || 'hourly' !== $event->schedule ) {
	$fail( 'The import job is scheduled hourly' );
}
global $wpdb, $wp_filter, $wp_query;
// Every library option is non-autoloaded and far below the database packet limit; the catalog is chunked.
$stored = $wpdb->get_results( "SELECT option_name, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name LIKE 'hs\\_card\\_library\\_%'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
$sizes  = array();
foreach ( $stored as $row ) {
	if ( HS_Card_Library_Page::DISABLE_OPTION !== $row['option_name'] && ! in_array( $row['autoload'], array( 'no', 'off' ), true ) ) {
		$fail( $row['option_name'] . ' must not be autoloaded: ' . $row['autoload'] );
	}
	if ( (int) $row['bytes'] > HS_Card_Library_Store::MAX_BYTES ) {
		$fail( $row['option_name'] . ' is larger than the packet budget: ' . $row['bytes'] );
	}
	$sizes[ $row['option_name'] ] = (int) $row['bytes'];
}
$manifest = HS_Card_Library_Snapshot::manifest( HS_Card_Library_Snapshot::CARDS_OPTION );
if ( count( $manifest['chunks'] ) < 6 || ! isset( $sizes[ $manifest['index'] ], $sizes[ $manifest['ids'] ], $sizes[ HS_Card_Library_Sync::BUILD_OPTION ] ) ) {
	$fail( 'The catalog is stored in chunks with its indexes' );
}

/**
 * Library options and bytes a request reads, and its peak memory above the start.
 *
 * @param string $uri Request path.
 * @return array{options: list<string>, bytes: int, memory: int, status: string}
 */
$measure = static function ( string $uri ) use ( $sizes ): array {
	global $wp_query;
	wp_cache_flush();
	HS_Card_Library_Snapshot::forget();
	HS_Card_Library_Page::forget();
	$read   = array();
	$record = static function ( $pre, $option ) use ( &$read ) {
		if ( str_starts_with( (string) $option, 'hs_card_library_' ) ) {
			$read[] = (string) $option;
		}
		return $pre;
	};
	add_filter( 'pre_option', $record, 10, 2 );
	$_SERVER['REQUEST_URI'] = $uri;
	$_GET                   = array();
	gc_collect_cycles();
	memory_reset_peak_usage();
	$start          = memory_get_usage();
	$wp_query                = new WP_Query();
	$GLOBALS['wp_the_query'] = $wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the measured request is the main query.
	$wp_query->query_vars    = (array) HS_Card_Library_Page::request( array() );
	HS_Card_Library_Page::parse_query( $wp_query );
	$status = 'unclaimed';
	if ( $wp_query->get( 'hs_card_library' ) ) {
		HS_Card_Library_Page::prepare();
		$status = '' === (string) HS_Card_Library_Page::body() ? 'empty' : 'page';
		HS_Card_Library_Meta::current();
	}
	$memory = memory_get_peak_usage() - $start;
	remove_filter( 'pre_option', $record, 10 );
	$read = array_values( array_unique( $read ) );
	return array(
		'options' => $read,
		'bytes'   => array_sum( array_map( static fn( string $name ): int => $sizes[ $name ] ?? 0, $read ) ),
		'memory'  => $memory,
		'status'  => $status,
	);
};
$catalog = 0;
foreach ( $manifest['chunks'] as $chunk ) {
	$catalog += $sizes[ $chunk[0] ] ?? 0;
}
$pages    = array(
	'standard' => $measure( '/library/' ),
	'wild'     => $measure( '/library/wild/' ),
	'card'     => $measure( HS_Card_Library_Page::card_path( (array) HS_Card_Library_Snapshot::card( 122871 ) ) ),
	'junk'     => $measure( '/library/junk-999999/' ),
	'junk-id'  => $measure( '/library/JUNK_404/' ),
);
$chunk_part = array_column( $manifest['chunks'], 1, 0 );
foreach ( $pages['standard']['options'] as $name ) {
	if ( isset( $chunk_part[ $name ] ) && ! str_starts_with( $chunk_part[ $name ], 'std:' ) ) {
		$fail( 'The Standard list reads a Wild chunk: ' . $name );
	}
}
if ( 'page' !== $pages['card']['status'] || $pages['card']['bytes'] > $catalog * 0.5 || $pages['card']['memory'] > 32 * MB_IN_BYTES ) {
	$fail( 'A card page reads its index and its class chunks only: ' . wp_json_encode( $pages['card'] ) );
}
foreach ( array( 'junk', 'junk-id' ) as $junk ) {
	if ( 'unclaimed' !== $pages[ $junk ]['status'] || array() !== array_filter( $pages[ $junk ]['options'], static fn( string $name ): bool => isset( $chunk_part[ $name ] ) ) || $pages[ $junk ]['memory'] > 8 * MB_IN_BYTES ) {
		$fail( 'A junk address reads no chunk: ' . wp_json_encode( $pages[ $junk ] ) );
	}
}
if ( $pages['standard']['bytes'] >= $pages['wild']['bytes'] || $pages['wild']['memory'] > 96 * MB_IN_BYTES ) {
	$fail( 'Lists read their format only and stay within memory: ' . wp_json_encode( array( $pages['standard'], $pages['wild'] ) ) );
}
$report = array( 'catalog_bytes' => $catalog );
foreach ( $pages as $key => $page ) {
	$report[ $key ] = array(
		'options' => count( $page['options'] ),
		'bytes'   => $page['bytes'],
		'memory'  => $page['memory'],
	);
}
echo 'card-library measure: ' . wp_json_encode( $report ) . "\n";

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
