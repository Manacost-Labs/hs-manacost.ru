<?php
/**
 * Captures related URLs before post/attachment deletion and purges them in batches after response.
 *
 * By PHP shutdown, permanently deleted posts and their term relationships no longer
 * exist in the database, so calling Cloudflare\APO\WordPress\Hooks::purgeCacheByRelevantURLs()
 * at shutdown would see get_post() === null and skip purging. Capturing URLs before
 * deletion and flushing unique chunks of 30 on shutdown preserves full edge invalidation
 * while making single and bulk deletes instantaneous.
 *
 * @package HSEditorCloudflareDeferredPurge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles pre-delete URL capture and batched post-response Cloudflare URL purging.
 */
final class HS_CF_Deleted_URL_Purger {
	private const CHUNK_SIZE = 30;

	/**
	 * Cloudflare's default cacheable static file extensions (mirrors Cloudflare\APO\WordPress\Hooks).
	 */
	private const CACHEABLE_EXTENSIONS = '7z csv gif midi png tif zip avi doc gz mkv ppt tiff zst avif docx ico mp3 pptx ttf apk dmg iso mp4 ps webm bin ejs jar ogg rar webp bmp eot jpg otf svg woff bz2 eps jpeg pdf svgz woff2 class exe js pict swf xls css flac mid pls tar xlsx';

	/**
	 * Optional test override for creating the Cloudflare API client context.
	 *
	 * @var callable|null
	 */
	private static $context_factory = null;

	/**
	 * Overrides the runtime context factory (used by unit tests).
	 *
	 * @param callable|null $factory Factory returning the Cloudflare purge context array or null.
	 * @return void
	 */
	public static function set_context_factory( ?callable $factory ): void {
		self::$context_factory = $factory;
	}

	/**
	 * Captures Cloudflare-relevant URLs for a post or attachment before DB deletion.
	 *
	 * @param int          $post_id Post or attachment ID.
	 * @param WP_Post|null $post    Post object if already resolved.
	 * @param object|null  $hooks   Registered Cloudflare Hooks instance.
	 * @return array<int, string> Filtered related URLs (empty for drafts, revisions, or private types).
	 */
	public static function capture_post_urls( int $post_id, ?WP_Post $post = null, ?object $hooks = null ): array {
		if ( $post_id <= 0 || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return array();
		}

		$post = $post instanceof WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return array();
		}

		// Never waste Cloudflare purges on drafts or unpublished private statuses.
		if ( ! in_array( $post->post_status, array( 'publish', 'trash', 'inherit' ), true ) ) {
			return array();
		}

		if ( 'inherit' === $post->post_status && 'attachment' !== $post->post_type ) {
			return array();
		}

		$post_type_object = get_post_type_object( $post->post_type );
		if ( ! $post_type_object instanceof WP_Post_Type || ! is_post_type_viewable( $post_type_object ) ) {
			return array();
		}

		$raw_urls = array();
		if ( null !== $hooks && is_callable( array( $hooks, 'getPostRelatedLinks' ) ) ) {
			$result = call_user_func( array( $hooks, 'getPostRelatedLinks' ), $post_id );
			if ( is_array( $result ) ) {
				$raw_urls = $result;
			}
		} else {
			$permalink = get_permalink( $post_id );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				$raw_urls[] = $permalink;
			}
			$raw_urls[] = home_url( '/' );
		}

		/** This filter is documented in wp-content/plugins/cloudflare/cloudflare.loader.php */
		$filtered = apply_filters( 'cloudflare_purge_by_url', $raw_urls, $post_id );
		if ( ! is_array( $filtered ) ) {
			return array();
		}

		$urls = array();
		foreach ( $filtered as $item ) {
			if ( is_string( $item ) && '' !== $item ) {
				$urls[] = $item;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Purges a deduplicated list of pre-captured URLs via Cloudflare's client API.
	 *
	 * @param array<int, string> $urls     Pre-captured URLs.
	 * @param array<int, int>    $post_ids Deleted post/attachment IDs for the cloudflare_purged_urls action.
	 * @return bool True when at least one purge batch succeeded.
	 */
	public static function purge_urls( array $urls, array $post_ids = array() ): bool {
		$urls = array_values( array_filter( array_unique( $urls ), 'is_string' ) );
		if ( empty( $urls ) ) {
			return false;
		}

		$context = self::build_context();
		if ( null === $context ) {
			return false;
		}

		$domain          = $context['domain'];
		$zone_tag        = $context['zone_tag'];
		$api             = $context['api'];
		$apo_enabled     = $context['apo_enabled'];
		$apo_device_type = $context['apo_device_type'];

		$urls = self::filter_urls_for_zone( $urls, $domain );
		if ( empty( $urls ) ) {
			return false;
		}

		$active_rules = is_callable( array( $api, 'getPageRules' ) ) ? call_user_func( array( $api, 'getPageRules' ), $zone_tag, 'active' ) : array();
		$has_override = self::page_rule_has_cache_everything( is_array( $active_rules ) ? $active_rules : array() );

		if ( ! $has_override ) {
			$urls = array_values( array_filter( $urls, array( __CLASS__, 'is_not_feed_url' ) ) );
		}

		if ( ! $has_override && ! $apo_enabled ) {
			$urls = array_values( array_filter( $urls, array( __CLASS__, 'has_cacheable_extension' ) ) );
		}

		$https_setting = is_callable( array( $api, 'getZoneSetting' ) ) ? call_user_func( array( $api, 'getZoneSetting' ), $zone_tag, 'always_use_https' ) : array();
		if ( is_array( $https_setting ) && ! empty( $https_setting['value'] ) && 'on' === $https_setting['value'] ) {
			$urls = array_values( array_filter( $urls, array( __CLASS__, 'is_https_url' ) ) );
		}

		if ( empty( $urls ) || ! is_callable( array( $api, 'zonePurgeFiles' ) ) ) {
			return false;
		}

		/** This action is documented in wp-content/plugins/cloudflare/src/WordPress/Hooks.php */
		do_action( 'cloudflare_purged_urls', $urls, $post_ids );

		$ok = false;
		foreach ( array_chunk( $urls, self::CHUNK_SIZE ) as $chunk ) {
			$purged = call_user_func( array( $api, 'zonePurgeFiles' ), $zone_tag, $chunk );
			$ok     = $ok || (bool) $purged;

			if ( $apo_device_type ) {
				$mobile_chunk = array_map( array( __CLASS__, 'to_mobile_purge_object' ), $chunk );
				$mobile_ok    = call_user_func( array( $api, 'zonePurgeFiles' ), $zone_tag, $mobile_chunk );
				$ok           = $ok || (bool) $mobile_ok;
			}
		}

		return $ok;
	}

	/**
	 * Builds the Cloudflare plugin runtime context without static vendor class imports.
	 *
	 * @return array{domain:string,zone_tag:string,api:object,apo_enabled:bool,apo_device_type:bool}|null
	 */
	private static function build_context(): ?array {
		if ( is_callable( self::$context_factory ) ) {
			return self::validate_context( call_user_func( self::$context_factory ) );
		}

		$plugin_cache    = self::is_cf_setting_enabled( 'plugin_specific_cache' );
		$apo_enabled     = self::is_cf_setting_enabled( 'automatic_platform_optimization' );
		$apo_device_type = self::is_cf_setting_enabled( 'automatic_platform_optimization_cache_by_device_type' );

		if ( ! $plugin_cache && ! $apo_enabled ) {
			return null;
		}

		$runtime = self::instantiate_cloudflare_runtime();
		if ( null === $runtime ) {
			return null;
		}

		$wp_api  = $runtime['wp_api'];
		$client  = $runtime['client'];
		$domains = is_callable( array( $wp_api, 'getDomainList' ) ) ? call_user_func( array( $wp_api, 'getDomainList' ) ) : array();
		if ( ! is_array( $domains ) || empty( $domains[0] ) || ! is_string( $domains[0] ) ) {
			return null;
		}

		$domain   = $domains[0];
		$zone_tag = is_callable( array( $client, 'getZoneTag' ) ) ? call_user_func( array( $client, 'getZoneTag' ), $domain ) : null;
		if ( ! is_string( $zone_tag ) || '' === $zone_tag ) {
			return null;
		}

		return array(
			'domain'          => $domain,
			'zone_tag'        => $zone_tag,
			'api'             => $client,
			'apo_enabled'     => $apo_enabled,
			'apo_device_type' => $apo_device_type,
		);
	}

	/**
	 * Instantiates Cloudflare plugin runtime objects without static vendor coupling.
	 *
	 * @return array{wp_api:object,client:object}|null
	 */
	private static function instantiate_cloudflare_runtime(): ?array {
		if ( ! defined( 'CLOUDFLARE_PLUGIN_DIR' ) ) {
			return null;
		}

		$config_path = rtrim( (string) CLOUDFLARE_PLUGIN_DIR, '/\\' ) . '/config.json';
		if ( ! is_readable( $config_path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local plugin config JSON.
		$config_json = file_get_contents( $config_path );
		if ( ! is_string( $config_json ) || '' === $config_json ) {
			return null;
		}

		$config = self::instantiate_runtime_class( 'Cloudflare\\APO\\Integration\\DefaultConfig', array( $config_json ) );
		if ( null === $config ) {
			return null;
		}

		$debug       = is_callable( array( $config, 'getValue' ) ) ? call_user_func( array( $config, 'getValue' ), 'debug' ) : false;
		$logger      = self::instantiate_runtime_class( 'Cloudflare\\APO\\Integration\\DefaultLogger', array( $debug ) );
		$data_store  = null !== $logger ? self::instantiate_runtime_class( 'Cloudflare\\APO\\WordPress\\DataStore', array( $logger ) ) : null;
		$wp_api      = null !== $data_store ? self::instantiate_runtime_class( 'Cloudflare\\APO\\WordPress\\WordPressAPI', array( $data_store ) ) : null;
		$integration = null !== $wp_api
			? self::instantiate_runtime_class( 'Cloudflare\\APO\\Integration\\DefaultIntegration', array( $config, $wp_api, $data_store, $logger ) )
			: null;
		$client      = null !== $integration ? self::instantiate_runtime_class( 'Cloudflare\\APO\\WordPress\\WordPressClientAPI', array( $integration ) ) : null;

		if ( null === $wp_api || null === $client ) {
			return null;
		}

		return array(
			'wp_api' => $wp_api,
			'client' => $client,
		);
	}

	/**
	 * Instantiates a runtime third-party class via Reflection so first-party code has no static vendor coupling.
	 *
	 * @param string            $class_name Fully qualified class name without leading slash.
	 * @param array<int, mixed> $args       Constructor arguments.
	 * @return object|null
	 */
	private static function instantiate_runtime_class( string $class_name, array $args ): ?object {
		if ( ! class_exists( $class_name ) ) {
			return null;
		}

		try {
			$reflection = new ReflectionClass( $class_name );
			return $reflection->newInstanceArgs( $args );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * Validates a custom context array returned by the test factory.
	 *
	 * @param mixed $candidate Raw context value.
	 * @return array{domain:string,zone_tag:string,api:object,apo_enabled:bool,apo_device_type:bool}|null
	 */
	private static function validate_context( $candidate ): ?array {
		if ( ! is_array( $candidate )
			|| empty( $candidate['domain'] ) || ! is_string( $candidate['domain'] )
			|| empty( $candidate['zone_tag'] ) || ! is_string( $candidate['zone_tag'] )
			|| empty( $candidate['api'] ) || ! is_object( $candidate['api'] )
		) {
			return null;
		}

		return array(
			'domain'          => $candidate['domain'],
			'zone_tag'        => $candidate['zone_tag'],
			'api'             => $candidate['api'],
			'apo_enabled'     => ! empty( $candidate['apo_enabled'] ),
			'apo_device_type' => ! empty( $candidate['apo_device_type'] ),
		);
	}

	/**
	 * Reads a Cloudflare plugin boolean/string setting option.
	 *
	 * @param string $option_name Option name stored by Cloudflare DataStore.
	 * @return bool
	 */
	private static function is_cf_setting_enabled( string $option_name ): bool {
		$setting = get_option( $option_name, array() );
		if ( ! is_array( $setting ) || ! array_key_exists( 'value', $setting ) ) {
			return false;
		}

		$value = $setting['value'];
		return null !== $value && false !== $value && 'off' !== $value && 0 !== $value && '0' !== $value && '' !== $value;
	}

	/**
	 * Keeps only URLs whose host matches or is a subdomain of the configured zone domain.
	 *
	 * @param array<int, string> $urls   Candidate URLs.
	 * @param string             $domain Configured Cloudflare zone domain.
	 * @return array<int, string>
	 */
	private static function filter_urls_for_zone( array $urls, string $domain ): array {
		$domain = strtolower( ltrim( $domain, '.' ) );
		if ( '' === $domain ) {
			return array();
		}
		$kept = array();

		foreach ( $urls as $url ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( ! is_string( $host ) || '' === $host ) {
				continue;
			}
			$host = strtolower( $host );
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				$kept[] = $url;
			}
		}

		return $kept;
	}

	/**
	 * Checks whether any active page rule sets cache_level to cache_everything.
	 *
	 * @param array<int, mixed> $rules Active page rules.
	 * @return bool
	 */
	private static function page_rule_has_cache_everything( array $rules ): bool {
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['actions'] ) || ! is_array( $rule['actions'] ) ) {
				continue;
			}
			foreach ( $rule['actions'] as $action ) {
				if ( is_array( $action )
					&& ( $action['id'] ?? '' ) === 'cache_level'
					&& ( $action['value'] ?? '' ) === 'cache_everything'
				) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Filters out RSS/Atom feed paths when cache_everything is not active.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private static function is_not_feed_url( string $url ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return 1 !== preg_match( '/\/feed(?:\/(?:atom\/?|r(?:df|ss)\/?)?)?$/', $path );
	}

	/**
	 * Checks whether a URL ends with a Cloudflare default-cacheable extension.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private static function has_cacheable_extension( string $url ): bool {
		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		foreach ( explode( ' ', self::CACHEABLE_EXTENSIONS ) as $ext ) {
			if ( str_ends_with( $path, '.' . $ext ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks whether a URL uses HTTPS.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private static function is_https_url( string $url ): bool {
		return 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	}

	/**
	 * Formats a URL entry for Cloudflare APO Cache By Device Type mobile purge.
	 *
	 * @param string $url URL to purge on mobile.
	 * @return object
	 */
	private static function to_mobile_purge_object( string $url ): object {
		return (object) array(
			'url'     => $url,
			'headers' => (object) array(
				'CF-Device-Type' => 'mobile',
			),
		);
	}
}
