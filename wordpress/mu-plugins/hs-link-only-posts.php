<?php
/**
 * Plugin Name: HS Link-Only Posts
 * Description: Lets editors publish an article that opens by its direct link but stays out of listings, search, feeds and indexing.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Publishes selected articles "by link only".
 *
 * The article stays a normal published post, so its URL, comments, views and
 * caches behave as usual. Every public WP_Query that lists posts skips it, its
 * page gets noindex, and IndexPilot leaves it out of the sitemap and IndexNow.
 * Editors in wp-admin and in editor-side AJAX/REST requests still see it.
 */
final class HS_Link_Only_Posts {
	public const META_KEY      = '_hs_link_only';
	public const OPTION        = 'hs_link_only_ids';
	private const FIELD_NAME   = 'hs_link_only';
	private const NONCE_ACTION = 'hs_link_only_save';
	private const NONCE_NAME   = 'hs_link_only_nonce';

	/**
	 * IDs of link-only articles for this request.
	 *
	 * @var int[]|null
	 */
	private static ?array $ids = null;

	/** Registers the editor control, the save path and every listing filter. */
	public static function boot(): void {
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'post_submitbox_misc_actions', array( __CLASS__, 'render_submit_box_control' ) );
		// IndexPilot pings IndexNow and resets its sitemap on transition_post_status, which runs
		// before save_post; saving on pre_post_update lets the very first publish stay unannounced.
		add_action( 'pre_post_update', array( __CLASS__, 'save_from_editor' ), 5 );
		add_action( 'save_post_post', array( __CLASS__, 'save_from_editor' ), 5 );
		add_action( 'deleted_post', array( __CLASS__, 'forget' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'post_states' ), 10, 2 );

		// A second, last pass catches listings that set post__in in their own pre_get_posts (site search ranking).
		add_action( 'pre_get_posts', array( __CLASS__, 'exclude_from_query' ), 1 );
		add_action( 'pre_get_posts', array( __CLASS__, 'exclude_from_query' ), PHP_INT_MAX );
		add_filter( 'get_previous_post_where', array( __CLASS__, 'exclude_from_adjacent' ) );
		add_filter( 'get_next_post_where', array( __CLASS__, 'exclude_from_adjacent' ) );
		add_filter( 'indexpilot_robots', array( __CLASS__, 'indexpilot_robots' ), 20, 2 );
		add_filter( 'wp_robots', array( __CLASS__, 'wp_robots' ), 1000 );
		add_filter( 'hs_search_exclude_post', array( __CLASS__, 'exclude_from_search_index' ), 10, 2 );
	}

	/**
	 * Whether an article is published by link only.
	 *
	 * @param int $post_id Article ID.
	 */
	public static function is_link_only( int $post_id ): bool {
		return $post_id > 0 && in_array( $post_id, self::ids(), true );
	}

	/** Adds the control as a sidebar box in the block editor fallback. */
	public static function add_meta_box(): void {
		if ( self::rendering_in_submit_box() ) {
			return;
		}

		add_meta_box( 'hs-link-only', 'Доступ по ссылке', array( __CLASS__, 'render_control' ), 'post', 'side', 'high' );
	}

	/**
	 * Renders the control in the Classic Editor publish box.
	 *
	 * @param WP_Post $post Current article.
	 */
	public static function render_submit_box_control( WP_Post $post ): void {
		if ( 'post' !== $post->post_type || ! self::rendering_in_submit_box() ) {
			return;
		}

		echo '<div class="misc-pub-section hs-link-only">';
		self::render_control( $post );
		echo '</div>';
	}

	/**
	 * Renders the link-only checkbox and what it does.
	 *
	 * @param WP_Post $post Current article.
	 */
	public static function render_control( WP_Post $post ): void {
		wp_nonce_field( self::nonce_action( $post->ID ), self::NONCE_NAME );

		echo '<p><label for="hs_link_only">';
		echo '<input type="checkbox" id="hs_link_only" name="' . esc_attr( self::FIELD_NAME ) . '" value="1" aria-describedby="hs_link_only_help" ' . checked( '1' === get_post_meta( $post->ID, self::META_KEY, true ), true, false ) . '>';
		echo ' Только по ссылке';
		echo '</label></p>';
		echo '<p class="description" id="hs_link_only_help">Статья откроется по прямой ссылке, но не появится на главной, в лентах, разделах, поиске, RSS и карте сайта. Поисковики её не индексируют.</p>';
	}

	/**
	 * Saves the editor choice. Requests without the editor nonce (quick edit, REST, cron) leave it as is.
	 *
	 * @param int $post_id Article ID.
	 */
	public static function save_from_editor( $post_id ): void {
		$post_id = (int) $post_id;
		if (
			$post_id <= 0 ||
			! isset( $_POST[ self::NONCE_NAME ] ) ||
			'post' !== get_post_type( $post_id ) ||
			wp_is_post_autosave( $post_id ) ||
			wp_is_post_revision( $post_id )
		) {
			return;
		}

		$raw_nonce = wp_unslash( $_POST[ self::NONCE_NAME ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The scalar value is sanitized before verification.
		if ( ! is_string( $raw_nonce ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( $raw_nonce ), self::nonce_action( $post_id ) ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$wanted = false;
		if ( isset( $_POST[ self::FIELD_NAME ] ) ) {
			$raw_value = wp_unslash( $_POST[ self::FIELD_NAME ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with a fixed value below.
			if ( ! is_string( $raw_value ) || '1' !== sanitize_text_field( $raw_value ) ) {
				return;
			}
			$wanted = true;
		}

		self::set( $post_id, $wanted );
	}

	/**
	 * Stores the marker and rebuilds the ID list from post meta.
	 *
	 * Rebuilding instead of editing the stored list means two editors saving at
	 * the same moment cannot drop each other's article from it.
	 *
	 * @param int  $post_id Article ID.
	 * @param bool $link_only Whether the article is link-only.
	 */
	public static function set( int $post_id, bool $link_only ): void {
		if ( $link_only && '1' !== get_post_meta( $post_id, self::META_KEY, true ) ) {
			update_post_meta( $post_id, self::META_KEY, '1' );
		}
		if ( ! $link_only && '' !== get_post_meta( $post_id, self::META_KEY, true ) ) {
			delete_post_meta( $post_id, self::META_KEY );
		}

		self::rebuild();
	}

	/**
	 * Drops a deleted article from the ID list (its meta is already gone).
	 *
	 * @param int $post_id Deleted post ID.
	 */
	public static function forget( $post_id ): void {
		if ( self::is_link_only( (int) $post_id ) ) {
			self::rebuild();
		}
	}

	/**
	 * Labels link-only articles in the wp-admin post list.
	 *
	 * @param mixed $states Existing post states.
	 * @param mixed $post   Listed post.
	 * @return array<string, string>
	 */
	public static function post_states( $states, $post ): array {
		$states = is_array( $states ) ? $states : array();
		if ( $post instanceof WP_Post && self::is_link_only( $post->ID ) ) {
			$states['hs_link_only'] = 'По ссылке';
		}

		return $states;
	}

	/**
	 * Leaves link-only articles out of every public listing query.
	 *
	 * Lookups of one article (its URL, preview) stay untouched, so it keeps opening
	 * by its link. WP_Query ignores post__not_in once post__in is set, so lists of
	 * chosen IDs (TagDiv sort modes, search ranking) lose the IDs directly.
	 *
	 * @param mixed $query Query being prepared.
	 */
	public static function exclude_from_query( $query ): void {
		if ( ! $query instanceof WP_Query || ! self::hides_in_this_request() || self::is_direct_lookup( $query ) ) {
			return;
		}

		$ids = self::hidden_in_listings();
		if ( array() === $ids ) {
			return;
		}

		$post_in = $query->get( 'post__in' );
		if ( is_array( $post_in ) && array() !== $post_in ) {
			$kept = array_values( array_diff( array_map( 'intval', $post_in ), $ids ) );
			$query->set( 'post__in', array() === $kept ? array( 0 ) : $kept );
			return;
		}

		$existing = $query->get( 'post__not_in' );
		$existing = is_array( $existing ) ? array_map( 'intval', $existing ) : array();
		$query->set( 'post__not_in', array_values( array_unique( array_merge( $existing, $ids ) ) ) );
	}

	/**
	 * Keeps link-only articles out of previous/next article links.
	 *
	 * @param string $where WHERE clause of the adjacent-post query (table alias p).
	 */
	public static function exclude_from_adjacent( $where ): string {
		$where = (string) $where;
		$ids   = self::hidden_in_listings();
		if ( array() === $ids || ! self::hides_in_this_request() ) {
			return $where;
		}

		return $where . ' AND p.ID NOT IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
	}

	/**
	 * Marks link-only articles noindex for IndexPilot: head robots, sitemap and IndexNow.
	 *
	 * @param mixed $robots  Directives such as index, follow, noindex.
	 * @param mixed $context IndexPilot page context.
	 * @return mixed
	 */
	public static function indexpilot_robots( $robots, $context ) {
		if ( ! is_object( $context ) || ! isset( $context->type, $context->object_id ) || 'post' !== $context->type ) {
			return $robots;
		}

		if ( ! self::is_link_only( (int) $context->object_id ) ) {
			return $robots;
		}

		$follow = is_array( $robots ) && in_array( 'nofollow', $robots, true ) ? 'nofollow' : 'follow';

		return array( 'noindex', $follow );
	}

	/**
	 * Adds noindex to the article page itself, also when IndexPilot is not active.
	 *
	 * @param mixed $robots Robots directives.
	 * @return array<string, bool|string>
	 */
	public static function wp_robots( $robots ): array {
		$robots = is_array( $robots ) ? $robots : array();
		if ( ! is_singular( 'post' ) || ! self::is_link_only( (int) get_queried_object_id() ) ) {
			return $robots;
		}

		unset( $robots['index'] );
		$robots['noindex'] = true;
		if ( empty( $robots['nofollow'] ) ) {
			$robots['follow'] = true;
		}

		return $robots;
	}

	/**
	 * Keeps link-only articles out of the site search index.
	 *
	 * @param mixed $exclude Whether another rule already excludes the post.
	 * @param mixed $post    Post being indexed.
	 */
	public static function exclude_from_search_index( $exclude, $post ): bool {
		return (bool) $exclude || ( $post instanceof WP_Post && self::is_link_only( $post->ID ) );
	}

	/**
	 * Current link-only IDs. The option is a derived index of the post meta and is rebuilt if lost.
	 *
	 * @return int[]
	 */
	private static function ids(): array {
		if ( null !== self::$ids ) {
			return self::$ids;
		}

		$stored = get_option( self::OPTION, null );
		if ( is_array( $stored ) ) {
			self::$ids = self::clean( $stored );
			return self::$ids;
		}

		return self::rebuild();
	}

	/**
	 * Link-only IDs to leave out of listings: on an article's own page the article itself
	 * stays available to its page modules.
	 *
	 * @return int[]
	 */
	private static function hidden_in_listings(): array {
		$current = is_singular() ? (int) get_queried_object_id() : 0;

		return array_values( array_diff( self::ids(), array( $current ) ) );
	}

	/**
	 * Recomputes the ID list from post meta and stores it for later requests.
	 *
	 * @return int[]
	 */
	private static function rebuild(): array {
		global $wpdb;
		$found     = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'", self::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs only on editor saves or a lost option; WP_Query would re-enter this filter.
		self::$ids = self::clean( is_array( $found ) ? $found : array() );
		update_option( self::OPTION, self::$ids, true );

		return self::$ids;
	}

	/**
	 * Unique positive integer IDs in ascending order.
	 *
	 * @param array<int|string, mixed> $ids Raw IDs.
	 * @return int[]
	 */
	private static function clean( array $ids ): array {
		$clean = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		sort( $clean );

		return $clean;
	}

	/**
	 * Whether listings in this request are public: the front end always, AJAX and REST only for non-editors.
	 * WP-Cron and WP-CLI maintenance keeps seeing every article.
	 */
	private static function hides_in_this_request(): bool {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return false;
		}

		$rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		$ajax = wp_doing_ajax();
		if ( is_admin() && ! $ajax ) {
			return false;
		}

		if ( $rest || $ajax ) {
			return ! current_user_can( 'edit_posts' );
		}

		return true;
	}

	/**
	 * Whether a query looks up one post by ID or slug rather than listing posts.
	 *
	 * @param WP_Query $query Query being prepared.
	 */
	private static function is_direct_lookup( WP_Query $query ): bool {
		foreach ( array( 'p', 'page_id', 'name', 'pagename', 'attachment', 'attachment_id' ) as $var ) {
			$value = $query->get( $var );
			if ( '' !== $value && 0 !== $value && null !== $value && '0' !== $value ) {
				return true;
			}
		}

		return false;
	}

	/** Whether the current editor uses the Classic Editor publish box. */
	private static function rendering_in_submit_box(): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return true;
		}

		$screen = get_current_screen();

		return null === $screen || ! $screen->is_block_editor();
	}

	/**
	 * Article-specific nonce action.
	 *
	 * @param int $post_id Article ID.
	 */
	private static function nonce_action( int $post_id ): string {
		return self::NONCE_ACTION . '_' . $post_id;
	}
}

HS_Link_Only_Posts::boot();
