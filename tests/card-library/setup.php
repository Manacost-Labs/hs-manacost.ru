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

delete_option( HS_Card_Library_Page::DISABLE_OPTION );
foreach ( array( HS_Card_Library_Sync::BUILD_OPTION, HS_Card_Library_Data::CARDS_OPTION, HS_Card_Library_Data::STATS_OPTION, HS_Card_Library_Data::BG_OPTION ) as $option ) {
	delete_option( $option );
}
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
	delete_transient( 'hs_card_library_sync_lock' );
	$result = HS_Card_Library_Sync::run();
	HS_Card_Library_Data::forget();
	if ( $result['completed'] ) {
		break;
	}
}
if ( ! $result['completed'] || count( HS_Card_Library_Data::cards() ) < 1000 ) {
	$fail( 'The import did not finish: ' . wp_json_encode( $result ) );
}

$standard = HS_Card_Library_Data::card( 122871 );
$wild     = null;
foreach ( HS_Card_Library_Data::cards() as $card ) {
	if ( ! $card['std'] && null !== HS_Card_Library_Data::stats( 'wild' ) && isset( HS_Card_Library_Data::stats( 'wild' )['rows'][ $card['dbf'] ] ) && $card['dbf'] < 900000 ) {
		$wild = $card;
		break;
	}
}
$minion = null;
foreach ( HS_Card_Library_Data::bg_cards( 'minion' ) as $card ) {
	if ( $card['pool'] && isset( HS_Card_Library_Data::bg_stats( 'minion' )['rows'][ $card['dbf'] ] ) ) {
		$minion = $card;
		break;
	}
}
if ( null === $standard || null === $wild || null === $minion ) {
	$fail( 'Sample cards are missing' );
}
echo wp_json_encode(
	array(
		'cards'    => count( HS_Card_Library_Data::cards() ),
		'standard' => count( array_filter( HS_Card_Library_Data::cards(), static fn( array $card ): bool => $card['std'] ) ),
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
		'minions'  => count( array_filter( HS_Card_Library_Data::bg_cards( 'minion' ), static fn( array $card ): bool => $card['pool'] ) ),
	),
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
