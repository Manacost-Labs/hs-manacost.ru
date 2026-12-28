<?php
/**
 * Plugin Name: HS Morph
 * Description: Определяет архетип колоды по её коду через локальную службу Morph. Без службы сайт работает как раньше.
 * Version: 1.0.0
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_morph_files = array( 'client.php', 'names.php', 'terms.php', 'decks.php', 'catalogue.php', 'store.php', 'backfill.php', 'cli.php' );
foreach ( $hs_morph_files as $hs_morph_file ) {
	// A release can put this loader in place seconds before its folder.
	if ( ! is_readable( __DIR__ . '/hs-morph/' . $hs_morph_file ) ) {
		return;
	}
}
foreach ( $hs_morph_files as $hs_morph_file ) {
	require_once __DIR__ . '/hs-morph/' . $hs_morph_file;
}
unset( $hs_morph_files, $hs_morph_file );

HS_Morph_Decks::register();
HS_Morph_Catalogue::register();
HS_Morph_Backfill::register();
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	HS_Morph_CLI::register();
}
