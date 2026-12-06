<?php
/**
 * Capability catalogue: names, areas and the full list the roles screen can grant.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Capabilities the plugin owns and the catalogue shown on the roles screen.
 */
final class HS_Roles_Caps {

	/** Version of the plugin's scripts and styles. */
	public const ASSETS = '1.0.0';

	/** Opens «Пользователи → Роли»; administrators always keep it. */
	public const ACCESS = 'manage_options';

	/** Marker of the restricted author workspace (menu, own items, no deletion). */
	public const WORKSPACE = 'hs_author_workspace';

	/** Without it a saved deck always lands in the hidden pool, never in the deck feed. */
	public const FEED = 'hs_deck_publish_to_feed';

	/**
	 * Administrator capabilities the screen never removes. The feed capability is here so an unticked
	 * box never leaves the administrator role without it.
	 */
	public const ADMIN_LOCKED = array( 'manage_options', 'promote_users', 'edit_users', 'list_users', self::FEED );

	/** WordPress built-in role slugs (for display classification). */
	public const BUILTIN_ROLES = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );

	/** Essential site roles that can never be deleted or pruned. */
	public const PROTECTED_ROLES = array( 'administrator', 'author', 'teamplanner_publisher' );

	/** Values that are never real capabilities. */
	private const RESERVED = array( 'do_not_allow', 'exist' );

	/**
	 * Area of a capability.
	 *
	 * @param string $cap Capability.
	 */
	public static function group_of( string $cap ): string {
		foreach ( HS_Roles_Labels::CORE as $group => $caps ) {
			if ( in_array( $cap, $caps, true ) ) {
				return $group;
			}
		}
		if ( str_contains( $cap, 'hs_deck' ) ) {
			return 'decks';
		}
		if ( str_contains( $cap, 'wpdiscuz' ) || str_contains( $cap, 'comment' ) ) {
			return 'comments';
		}
		foreach ( HS_Roles_Labels::PREFIX_GROUPS as $prefix => $group ) {
			if ( str_starts_with( $cap, $prefix ) ) {
				return $group;
			}
		}
		return 'plugins';
	}

	/**
	 * Plain Russian name. Third-party capabilities get the plugin name and a readable remainder.
	 *
	 * @param string $cap Capability.
	 */
	public static function label( string $cap ): string {
		if ( isset( HS_Roles_Labels::LABELS[ $cap ] ) ) {
			return HS_Roles_Labels::LABELS[ $cap ];
		}
		$deck = self::deck_labels();
		if ( isset( $deck[ $cap ] ) ) {
			return $deck[ $cap ];
		}
		foreach ( HS_Roles_Labels::PREFIXES as $prefix => $name ) {
			if ( str_starts_with( $cap, $prefix ) ) {
				return $name . self::humanize( substr( $cap, strlen( $prefix ) ) );
			}
		}
		return 'Право плагина: ' . self::humanize( $cap );
	}

	/**
	 * Deck capability names from the deck plugin when it is loaded.
	 *
	 * @return array<string, string>
	 */
	private static function deck_labels(): array {
		$source = array( 'Unified_HS_Capabilities', 'all_capability_labels' );
		if ( ! class_exists( 'Unified_HS_Capabilities' ) || ! is_callable( $source ) ) {
			return array();
		}
		return array_map( 'strval', (array) call_user_func( $source ) );
	}

	/**
	 * Readable remainder of a technical name.
	 *
	 * @param string $text Remainder.
	 */
	private static function humanize( string $text ): string {
		$text = trim( str_replace( array( '_', '/' ), array( ' ', ' / ' ), $text ) );
		return '' === $text ? '—' : $text;
	}

	/**
	 * Whether a string can be a capability (not a reserved meta value).
	 *
	 * @param string $cap Capability.
	 */
	public static function is_real( string $cap ): bool {
		return '' !== $cap && ! in_array( $cap, self::RESERVED, true );
	}

	/**
	 * Every capability the screen can grant: present in any role, core names, owned names,
	 * deck capabilities and capabilities of custom post types and taxonomies.
	 *
	 * @return list<string>
	 */
	public static function universe(): array {
		$caps = array();
		foreach ( wp_roles()->roles as $role ) {
			foreach ( array_keys( (array) ( $role['capabilities'] ?? array() ) ) as $cap ) {
				$caps[ (string) $cap ] = true;
			}
		}
		foreach ( HS_Roles_Labels::CORE as $group_caps ) {
			$caps += array_fill_keys( $group_caps, true );
		}
		$caps += array_fill_keys( array( self::FEED ), true );
		$caps += array_fill_keys( array_keys( self::deck_labels() ), true );
		foreach ( self::object_caps() as $cap ) {
			$caps[ $cap ] = true;
		}
		$caps = array_filter(
			array_map( 'strval', array_keys( $caps ) ),
			array( self::class, 'is_real' )
		);
		sort( $caps, SORT_STRING );
		return $caps;
	}

	/**
	 * Primitive capabilities of custom post types and taxonomies (core types are already listed).
	 *
	 * @return list<string>
	 */
	private static function object_caps(): array {
		$caps    = array();
		$objects = array_merge(
			array_values( get_post_types( array( '_builtin' => false ), 'objects' ) ),
			array_values( get_taxonomies( array( '_builtin' => false ), 'objects' ) )
		);
		foreach ( $objects as $object ) {
			foreach ( (array) $object->cap as $key => $cap ) {
				if ( ! in_array( $key, array( 'edit_post', 'read_post', 'delete_post' ), true ) && is_string( $cap ) ) {
					$caps[] = $cap;
				}
			}
		}
		return $caps;
	}

	/**
	 * Catalogue of a role for the editor: groups in screen order, each with its rows.
	 *
	 * @param array<int|string, bool> $role_caps Stored capabilities of the role.
	 * @param string                  $slug      Role slug.
	 * @return array<string, list<array{cap: string, label: string, on: bool, denied: bool, locked: bool}>>
	 */
	public static function catalogue( array $role_caps, string $slug ): array {
		$groups = array_fill_keys( array_keys( HS_Roles_Labels::GROUPS ), array() );
		$locked = 'administrator' === $slug ? self::ADMIN_LOCKED : array();
		foreach ( self::universe() as $cap ) {
			$value                              = $role_caps[ $cap ] ?? null;
			$groups[ self::group_of( $cap ) ][] = array(
				'cap'    => $cap,
				'label'  => self::label( $cap ),
				'on'     => ! empty( $value ),
				'denied' => false === $value,
				'locked' => in_array( $cap, $locked, true ),
			);
		}
		foreach ( $groups as $group => $rows ) {
			usort( $rows, array( self::class, 'compare_rows' ) );
			$groups[ $group ] = $rows;
		}
		return array_filter( $groups );
	}

	/**
	 * Core capabilities keep their curated order; the rest are sorted by name.
	 *
	 * @param array{cap: string} $a Row.
	 * @param array{cap: string} $b Row.
	 */
	private static function compare_rows( array $a, array $b ): int {
		$order = array_flip( array_merge( ...array_values( HS_Roles_Labels::CORE ) ) );
		$left  = $order[ $a['cap'] ] ?? PHP_INT_MAX;
		$right = $order[ $b['cap'] ] ?? PHP_INT_MAX;
		return $left === $right ? strnatcmp( $a['cap'], $b['cap'] ) : $left <=> $right;
	}
}
