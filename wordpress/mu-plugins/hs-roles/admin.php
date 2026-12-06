<?php
/**
 * «Пользователи → Роли»: routing, form handling and the redirect from the old Members screens.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/view.php';
require_once __DIR__ . '/view-edit.php';

/**
 * Screen controller. Every write checks the capability and a purpose-specific nonce,
 * then redirects (POST/redirect/GET); a refused write re-renders the form with the entered values.
 */
final class HS_Roles_Admin {

	public const PAGE = 'hs-roles';

	/** Members screens that now open the own screen. */
	private const LEGACY_PAGES = array( 'roles', 'members', 'role-new', 'members-settings' );

	/**
	 * Error of the refused write, shown above the form.
	 *
	 * @var string
	 */
	public static string $error = '';

	/**
	 * Values of the refused write.
	 *
	 * @var array<string, mixed>
	 */
	public static array $posted = array();

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_menu', array( self::class, 'legacy_redirect' ), 0 );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array<string, string|int> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'users.php' ) );
	}

	/** Submenu under «Пользователи». */
	public static function menu(): void {
		$hook = add_users_page( 'Роли', 'Роли', HS_Roles_Caps::ACCESS, self::PAGE, array( HS_Roles_View::class, 'render' ) );
		if ( false !== $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/** Old bookmarks of the Members screens (admin.php?page=roles…) open «Пользователи → Роли». */
	public static function legacy_redirect(): void {
		global $pagenow;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect of an old URL.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'admin.php' !== $pagenow || ! in_array( $page, self::LEGACY_PAGES, true ) || class_exists( 'Members_Plugin' ) || ! current_user_can( HS_Roles_Caps::ACCESS ) ) {
			return;
		}
		$role = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		// phpcs:enable
		$args = array();
		if ( in_array( $page, array( 'members', 'role-new' ), true ) ) {
			$args['action'] = 'new';
		} elseif ( '' !== $role && wp_roles()->is_role( $role ) ) {
			$args['role'] = $role;
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/** Before output: styles, scripts and form handling. */
	public static function load(): void {
		if ( ! current_user_can( HS_Roles_Caps::ACCESS ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		wp_enqueue_style( 'hs-roles-admin', plugins_url( 'admin.css', __FILE__ ), array(), HS_Roles_Caps::ASSETS );
		wp_enqueue_script( 'hs-roles-admin', plugins_url( 'admin.js', __FILE__ ), array(), HS_Roles_Caps::ASSETS, true );
		if ( 'post' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; each handler verifies its own nonce first.
		$action = isset( $_POST['hs_roles_action'] ) ? sanitize_key( wp_unslash( $_POST['hs_roles_action'] ) ) : '';
		if ( 'create' === $action ) {
			self::handle_create();
		} elseif ( 'save' === $action ) {
			self::handle_save();
		} elseif ( 'delete' === $action ) {
			self::handle_delete();
		} elseif ( 'prune' === $action ) {
			self::handle_prune();
		} elseif ( 'restore_pruned' === $action ) {
			self::handle_restore_pruned();
		}
	}

	/** Create or clone a role. */
	private static function handle_create(): void {
		check_admin_referer( 'hs_roles_create' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$name = isset( $_POST['role_name'] ) ? sanitize_text_field( wp_unslash( $_POST['role_name'] ) ) : '';
		$slug = isset( $_POST['role_slug'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['role_slug'] ) ) ) : '';
		$from = isset( $_POST['role_from'] ) ? sanitize_key( wp_unslash( $_POST['role_from'] ) ) : '';
		// phpcs:enable
		$result = HS_Roles_Store::create( $slug, $name, $from );
		if ( is_wp_error( $result ) ) {
			self::refuse( $result, compact( 'name', 'slug', 'from' ) );
			return;
		}
		self::done(
			array(
				'role'   => $slug,
				'notice' => 'created',
			)
		);
	}

	/** Rename a role and save its capabilities. */
	private static function handle_save(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce below is bound to this role.
		$slug = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
		check_admin_referer( 'hs_roles_save_' . $slug );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$name = isset( $_POST['role_name'] ) ? sanitize_text_field( wp_unslash( $_POST['role_name'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value passes cap_value() and the capability catalogue in HS_Roles_Store::save().
		$granted = isset( $_POST['caps'] ) && is_array( $_POST['caps'] ) ? array_values( array_filter( array_map( array( self::class, 'cap_value' ), wp_unslash( $_POST['caps'] ) ) ) ) : array();
		$typed   = isset( $_POST['new_caps'] ) ? sanitize_text_field( wp_unslash( $_POST['new_caps'] ) ) : '';
		// phpcs:enable
		$added = self::typed_caps( $typed );
		if ( is_wp_error( $added ) ) {
			self::refuse( $added, compact( 'name', 'granted', 'typed' ) );
			return;
		}
		$result = HS_Roles_Store::save( $slug, $name, $granted, $added, wp_get_current_user() );
		if ( is_wp_error( $result ) ) {
			self::refuse( $result, compact( 'name', 'granted', 'typed' ) );
			return;
		}
		self::done(
			array(
				'role'    => $slug,
				'notice'  => 'saved',
				'added'   => $result['added'],
				'removed' => $result['removed'],
			)
		);
	}

	/** Delete a custom role without users. */
	private static function handle_delete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce below is bound to this role.
		$slug = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
		check_admin_referer( 'hs_roles_delete_' . $slug );
		$name   = translate_user_role( (string) ( wp_roles()->roles[ $slug ]['name'] ?? $slug ) );
		$result = HS_Roles_Store::delete( $slug );
		if ( is_wp_error( $result ) ) {
			self::refuse( $result, array() );
			return;
		}
		self::done(
			array(
				'notice'  => 'deleted',
				'deleted' => rawurlencode( $name ),
			)
		);
	}

	/** Prune all unused non-essential roles, saving a backup for 1-click restore. */
	private static function handle_prune(): void {
		check_admin_referer( 'hs_roles_prune' );
		$pruned = HS_Roles_Migration::prune_unused_roles();
		self::done(
			array(
				'notice' => 'pruned',
				'count'  => count( $pruned ),
			)
		);
	}

	/** Restore previously pruned roles from backup without overwriting existing ones. */
	private static function handle_restore_pruned(): void {
		check_admin_referer( 'hs_roles_restore_pruned' );
		$restored = HS_Roles_Migration::restore_pruned_roles();
		self::done(
			array(
				'notice' => 'restored',
				'count'  => count( $restored ),
			)
		);
	}

	/**
	 * A ticked capability: a string as sent, never trimmed into another name.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function cap_value( $value ): string {
		return is_string( $value ) && HS_Roles_Caps::is_real( $value ) && strlen( $value ) <= 191 ? $value : '';
	}

	/**
	 * Capabilities typed by hand: separated by spaces or commas, latin letters, digits and _.
	 * A name equal to a role slug is refused: WordPress reads such a key as a role, not a right.
	 *
	 * @param string $typed Field value.
	 * @return list<string>|WP_Error
	 */
	public static function typed_caps( string $typed ) {
		$caps  = array();
		$parts = preg_split( '/[\s,]+/', $typed, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( false === $parts ? array() : $parts as $cap ) {
			if ( ! preg_match( '/^[a-z][a-z0-9_]{1,63}$/', $cap ) || ! HS_Roles_Caps::is_real( $cap ) ) {
				return new WP_Error( 'hs_roles_typed', sprintf( 'Право «%s»: латинские строчные буквы, цифры и подчёркивание, от 2 до 64 символов.', $cap ) );
			}
			if ( wp_roles()->is_role( $cap ) ) {
				return new WP_Error( 'hs_roles_typed', sprintf( 'Право «%s» совпадает с идентификатором роли — выберите другое название.', $cap ) );
			}
			$caps[] = $cap;
		}
		return $caps;
	}

	/**
	 * Keep the refused values and the message for the re-rendered form.
	 *
	 * @param WP_Error             $error  Refusal.
	 * @param array<string, mixed> $posted Entered values.
	 */
	private static function refuse( WP_Error $error, array $posted ): void {
		self::$error  = $error->get_error_message();
		self::$posted = $posted;
	}

	/**
	 * Redirect after a successful write.
	 *
	 * @param array<string, string|int> $args Query arguments of the result.
	 */
	private static function done( array $args ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}
}
