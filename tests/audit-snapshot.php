<?php
/** Regression test: prefetch only the requested class, preserving row order. */
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../wordpress/mu-plugins/hs-card-library/snapshot.php';
function get_option( $key, $default ) {
	$values = array(
		HS_Card_Library_Snapshot::CARDS_OPTION => array(
			'chunks' => array( array( 'a', 'std:MAGE' ), array( 'b', 'wild:MAGE' ), array( 'c', 'std:ROGUE' ) ),
		),
		'a' => array( 9 => array( 'dbf' => 9 ) ),
		'b' => array( 1 => array( 'dbf' => 1 ) ),
	);
	if ( 'c' === $key ) {
		throw new RuntimeException( 'Unrelated chunk loaded' );
	}
	return $values[ $key ] ?? $default;
}
function wp_prime_option_caches( $keys ) {
	$GLOBALS['batches'][] = $keys;
}
$rows = HS_Card_Library_Snapshot::class_cards( 'MAGE', false );
if ( array( 1, 9 ) !== array_keys( $rows ) || array( array( 'a', 'b' ) ) !== ( $GLOBALS['batches'] ?? array() ) ) {
	throw new RuntimeException( 'Expected one batch for two matching chunks' );
}
echo "Snapshot batch OK\n";
