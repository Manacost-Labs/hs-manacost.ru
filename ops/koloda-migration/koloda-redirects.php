<?php
/**
 * Points kolodahearthstone.com articles at their hs-manacost.ru copies (run on Koloda).
 *
 *   sudo -u koloda wp --path=/var/www/koloda/data/www/kolodahearthstone.ru --skip-themes \
 *     eval-file ops/koloda-migration/koloda-redirects.php \
 *     report=/var/www/koloda/data/.koloda-migration/report-prod.json [dry_run=1] [catch_all=1] [undo=1]
 *
 * Adds one exact 301 IndexPilot rule per imported article: /<koloda-slug>/ -> its
 * hs-manacost.ru permalink from the production import report. catch_all=1 also
 * sends every other public page to the hs-manacost.ru home page while keeping
 * wp-admin, wp-login, REST (the VIP bot routes) and cron on Koloda.
 * Every rule carries the note "koloda-migration"; undo=1 deletes exactly those.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

use IndexPilot\Redirects\Matcher;
use IndexPilot\Redirects\WpStore;

if ( ! class_exists( WpStore::class ) ) {
	WP_CLI::error( 'IndexPilot is not active on this site.' );
}

$koloda_opt = array();
foreach ( $args as $koloda_arg ) {
	[ $koloda_key, $koloda_value ] = array_pad( explode( '=', $koloda_arg, 2 ), 2, '' );
	$koloda_opt[ $koloda_key ]     = $koloda_value;
}
$koloda_dry  = ! empty( $koloda_opt['dry_run'] );
$koloda_note = 'koloda-migration';

global $wpdb;
$koloda_store = new WpStore( $wpdb );
$koloda_table = $koloda_store->table();

if ( ! empty( $koloda_opt['undo'] ) ) {
	$koloda_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$koloda_table} WHERE note = %s", $koloda_note ) ); // phpcs:ignore WordPress.DB
	if ( ! $koloda_dry ) {
		foreach ( $koloda_ids as $koloda_id ) {
			$koloda_store->delete( (int) $koloda_id );
		}
		$koloda_store->rebuild_index();
	}
	WP_CLI::success( ( $koloda_dry ? 'DRY RUN ' : '' ) . 'removed ' . count( $koloda_ids ) . ' rules' );
	return;
}

$koloda_json   = empty( $koloda_opt['report'] ) ? false : file_get_contents( $koloda_opt['report'] );
$koloda_report = false === $koloda_json ? null : json_decode( $koloda_json, true );
if ( ! is_array( $koloda_report ) || ! empty( $koloda_report['dry_run'] ) ) {
	WP_CLI::error( 'report=<json> must be the report of the real production import.' );
}

$koloda_rules = array();
foreach ( $koloda_report['posts'] as $koloda_row ) {
	$koloda_target = (string) ( $koloda_row['url'] ?? '' );
	if ( ! str_starts_with( $koloda_target, 'https://hs-manacost.ru/' ) ) {
		WP_CLI::error( "Report row {$koloda_row['slug']} has no hs-manacost.ru URL: $koloda_target" );
	}
	$koloda_rules[] = array(
		'source' => '/' . $koloda_row['slug'] . '/',
		'regex'  => false,
		'target' => $koloda_target,
	);
}
if ( ! empty( $koloda_opt['catch_all'] ) ) {
	$koloda_rules[] = array(
		'source' => '^/(?!wp-admin|wp-login\.php|wp-json|wp-cron\.php|xmlrpc\.php|\?rest_route=)(.*)$',
		'regex'  => true,
		'target' => 'https://hs-manacost.ru/',
	);
}

$koloda_added = 0;
foreach ( $koloda_rules as $koloda_rule ) {
	$koloda_exists = $koloda_rule['regex']
		? $wpdb->get_row( $wpdb->prepare( "SELECT id, target, enabled FROM {$koloda_table} WHERE regex = 1 AND source = %s", $koloda_rule['source'] ), ARRAY_A ) // phpcs:ignore WordPress.DB
		: $koloda_store->find_by_source( Matcher::key( $koloda_rule['source'] ) );
	if ( $koloda_exists ) {
		if ( ! $koloda_exists['enabled'] || $koloda_exists['target'] !== $koloda_rule['target'] ) {
			WP_CLI::warning( "Rule #{$koloda_exists['id']} for {$koloda_rule['source']} already exists ({$koloda_exists['target']}, enabled={$koloda_exists['enabled']}); left as is." );
		}
		continue;
	}
	++$koloda_added;
	if ( ! $koloda_dry ) {
		$koloda_store->insert( $koloda_rule + array( 'code' => 301, 'note' => $koloda_note ) );
	}
}
if ( ! $koloda_dry && $koloda_added ) {
	$koloda_store->rebuild_index();
}

WP_CLI::success( sprintf( '%s%d of %d rules added', $koloda_dry ? 'DRY RUN ' : '', $koloda_added, count( $koloda_rules ) ) );
