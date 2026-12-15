<?php
/** Run with wp eval-file and the expected canonical host as its only argument. */

if ( 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$host = wp_parse_url( home_url(), PHP_URL_HOST );
if ( ! in_array( $host, array( 'hs-manacost.ru', 'test.hs-manacost.ru' ), true ) || array( $host ) !== $args || is_user_logged_in() ) {
	WP_CLI::error( 'Expected a matching site and anonymous context.' );
}

$manager = $GLOBALS['hs_decks_manager'] ?? null;
if ( ! $manager instanceof HS_Decks_Manager || ! is_callable( array( $manager, 'warm_public_feed' ) ) || ! class_exists( 'HS_Manacost_SEO_Decks_Routes' ) ) {
	WP_CLI::error( 'Deck warming is unavailable on this release.' );
}

$classes = array_merge( array( '' ), array_keys( HS_Manacost_SEO_Decks_Routes::CLASSES ) );
foreach ( $classes as $slug ) {
	if ( ! $manager->warm_public_feed( $slug ) ) {
		WP_CLI::error( 'Deck feed could not be verified in the server cache.' );
	}
}
WP_CLI::success( sprintf( 'Verified %d public deck feeds.', count( $classes ) ) );
