<?php
/**
 * Author workspace lists show own and public posts and decks, but only own media.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read scope of the author workspace.
 */
final class HS_Roles_Author_Scope {

	/** Admin list screens scoped to the author. */
	private const LIST_SCREENS = array( 'edit.php', 'upload.php' );

	private const HIDDEN_FLAGS = array(
		'post'    => array( HS_Link_Only_Posts::META_KEY => true ),
		'hs_deck' => array(
			HS_Roles_Feed::META => true,
			'_hs_deck_archived' => true,
		),
	);

	/** Members treated the presence of either current or legacy role metadata as restricted access. */
	private const MEMBERS_FLAGS = array(
		'_members_access_role' => false,
		'_role'                => false,
	);

	/**
	 * Visible counts per post type, computed once per request.
	 *
	 * @var array<string, object>
	 */
	private static array $counts = array();

	/** Hook registration. */
	public static function register(): void {
		add_action( 'load-edit.php', array( self::class, 'default_all' ) );
		add_action( 'pre_get_posts', array( self::class, 'own_media_list' ) );
		add_filter( 'posts_where', array( self::class, 'inventory_where' ), 10, 2 );
		add_filter( 'post_search_columns', array( self::class, 'title_search' ), 10, 3 );
		add_filter( 'posts_search_orderby', array( self::class, 'title_search_order' ), 10, 2 );
		add_filter( 'get_the_excerpt', array( self::class, 'own_excerpt' ), PHP_INT_MAX, 2 );
		add_filter( 'views_edit-post', array( self::class, 'hide_sticky_count' ) );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'own_attachments' ) );
		add_filter( 'rest_attachment_query', array( self::class, 'own_attachments' ) );
		add_filter( 'wp_count_posts', array( self::class, 'inventory_counts' ), 10, 2 );
		add_filter( 'wp_count_attachments', array( self::class, 'own_attachment_counts' ) );
		add_filter( 'manage_posts_columns', array( self::class, 'columns' ), 99 );
		add_filter( 'manage_media_columns', array( self::class, 'columns' ), 99 );
	}

	/** Whether the current request is an author workspace list screen. */
	private static function on_list_screen(): bool {
		global $pagenow;
		return is_admin() && in_array( (string) $pagenow, self::LIST_SCREENS, true ) && HS_Roles_Author::applies();
	}

	/** Opt out of core's implicit Mine filter without granting edit_others_posts. */
	public static function default_all(): void {
		if ( ! self::on_list_screen() ) {
			return;
		}
		// Core's unscoped sticky-post count can otherwise appear in empty-page pagination.
		unset( $_REQUEST['show_sticky'], $_GET['show_sticky'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list routing.
		if ( empty( $_REQUEST['author'] ) && empty( $_REQUEST['post_status'] ) ) {
			$_REQUEST['all_posts'] = 1;
		}
	}

	/**
	 * Media list (list mode): only the author's own items.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function own_media_list( WP_Query $query ): void {
		if ( ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) || ! self::on_list_screen() ) {
			return;
		}
		$query->set( 'author', get_current_user_id() );
		$query->set( 'author__in', array() );
		$query->set( 'author__not_in', array() );
	}

	/**
	 * Restrict the posts/decks list at SQL level so search, pagination and totals use the same boundary.
	 *
	 * @param string   $where WHERE clause.
	 * @param WP_Query $query Query.
	 */
	public static function inventory_where( string $where, WP_Query $query ): string {
		$type = $query->get( 'post_type' );
		if ( ! is_string( $type ) || ! self::inventory_query( $query ) ) {
			return $where;
		}
		return $where . ' AND ' . self::inventory_predicate( $type );
	}

	/**
	 * Admin inventory access: own records OR published, unprotected records in the public inventory.
	 *
	 * @param string $type Listed post type.
	 */
	private static function inventory_predicate( string $type ): string {
		global $wpdb;
		$owns = (string) $wpdb->prepare( "{$wpdb->posts}.post_author = %d", get_current_user_id() );
		if ( ! current_user_can( 'read' ) ) {
			return '(' . $owns . ')';
		}

		$visible = "{$wpdb->posts}.post_status = 'publish' AND {$wpdb->posts}.post_password = ''";
		foreach ( self::HIDDEN_FLAGS[ $type ] + self::MEMBERS_FLAGS as $key => $requires_one ) {
			$visible .= $wpdb->prepare(
				" AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} AS hs_hidden
				 WHERE hs_hidden.post_id = {$wpdb->posts}.ID AND hs_hidden.meta_key = %s
				 AND (%d = 0 OR hs_hidden.meta_value = '1'))",
				$key,
				(int) $requires_one
			);
		}
		return '(' . $owns . ' OR (' . $visible . '))';
	}

	/**
	 * Recheck public record visibility independently at the source screen boundary.
	 *
	 * @param WP_Post $post Record.
	 */
	public static function can_read_source( WP_Post $post ): bool {
		if ( ! isset( self::HIDDEN_FLAGS[ $post->post_type ] ) || 'publish' !== $post->post_status || '' !== $post->post_password
			|| get_current_user_id() === (int) $post->post_author || ! HS_Roles_Author::applies() || ! current_user_can( 'read_post', $post->ID ) ) {
			return false;
		}
		foreach ( self::HIDDEN_FLAGS[ $post->post_type ] + self::MEMBERS_FLAGS as $key => $requires_one ) {
			$values = get_post_meta( $post->ID, $key, false );
			if ( $requires_one ? in_array( '1', $values, true ) : array() !== $values ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Foreign published shells are searchable by title, not by their potentially restricted text.
	 *
	 * @param string[] $columns Core search columns.
	 * @param string   $search  Search term.
	 * @param WP_Query $query   Query.
	 * @return string[]
	 */
	public static function title_search( array $columns, string $search, WP_Query $query ): array {
		return self::inventory_query( $query ) ? array( 'post_title' ) : $columns;
	}

	/**
	 * Core relevance also ranks hits by excerpt/body, independently of its search columns.
	 *
	 * @param string   $orderby Search relevance expression.
	 * @param WP_Query $query   Query.
	 */
	public static function title_search_order( string $orderby, WP_Query $query ): string {
		return self::inventory_query( $query ) ? '' : $orderby;
	}

	/**
	 * Does this query belong to the author inventory rather than media or a frontend list?
	 *
	 * @param WP_Query $query Query.
	 */
	private static function inventory_query( WP_Query $query ): bool {
		$type = $query->get( 'post_type' );
		return $query->is_main_query() && self::on_list_screen() && is_string( $type ) && isset( self::HIDDEN_FLAGS[ $type ] );
	}

	/**
	 * Do not render excerpts of foreign records in wp-admin (the generated excerpt can include locked text).
	 *
	 * @param string  $excerpt Excerpt.
	 * @param WP_Post $post    Record.
	 */
	public static function own_excerpt( string $excerpt, WP_Post $post ): string {
		if ( isset( self::HIDDEN_FLAGS[ $post->post_type ] ) && self::on_list_screen() && get_current_user_id() !== (int) $post->post_author ) {
			return '';
		}
		return $excerpt;
	}

	/**
	 * Core's sticky count bypasses the inventory filter.
	 *
	 * @param array<string, string> $views Status views.
	 * @return array<string, string>
	 */
	public static function hide_sticky_count( array $views ): array {
		if ( self::on_list_screen() ) {
			unset( $views['sticky'] );
		}
		return $views;
	}

	/**
	 * Media grid, media modal and REST media: only the author's own uploads.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public static function own_attachments( $args ): array {
		$args = (array) $args;
		if ( HS_Roles_Author::applies() ) {
			$args['author']         = get_current_user_id();
			$args['author__in']     = array( get_current_user_id() );
			$args['author__not_in'] = array();
		}
		return $args;
	}

	/**
	 * «Все (N) | Опубликованные (N)» count only the visible inventory.
	 *
	 * @param object $counts Counts by status.
	 * @param string $type   Post type.
	 * @return object
	 */
	public static function inventory_counts( $counts, $type ) {
		if ( ! self::on_list_screen() || ! in_array( (string) $type, HS_Roles_Author::POST_TYPES, true ) ) {
			return $counts;
		}
		$type = (string) $type;
		if ( ! isset( self::$counts[ $type ] ) ) {
			global $wpdb;
			$predicate = self::inventory_predicate( $type );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Per-request grouped count using the pre-prepared inventory predicate.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_status, COUNT(*) AS num FROM {$wpdb->posts} WHERE post_type = %s AND {$predicate} GROUP BY post_status", $type ) );
			$own  = array_fill_keys( get_post_stati(), 0 );
			foreach ( $rows as $row ) {
				$own[ (string) $row->post_status ] = (int) $row->num;
			}
			self::$counts[ $type ] = (object) $own;
		}
		return self::$counts[ $type ];
	}

	/**
	 * Media list mode type filters count only the author's own files.
	 *
	 * @param object $counts Counts by MIME type.
	 * @return object
	 */
	public static function own_attachment_counts( $counts ) {
		if ( ! self::on_list_screen() ) {
			return $counts;
		}
		if ( ! isset( self::$counts['attachment'] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- per-request cache above; one grouped count of the author's own files.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_mime_type, COUNT(*) AS num FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash' AND post_author = %d GROUP BY post_mime_type", get_current_user_id() ) );
			$own  = array( 'trash' => 0 );
			foreach ( $rows as $row ) {
				$own[ (string) $row->post_mime_type ] = (int) $row->num;
			}
			self::$counts['attachment'] = (object) $own;
		}
		return self::$counts['attachment'];
	}

	/**
	 * No comments column (the comments screen is closed) and no author column (every row is the author's own).
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ): array {
		$columns = (array) $columns;
		if ( HS_Roles_Author::applies() ) {
			unset( $columns['comments'], $columns['author'] );
		}
		return $columns;
	}
}
