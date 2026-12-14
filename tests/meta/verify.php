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
if ( ! wp_next_scheduled( 'hs_archetypes_sync' ) ) {
	throw new RuntimeException( 'Missing hourly importer' );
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
echo "Shared snapshot and switch PASS\n";
