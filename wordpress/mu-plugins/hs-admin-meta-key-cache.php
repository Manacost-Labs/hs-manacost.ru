<?php
/**
 * Plugin Name: HS Admin Meta Key Cache
 * Description: Reuses the Custom Fields key dropdown without rescanning the postmeta archive.
 * Version: 1.1.0
 *
 * @package HS_Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cache only core's shared key names, never metadata values or editor HTML.
 */
final class HS_Admin_Meta_Key_Cache {

	private const GROUP         = 'hs_admin_meta_keys';
	private const DEFAULT_LIMIT = 30;
	private const TTL_SECONDS   = 10 * MINUTE_IN_SECONDS;

	/**
	 * Successful by-ID renames can remove public keys even when the new key is private.
	 *
	 * @var array<string, bool>
	 */
	private static array $pending_renames = array();

	/**
	 * Supply the same bounded key list that core would otherwise query.
	 *
	 * @param mixed $keys A preceding plugin's override, or null for core behavior.
	 * @return mixed Preserved override, cached key names, or null for core fallback.
	 */
	public static function keys( $keys ) {
		if ( null !== $keys || ! is_admin() ) {
			return $keys;
		}

		$limit = (int) apply_filters( 'postmeta_form_limit', self::DEFAULT_LIMIT );
		if ( $limit < 1 || $limit > 1000 ) {
			return null;
		}

		// A late fill belongs to the old generation if a write races this query.
		$last_changed = wp_cache_get_last_changed( self::GROUP );
		$cache_key    = 'v1:' . $limit . ':' . $last_changed;
		$cached       = wp_cache_get( $cache_key, self::GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Core has no key-list API; cache the exact meta_form() query without loading metadata values.
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key
				FROM $wpdb->postmeta
				WHERE meta_key NOT BETWEEN '_' AND '_z'
				HAVING meta_key NOT LIKE %s
				ORDER BY meta_key
				LIMIT %d",
				$wpdb->esc_like( '_' ) . '%',
				$limit
			)
		);
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		wp_cache_set( $cache_key, $keys, self::GROUP, self::TTL_SECONDS );
		if ( self::DEFAULT_LIMIT !== $limit ) {
			wp_cache_set( 'custom_limit:' . $last_changed, 1, self::GROUP, self::TTL_SECONDS );
		}
		return $keys;
	}

	/**
	 * Observe a possible rename without changing whether WordPress allows it.
	 *
	 * @param mixed        $check      Existing metadata API override.
	 * @param int          $meta_id    Metadata row ID.
	 * @param mixed        $meta_value Unused metadata value; never cached.
	 * @param string|false $meta_key   Proposed key, or false for a value-only update.
	 * @return mixed The existing metadata API override, unchanged.
	 */
	public static function track_rename( $check, $meta_id, $meta_value, $meta_key ) {
		unset( $meta_value );
		if ( null === $check && is_string( $meta_key ) ) {
			global $wpdb;
			self::$pending_renames[ $wpdb->postmeta . ':' . $meta_id ] = true;
		}
		return $check;
	}

	/**
	 * Invalidate on public meta insertion only when the key can enter the cached top-N list.
	 *
	 * High-churn public keys such as view counters (`post_views_*`) and existing deck fields
	 * (`code`, `evidence`, `enable_backlight`) cannot alter a full 30-key alphabetical prefix
	 * and must not force a 500ms scan of `wp_postmeta` on every `post.php` open.
	 *
	 * @param int|int[] $meta_id  Inserted row ID.
	 * @param int       $post_id  Unused post ID; core's key list is site-wide.
	 * @param string    $meta_key Inserted meta key.
	 * @return void
	 */
	public static function invalidate_added( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id, $post_id );
		if ( str_starts_with( $meta_key, '_' ) ) {
			return;
		}

		$cached = self::current_default_list();
		if ( null !== $cached && '' !== $meta_key ) {
			if ( in_array( $meta_key, $cached, true ) ) {
				return;
			}
			$last_key = $cached[ self::DEFAULT_LIMIT - 1 ];
			if ( self::sorts_strictly_after_uca( $meta_key, $last_key ) ) {
				return;
			}
		}

		wp_cache_set_last_changed( self::GROUP );
	}

	/**
	 * Invalidate on public meta deletion only when the deleted key could belong to the cached list.
	 *
	 * @param int|int[] $meta_id  Deleted row IDs.
	 * @param int       $post_id  Unused post ID; core's key list is site-wide.
	 * @param string    $meta_key Deleted meta key, or empty when all keys were deleted.
	 * @return void
	 */
	public static function invalidate( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id, $post_id );
		if ( str_starts_with( $meta_key, '_' ) ) {
			return;
		}

		$cached = self::current_default_list();
		if ( null !== $cached && self::is_plain_ascii( $meta_key ) && self::all_plain_ascii( $cached ) && ! self::contains_key_ci( $cached, $meta_key ) ) {
			return;
		}

		wp_cache_set_last_changed( self::GROUP );
	}

	/**
	 * Value updates, including public view counters, cannot change the key list.
	 *
	 * @param int $meta_id Successfully updated metadata row ID.
	 * @return void
	 */
	public static function invalidate_rename( $meta_id ): void {
		global $wpdb;
		$pending_key = $wpdb->postmeta . ':' . $meta_id;
		if ( isset( self::$pending_renames[ $pending_key ] ) ) {
			unset( self::$pending_renames[ $pending_key ] );
			wp_cache_set_last_changed( self::GROUP );
		}
	}

	/**
	 * Returns the currently cached full default-limit key list when no custom limit is active.
	 *
	 * @return list<string>|null
	 */
	private static function current_default_list(): ?array {
		$limit = (int) apply_filters( 'postmeta_form_limit', self::DEFAULT_LIMIT );
		if ( self::DEFAULT_LIMIT !== $limit ) {
			return null;
		}
		$last_changed = wp_cache_get( 'last_changed', self::GROUP );
		if ( ! is_string( $last_changed ) || '' === $last_changed ) {
			return null;
		}
		if ( false !== wp_cache_get( 'custom_limit:' . $last_changed, self::GROUP ) ) {
			return null;
		}
		$cached = wp_cache_get( 'v1:' . self::DEFAULT_LIMIT . ':' . $last_changed, self::GROUP );
		if ( ! is_array( $cached ) || self::DEFAULT_LIMIT !== count( $cached ) ) {
			return null;
		}
		$keys = array_values( array_filter( $cached, 'is_string' ) );
		return self::DEFAULT_LIMIT === count( $keys ) ? $keys : null;
	}

	/**
	 * Checks whether `$candidate` sorts strictly after `$last_key` under both ASCII and MySQL UCA collations.
	 *
	 * Requires both strings to be non-empty printable ASCII without whitespace and requires the first
	 * differing character to be ASCII alphanumeric (`[0-9A-Za-z]`) with strictly greater case-folded rank.
	 * Punctuation, whitespace and non-ASCII characters always fall back to invalidation.
	 *
	 * @param string $candidate Newly inserted meta key.
	 * @param string $last_key  Last key in the full cached top-30 list.
	 */
	private static function sorts_strictly_after_uca( string $candidate, string $last_key ): bool {
		if ( ! self::is_plain_ascii( $candidate ) || ! self::is_plain_ascii( $last_key ) ) {
			return false;
		}
		$min_len = min( strlen( $candidate ), strlen( $last_key ) );
		for ( $i = 0; $i < $min_len; ++$i ) {
			if ( $candidate[ $i ] === $last_key[ $i ] ) {
				continue;
			}
			if ( ! ctype_alnum( $candidate[ $i ] ) || ! ctype_alnum( $last_key[ $i ] ) ) {
				return false;
			}
			return ord( $candidate[ $i ] ) > ord( $last_key[ $i ] )
				&& ord( strtolower( $candidate[ $i ] ) ) > ord( strtolower( $last_key[ $i ] ) );
		}
		return false;
	}

	/**
	 * Checks whether a key consists solely of printable non-space ASCII characters.
	 *
	 * @param string $value Candidate meta key.
	 */
	private static function is_plain_ascii( string $value ): bool {
		return 1 === preg_match( '/^[\x21-\x7E]+$/', $value );
	}

	/**
	 * Checks whether every cached key consists solely of printable non-space ASCII characters.
	 *
	 * @param string[] $keys Cached key list.
	 */
	private static function all_plain_ascii( array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( ! self::is_plain_ascii( $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Case-insensitive ASCII membership check for validated plain-ASCII keys.
	 *
	 * @param string[] $keys   Cached keys.
	 * @param string   $needle Candidate meta key.
	 */
	private static function contains_key_ci( array $keys, string $needle ): bool {
		foreach ( $keys as $key ) {
			if ( 0 === strcasecmp( $key, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}

add_filter( 'postmeta_form_keys', array( 'HS_Admin_Meta_Key_Cache', 'keys' ), PHP_INT_MAX );
add_filter( 'update_post_metadata_by_mid', array( 'HS_Admin_Meta_Key_Cache', 'track_rename' ), PHP_INT_MAX, 4 );
add_action( 'added_post_meta', array( 'HS_Admin_Meta_Key_Cache', 'invalidate_added' ), 10, 3 );
add_action( 'updated_post_meta', array( 'HS_Admin_Meta_Key_Cache', 'invalidate_rename' ) );
add_action( 'deleted_post_meta', array( 'HS_Admin_Meta_Key_Cache', 'invalidate' ), 10, 3 );
