<?php
/**
 * Integration fixture: every slice of the heroes tier list from one real HSReplay response
 * in the Koloda API contract, except «all players, current patch», which stays missing.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress; no provider request is made.
 *
 * @package HSManacost
 */

$payload = json_decode( (string) file_get_contents( '/var/www/html/.integration/bg-heroes/hero-stats.json' ), true );
$parsed  = HS_BG_Heroes_Data::parse( $payload );
if ( null === $parsed ) {
	fwrite( STDERR, "Fixture payload is not a valid slice\n" );
	exit( 1 );
}
$slices = array();
foreach ( HS_BG_Heroes_Data::slices() as $slice ) {
	$key = HS_BG_Heroes_Data::key( $slice['mmr'], $slice['period'] );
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
HS_BG_Heroes_Data::save(
	array(
		'version' => 1,
		'updated' => time(),
		'heroes'  => $parsed['heroes'],
		'minions' => $parsed['minions'],
		'slices'  => $slices,
	)
);
delete_option( HS_BG_Heroes_Page::DISABLE_OPTION );

$best   = HS_BG_Heroes_Data::sort( array_map( static fn( array $row ): array => $parsed['heroes'][ $row['dbf'] ] + $row, $parsed['rows'] ) );
$builds = array();
foreach ( $parsed['rows'] as $row ) {
	foreach ( is_array( $row['build'] ) ? $row['build']['tribes'] : array() as $tribe ) {
		$builds[ $tribe ] = ( $builds[ $tribe ] ?? 0 ) + 1;
	}
}
$armored = array_filter( $parsed['rows'], static fn( array $row ): bool => is_int( $row['armor'] ) && $row['armor'] >= 15 );
echo wp_json_encode(
	array(
		'heroes'  => count( $parsed['heroes'] ),
		'best'    => $best[0]['name'],
		'bestId'  => $best[0]['id'],
		'builds'  => $builds,
		'armored' => count( $armored ),
		'url'     => HS_BG_Heroes_Page::url(),
	),
	JSON_UNESCAPED_UNICODE
);
