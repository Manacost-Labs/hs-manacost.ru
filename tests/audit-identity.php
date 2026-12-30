<?php
/** Standalone regression test for the catalogue and its imported snapshots. */
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
function get_option( $key, $default = null ) {
	return array( 'formats' => array( 'standard' => array( 'items' => $GLOBALS['mages'] ) ) );
}
function apply_filters( $key, $default ) {
	return 'Манашторм Маг';
}
function wp_strip_all_tags( $text ) {
	return strip_tags( $text );
}
foreach ( array( 'values', 'parse', 'data', 'links' ) as $module ) {
	require __DIR__ . '/../wordpress/mu-plugins/hs-archetypes/' . $module . '.php';
}
$mages = array(
	'summoner-mage' => array( 'en' => 'Summoner Mage', 'name' => 'Манашторм Маг', 'games' => 2524 ),
	'manastorm-mage' => array( 'en' => 'Manastorm Mage', 'name' => 'Манашторм Маг', 'games' => 2442 ),
);
$expected = $mages;
$expected['summoner-mage']['name'] = 'Маг-призыватель';
$public = $mages;
$public['summoner-mage']['alias'] = 'Маг-призыватель';
if ( $expected !== HS_Archetypes_Links::translate( $mages ) || $public !== HS_Archetypes_Data::items( 'standard' ) ) {
	throw new RuntimeException( 'Changed mage identities, search aliases or measurements' );
}
echo "Mage identity OK\n";
