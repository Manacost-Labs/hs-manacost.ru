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

	public const VERSION = '1';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_run' ), 20 );
	}

	/** Apply the defaults when the stored marker differs. One autoloaded option read otherwise. */
	public static function maybe_run(): void {
		if ( self::VERSION !== get_option( self::OPTION ) ) {
			self::run();
		}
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

	/** Write the defaults with one option update and store the marker. */
	public static function run(): void {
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
		update_option( self::OPTION, self::VERSION, true );
		// The signed-in user was loaded before init with the old role capabilities; this request
		// (the first one after the release) must already see the new ones.
		$user = wp_get_current_user();
		if ( $user->exists() ) {
			$user->get_role_caps();
		}
	}
}
