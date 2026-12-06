<?php
/**
 * Keeps the search index current: deferred reindexing of touched posts and the background full rebuild.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Saves, meta and term changes queue a post; the queue is written once on shutdown. A full rebuild runs in
 * WP-Cron steps over post IDs and resumes from its cursor after a crash.
 */
final class HS_Search_Sync {

	public const REBUILD          = 'hs_search_rebuild';
	private const CURSOR          = 'hs_search_cursor';
	private const BATCH           = 300;
	private const PER_RUN         = 4;
	private const META_KEYS       = array( '_hide_from_feed', '_hs_deck_archived' );
	private const TERM_TAXES      = array( 'category', 'post_tag', 'deck_class', 'deck_archetype', 'deck_mode', 'deck_streamer', 'deck_custom_tag' );
	private const TERM_EDIT_LIMIT = 300;

	/**
	 * Posts touched in this request; reindexed once on shutdown, after imports finish their meta and terms.
	 *
	 * @var array<int, true>
	 */
	private static array $queue = array();

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'resume_rebuild' ), 6 );
		add_action( self::REBUILD, array( self::class, 'rebuild_step' ) );
		add_action( 'save_post', array( self::class, 'on_save' ), 30, 2 );
		add_action( 'added_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'set_object_terms', array( self::class, 'on_terms' ), 10, 4 );
		add_action( 'edited_term', array( self::class, 'on_term_edit' ), 10, 3 );
		add_action( 'shutdown', array( self::class, 'flush_queue' ) );
	}

	/** Queues a full background rebuild (WP-Cron, a few batches per run); the old rows stay searchable meanwhile. */
	public static function start_rebuild(): void {
		update_option(
			self::CURSOR,
			array(
				'type' => 'post',
				'last' => 0,
			),
			true
		);
		if ( false === wp_next_scheduled( self::REBUILD ) ) {
			wp_schedule_single_event( time(), self::REBUILD );
		}
	}

	/** A rebuild whose next run was lost (fatal error, cleared cron) is picked up again on the next request. */
	public static function resume_rebuild(): void {
		if ( is_array( get_option( self::CURSOR ) ) && false === wp_next_scheduled( self::REBUILD ) ) {
			wp_schedule_single_event( time(), self::REBUILD );
		}
	}

	/** One cron run of the background rebuild; the next run is booked first, so a crash cannot end the chain. */
	public static function rebuild_step(): void {
		$cursor = get_option( self::CURSOR );
		if ( ! is_array( $cursor ) || ! isset( $cursor['type'], $cursor['last'] ) || ! isset( HS_Search_Index::KINDS[ (string) $cursor['type'] ] ) ) {
			delete_option( self::CURSOR );
			return;
		}
		wp_schedule_single_event( time() + 15, self::REBUILD );
		$types = array_keys( HS_Search_Index::KINDS );
		$type  = (string) $cursor['type'];
		$last  = (int) $cursor['last'];
		for ( $run = 0; $run < self::PER_RUN; $run++ ) {
			list( $read, $last ) = self::rebuild_batch( $type, $last, self::BATCH );
			update_option(
				self::CURSOR,
				array(
					'type' => $type,
					'last' => $last,
				),
				true
			);
			if ( $read >= self::BATCH ) {
				continue;
			}
			HS_Search_Index::prune( HS_Search_Index::KINDS[ $type ] );
			$next = array_search( $type, $types, true );
			$next = false === $next ? null : ( $types[ $next + 1 ] ?? null );
			if ( null === $next ) {
				HS_Search_Index::rebuild_terms();
				HS_Search_Index::mark_ready();
				delete_option( self::CURSOR );
				wp_clear_scheduled_hook( self::REBUILD );
				return;
			}
			$type = $next;
			$last = 0;
		}
	}

	/**
	 * Queue a post after any save; it is indexed on shutdown with its final meta and terms.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function on_save( int $post_id, WP_Post $post ): void {
		if ( isset( HS_Search_Index::KINDS[ $post->post_type ] ) && ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) ) {
			self::$queue[ $post_id ] = true;
		}
	}

	/**
	 * Hiding or archiving a deck only changes meta; queue it too.
	 *
	 * @param mixed $meta_ids  Meta ID(s).
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 */
	public static function on_meta( $meta_ids, $object_id, $meta_key ): void {
		unset( $meta_ids );
		if ( in_array( (string) $meta_key, self::META_KEYS, true ) ) {
			self::$queue[ (int) $object_id ] = true;
		}
	}

	/**
	 * Class, archetype and category changes alter the stems and labels.
	 *
	 * @param mixed $object_id Object ID.
	 * @param mixed $terms     Terms.
	 * @param mixed $tt_ids    Term taxonomy IDs.
	 * @param mixed $taxonomy  Taxonomy.
	 */
	public static function on_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		unset( $terms, $tt_ids );
		if ( in_array( (string) $taxonomy, self::TERM_TAXES, true ) ) {
			self::$queue[ (int) $object_id ] = true;
		}
	}

	/**
	 * A renamed class/archetype/category changes the labels of every post in it.
	 * Huge terms are left to the background rebuild.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function on_term_edit( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );
		if ( ! in_array( (string) $taxonomy, self::TERM_TAXES, true ) ) {
			return;
		}
		$object_ids = get_objects_in_term( (int) $term_id, (string) $taxonomy );
		if ( is_wp_error( $object_ids ) || count( $object_ids ) > self::TERM_EDIT_LIMIT ) {
			return;
		}
		foreach ( $object_ids as $object_id ) {
			self::$queue[ (int) $object_id ] = true;
		}
	}

	/** Re-index everything queued in this request. */
	public static function flush_queue(): void {
		if ( array() === self::$queue ) {
			return;
		}
		foreach ( array_keys( self::$queue ) as $post_id ) {
			HS_Search_Index::reindex( (int) $post_id );
		}
		self::$queue = array();
		HS_Search_Index::bump();
	}

	/**
	 * Rebuilds the next batch of one post type after $after_id (ID order, so unpublishing mid-run skips nothing).
	 * Rows of posts that are no longer searchable (hidden or archived decks) are removed.
	 *
	 * @param string $post_type post|hs_deck.
	 * @param int    $after_id  Last processed ID.
	 * @param int    $limit     Batch size.
	 * @return array{0:int, 1:int} Posts read and the last ID.
	 */
	public static function rebuild_batch( string $post_type, int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- batch cursor over core posts; nothing to cache.
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", $post_type, $after_id, $limit ) );
		$last = $after_id;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$last = (int) $id;
			HS_Search_Index::reindex( $last );
		}
		wp_cache_flush_runtime();
		HS_Search_Index::bump();
		return array( count( is_array( $ids ) ? $ids : array() ), $last );
	}
}
