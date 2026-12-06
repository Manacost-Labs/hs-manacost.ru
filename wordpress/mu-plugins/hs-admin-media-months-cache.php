<?php
/**
 * Plugin Name: HS Admin Media Months Cache
 * Description: Reuses core's media month list without repeating the attachment archive scan.
 * Version: 1.0.0
 *
 * @package HS_Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cache shared date pairs, never media permissions, URLs, HTML or translated labels.
 */
final class HS_Admin_Media_Months_Cache {

	private const TTL = 600;

	/**
	 * Cold core query awaiting capture (grid/modal mode).
	 *
	 * @var array{group:string,epoch:string,built_at:int}|null
	 */
	private static ?array $pending = null;

	/**
	 * Cold list-table months query awaiting capture (`upload.php` list mode).
	 *
	 * @var array{group:string,epoch:string,built_at:int}|null
	 */
	private static ?array $pending_list = null;

	/**
	 * Scope the two fixed keys to the database and site, including multisite switches.
	 *
	 * @return string
	 */
	private static function group(): string {
		global $wpdb;
		return 'hs_media_months_' . hash( 'sha256', 'v1' . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . "\0" . $wpdb->prefix );
	}

	/**
	 * An equal-priority provider has ambiguous ordering; leave its results uncached.
	 *
	 * @param string $hook     Core filter name.
	 * @param int    $priority Required priority.
	 * @return bool
	 */
	private static function sole( string $hook, int $priority ): bool {
		global $wp_filter;
		return isset( $wp_filter[ $hook ] ) && 1 === count( $wp_filter[ $hook ]->callbacks[ $priority ] ?? array() );
	}

	/**
	 * Core's placeholder unescaper is safe; custom SQL rewriting is not shared.
	 *
	 * @return bool
	 */
	private static function core_query(): bool {
		global $wpdb, $wp_filter;
		foreach ( $wp_filter['query']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( array( $wpdb, 'remove_placeholder_escape' ) !== $callback['function'] ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Validate raw SQL date strings and preserve their exact types and ordering.
	 *
	 * @param mixed $rows Core rows or cached pairs.
	 * @return array<int,array{year:string,month:string}>|null
	 */
	private static function pairs( $rows ): ?array {
		if ( ! is_array( $rows ) || ! $rows || count( $rows ) > 1200 ) {
			return null;
		}
		$pairs = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) && ! is_array( $row ) ) {
				return null;
			}
			$year  = is_object( $row ) ? ( $row->year ?? null ) : ( $row['year'] ?? null );
			$month = is_object( $row ) ? ( $row->month ?? null ) : ( $row['month'] ?? null );
			if ( ! is_string( $year ) || ! is_string( $month ) || ! preg_match( '/^[0-9]{1,4}$/D', $year ) || ! preg_match( '/^(?:[0-9]|1[0-2])$/D', $month ) ) {
				return null;
			}
			$pairs[] = array(
				'year'  => $year,
				'month' => $month,
			);
		}
		return $pairs;
	}

	/**
	 * A miss delegates SQL and error handling to installed WordPress core.
	 *
	 * @param mixed $months Existing provider's override, or null.
	 * @return mixed Existing override, fresh raw rows, or null for core.
	 */
	public static function months( $months ) {
		global $wpdb;
		self::$pending = null;
		if ( file_exists( WP_CONTENT_DIR . '/db.php' ) || 'wpdb' !== get_class( $wpdb ) || ! self::core_query() || null !== $months || ! is_admin() || ! current_user_can( 'upload_files' ) || ! wp_using_ext_object_cache()
			|| ! self::sole( 'media_library_months_with_files', PHP_INT_MAX ) || ! self::sole( 'media_view_settings', PHP_INT_MIN ) ) {
			return $months;
		}

		$group  = self::group();
		$values = wp_cache_get_multiple( array( 'epoch', 'payload' ), $group, true );
		$epoch  = self::ensure_epoch( $values['epoch'] ?? false, $group );
		if ( null === $epoch ) {
			return null;
		}

		$payload = $values['payload'];
		if ( is_array( $payload ) && ( $payload['epoch'] ?? null ) === $epoch && is_int( $payload['built_at'] ?? null ) ) {
			$age   = time() - $payload['built_at'];
			$pairs = self::pairs( $payload['pairs'] ?? null );
			if ( $age >= 0 && $age < self::TTL && null !== $pairs ) {
				return array_map( static fn ( array $pair ): object => (object) $pair, $pairs );
			}
		}
		self::$pending = array(
			'group'    => $group,
			'epoch'    => $epoch,
			'built_at' => time(),
		);
		return null;
	}

	/**
	 * Capture before user-specific settings filters and discard translated labels.
	 *
	 * @param mixed $settings Core media settings, unchanged.
	 * @return mixed
	 */
	public static function capture( $settings ) {
		$pending       = self::$pending;
		self::$pending = null;
		if ( ! is_array( $settings ) || null === $pending || self::group() !== $pending['group'] || ! self::sole( 'media_view_settings', PHP_INT_MIN ) ) {
			return $settings;
		}
		$pairs = self::pairs( $settings['months'] ?? null );
		if ( null !== $pairs ) {
			wp_cache_set(
				'payload',
				array(
					'epoch'    => $pending['epoch'],
					'built_at' => $pending['built_at'],
					'pairs'    => $pairs,
				),
				$pending['group'],
				self::TTL
			);
		}
		return $settings;
	}

	/**
	 * Short-circuits `WP_List_Table::months_dropdown('attachment')` on `upload.php` list mode.
	 *
	 * Reuses the exact same atomic Redis generation as grid mode without altering trash views.
	 *
	 * @param mixed  $months    Existing filter value (false for core query).
	 * @param string $post_type List-table post type.
	 * @return mixed
	 */
	public static function list_months( $months, $post_type = '' ) {
		global $wpdb;
		self::$pending_list = null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core reads post_status query arg identically in WP_List_Table::months_dropdown().
		$has_post_status = isset( $_GET['post_status'] );
		if ( 'attachment' !== $post_type || false !== $months || $has_post_status
			|| file_exists( WP_CONTENT_DIR . '/db.php' ) || 'wpdb' !== get_class( $wpdb ) || ! self::core_query()
			|| ! is_admin() || ! current_user_can( 'upload_files' ) || ! wp_using_ext_object_cache()
			|| ! self::sole( 'pre_months_dropdown_query', PHP_INT_MAX ) || ! self::sole( 'months_dropdown_results', PHP_INT_MIN ) ) {
			return $months;
		}

		$group  = self::group();
		$values = wp_cache_get_multiple( array( 'epoch', 'list_payload' ), $group, true );
		$epoch  = self::ensure_epoch( $values['epoch'] ?? false, $group );
		if ( null === $epoch ) {
			return false;
		}

		$payload = $values['list_payload'] ?? false;
		if ( is_array( $payload ) && ( $payload['epoch'] ?? null ) === $epoch && is_int( $payload['built_at'] ?? null ) ) {
			$age   = time() - $payload['built_at'];
			$pairs = self::pairs( $payload['pairs'] ?? null );
			if ( $age >= 0 && $age < self::TTL && null !== $pairs ) {
				return array_map( static fn ( array $pair ): object => (object) $pair, $pairs );
			}
		}

		self::$pending_list = array(
			'group'    => $group,
			'epoch'    => $epoch,
			'built_at' => time(),
		);
		return false;
	}

	/**
	 * Captures core's attachment months query result on `upload.php` list mode.
	 *
	 * @param mixed  $months    Months rows from core.
	 * @param string $post_type List-table post type.
	 * @return mixed
	 */
	public static function capture_list_months( $months, $post_type = '' ) {
		$pending            = self::$pending_list;
		self::$pending_list = null;
		if ( 'attachment' !== $post_type || null === $pending || self::group() !== $pending['group']
			|| ! self::sole( 'months_dropdown_results', PHP_INT_MIN ) ) {
			return $months;
		}
		$pairs = self::pairs( $months );
		if ( null !== $pairs ) {
			wp_cache_set(
				'list_payload',
				array(
					'epoch'    => $pending['epoch'],
					'built_at' => $pending['built_at'],
					'pairs'    => $pairs,
				),
				$pending['group'],
				self::TTL
			);
		}
		return $months;
	}

	/**
	 * Caches `get_available_post_mime_types('attachment')` on `upload.php` under the same epoch.
	 *
	 * Eliminates the ~50ms `SELECT DISTINCT post_mime_type` scan over 160k+ attachments.
	 *
	 * @param mixed  $mime_types Existing override, or null for core.
	 * @param string $type       Post type queried by core.
	 * @return mixed
	 */
	public static function mime_types( $mime_types, $type = 'attachment' ) {
		global $wpdb;
		if ( null !== $mime_types || 'attachment' !== $type
			|| file_exists( WP_CONTENT_DIR . '/db.php' ) || 'wpdb' !== get_class( $wpdb ) || ! self::core_query()
			|| ! is_admin() || ! current_user_can( 'upload_files' ) || ! wp_using_ext_object_cache()
			|| ! self::sole( 'pre_get_available_post_mime_types', PHP_INT_MAX ) ) {
			return $mime_types;
		}

		$group  = self::group();
		$values = wp_cache_get_multiple( array( 'epoch', 'mime_payload' ), $group, true );
		$epoch  = self::ensure_epoch( $values['epoch'] ?? false, $group );
		if ( null === $epoch ) {
			return null;
		}

		$payload = $values['mime_payload'] ?? false;
		if ( is_array( $payload ) && ( $payload['epoch'] ?? null ) === $epoch && is_int( $payload['built_at'] ?? null ) ) {
			$age   = time() - $payload['built_at'];
			$mimes = self::valid_mimes( $payload['mimes'] ?? null );
			if ( $age >= 0 && $age < self::TTL && null !== $mimes ) {
				return $mimes;
			}
		}

		$built_at = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Exact WordPress core query cached under atomic attachment generation.
		$queried = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_mime_type FROM %i WHERE post_type = %s AND post_mime_type != ''",
				$wpdb->posts,
				'attachment'
			)
		);
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$mimes = self::valid_mimes( $queried );
		if ( null !== $mimes ) {
			wp_cache_set(
				'mime_payload',
				array(
					'epoch'    => $epoch,
					'built_at' => $built_at,
					'mimes'    => $mimes,
				),
				$group,
				self::TTL
			);
			return $mimes;
		}

		return null;
	}

	/**
	 * Initializes or validates the atomic cache generation token.
	 *
	 * @param mixed  $epoch Current cached epoch value.
	 * @param string $group Cache group.
	 */
	private static function ensure_epoch( $epoch, string $group ): ?string {
		if ( ! is_string( $epoch ) || '' === $epoch ) {
			$candidate = bin2hex( random_bytes( 16 ) );
			if ( wp_cache_add( 'epoch', $candidate, $group ) ) {
				$epoch = $candidate;
			} else {
				$epoch = wp_cache_get( 'epoch', $group, true );
			}
		}
		return ( is_string( $epoch ) && '' !== $epoch ) ? $epoch : null;
	}

	/**
	 * Validates non-empty MIME type strings returned by core or cache.
	 *
	 * @param mixed $mimes Candidate list.
	 * @return list<string>|null
	 */
	private static function valid_mimes( $mimes ): ?array {
		if ( ! is_array( $mimes ) || count( $mimes ) > 500 ) {
			return null;
		}
		$clean = array();
		foreach ( $mimes as $mime ) {
			if ( ! is_string( $mime ) || '' === $mime || strlen( $mime ) > 128 ) {
				return null;
			}
			$clean[] = $mime;
		}
		return $clean;
	}

	/**
	 * Successful attachment mutations advance the generation before later hooks run.
	 *
	 * @return void
	 */
	public static function invalidate(): void {
		$group = self::group();
		if ( ! wp_cache_set( 'epoch', bin2hex( random_bytes( 16 ) ), $group ) ) {
			wp_cache_delete( 'epoch', $group );
		}
		wp_cache_delete( 'payload', $group );
		wp_cache_delete( 'list_payload', $group );
		wp_cache_delete( 'mime_payload', $group );
	}

	/**
	 * Core supplies the original post after successful deletion.
	 *
	 * @param mixed $post_id Unused deleted ID.
	 * @param mixed $post    Deleted post, when supplied by core.
	 * @return void
	 */
	public static function deleted( $post_id, $post = null ): void {
		unset( $post_id );
		if ( ! ( $post instanceof WP_Post ) || 'attachment' === $post->post_type ) {
			self::invalidate();
		}
	}

	/**
	 * Also cover attachments converted to other post types through wp_update_post().
	 *
	 * @param mixed $post_id Unused updated ID.
	 * @param mixed $after   Updated post, when supplied by core.
	 * @param mixed $before  Original post, when supplied by core.
	 * @return void
	 */
	public static function updated( $post_id, $after = null, $before = null ): void {
		unset( $post_id );
		if ( ! ( $before instanceof WP_Post ) || ! ( $after instanceof WP_Post ) || ( 'attachment' === $before->post_type && 'attachment' !== $after->post_type ) ) {
			self::invalidate();
		}
	}
}

add_filter( 'media_library_months_with_files', array( 'HS_Admin_Media_Months_Cache', 'months' ), PHP_INT_MAX );
add_filter( 'media_view_settings', array( 'HS_Admin_Media_Months_Cache', 'capture' ), PHP_INT_MIN );
add_filter( 'pre_months_dropdown_query', array( 'HS_Admin_Media_Months_Cache', 'list_months' ), PHP_INT_MAX, 2 );
add_filter( 'months_dropdown_results', array( 'HS_Admin_Media_Months_Cache', 'capture_list_months' ), PHP_INT_MIN, 2 );
add_filter( 'pre_get_available_post_mime_types', array( 'HS_Admin_Media_Months_Cache', 'mime_types' ), PHP_INT_MAX, 2 );
add_action( 'add_attachment', array( 'HS_Admin_Media_Months_Cache', 'invalidate' ), PHP_INT_MIN );
add_action( 'edit_attachment', array( 'HS_Admin_Media_Months_Cache', 'invalidate' ), PHP_INT_MIN );
add_action( 'deleted_post', array( 'HS_Admin_Media_Months_Cache', 'deleted' ), PHP_INT_MIN, 2 );
add_action( 'post_updated', array( 'HS_Admin_Media_Months_Cache', 'updated' ), PHP_INT_MIN, 3 );
