<?php
/**
 * Integration setup: import the whole sample catalog through the real job and shared client, and recreate the
 * production trap where url_to_postid() resolves /library/wild/ and friends to old attachments.
 *
 * Runs through `wp eval-file`; prints the addresses the browser test opens.
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'hs\\_card\\_library\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- integration reset of every library option.
wp_cache_flush();
delete_transient( 'hs_koloda_rate_limit' );

// Old media: a "library" page with attachments named like the mode segments.
$parent = get_page_by_path( 'library' );
$parent = $parent ? $parent->ID : wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Library',
		'post_name'   => 'library',
	)
);
foreach ( array( 'standard', 'wild', 'battlegrounds' ) as $slug ) {
	if ( ! get_page_by_path( 'library/' . $slug, OBJECT, 'attachment' ) ) {
		wp_insert_attachment(
			array(
				'post_title'     => $slug,
				'post_name'      => $slug,
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/png',
			),
			false,
			$parent
		);
	}
}
flush_rewrite_rules( false );
if ( 0 === url_to_postid( home_url( '/library/wild/' ) ) ) {
	$fail( 'The attachment trap is not reproduced' );
}

$result = array();
for ( $step = 0; $step < 12; $step++ ) {
	$result = HS_Card_Library_Sync::run();
	HS_Card_Library_Snapshot::forget();
	if ( $result['completed'] ) {
		break;
	}
}
if ( ! $result['completed'] || array() !== $result['errors'] || $result['memory'] < 1 || count( HS_Card_Library_Snapshot::cards() ) < 1000 ) {
	$fail( 'The import did not finish: ' . wp_json_encode( $result ) );
}

$standard = HS_Card_Library_Snapshot::card( 122871 );
$wild     = null;
foreach ( HS_Card_Library_Snapshot::cards() as $card ) {
	if ( ! $card['std'] && null !== HS_Card_Library_Snapshot::stat( 'wild', 'legend', (int) $card['dbf'] ) && $card['dbf'] < 900000 ) {
		$wild = $card;
		break;
	}
}
$minion = null;
foreach ( HS_Card_Library_Snapshot::bg_cards( 'minion' ) as $card ) {
	if ( $card['pool'] && isset( HS_Card_Library_Snapshot::bg_stats( 'minion' )['rows'][ $card['dbf'] ] ) ) {
		$minion = $card;
		break;
	}
}
if ( null === $standard || null === $wild || null === $minion ) {
	$fail( 'Sample cards are missing' );
}
// One encoded card exercises the real embedded feed, independently of the remote catalogue.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$activation = activate_plugin( 'wp-manacost-decks_old/unified-hs-plugins.php' );
if ( is_wp_error( $activation ) ) {
	$fail( $activation->get_error_message() );
}
HS_Archetypes_Data::save_cards(
	array(
		122871 => array( $standard['id'], 'Ebyssian', 8, 'LEGENDARY' ),
		17     => array( 'EX1_001', 'Хранительница тайн', 1, 'RARE' ),
	)
);
$build = array(
	'code'   => 'AAECAR8B978HAAABARH3vwcAAA==',
	'class'  => 'hunter',
	'name'   => 'Охотник',
	'format' => 'standard',
	'games'  => 200,
	'wr'     => 53.1,
);
set_transient( 'hs_arch_card_builds_' . ( 122871 % 32 ), array( 122871 => array( $build ) ), HOUR_IN_SECONDS );
echo wp_json_encode(
	array(
		'cards'    => count( HS_Card_Library_Snapshot::cards() ),
		'standard' => HS_Card_Library_Snapshot::card_count( 'standard' ),
		'card'     => array(
			'path' => HS_Card_Library_Page::card_path( $standard ),
			'name' => $standard['name'],
			'id'   => $standard['id'],
		),
		'wild'     => array(
			'path' => HS_Card_Library_Page::card_path( $wild ),
			'name' => $wild['name'],
		),
		'minion'   => array(
			'path' => HS_Card_Library_Page::bg_card_path( $minion ),
			'name' => $minion['name'],
		),
		'minions'  => count( array_filter( HS_Card_Library_Snapshot::bg_cards( 'minion' ), static fn( array $card ): bool => $card['pool'] ) ),
	),
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
