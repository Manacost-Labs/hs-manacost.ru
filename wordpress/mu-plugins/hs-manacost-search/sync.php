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

	public const REBUILD       = 'hs_search_rebuild';
	private const CURSOR       = 'hs_search_cursor';
	private const BATCH        = 300;
	private const PER_RUN      = 4;
	private const META_KEYS    = array( '_hide_from_feed', '_hs_deck_archived' );
	private const TERM_TAXES   = array( 'category', 'post_tag', 'deck_class', 'deck_archetype', 'deck_mode', 'deck_streamer', 'deck_custom_tag' );
	private const REFRESH_TERM = 'hs_search_refresh_term';
	private const RETRY_POSTS  = 'hs_search_retry_posts';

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
		add_action( self::REFRESH_TERM, array( self::class, 'refresh_term' ), 10, 2 );
		add_action( self::RETRY_POSTS, array( self::class, 'refresh_posts' ), 10, 2 );
		add_action( HS_Search_Engine::REFRESH_VOCAB, array( HS_Search_Engine::class, 'refresh_vocabulary' ) );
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
		global $wpdb;
		$cursor = get_option( self::CURSOR );
		if ( false === $cursor && '' !== $wpdb->last_error ) {
			wp_schedule_single_event( time() + 15, self::REBUILD );
			return;
		}
		if ( ! is_array( $cursor ) || ! isset( $cursor['type'], $cursor['last'] ) || ! isset( HS_Search_Index::KINDS[ (string) $cursor['type'] ] ) ) {
			delete_option( self::CURSOR );
			return;
		}
		wp_schedule_single_event( time() + 15, self::REBUILD );
		$types = array_keys( HS_Search_Index::KINDS );
		$type  = (string) $cursor['type'];
		$last  = (int) $cursor['last'];
		for ( $run = 0; $run < self::PER_RUN; $run++ ) {
			$batch = self::rebuild_batch( $type, $last, self::BATCH );
			if ( null === $batch ) {
				return;
			}
			list( $read, $last ) = $batch;
			if ( $read < self::BATCH ) {
				if ( null === HS_Search_Index::prune( HS_Search_Index::KINDS[ $type ] ) ) {
					return;
				}
				$position = array_search( $type, $types, true );
				$next     = false === $position ? null : ( $types[ $position + 1 ] ?? null );
				if ( null === $next ) {
					self::finish_rebuild();
					return;
				}
				$type = $next;
				$last = 0;
			}
			$cursor = array(
				'type' => $type,
				'last' => $last,
			);
			if ( ! update_option( self::CURSOR, $cursor, true ) ) {
				return;
			}
		}
	}

	/** Commit readiness only after the final batch, pruning and category writes have succeeded. */
	private static function finish_rebuild(): void {
		if ( null !== HS_Search_Index::rebuild_terms() && HS_Search_Index::mark_ready() && delete_option( self::CURSOR ) ) {
			wp_clear_scheduled_hook( self::REBUILD );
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
	 * Probe one extra ID to defer large terms without loading all their objects.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function on_term_edit( $term_id, $tt_id, $taxonomy ): void {
		unset( $term_id );
		$tt_id = (int) $tt_id;
		if ( $tt_id <= 0 || ! in_array( (string) $taxonomy, self::TERM_TAXES, true ) ) {
			return;
		}
		$object_ids = self::term_ids( $tt_id, 0 );
		if ( null === $object_ids || count( $object_ids ) > self::BATCH ) {
			self::schedule_term( $tt_id, 0 );
			return;
		}
		foreach ( $object_ids as $object_id ) {
			self::$queue[ (int) $object_id ] = true;
		}
	}

	/**
	 * Use the relationship key, so a deleted term simply has no more rows.
	 *
	 * @param int $tt_id Term taxonomy ID.
	 * @param int $after_id Last completed object ID.
	 * @return array<int, int|string>|null
	 */
	private static function term_ids( int $tt_id, int $after_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded, fresh relationship IDs for reindexing.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d AND object_id > %d ORDER BY object_id ASC LIMIT %d", $tt_id, $after_id, self::BATCH + 1 ) );
		return '' === $wpdb->last_error && is_array( $ids ) ? $ids : null;
	}

	/**
	 * The event arguments are the durable cursor, independent of a full rebuild.
	 *
	 * @param int $tt_id Term taxonomy ID.
	 * @param int $after_id Last completed object ID.
	 */
	private static function schedule_term( int $tt_id, int $after_id ): void {
		$args = array( $tt_id, $after_id );
		if ( false === wp_next_scheduled( self::REFRESH_TERM, $args ) ) {
			wp_schedule_single_event( time() + 15, self::REFRESH_TERM, $args );
		}
	}

	/**
	 * Refresh one batch after a term edit. Retry the same cursor on a failed read or write.
	 *
	 * @param int $tt_id Term taxonomy ID.
	 * @param int $after_id Last completed object ID.
	 */
	public static function refresh_term( int $tt_id, int $after_id ): void {
		$ids   = self::term_ids( $tt_id, $after_id );
		$batch = null === $ids ? null : self::index_batch( array_slice( $ids, 0, self::BATCH ), $after_id );
		if ( null === $batch ) {
			self::schedule_term( $tt_id, $after_id );
		} elseif ( count( $ids ) > self::BATCH ) {
			self::schedule_term( $tt_id, $batch[1] );
		}
	}

	/** Re-index everything queued in this request. */
	public static function flush_queue(): void {
		if ( array() === self::$queue ) {
			return;
		}
		$ids         = array_keys( self::$queue );
		self::$queue = array();
		self::refresh_posts( $ids );
	}

	/**
	 * Retry only failed IDs, in bounded batches. Re-read the current visibility on every attempt.
	 *
	 * @param int[] $ids Post IDs.
	 * @param int   $attempt Previous retries.
	 */
	public static function refresh_posts( array $ids, int $attempt = 0 ): void {
		$failed = array();
		foreach ( $ids as $post_id ) {
			if ( ! HS_Search_Index::reindex( $post_id ) ) {
				$failed[] = $post_id;
			}
		}
		HS_Search_Index::bump();
		if ( $attempt >= 3 ) {
			return;
		}
		foreach ( array_chunk( $failed, self::BATCH ) as $batch ) {
			$args = array( $batch, $attempt + 1 );
			if ( false === wp_next_scheduled( self::RETRY_POSTS, $args ) ) {
				wp_schedule_single_event( time() + ( $attempt + 1 ) * MINUTE_IN_SECONDS, self::RETRY_POSTS, $args );
			}
		}
	}

	/**
	 * Rebuilds the next batch of one post type after $after_id (ID order, so unpublishing mid-run skips nothing).
	 * Rows of posts that are no longer searchable (hidden or archived decks) are removed.
	 *
	 * @param string $post_type post|hs_deck.
	 * @param int    $after_id  Last processed ID.
	 * @param int    $limit     Batch size.
	 * @return array{0:int, 1:int}|null Posts read and the last ID, or null to retry this batch.
	 */
	public static function rebuild_batch( string $post_type, int $after_id, int $limit ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- batch cursor over core posts; nothing to cache.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", $post_type, $after_id, $limit ) );
		if ( '' !== $wpdb->last_error || ! is_array( $ids ) ) {
			return null;
		}
		return self::index_batch( $ids, $after_id );
	}

	/**
	 * A retry may replace an already written prefix. Always invalidate its cached answers.
	 *
	 * @param array<int, int|string> $ids IDs in ascending order.
	 * @param int                    $after_id Previous cursor.
	 * @return array{0:int, 1:int}|null
	 */
	private static function index_batch( array $ids, int $after_id ): ?array {
		$last = $after_id;
		foreach ( $ids as $id ) {
			if ( ! HS_Search_Index::reindex( (int) $id ) ) {
				$last = null;
				break;
			}
			$last = (int) $id;
		}
		wp_cache_flush_runtime();
		HS_Search_Index::bump();
		return null === $last ? null : array( count( $ids ), $last );
	}
}
