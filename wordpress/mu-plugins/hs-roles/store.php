<?php
/**
 * Role changes through WP_Roles: create, clone, rename, capabilities, delete, with the lockout guard.
 *
 * Roles live in the `{prefix}user_roles` option, the same storage Members used, so roles and
 * capabilities survive the plugin removal unchanged.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validated role writes. Every public write returns a WP_Error with a Russian message on refusal.
 */
final class HS_Roles_Store {

	/**
	 * Users per role, counted once per request.
	 *
	 * @var array<string, int>|null
	 */
	private static ?array $counts = null;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'user_has_cap', array( self::class, 'denied_caps_win' ), 10, 4 );
	}

	/**
	 * A user with several roles keeps a capability denied by any of them (the Members behaviour kept on removal).
	 *
	 * @param array<int|string, bool> $allcaps Capabilities of the user.
	 * @param array<int, string>      $caps    Requested primitive capabilities.
	 * @param array<int, mixed>       $args    has_cap arguments.
	 * @param WP_User                 $user    User.
	 * @return array<int|string, bool>
	 */
	public static function denied_caps_win( array $allcaps, array $caps, array $args, WP_User $user ): array {
		unset( $caps, $args );
		if ( count( (array) $user->roles ) < 2 ) {
			return $allcaps;
		}
		$roles = array();
		foreach ( (array) $user->roles as $slug ) {
			$roles[] = (array) ( wp_roles()->roles[ $slug ]['capabilities'] ?? array() );
		}
		foreach ( self::denied( $roles ) as $cap ) {
			$allcaps[ $cap ] = false;
		}
		return $allcaps;
	}

	/**
	 * Capabilities explicitly denied by any of the roles.
	 *
	 * @param list<array<int|string, bool>> $roles Capabilities of each role.
	 * @return list<string>
	 */
	public static function denied( array $roles ): array {
		$denied = array();
		foreach ( $roles as $caps ) {
			foreach ( $caps as $cap => $grant ) {
				if ( false === $grant ) {
					$denied[] = (string) $cap;
				}
			}
		}
		return array_values( array_unique( $denied ) );
	}

	/**
	 * Effective capabilities as WP_User builds them: roles in order (later wins), then user-level
	 * capabilities, then denials of any role when the user has several.
	 *
	 * @param list<array<int|string, bool>> $roles     Capabilities of each role of the user, in order.
	 * @param array<int|string, bool>       $user_caps Capabilities stored on the user (role names excluded).
	 * @return array<int|string, bool>
	 */
	public static function effective( array $roles, array $user_caps ): array {
		$all = array();
		foreach ( $roles as $caps ) {
			$all = array_replace( $all, $caps );
		}
		$all = array_replace( $all, $user_caps );
		if ( count( $roles ) > 1 ) {
			foreach ( self::denied( $roles ) as $cap ) {
				$all[ $cap ] = false;
			}
		}
		return $all;
	}

	/**
	 * Whether the user keeps access to the roles screen if role $slug gets $next.
	 *
	 * @param WP_User                  $user User making the change.
	 * @param string                   $slug Changed role.
	 * @param array<int|string, mixed> $next New capabilities of the role.
	 */
	public static function keeps_access( WP_User $user, string $slug, array $next ): bool {
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return true;
		}
		$roles = array();
		foreach ( (array) $user->roles as $role ) {
			$roles[] = $role === $slug ? $next : (array) ( wp_roles()->roles[ $role ]['capabilities'] ?? array() );
		}
		$own = array_diff_key( (array) $user->caps, wp_roles()->roles );
		$all = self::effective( $roles, $own );
		return ! empty( $all[ HS_Roles_Caps::ACCESS ] );
	}

	/**
	 * Next capability map: explicit denials are kept, granted list replaces the rest. A capability
	 * that stays ticked keeps its stored truthy value (1, '1', true), so a save changes only what changed.
	 *
	 * @param array<int|string, mixed> $current Stored capabilities.
	 * @param array<int, string>       $granted Capabilities ticked on the screen.
	 * @return array<string, mixed>
	 */
	public static function next_caps( array $current, array $granted ): array {
		$next = array();
		foreach ( $current as $cap => $grant ) {
			if ( false === $grant && ! in_array( (string) $cap, $granted, true ) ) {
				$next[ (string) $cap ] = false;
			}
		}
		foreach ( $granted as $cap ) {
			$next[ $cap ] = empty( $current[ $cap ] ) ? true : $current[ $cap ];
		}
		return $next;
	}

	/**
	 * Validate a new role slug.
	 *
	 * @param string             $slug     Proposed slug (already lower-case).
	 * @param array<int, string> $existing Existing role slugs.
	 * @param array<int, string> $caps     Known capabilities: a role named like one would grant it.
	 */
	public static function slug_error( string $slug, array $existing, array $caps ): string {
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{1,49}$/', $slug ) ) {
			return 'Идентификатор: от 2 до 50 символов, латинские буквы, цифры, дефис и подчёркивание, начинается с буквы.';
		}
		if ( in_array( $slug, $existing, true ) ) {
			return 'Роль с таким идентификатором уже есть.';
		}
		if ( in_array( $slug, $caps, true ) ) {
			return 'Идентификатор совпадает с названием права — выберите другой.';
		}
		return '';
	}

	/**
	 * Validate a display name.
	 *
	 * @param string $name Name.
	 */
	public static function name_error( string $name ): string {
		$length = mb_strlen( $name );
		return ( $length < 2 || $length > 60 ) ? 'Название: от 2 до 60 символов.' : '';
	}

	/**
	 * Users per role.
	 *
	 * @return array<string, int>
	 */
	public static function counts(): array {
		if ( null === self::$counts ) {
			$users        = count_users();
			self::$counts = array_map( 'intval', $users['avail_roles'] );
		}
		return self::$counts;
	}

	/** Reset the per-request user-count cache after bulk role changes. */
	public static function reset_counts(): void {
		self::$counts = null;
	}

	/**
	 * Why a role cannot be deleted, or '' when it can.
	 *
	 * Essential roles (`administrator`, `author`, `teamplanner_publisher`), any role with assigned
	 * users, and the default registration role (only when open registration is enabled) are kept.
	 *
	 * @param string $slug Role.
	 */
	public static function delete_blocker( string $slug ): string {
		if ( ! wp_roles()->is_role( $slug ) ) {
			return 'Роль не найдена.';
		}
		if ( in_array( $slug, HS_Roles_Caps::PROTECTED_ROLES, true ) ) {
			return in_array( $slug, HS_Roles_Caps::BUILTIN_ROLES, true )
				? 'Встроенную обязательную роль удалить нельзя.'
				: 'Обязательную роль сайта удалить нельзя.';
		}
		if ( ! empty( get_option( 'users_can_register' ) ) && get_option( 'default_role' ) === $slug ) {
			return 'Эта роль назначается новым пользователям по умолчанию при открытой регистрации.';
		}
		$users = self::counts()[ $slug ] ?? 0;
		return $users > 0 ? sprintf( 'У роли есть пользователи (%d). Сначала смените им роль.', $users ) : '';
	}

	/**
	 * Create a role, optionally with the capabilities of another one.
	 *
	 * @param string $slug Slug.
	 * @param string $name Display name.
	 * @param string $from Source role for a clone, or ''.
	 * @return true|WP_Error
	 */
	public static function create( string $slug, string $name, string $from ) {
		$error = self::name_error( $name );
		if ( '' === $error ) {
			$error = self::slug_error( $slug, array_keys( wp_roles()->roles ), HS_Roles_Caps::universe() );
		}
		if ( '' === $error && '' !== $from && ! wp_roles()->is_role( $from ) ) {
			$error = 'Роль для копирования прав не найдена.';
		}
		if ( '' !== $error ) {
			return new WP_Error( 'hs_roles_invalid', $error );
		}
		$caps         = '' === $from ? array( 'read' => true ) : (array) wp_roles()->roles[ $from ]['capabilities'];
		self::$counts = null;
		return null === add_role( $slug, $name, $caps ) ? new WP_Error( 'hs_roles_exists', 'Роль с таким идентификатором уже есть.' ) : true;
	}

	/**
	 * Rename and set capabilities of a role in one write.
	 *
	 * @param string             $slug    Role.
	 * @param string             $name    New display name.
	 * @param array<int, string> $granted Ticked capabilities from the screen.
	 * @param array<int, string> $added   New capability names typed by hand (already sanitised).
	 * @param WP_User            $actor   User saving the role.
	 * @return array{added: int, removed: int}|WP_Error
	 */
	public static function save( string $slug, string $name, array $granted, array $added, WP_User $actor ) {
		$roles = wp_roles();
		if ( ! $roles->is_role( $slug ) ) {
			return new WP_Error( 'hs_roles_missing', 'Роль не найдена.' );
		}
		$error = self::name_error( $name );
		if ( '' !== $error ) {
			return new WP_Error( 'hs_roles_invalid', $error );
		}
		$known   = array_flip( HS_Roles_Caps::universe() );
		$granted = array_values( array_unique( array_merge( array_filter( $granted, static fn( $cap ) => isset( $known[ $cap ] ) ), $added ) ) );
		if ( 'administrator' === $slug && array_diff( HS_Roles_Caps::ADMIN_LOCKED, $granted ) ) {
			return new WP_Error( 'hs_roles_locked', 'У администратора нельзя снять права ' . implode( ', ', HS_Roles_Caps::ADMIN_LOCKED ) . '.' );
		}
		$current = (array) $roles->roles[ $slug ]['capabilities'];
		$next    = self::next_caps( $current, $granted );
		if ( ! self::keeps_access( $actor, $slug, $next ) ) {
			return new WP_Error( 'hs_roles_lockout', 'После такого изменения вы потеряете доступ к управлению ролями (право manage_options). Изменение не сохранено.' );
		}
		$result = array(
			'added'   => count( array_diff_key( array_filter( $next ), array_filter( $current ) ) ),
			'removed' => count( array_diff_key( array_filter( $current ), array_filter( $next ) ) ),
		);
		self::write( $slug, $name, $next );
		return $result;
	}

	/**
	 * Delete a role that has no users and is not built in.
	 *
	 * @param string $slug Role.
	 * @return true|WP_Error
	 */
	public static function delete( string $slug ) {
		$blocker = self::delete_blocker( $slug );
		if ( '' !== $blocker ) {
			return new WP_Error( 'hs_roles_delete', $blocker );
		}
		remove_role( $slug );
		self::$counts = null;
		return true;
	}

	/**
	 * Store name and capabilities of one role with a single option write.
	 *
	 * @param string               $slug Role.
	 * @param string               $name Display name.
	 * @param array<string, mixed> $caps Capabilities.
	 */
	public static function write( string $slug, string $name, array $caps ): void {
		$roles                                 = wp_roles();
		$roles->roles[ $slug ]['name']         = $name;
		$roles->roles[ $slug ]['capabilities'] = $caps;
		self::persist();
	}

	/** Persist WP_Roles to its option and rebuild the role objects. */
	public static function persist(): void {
		$roles = wp_roles();
		if ( $roles->use_db ) {
			update_option( $roles->role_key, $roles->roles );
		}
		$roles->for_site();
	}
}
