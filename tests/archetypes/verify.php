<?php
/**
 * Integration checks inside WordPress: hourly job, small non-autoloaded storage, routing priority,
 * real 404s for unknown archetypes and the disable switch.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

HS_Archetypes_Sync::schedule();
$event = wp_get_scheduled_event( HS_Archetypes_Sync::HOOK );
if ( false === $event || 'hourly' !== $event->schedule ) {
	$fail( 'The import job is scheduled hourly' );
}
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'hs_archetypes_' ) . '%' ), ARRAY_A );
$names = array_column( $rows, 'option_name' );
foreach ( array( HS_Archetypes_Data::OPTION, HS_Archetypes_Data::STATE_OPTION, HS_Archetypes_Data::CARDS_OPTION, HS_Archetypes_Links::OPTION, HS_Archetypes_Data::slice_option( 'standard', 'all', 'patch' ), HS_Archetypes_Data::extra_option( 'standard', 'c-thun-druid' ) ) as $option ) {
	if ( ! in_array( $option, $names, true ) ) {
		$fail( 'Stored after the import: ' . $option );
	}
}
if ( count( preg_grep( '/^' . preg_quote( HS_Archetypes_Data::DETAIL_PREFIX, '/' ) . '[sw]_/', $names ) ) < 10 ) {
	$fail( 'Every archetype keeps its own detail option' );
}
// What a list or an unknown slug loads: the index and one slice stay small, decks live elsewhere.
$bytes = array_column( $rows, 'bytes', 'option_name' );
$total = array_sum( $bytes );
$slice = (int) $bytes[ HS_Archetypes_Data::slice_option( 'standard', 'all', 'patch' ) ];
if ( (int) $bytes[ HS_Archetypes_Data::OPTION ] * 20 > $total || ( (int) $bytes[ HS_Archetypes_Data::OPTION ] + $slice ) * 10 > $total ) {
	$fail( 'The index (' . $bytes[ HS_Archetypes_Data::OPTION ] . ' B) and a slice (' . $slice . ' B) are small against all stored data (' . $total . ' B)' );
}
if ( in_array( 'hs_archetypes_snapshot', $names, true ) || str_contains( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", HS_Archetypes_Data::OPTION ) ), '"decks"' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration assertion.
	$fail( 'Decks stay out of the index' );
}
foreach ( $rows as $row ) {
	if ( ! in_array( $row['autoload'], array( 'no', 'off' ), true ) ) {
		$fail( 'Not autoloaded: ' . $row['option_name'] . ' = ' . $row['autoload'] );
	}
}
// Production maps /archetypes/wild/ and some detail slugs to old attachments: the section must win.
if ( 20 !== has_filter( 'pre_handle_404', array( 'HS_Archetypes_Page', 'pre_handle_404' ) ) ) {
	$fail( 'pre_handle_404 runs at 20, after tagDiv' );
}
$route = static function ( string $path ): array {
	$_SERVER['REQUEST_URI'] = $path;
	return HS_Archetypes_Page::request( array() );
};
if ( 'list' !== ( $route( '/archetypes/wild/' )['hs_archetypes'] ?? '' ) || 'detail' !== ( $route( '/archetypes/c-thun-druid/' )['hs_archetypes'] ?? '' ) ) {
	$fail( 'Lists and details are routed' );
}
foreach ( array( '/archetypes/no-such-deck/', '/archetypes/wild/wild/', '/archetypes/wild/c-thun-druid/x/' ) as $path ) {
	if ( '404' !== ( $route( $path )['error'] ?? '' ) ) {
		$fail( 'A real 404 for ' . $path );
	}
}
if ( array() !== $route( '/deck-archetype/druid-ktuna/' ) ) {
	$fail( 'Other paths are left alone' );
}
// Even a cached feed ID list must not expose a newly hidden deck or count it.
$deck = get_page_by_path( 'druid-ktuna-integration', OBJECT, 'hs_deck' );
$ids  = static fn() => array( $deck->ID );
add_filter( 'hs_decks_archetype_ids', $ids, 99 );
update_post_meta( $deck->ID, '_hide_from_feed', '1' );
$hidden = HS_Archetypes_Render::detail( 'standard', 'c-thun-druid' );
update_post_meta( $deck->ID, '_hide_from_feed', '0' );
remove_filter( 'hs_decks_archetype_ids', $ids, 99 );
if ( str_contains( $hidden, 'id="hs-arch-site"' ) ) {
	$fail( 'Hidden decks excluded before pagination' );
}
update_option( HS_Archetypes_Page::DISABLE_OPTION, 1 );
if ( '404' !== ( $route( '/archetypes/' )['error'] ?? '' ) ) {
	$fail( 'The disabled section answers 404' );
}
if ( 'disabled' !== HS_Archetypes_Sync::run()['skipped'] ) {
	$fail( 'Disabled import does nothing' );
}
HS_Archetypes_Sync::schedule();
if ( false !== wp_next_scheduled( HS_Archetypes_Sync::HOOK ) ) {
	$fail( 'A disabled import removes its job and is not booked again' );
}
delete_option( HS_Archetypes_Page::DISABLE_OPTION );
echo "archetypes verify: PASS\n";
