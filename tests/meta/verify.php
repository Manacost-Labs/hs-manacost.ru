<?php
// Runs only in the disposable integration WordPress after the shared importer.
$autoload = wp_load_alloptions();
foreach ( array( 'standard', 'wild' ) as $format ) {
	$view = HS_Meta_Data::view( $format, HS_Meta_Data::DEFAULTS );
	$option = HS_Archetypes_Data::slice_option( $format, 'diamond', 'patch' );
	if ( count( $view['rows'] ) < 5 || isset( $autoload[ $option ] ) || isset( $autoload[ HS_Archetypes_Data::OPTION ] ) ) {
		throw new RuntimeException( 'Missing or autoloaded snapshot for ' . $format );
	}
}
// The import also stores the slices of the clean pages.
$slices = get_option( HS_Meta_Source::OPTION );
if ( array( 'standard', 'wild' ) !== array_keys( $slices ) || count( $slices['wild']['rows'] ) < 5 || isset( $autoload[ HS_Meta_Source::OPTION ] ) ) {
	throw new RuntimeException( 'Missing or autoloaded meta slices' );
}
// Archetypes outside the catalogue have pages of their own.
$rare = get_option( HS_Meta_Source::RARE_OPTION );
if ( ! isset( $rare['standard']['rows']['xl-deckless-warlock'], $rare['wild'] ) || isset( $autoload[ HS_Meta_Source::RARE_OPTION ] ) || array_intersect_key( $rare['standard']['rows'], HS_Archetypes_Data::items( 'standard' ) ) ) {
	throw new RuntimeException( 'Missing, autoloaded or repeated rare archetypes' );
}
if ( ! wp_next_scheduled( 'hs_archetypes_sync' ) ) {
	throw new RuntimeException( 'Missing hourly importer' );
}
// Record the WP Rocket boundary while exercising the real taxonomy and WordPress update hooks.
function rocket_clean_files( $urls ) {
	$GLOBALS['meta_purges'][] = $urls;
}
$term = wp_insert_term( 'Meta rename fixture', 'deck_archetype' );
if ( is_wp_error( $term ) ) {
	throw new RuntimeException( $term->get_error_message() );
}
try {
	$GLOBALS['meta_purges'] = array();
	$renamed = wp_update_term( $term['term_id'], 'deck_archetype', array( 'name' => 'Проверка переименования' ) );
	if ( is_wp_error( $renamed ) || ! in_array( array_map( 'home_url', array( '/meta/', '/meta/wild/' ) ), $GLOBALS['meta_purges'], true ) ) {
		throw new RuntimeException( 'Archetype rename did not purge the meta lists' );
	}
} finally {
	wp_delete_term( $term['term_id'], 'deck_archetype' );
}
update_option( 'hs_meta_disabled', 1, false );
try {
	$_SERVER['REQUEST_URI'] = '/meta/';
	$tree = require WPMU_PLUGIN_DIR . '/hs-manacost-site-header/tree.php';
	if ( array( 'error' => '404' ) !== HS_Meta_Page::request( array() ) || str_contains( wp_json_encode( $tree, JSON_UNESCAPED_SLASHES ), '"/meta/"' ) ) {
		throw new RuntimeException( 'Disabled meta route or menu still visible' );
	}
} finally {
	delete_option( 'hs_meta_disabled' );
}
echo "Shared snapshot, rename purge and switch PASS\n";
