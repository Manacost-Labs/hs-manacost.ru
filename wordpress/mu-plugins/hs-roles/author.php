<?php
/**
 * Author workspace: users with `hs_author_workspace` (and without manage_options) see only
 * Записи, Колоды, Медиафайлы and Шорткоды, cannot open other admin screens and cannot delete anything.
 *
 * Menus are whitelisted by slug, never by label, so other plugins may rename items freely.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu, screen access, admin bar and deletion rules of the author workspace.
 */
final class HS_Roles_Author {

	/** Top-level menu slugs, in display order. */
	public const MENU = array( 'edit.php', 'unified-hs-plugins', 'upload.php', 'shortcodes-ultimate' );

	/**
	 * Allowed submenu slugs per top-level menu.
	 *
	 * @var array<string, list<string>>
	 */
	public const SUBMENU = array(
		'edit.php'            => array( 'edit.php', 'post-new.php' ),
		'unified-hs-plugins'  => array( 'edit.php?post_type=hs_deck', 'post-new.php?post_type=hs_deck' ),
		'upload.php'          => array( 'upload.php', 'media-new.php', 'hs-media-favorites' ),
		'shortcodes-ultimate' => array( 'shortcodes-ultimate' ),
		'profile.php'         => array( 'profile.php', 'hs-author-profile', 'hs-editor-stats' ),
	);

	/** Post types the author lists and creates. */
	public const POST_TYPES = array( 'post', 'hs_deck' );

	/** Admin files the author may open. Everything else is refused. */
	private const SCREENS = array( 'edit.php', 'post-new.php', 'post.php', 'upload.php', 'media-new.php', 'async-upload.php', 'media-upload.php', 'profile.php', 'revision.php', 'admin.php', 'admin-post.php' );

	/** Plugin pages (admin.php?page=…) the author may open. */
	public const SOURCE_PAGE = 'hs-author-source';

	/** Admin pages available in the author workspace. */
	private const PAGES = array( 'shortcodes-ultimate', self::SOURCE_PAGE );

	/** Deleting or moderating actions refused on any screen. */
	private const DELETE_ACTIONS = array( 'trash', 'untrash', 'delete', 'delete_all', 'spam', 'unspam' );

	/** Admin bar nodes kept for the author. */
	private const BAR = array( 'top-secondary', 'menu-toggle', 'my-account', 'user-actions', 'user-info', 'edit-profile', 'logout', 'site-name', 'view-site', 'new-content', 'new-post', 'new-media', 'new-hs_deck', 'edit', 'view', 'preview', 'archive', 'search' );

	/** Meta capabilities that edit or moderate comments. */
	private const COMMENT_CAPS = array( 'edit_comment', 'moderate_comment', 'moderate_comments' );

	/** `delete_*` capabilities that only revoke the user's own access keys on the profile screen. */
	private const DELETE_KEPT = array( 'delete_app_password', 'delete_app_passwords' );

	/** Capability the shortcodes gallery needs: the author writes posts. */
	public const SHORTCODES_CAPABILITY = 'edit_posts';

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'deny_deletion' ), PHP_INT_MAX, 3 );
		add_filter( 'map_meta_cap', array( self::class, 'deny_cross_author_edits' ), PHP_INT_MAX, 3 );
		// The shortcodes plugin registers its top-level page at admin_menu 0 and its settings at 20.
		add_action( 'admin_menu', array( self::class, 'open_shortcodes' ), -1 );
		add_action( 'admin_menu', array( self::class, 'close_shortcodes' ), 1 );
		add_action( 'admin_menu', array( self::class, 'menu' ), PHP_INT_MAX );
		add_filter( 'custom_menu_order', array( self::class, 'custom_order' ), PHP_INT_MAX );
		add_filter( 'menu_order', array( self::class, 'order' ), PHP_INT_MAX );
		add_action( 'admin_init', array( self::class, 'guard_screen' ), 1 );
		add_action( 'wp_before_admin_bar_render', array( self::class, 'admin_bar' ), PHP_INT_MAX );
	}

	/**
	 * Whether the user works in the author workspace. Administrators never do.
	 *
	 * @param int|null $user_id User; null for the current one. 0 (a visitor in user_can()) never applies.
	 */
	public static function applies( ?int $user_id = null ): bool {
		if ( null !== $user_id && $user_id <= 0 ) {
			return false;
		}
		$user = null === $user_id ? wp_get_current_user() : get_userdata( $user_id );
		if ( ! $user instanceof WP_User || ! $user->exists() ) {
			return false;
		}
		$caps = (array) $user->allcaps;
		return ! empty( $caps[ HS_Roles_Caps::WORKSPACE ] ) && empty( $caps[ HS_Roles_Caps::ACCESS ] );
	}

	/**
	 * Nothing is deleted or trashed (posts, decks, media, terms, users) and comments are not moderated,
	 * whatever capabilities a later edit of the role adds. Clearing a field (delete_*_meta) is editing and
	 * revoking own application passwords is profile care; both stay allowed.
	 *
	 * @param array<int, string> $caps    Primitive capabilities.
	 * @param string             $cap     Requested capability.
	 * @param int                $user_id User.
	 * @return array<int, string>
	 */
	public static function deny_deletion( $caps, $cap, $user_id ): array {
		$cap     = (string) $cap;
		$deletes = str_starts_with( $cap, 'delete_' ) && ! str_ends_with( $cap, '_meta' ) && ! in_array( $cap, self::DELETE_KEPT, true );
		if ( ( $deletes || in_array( $cap, self::COMMENT_CAPS, true ) ) && self::applies( (int) $user_id ) ) {
			return array( 'do_not_allow' );
		}
		return (array) $caps;
	}

	/**
	 * A role editor must not turn a restricted workspace into a cross-author editor.
	 *
	 * @param array<int, string> $caps    Primitive capabilities.
	 * @param string             $cap     Requested meta or primitive capability.
	 * @param int                $user_id User.
	 * @return array<int, string>
	 */
	public static function deny_cross_author_edits( array $caps, string $cap, int $user_id ): array {
		$cross_author = array( 'edit_others_posts', 'edit_others_hs_decks' );
		if ( ( in_array( $cap, $cross_author, true ) || array_intersect( $cross_author, $caps ) ) && self::applies( $user_id ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * «Шорткоды» for the author. The plugin gates its top-level page with `su/admin/capability`
	 * (manage_options by default); the filter is open only while that page registers (admin_menu 0),
	 * so the settings page registered at 20 keeps manage_options and guard_screen() refuses it anyway.
	 * Where the plugin already opens the page to edit_posts, the filter is simply unused.
	 */
	public static function open_shortcodes(): void {
		if ( self::applies() ) {
			add_filter( 'su/admin/capability', array( self::class, 'shortcodes_capability' ) );
		}
	}

	/** End of the shortcodes page registration. */
	public static function close_shortcodes(): void {
		remove_filter( 'su/admin/capability', array( self::class, 'shortcodes_capability' ) );
	}

	/** Capability of the shortcodes top-level page while it registers for the author. */
	public static function shortcodes_capability(): string {
		return self::SHORTCODES_CAPABILITY;
	}

	/** Keep only the whitelisted menus and submenus. */
	public static function menu(): void {
		if ( ! self::applies() ) {
			return;
		}
		global $menu, $submenu;
		foreach ( (array) $menu as $position => $item ) {
			if ( ! in_array( (string) ( $item[2] ?? '' ), self::MENU, true ) ) {
				unset( $menu[ $position ] );
			}
		}
		foreach ( array_keys( (array) $submenu ) as $parent ) {
			$allowed = self::SUBMENU[ $parent ] ?? array();
			foreach ( (array) $submenu[ $parent ] as $index => $item ) {
				if ( ! in_array( (string) ( $item[2] ?? '' ), $allowed, true ) ) {
					unset( $submenu[ $parent ][ $index ] );
				}
			}
		}
	}

	/**
	 * Enable the custom order for the author.
	 *
	 * @param bool $custom Current value.
	 */
	public static function custom_order( $custom ): bool {
		return self::applies() ? true : (bool) $custom;
	}

	/**
	 * Записи, Колоды, Медиафайлы, Шорткоды.
	 *
	 * @param array<int, string> $order Menu order.
	 * @return array<int, string>
	 */
	public static function order( $order ): array {
		return self::applies() ? self::MENU : (array) $order;
	}

	/** Dashboard goes to the posts list; any other screen outside the workspace is refused. */
	public static function guard_screen(): void {
		if ( ! self::applies() || wp_doing_ajax() ) {
			return;
		}
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of the requested screen.
		$verdict = self::verdict( (string) $pagenow, wp_unslash( $_REQUEST ) );
		if ( 'dashboard' === $verdict ) {
			wp_safe_redirect( admin_url( 'edit.php' ) );
			exit;
		}
		// Core update notices ask to «notify the site administrator»; the author cannot act on them.
		remove_action( 'admin_notices', 'update_nag', 3 );
		remove_action( 'admin_notices', 'maintenance_nag', 10 );
		if ( 'deny' === $verdict ) {
			wp_die(
				'<p>У роли «Автор» нет доступа к этому разделу.</p><p><a href="' . esc_url( admin_url( 'edit.php' ) ) . '">Перейти к записям</a></p>',
				'Нет доступа',
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Verdict for an admin file and its query: 'allow', 'deny' or 'dashboard'.
	 *
	 * @param string               $screen Admin file name.
	 * @param array<string, mixed> $query  Request parameters.
	 */
	public static function verdict( string $screen, array $query ): string {
		if ( 'index.php' === $screen ) {
			return 'dashboard';
		}
		if ( ! in_array( $screen, self::SCREENS, true ) ) {
			return 'deny';
		}
		$page = self::param( $query, 'page' );
		if ( 'admin.php' === $screen ) {
			return in_array( $page, self::pages(), true ) ? 'allow' : 'deny';
		}
		if ( 'upload.php' === $screen && 'hs-media-favorites' === $page && ! self::deletes( $query ) ) {
			return 'allow';
		}
		if ( 'profile.php' === $screen && in_array( $page, array( 'hs-author-profile', 'hs-editor-stats' ), true ) && ! self::deletes( $query ) ) {
			return 'allow';
		}
		if ( '' !== $page || self::deletes( $query ) ) {
			return 'deny';
		}
		$type = self::param( $query, 'post_type' );
		if ( in_array( $screen, array( 'edit.php', 'post-new.php' ), true ) && ! in_array( '' === $type ? 'post' : $type, self::POST_TYPES, true ) ) {
			return 'deny';
		}
		return 'allow';
	}

	/**
	 * Whether the request asks for a deleting action (row link or bulk action).
	 *
	 * @param array<string, mixed> $query Request parameters.
	 */
	private static function deletes( array $query ): bool {
		foreach ( array( 'action', 'action2' ) as $key ) {
			if ( in_array( self::param( $query, $key ), self::DELETE_ACTIONS, true ) ) {
				return true;
			}
		}
		return isset( $query['delete_all'] ) || isset( $query['delete_all2'] );
	}

	/**
	 * Scalar request parameter as a string.
	 *
	 * @param array<string, mixed> $query Request parameters.
	 * @param string               $key   Key.
	 */
	private static function param( array $query, string $key ): string {
		return isset( $query[ $key ] ) && is_scalar( $query[ $key ] ) ? (string) $query[ $key ] : '';
	}

	/**
	 * Plugin pages the author may open.
	 *
	 * @return list<string>
	 */
	private static function pages(): array {
		/**
		 * Filter plugin pages (admin.php?page=…) open to the author workspace.
		 *
		 * @param list<string> $pages Page slugs.
		 */
		return array_map( 'strval', (array) apply_filters( 'hs_roles_author_pages', self::PAGES ) );
	}

	/** Admin bar: profile, logout, site link, «Добавить» and the edit/view links only. */
	public static function admin_bar(): void {
		global $wp_admin_bar;
		if ( ! self::applies() || ! $wp_admin_bar instanceof WP_Admin_Bar ) {
			return;
		}
		foreach ( array_keys( (array) $wp_admin_bar->get_nodes() ) as $id ) {
			if ( ! in_array( (string) $id, self::BAR, true ) ) {
				$wp_admin_bar->remove_node( (string) $id );
			}
		}
	}
}
