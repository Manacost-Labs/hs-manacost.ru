<?php
/**
 * Reverses the Koloda import from the markers it left in the database.
 *
 *   sudo -u koloda wp --path=<site> --skip-themes eval-file ops/koloda-migration/rollback.php \
 *     [dry_run=1] [ids=<hs-manacost post id>,...] [purge_media=1]
 *
 * - Teasers whose body was replaced get their saved title, content, excerpt,
 *   featured image and canonical back (the import revision stays in history).
 * - Posts the import created are moved to the trash.
 * - Comments the import added to those posts are deleted.
 * - IndexPilot rules the import switched off or re-pointed get their previous
 *   state back (option koloda_migration_redirects). Skipped with ids=.
 * - Imported decks stay (hidden from the feed, possibly used elsewhere).
 * - purge_media=1 deletes imported attachments that no remaining post uses as
 *   a featured image or in its content.
 *
 * Does not depend on any import report, so it works after a partial or repeated run.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

$koloda_opt = array();
foreach ( $args as $koloda_arg ) {
	[ $koloda_key, $koloda_value ] = array_pad( explode( '=', $koloda_arg, 2 ), 2, '' );
	$koloda_opt[ $koloda_key ]     = $koloda_value;
}
$koloda_dry  = ! empty( $koloda_opt['dry_run'] );
$koloda_only = empty( $koloda_opt['ids'] ) ? array() : array_map( 'intval', explode( ',', $koloda_opt['ids'] ) );
kses_remove_filters();

global $wpdb;
$koloda_done = array( 'restored' => 0, 'trashed' => 0, 'comments' => 0, 'redirects' => 0, 'media' => 0 );

$koloda_posts = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	"SELECT p.ID, pm.meta_value AS koloda_id FROM {$wpdb->posts} p
	 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_koloda_source_id'
	 WHERE p.post_type = 'post' AND p.post_status <> 'trash'"
);

foreach ( $koloda_posts as $koloda_post ) {
	$koloda_id = (int) $koloda_post->ID;
	if ( $koloda_only && ! in_array( $koloda_id, $koloda_only, true ) ) {
		continue;
	}

	$koloda_comments = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT c.comment_ID FROM {$wpdb->comments} c
			 INNER JOIN {$wpdb->commentmeta} cm ON cm.comment_id = c.comment_ID AND cm.meta_key = '_koloda_source_comment'
			 WHERE c.comment_post_ID = %d",
			$koloda_id
		)
	);
	$koloda_done['comments'] += count( $koloda_comments );

	if ( '1' === get_post_meta( $koloda_id, '_koloda_migration_created', true ) ) {
		++$koloda_done['trashed'];
		if ( ! $koloda_dry ) {
			foreach ( $koloda_comments as $koloda_comment ) {
				wp_delete_comment( (int) $koloda_comment, true );
			}
			wp_trash_post( $koloda_id );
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
	foreach ( $koloda_comments as $koloda_comment ) {
		wp_delete_comment( (int) $koloda_comment, true );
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
	if ( ! empty( $koloda_backup['canonical'] ) ) {
		update_post_meta( $koloda_id, '_indexpilot_canonical', wp_slash( $koloda_backup['canonical'] ) );
	}
	delete_post_meta( $koloda_id, '_koloda_migration_backup' );
	delete_post_meta( $koloda_id, '_koloda_source_id' );
}

if ( ! $koloda_only ) {
	$koloda_log   = (array) get_option( 'koloda_migration_redirects', array() );
	$koloda_table = $wpdb->prefix . 'indexpilot_redirects';
	foreach ( $koloda_log as $koloda_rule_id => $koloda_state ) {
		++$koloda_done['redirects'];
		if ( $koloda_dry ) {
			continue;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$koloda_table,
			array(
				'enabled' => 1,
				'target'  => (string) $koloda_state['target'],
			),
			array( 'id' => (int) $koloda_rule_id )
		);
	}
	if ( ! $koloda_dry && $koloda_log ) {
		delete_option( 'koloda_migration_redirects' );
		if ( class_exists( '\IndexPilot\Redirects\WpStore' ) ) {
			( new \IndexPilot\Redirects\WpStore( $wpdb ) )->rebuild_index();
		}
	}
}

if ( ! empty( $koloda_opt['purge_media'] ) ) {
	$koloda_media = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		"SELECT p.ID FROM {$wpdb->posts} p
		 INNER JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = '_koloda_migration_created'
		 WHERE p.post_type = 'attachment'"
	);
	foreach ( $koloda_media as $koloda_att ) {
		$koloda_att  = (int) $koloda_att;
		$koloda_file = basename( (string) get_attached_file( $koloda_att ) );
		$koloda_used = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} t INNER JOIN {$wpdb->posts} o ON o.ID = t.post_id
				 WHERE t.meta_key = '_thumbnail_id' AND t.meta_value = %d AND o.post_status <> 'trash'",
				$koloda_att
			)
		) + (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status NOT IN ('trash', 'inherit') AND post_type <> 'attachment'
				 AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)",
				'%wp-image-' . $koloda_att . '%',
				'%image_id="' . $koloda_att . '"%',
				'%' . $wpdb->esc_like( pathinfo( $koloda_file, PATHINFO_FILENAME ) ) . '%'
			)
		);
		if ( $koloda_used ) {
			continue;
		}
		++$koloda_done['media'];
		if ( ! $koloda_dry ) {
			wp_delete_attachment( $koloda_att, true );
		}
	}
}

WP_CLI::success( ( $koloda_dry ? 'DRY RUN ' : '' ) . wp_json_encode( $koloda_done ) );
