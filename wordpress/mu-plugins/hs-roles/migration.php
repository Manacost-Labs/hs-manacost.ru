<?php
/**
 * Versioned role defaults: the «Автор» role and the deck feed capability.
 *
 * The defaults are written once per VERSION (marker option `hs_roles_version`). Later edits on the
 * roles screen are never overwritten on ordinary requests; raising VERSION re-applies the defaults
 * on purpose, so a release that does it must say so.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One-time role defaults.
 */
final class HS_Roles_Migration {

	public const OPTION = 'hs_roles_version';

	public const VERSION = '2';

	/** Non-autoloaded backup of pruned unused role definitions for 1-click rollback. */
	public const PRUNE_BACKUP_OPTION = 'hs_roles_pruned_backup';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_run' ), 20 );
	}

	/** Apply pending versioned migrations when the stored marker differs. One autoloaded option read otherwise. */
	public static function maybe_run(): void {
		if ( self::VERSION !== get_option( self::OPTION ) ) {
			$stored = get_option( self::OPTION );
			self::run( is_string( $stored ) ? $stored : '' );
		}
	}

	/**
	 * Whether WordPress is running in the local integration environment.
	 *
	 * Disposable local test suites create fixture users with WordPress core roles (`editor`,
	 * `contributor`, `subscriber`), so automatic pruning skips `local` while staying directly
	 * callable for tests and manual operations.
	 */
	public static function is_local_environment(): bool {
		return function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();
	}

	/**
	 * Exact capabilities of «Автор»: own posts with publishing, own decks only into the hidden pool,
	 * uploads, and the restricted workspace. No delete_* capability and no third-party capability.
	 *
	 * @return array<string, bool>
	 */
	public static function author_caps(): array {
		return array_fill_keys(
			array(
				'read',
				'level_0',
				'level_1',
				'level_2',
				'edit_posts',
				'edit_published_posts',
				'publish_posts',
				'upload_files',
				'edit_hs_decks',
				'edit_published_hs_decks',
				'publish_hs_decks',
				'create_hs_decks',
				'assign_hs_deck_terms',
				HS_Roles_Caps::WORKSPACE,
			),
			true
		);
	}

	/**
	 * Roles that keep publishing decks to the feed: administrators, editors and every role that
	 * already publishes or imports decks, except roles with the author workspace.
	 *
	 * @param string                  $slug Role.
	 * @param array<int|string, bool> $caps Capabilities of the role.
	 */
	public static function keeps_feed( string $slug, array $caps ): bool {
		if ( 'author' === $slug || ! empty( $caps[ HS_Roles_Caps::WORKSPACE ] ) ) {
			return false;
		}
		return in_array( $slug, array( 'administrator', 'editor' ), true )
			|| ! empty( $caps['publish_hs_decks'] )
			|| ! empty( $caps['import_hs_decks'] );
	}

	/**
	 * Run versioned role migrations incrementally and store the marker.
	 *
	 * @param string $from_version Previously applied migration version, or '' for a fresh run.
	 */
	public static function run( string $from_version = '' ): void {
		if ( '' === $from_version || version_compare( $from_version, '1', '<' ) ) {
			self::apply_v1_defaults();
		}
		if ( ( '' === $from_version || version_compare( $from_version, '2', '<' ) ) && ! self::is_local_environment() ) {
			self::prune_unused_roles();
		}
		update_option( self::OPTION, self::VERSION, true );
		// The signed-in user was loaded before init with the old role capabilities; this request
		// (the first one after the release) must already see the new ones.
		$user = wp_get_current_user();
		if ( $user->exists() ) {
			$user->get_role_caps();
		}
	}

	/** Apply v1 defaults: the «Автор» role and the deck feed capability. */
	private static function apply_v1_defaults(): void {
		$roles = wp_roles();
		if ( ! isset( $roles->roles['author'] ) ) {
			$roles->roles['author'] = array(
				'name'         => 'Автор',
				'capabilities' => array(),
			);
		}
		$roles->roles['author']['name']         = 'Автор';
		$roles->roles['author']['capabilities'] = self::author_caps();
		foreach ( $roles->roles as $slug => $role ) {
			if ( self::keeps_feed( (string) $slug, (array) $role['capabilities'] ) ) {
				$roles->roles[ $slug ]['capabilities'][ HS_Roles_Caps::FEED ] = true;
			}
		}
		HS_Roles_Store::persist();
	}

	/**
	 * Role slugs that can currently be pruned: non-protected, zero users, and not an open default_role.
	 *
	 * @return list<string>
	 */
	public static function prunable_roles(): array {
		HS_Roles_Store::reset_counts();
		$prunable = array();
		foreach ( array_keys( wp_roles()->roles ) as $slug ) {
			$slug = (string) $slug;
			if ( '' === HS_Roles_Store::delete_blocker( $slug ) ) {
				$prunable[] = $slug;
			}
		}
		return $prunable;
	}

	/**
	 * Remove all unused non-essential roles, backing up their definitions for 1-click rollback.
	 *
	 * Never removes `administrator`, `author`, `teamplanner_publisher`, or any role with >= 1 user.
	 *
	 * @return list<string> Removed role slugs.
	 */
	public static function prune_unused_roles(): array {
		$prunable = self::prunable_roles();
		if ( empty( $prunable ) ) {
			return array();
		}
		$roles    = wp_roles();
		$existing = get_option( self::PRUNE_BACKUP_OPTION, array() );
		$backup   = is_array( $existing ) ? $existing : array();
		foreach ( $prunable as $slug ) {
			if ( isset( $roles->roles[ $slug ] ) ) {
				$backup[ $slug ] = array(
					'name'         => (string) ( $roles->roles[ $slug ]['name'] ?? $slug ),
					'capabilities' => (array) ( $roles->roles[ $slug ]['capabilities'] ?? array() ),
				);
				unset( $roles->roles[ $slug ] );
			}
		}
		update_option( self::PRUNE_BACKUP_OPTION, $backup, false );
		HS_Roles_Store::persist();
		HS_Roles_Store::reset_counts();
		return $prunable;
	}

	/**
	 * Backed-up role definitions that are currently absent and can be restored.
	 *
	 * @return array<string, array{name: string, capabilities: array<string, mixed>}>
	 */
	public static function pruned_backup(): array {
		$raw = get_option( self::PRUNE_BACKUP_OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$roles     = wp_roles();
		$available = array();
		foreach ( $raw as $slug => $definition ) {
			$slug = (string) $slug;
			if ( '' === $slug || $roles->is_role( $slug ) || ! is_array( $definition ) ) {
				continue;
			}
			$available[ $slug ] = array(
				'name'         => (string) ( $definition['name'] ?? $slug ),
				'capabilities' => is_array( $definition['capabilities'] ?? null ) ? $definition['capabilities'] : array(),
			);
		}
		return $available;
	}

	/**
	 * Restore all backed-up pruned roles without overwriting any role that already exists.
	 *
	 * @return list<string> Restored role slugs.
	 */
	public static function restore_pruned_roles(): array {
		$available = self::pruned_backup();
		if ( empty( $available ) ) {
			return array();
		}
		$roles    = wp_roles();
		$restored = array();
		foreach ( $available as $slug => $definition ) {
			$roles->roles[ $slug ] = $definition;
			$restored[]            = $slug;
		}
		HS_Roles_Store::persist();
		HS_Roles_Store::reset_counts();
		delete_option( self::PRUNE_BACKUP_OPTION );
		return $restored;
	}
}
