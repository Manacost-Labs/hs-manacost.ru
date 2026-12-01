<?php
/**
 * Search index table: one compact row per published article, deck and category.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps {prefix}hs_search in sync with published content. Rows store stems, not raw text.
 *
 * @phpstan-type SearchRow array{object_id:int, kind:string, title:string, title_norm:string, title_stems:string, extra_stems:string, label:string, url:string, thumb:string, published:string, views:int}
 */
final class HS_Search_Index {

	public const KINDS       = array(
		'post'    => 'post',
		'hs_deck' => 'deck',
	);
	private const DB_VERSION = '1';
	private const DB_OPTION  = 'hs_search_db';
	private const GEN_OPTION = 'hs_search_gen';
	private const READY      = 'hs_search_ready';
	public const REBUILD     = 'hs_search_rebuild';
	private const CURSOR     = 'hs_search_cursor';
	private const BATCH      = 300;
	private const PER_RUN    = 4;
	private const SKIP_TERMS = array( 'черновик', 'без рубрики', 'uncategorized' );

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_install' ), 5 );
		add_action( self::REBUILD, array( self::class, 'rebuild_step' ) );
		add_action( 'save_post', array( self::class, 'on_save' ), 30, 2 );
		add_action( 'deleted_post', array( self::class, 'on_delete' ) );
		add_action( 'trashed_post', array( self::class, 'on_delete' ) );
		add_action( 'created_category', array( self::class, 'on_term' ) );
		add_action( 'edited_category', array( self::class, 'on_term' ) );
		add_action( 'delete_category', array( self::class, 'on_term_delete' ) );
	}

	/** Table name. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hs_search';
	}

	/** Index generation; changes whenever rows change, so cached answers expire. */
	public static function generation(): int {
		return (int) get_option( self::GEN_OPTION, 0 );
	}

	/** Whether a full build has completed at least once. */
	public static function ready(): bool {
		return '1' === (string) get_option( self::READY, '' );
	}

	/** Marks the index usable; set by the full rebuild. */
	public static function mark_ready(): void {
		update_option( self::READY, '1', true );
	}

	/** Creates or upgrades the table once per schema version. */
	public static function maybe_install(): void {
		if ( self::DB_VERSION === get_option( self::DB_OPTION ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
				object_id bigint(20) unsigned NOT NULL,
				kind varchar(8) NOT NULL,
				title varchar(255) NOT NULL,
				title_norm varchar(255) NOT NULL,
				title_stems varchar(500) NOT NULL,
				extra_stems varchar(1000) NOT NULL DEFAULT '',
				label varchar(120) NOT NULL DEFAULT '',
				url varchar(255) NOT NULL,
				thumb varchar(255) NOT NULL DEFAULT '',
				published datetime NOT NULL,
				views int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (kind,object_id),
				KEY kind_published (kind,published)
			) " . $wpdb->get_charset_collate() . ';'
		);
		update_option( self::DB_OPTION, self::DB_VERSION, true );
		self::start_rebuild();
	}

	/** Queues a full background rebuild (WP-Cron, a few batches per run); the old rows stay searchable meanwhile. */
	public static function start_rebuild(): void {
		update_option(
			self::CURSOR,
			array(
				'type'   => 'post',
				'offset' => 0,
			),
			false
		);
		if ( false === wp_next_scheduled( self::REBUILD ) ) {
			wp_schedule_single_event( time(), self::REBUILD );
		}
	}

	/** One cron run of the background rebuild; reschedules itself until every type is done. */
	public static function rebuild_step(): void {
		$cursor = get_option( self::CURSOR );
		if ( ! is_array( $cursor ) || ! isset( $cursor['type'], $cursor['offset'] ) ) {
			return;
		}
		$types = array_keys( self::KINDS );
		$type  = (string) $cursor['type'];
		$index = (int) array_search( $type, $types, true );
		for ( $run = 0; $run < self::PER_RUN; $run++ ) {
			$read              = self::rebuild_batch( $type, (int) $cursor['offset'], self::BATCH );
			$cursor['offset'] += $read;
			if ( $read < self::BATCH ) {
				self::prune( self::KINDS[ $type ] );
				if ( ! isset( $types[ $index + 1 ] ) ) {
					self::rebuild_terms();
					self::mark_ready();
					delete_option( self::CURSOR );
					return;
				}
				$type   = $types[ ++$index ];
				$cursor = array(
					'type'   => $type,
					'offset' => 0,
				);
			}
		}
		update_option( self::CURSOR, $cursor, false );
		wp_schedule_single_event( time() + 15, self::REBUILD );
	}

	/**
	 * Index or drop a post after any save.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function on_save( int $post_id, WP_Post $post ): void {
		if ( ! isset( self::KINDS[ $post->post_type ] ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$row = self::row_for_post( $post );
		if ( null === $row ) {
			self::delete( self::KINDS[ $post->post_type ], $post_id );
			return;
		}
		self::put( $row );
	}

	/**
	 * Drop a deleted or trashed post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( int $post_id ): void {
		$type = get_post_type( $post_id );
		if ( is_string( $type ) && isset( self::KINDS[ $type ] ) ) {
			self::delete( self::KINDS[ $type ], $post_id );
		}
	}

	/**
	 * Re-index one category.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function on_term( int $term_id ): void {
		$term = get_term( $term_id, 'category' );
		$row  = $term instanceof WP_Term ? self::row_for_term( $term ) : null;
		null === $row ? self::delete( 'term', $term_id ) : self::put( $row );
	}

	/**
	 * Drop a deleted category.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function on_term_delete( int $term_id ): void {
		self::delete( 'term', $term_id );
	}

	/**
	 * Row for a post, or null when it must not be searchable.
	 *
	 * @param WP_Post $post Post.
	 * @return array<string, mixed>|null
	 * @phpstan-return SearchRow|null
	 */
	public static function row_for_post( WP_Post $post ): ?array {
		if ( 'publish' !== $post->post_status || '' !== $post->post_password || ! isset( self::KINDS[ $post->post_type ] ) ) {
			return null;
		}
		$kind  = self::KINDS[ $post->post_type ];
		$title = self::plain( $post->post_title );
		if ( '' === $title || ( 'deck' === $kind && self::deck_hidden( $post->ID ) ) ) {
			return null;
		}
		$terms = 'deck' === $kind ? self::term_names( $post->ID, array( 'deck_class', 'deck_archetype', 'deck_mode', 'deck_streamer', 'deck_custom_tag' ) ) : self::term_names( $post->ID, array( 'category', 'post_tag' ) );
		$extra = $terms;
		if ( 'deck' === $kind ) {
			$extra[] = (string) get_post_meta( $post->ID, '_deck_player', true );
		}
		$label = 'deck' === $kind ? ( self::term_names( $post->ID, array( 'deck_class' ) )[0] ?? '' ) : self::primary_category( $post->ID );
		$thumb = get_the_post_thumbnail_url( $post, 'thumbnail' );
		return array(
			'object_id'   => (int) $post->ID,
			'kind'        => $kind,
			'title'       => mb_substr( $title, 0, 255 ),
			'title_norm'  => mb_substr( HS_Search_Text::normalize( $title ), 0, 255 ),
			'title_stems' => mb_substr( HS_Search_Text::stem_field( $title ), 0, 500 ),
			'extra_stems' => mb_substr( HS_Search_Text::stem_field( implode( ' ', $extra ) ), 0, 1000 ),
			'label'       => mb_substr( $label, 0, 120 ),
			'url'         => self::site_path( (string) get_permalink( $post ) ),
			'thumb'       => is_string( $thumb ) ? self::site_path( $thumb ) : '',
			'published'   => $post->post_date,
			'views'       => max( 0, (int) get_post_meta( $post->ID, 'post_views_count', true ) ),
		);
	}

	/**
	 * Row for a category hub; empty categories are skipped.
	 *
	 * @param WP_Term $term Category.
	 * @return array<string, mixed>|null
	 * @phpstan-return SearchRow|null
	 */
	public static function row_for_term( WP_Term $term ): ?array {
		$name = self::plain( $term->name );
		$link = get_term_link( $term );
		if ( $term->count < 1 || '' === $name || ! is_string( $link ) || in_array( mb_strtolower( $name ), self::SKIP_TERMS, true ) ) {
			return null;
		}
		$parent = $term->parent ? get_term( $term->parent, 'category' ) : null;
		return array(
			'object_id'   => (int) $term->term_id,
			'kind'        => 'term',
			'title'       => mb_substr( $name, 0, 255 ),
			'title_norm'  => mb_substr( HS_Search_Text::normalize( $name ), 0, 255 ),
			'title_stems' => mb_substr( HS_Search_Text::stem_field( $name ), 0, 500 ),
			'extra_stems' => $parent instanceof WP_Term ? HS_Search_Text::stem_field( $parent->name ) : '',
			'label'       => $parent instanceof WP_Term ? mb_substr( self::plain( $parent->name ), 0, 120 ) : 'Раздел',
			'url'         => self::site_path( $link ),
			'thumb'       => '',
			'published'   => '1970-01-01 00:00:00',
			'views'       => (int) $term->count,
		);
	}

	/**
	 * Rebuilds one batch of one post type; returns the number of posts read.
	 *
	 * @param string $post_type post|hs_deck.
	 * @param int    $offset    Offset.
	 * @param int    $limit     Batch size.
	 */
	public static function rebuild_batch( string $post_type, int $offset, int $limit ): int {
		$ids = get_posts(
			array(
				'post_type'        => $post_type,
				'post_status'      => 'publish',
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'offset'           => $offset,
				'posts_per_page'   => $limit,
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			$row  = $post instanceof WP_Post ? self::row_for_post( $post ) : null;
			if ( null !== $row ) {
				self::put( $row, false );
			}
		}
		self::bump();
		return count( $ids );
	}

	/** Re-indexes every category; returns rows written. */
	public static function rebuild_terms(): int {
		$count = 0;
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => true,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$row = self::row_for_term( $term );
			if ( null !== $row ) {
				self::put( $row, false );
				++$count;
			}
		}
		self::bump();
		return $count;
	}

	/**
	 * Removes rows whose source is gone (after a full rebuild).
	 *
	 * @param string $kind post|deck.
	 */
	public static function prune( string $kind ): int {
		global $wpdb;
		$type = array_search( $kind, self::KINDS, true );
		if ( false === $type ) {
			return 0;
		}
		$table   = self::table();
		$removed = (int) $wpdb->query( $wpdb->prepare( "DELETE s FROM {$table} s LEFT JOIN {$wpdb->posts} p ON p.ID = s.object_id AND p.post_type = %s AND p.post_status = 'publish' WHERE s.kind = %s AND p.ID IS NULL", $type, $kind ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- maintenance query on the plugin's own table; table names are internal.
		self::bump();
		return $removed;
	}

	/**
	 * Row count per kind.
	 *
	 * @return array<string, int>
	 */
	public static function counts(): array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- status query on the plugin's own table.
		$rows = $wpdb->get_results( "SELECT kind, COUNT(*) AS n FROM {$table} GROUP BY kind", ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['kind'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Insert or replace one row.
	 *
	 * @param array<string, mixed> $row  Row.
	 * @phpstan-param SearchRow $row
	 * @param bool                 $bump Whether to expire cached answers now.
	 */
	public static function put( array $row, bool $bump = true ): void {
		global $wpdb;
		$wpdb->replace( self::table(), $row, array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned index table.
		if ( $bump ) {
			self::bump();
		}
	}

	/**
	 * Delete one row.
	 *
	 * @param string $kind      Kind.
	 * @param int    $object_id Object ID.
	 */
	public static function delete( string $kind, int $object_id ): void {
		global $wpdb;
		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned index table.
			self::table(),
			array(
				'kind'      => $kind,
				'object_id' => $object_id,
			),
			array( '%s', '%d' )
		);
		if ( $deleted ) {
			self::bump();
		}
	}

	/** Expire cached answers. */
	public static function bump(): void {
		update_option( self::GEN_OPTION, self::generation() + 1, true );
	}

	/**
	 * Site URLs become root-relative paths, so the same row works on hs-manacost.ru and the .com mirror.
	 *
	 * @param string $url Absolute URL.
	 */
	public static function site_path( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$own  = '' === $host || (string) wp_parse_url( home_url(), PHP_URL_HOST ) === $host || 1 === preg_match( '/(^|\.)hs-manacost\.(ru|com)$/', $host );
		if ( ! $own ) {
			return $url;
		}
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Decks the feed hides or archives are not searchable.
	 *
	 * @param int $post_id Deck ID.
	 */
	private static function deck_hidden( int $post_id ): bool {
		foreach ( array( '_hs_deck_archived', '_hide_from_feed' ) as $key ) {
			if ( in_array( (string) get_post_meta( $post_id, $key, true ), array( '1', 'yes', 'true' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Term names of a post in the given taxonomies, without service terms.
	 *
	 * @param int                $post_id    Post ID.
	 * @param array<int, string> $taxonomies Taxonomies.
	 * @return array<int, string>
	 */
	private static function term_names( int $post_id, array $taxonomies ): array {
		$names = array();
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$terms = get_the_terms( $post_id, $taxonomy );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$name = self::plain( $term->name );
				if ( '' !== $name && ! in_array( mb_strtolower( $name ), self::SKIP_TERMS, true ) ) {
					$names[] = $name;
				}
			}
		}
		return $names;
	}

	/**
	 * Most specific category of an article (fewest posts), for the result label.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function primary_category( int $post_id ): string {
		$terms = get_the_terms( $post_id, 'category' );
		if ( ! is_array( $terms ) || array() === $terms ) {
			return '';
		}
		usort(
			$terms,
			static function ( WP_Term $a, WP_Term $b ): int {
				return $a->count <=> $b->count;
			}
		);
		return self::plain( $terms[0]->name );
	}

	/**
	 * Plain single-line text.
	 *
	 * @param string $text Text with possible markup or entities.
	 */
	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
