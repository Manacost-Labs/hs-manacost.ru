<?php
/**
 * Integration fixture: every slice of the timewarp tier list from one real HSReplay response
 * in the Koloda API contract, except «all players, current patch», which stays missing.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress; no provider request is made.
 *
 * @package HSManacost
 */

$payload = json_decode( (string) file_get_contents( '/var/www/html/.integration/bg-timewarp/timewarped.json' ), true );
$parsed  = HS_BG_Timewarp_Data::parse( $payload );
if ( null === $parsed ) {
	fwrite( STDERR, "Fixture payload is not a valid slice\n" );
	exit( 1 );
}
$slices = array();
foreach ( HS_BG_Timewarp_Data::slices() as $slice ) {
	$key = HS_BG_Timewarp_Data::key( $slice['mmr'], $slice['period'] );
	if ( 'all:patch' === $key ) {
		continue;
	}
	$slices[ $key ] = array(
		'fetched' => time() - HOUR_IN_SECONDS,
		'stored'  => time(),
		'level'   => $parsed['level'],
		'stale'   => false,
		'rows'    => $parsed['rows'],
	);
}
HS_BG_Timewarp_Data::save(
	array(
		'version' => 1,
		'updated' => time(),
		'cards'   => $parsed['cards'],
		'slices'  => $slices,
	)
);
delete_option( HS_BG_Timewarp_Page::DISABLE_OPTION );

$minor = array_filter( $parsed['cards'], static fn( array $card ): bool => 'minor' === $card['warp'] );
$best  = HS_BG_Timewarp_Data::sort( array_map( static fn( array $row ): array => $parsed['cards'][ $row['dbf'] ] + $row, $parsed['rows'] ) );
echo wp_json_encode(
	array(
		'cards'  => count( $parsed['cards'] ),
		'minor'  => count( $minor ),
		'major'  => count( $parsed['cards'] ) - count( $minor ),
		'spells' => count( array_filter( $minor, static fn( array $card ): bool => 'spell' === $card['type'] ) ),
		'best'   => $best[0]['name'],
		'url'    => HS_BG_Timewarp_Page::url(),
	)
);
