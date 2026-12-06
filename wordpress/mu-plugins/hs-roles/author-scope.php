<?php
/**
 * Author workspace lists show only the author's own posts, decks and media:
 * list screens, view counts, the media grid and modal (AJAX) and the REST media collection.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Own-items scope of the author workspace.
 */
final class HS_Roles_Author_Scope {

	/** Admin list screens scoped to the author. */
	private const LIST_SCREENS = array( 'edit.php', 'upload.php' );

	/**
	 * Own counts per post type, computed once per request.
	 *
	 * @var array<string, object>
	 */
	private static array $counts = array();

	/** Hook registration. */
	public static function register(): void {
		add_action( 'pre_get_posts', array( self::class, 'own_list' ) );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'own_attachments' ) );
		add_filter( 'rest_attachment_query', array( self::class, 'own_attachments' ) );
		add_filter( 'wp_count_posts', array( self::class, 'own_counts' ), 10, 2 );
		add_filter( 'wp_count_attachments', array( self::class, 'own_attachment_counts' ) );
		add_filter( 'manage_posts_columns', array( self::class, 'columns' ), 99 );
		add_filter( 'manage_media_columns', array( self::class, 'columns' ), 99 );
	}

	/** Whether the current request is an author workspace list screen. */
	private static function on_list_screen(): bool {
		global $pagenow;
		return is_admin() && in_array( (string) $pagenow, self::LIST_SCREENS, true ) && HS_Roles_Author::applies();
	}

	/**
	 * Posts list, deck list and media list (list mode): only the author's own items.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function own_list( WP_Query $query ): void {
		if ( ! $query->is_main_query() || ! self::on_list_screen() ) {
			return;
		}
		$query->set( 'author', get_current_user_id() );
		$query->set( 'author__in', array() );
		$query->set( 'author__not_in', array() );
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
	 * «Все (N) | Опубликованные (N)» count only the author's own items.
	 *
	 * @param object $counts Counts by status.
	 * @param string $type   Post type.
	 * @return object
	 */
	public static function own_counts( $counts, $type ) {
		if ( ! self::on_list_screen() || ! in_array( (string) $type, HS_Roles_Author::POST_TYPES, true ) ) {
			return $counts;
		}
		$type = (string) $type;
		if ( ! isset( self::$counts[ $type ] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- per-request cache above; one grouped count of the author's own rows.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_status, COUNT(*) AS num FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d GROUP BY post_status", $type, get_current_user_id() ) );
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
