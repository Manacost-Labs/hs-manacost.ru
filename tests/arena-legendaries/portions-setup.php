<?php
/**
 * Integration fixture for the portions of the list: 53 stored groups made from the seven of the dataset.
 *
 * Names are short or as long as the longest live ones, picks fall evenly, so the order is known.
 * Only the last group has the card «Последняя находка»: it is far from the first portion.
 *
 * @package HSManacost
 */

$stored = get_option( HS_Arena_Legendaries_Sync::OPTION );
$source = $stored['groups'];
$groups = array();
for ( $number = 1; $number <= 53; $number++ ) {
	$group         = $source[ $number % count( $source ) ];
	$group['id']   = 'MANY_' . $number;
	$group['name'] = ( 0 === $number % 3 ? 'Хранительница жизни Эонар ' : 'Группа ' ) . $number;
	foreach ( array_keys( $group['stats'] ) as $bucket ) {
		$group['stats'][ $bucket ][0] = 40 + $number / 4;
		$group['stats'][ $bucket ][1] = 99 - $number;
	}
	if ( 53 === $number ) {
		$group['cards'][0]['name'] = 'Последняя находка';
	}
	$groups[] = $group;
}
$stored['groups'] = $groups;
update_option( HS_Arena_Legendaries_Sync::OPTION, $stored, false );
$read = HS_Arena_Legendaries_Sync::stored()['groups'];
echo wp_json_encode(
	array(
		'names'   => array_column( $read, 'name' ),
		'paladin' => array_column( array_values( array_filter( $read, static fn( array $group ): bool => isset( $group['stats']['paladin'] ) ) ), 'name' ),
	),
	JSON_UNESCAPED_UNICODE
);
