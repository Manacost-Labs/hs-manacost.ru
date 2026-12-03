<?php
/**
 * Reverses a Koloda import using its report.
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/koloda-migration/rollback.php \
 *     report=/var/www/koloda/data/.koloda-migration/report-<site>.json [dry_run=1] [purge_media=1]
 *
 * - Teasers that were replaced get their saved title, content, excerpt and
 *   featured image back (the import revision also stays in history).
 * - Posts the import created are moved to the trash.
 * - IndexPilot redirects the import disabled are enabled again.
 * - Imported decks stay (hidden from the feed, possibly used elsewhere);
 *   purge_media=1 also deletes imported attachments that nothing uses as a thumbnail.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

$koloda_opt = array();
foreach ( $args as $koloda_arg ) {
	[ $koloda_key, $koloda_value ] = array_pad( explode( '=', $koloda_arg, 2 ), 2, '' );
	$koloda_opt[ $koloda_key ]     = $koloda_value;
}
$koloda_json   = empty( $koloda_opt['report'] ) ? false : file_get_contents( $koloda_opt['report'] );
$koloda_report = false === $koloda_json ? null : json_decode( $koloda_json, true );
if ( ! is_array( $koloda_report ) || ! empty( $koloda_report['dry_run'] ) ) {
	WP_CLI::error( 'report=<json> must be the report of a real (not dry) import.' );
}
$koloda_dry = ! empty( $koloda_opt['dry_run'] );
kses_remove_filters();

$koloda_done = array( 'restored' => 0, 'trashed' => 0, 'redirects' => 0, 'media' => 0 );
foreach ( $koloda_report['posts'] as $koloda_row ) {
	$koloda_id = (int) $koloda_row['post_id'];
	if ( 'create' === $koloda_row['action'] ) {
		if ( '1' === get_post_meta( $koloda_id, '_koloda_migration_created', true ) ) {
			++$koloda_done['trashed'];
			if ( ! $koloda_dry ) {
				wp_trash_post( $koloda_id );
			}
		}
		continue;
	}
	$koloda_backup = json_decode( (string) get_post_meta( $koloda_id, '_koloda_migration_backup', true ), true );
	if ( ! is_array( $koloda_backup ) ) {
		WP_CLI::warning( "Post $koloda_id has no backup; skipped." );
		continue;
	}
	++$koloda_done['restored'];
	if ( $koloda_dry ) {
		continue;
	}
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $koloda_id,
				'post_title'   => $koloda_backup['title'],
				'post_content' => $koloda_backup['content'],
				'post_excerpt' => $koloda_backup['excerpt'],
			)
		)
	);
	if ( $koloda_backup['thumbnail'] ) {
		set_post_thumbnail( $koloda_id, (int) $koloda_backup['thumbnail'] );
	} else {
		delete_post_thumbnail( $koloda_id );
	}
	delete_post_meta( $koloda_id, '_koloda_migration_backup' );
	delete_post_meta( $koloda_id, '_koloda_source_id' );
}

global $wpdb;
$koloda_table = $wpdb->prefix . 'indexpilot_redirects';
foreach ( $koloda_report['redirects'] as $koloda_rule ) {
	++$koloda_done['redirects'];
	if ( ! $koloda_dry ) {
		$wpdb->update( $koloda_table, array( 'enabled' => 1 ), array( 'id' => (int) $koloda_rule['id'] ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
if ( ! $koloda_dry && $koloda_done['redirects'] && class_exists( '\IndexPilot\Redirects\WpStore' ) ) {
	( new \IndexPilot\Redirects\WpStore( $wpdb ) )->rebuild_index();
}

if ( ! empty( $koloda_opt['purge_media'] ) ) {
	$koloda_media = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		"SELECT p.ID FROM {$wpdb->posts} p
		 INNER JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = '_koloda_migration_created'
		 LEFT JOIN {$wpdb->postmeta} t ON t.meta_key = '_thumbnail_id' AND t.meta_value = p.ID
		 WHERE p.post_type = 'attachment' AND t.meta_id IS NULL"
	);
	foreach ( $koloda_media as $koloda_att ) {
		++$koloda_done['media'];
		if ( ! $koloda_dry ) {
			wp_delete_attachment( (int) $koloda_att, true );
		}
	}
}

WP_CLI::success( ( $koloda_dry ? 'DRY RUN ' : '' ) . wp_json_encode( $koloda_done ) );
