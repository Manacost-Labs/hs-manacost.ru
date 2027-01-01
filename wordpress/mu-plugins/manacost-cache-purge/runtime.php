<?php
/**
 * Runtime invalidation operations for Manacost Cache Purge.
 *
 * @package ManacostCachePurge
 */

defined( 'ABSPATH' ) || exit;

// Registered next to the methods, so a deployment never exposes one without the other.
add_action( 'hs_local_image_optimizer_sidecars_ready', array( 'Manacost_Cache_Purge', 'schedule_image_purge' ), 10, 2 );
add_action( 'manacost_cache_retry_edges', array( 'Manacost_Cache_Purge', 'retry_edges' ), 10, 2 );
add_action( 'manacost_cache_purge_images', array( 'Manacost_Cache_Purge', 'purge_images' ), 10, 2 );

/**
 * Provides bounded filesystem and remote cache invalidation operations.
 */
trait Manacost_Cache_Purge_Runtime {
	/**
	 * Purges changed static asset URLs on every regional edge after a deployment.
	 *
	 * Called only by the root deployment helper through WP-CLI, in batches of up to ten paths.
	 *
	 * @param string $batch Base64-encoded JSON list of site-relative asset paths.
	 * @throws RuntimeException When the batch, settings or any edge response is invalid.
	 */
	public static function ci_assets( string $batch ): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			throw new RuntimeException( 'CLI only' );
		}
		// Objects stay stdClass, so only a JSON array (never {"0": ...}) passes is_array().
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes the deployment helper's base64 JSON batch argument.
		$paths = json_decode( (string) base64_decode( $batch, true ), false, 16, JSON_THROW_ON_ERROR );
		if ( ! is_array( $paths ) || ! $paths || ! array_is_list( $paths ) || count( $paths ) > 10 ) {
			throw new RuntimeException( 'Invalid URL batch' );
		}
		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || str_contains( $path, '..' ) || ! preg_match( '~^/(?:wp-content/(?:mu-plugins|plugins|themes)/|pwa-icons/)[a-zA-Z0-9._/-]+\\.(?:js|css|woff2?|ttf|svg|ico)(?:\\?ver=[a-zA-Z0-9._-]+)?$~iD', $path ) ) {
				throw new RuntimeException( 'Invalid asset path' );
			}
		}
		$config = self::reverse_proxy_config();
		if ( empty( $config['endpoints'] ) || empty( $config['token'] ) || '' === $config['host'] ) {
			throw new RuntimeException( 'Invalid purge settings' );
		}
		$failed = false;
		foreach ( $config['endpoints'] as $endpoint ) {
			try {
				$response = self::post_reverse_proxy_purge( $endpoint, $config, '0', implode( "\n", $paths ) );
				if ( ! self::confirmed_targeted_purge( $response ) ) {
					$failed = true;
				}
			} catch ( Throwable $error ) {
				$failed = true;
			}
		}
		if ( $failed ) {
			throw new RuntimeException( 'Targeted edge purge failed' );
		}
	}

	/**
	 * Require confirmation that the edge invalidated only the requested URLs.
	 *
	 * @param array|WP_Error $response Edge response.
	 * @phpstan-param array{response:array{code:int},body:string}|WP_Error $response
	 */
	private static function confirmed_targeted_purge( $response ): bool {
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return ! empty( $body['ok'] ) && 'targeted' === ( $body['mode'] ?? '' );
	}

	/**
	 * Schedules a purge of images whose WebP/AVIF sidecars have just been created.
	 *
	 * Edges cache whatever format they fetched first, so a visitor who opened an
	 * image before its sidecars existed leaves the heavy original there for weeks.
	 *
	 * @param int                $attachment_id Attachment post ID.
	 * @param array<int, string> $files         Absolute source files that have sidecars.
	 * @return void
	 */
	public static function schedule_image_purge( int $attachment_id, array $files ): void {
		unset( $attachment_id );

		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( $uploads['basedir'] );
		$prefix  = trailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
		$paths   = array();
		foreach ( $files as $file ) {
			if ( str_starts_with( $file, $base ) ) {
				$paths[] = $prefix . substr( $file, strlen( $base ) );
			}
		}

		$config = self::reverse_proxy_config();
		if ( empty( $config['endpoints'] ) || empty( $config['token'] ) ) {
			return;
		}

		// Nginx on the origin remembers a missing sidecar for up to 120 seconds
		// (open_file_cache). An earlier purge would cache the original again.
		foreach ( array_chunk( self::safe_image_paths( $paths ), 10 ) as $batch ) {
			self::schedule_image_purge_batch( $batch, 0, 3 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Removes only the given images from every regional edge.
	 *
	 * An unreachable edge does not stop the others. The batch is repeated a
	 * bounded number of times; repeating it on a healthy edge is harmless.
	 *
	 * @param array<int, string> $paths   Site-relative image paths.
	 * @param int                $attempt Retry number.
	 * @return void
	 */
	public static function purge_images( array $paths, int $attempt = 0 ): void {
		$paths  = self::safe_image_paths( $paths );
		$config = self::reverse_proxy_config();
		// An empty URL list would be a full purge.
		if ( ! $paths || empty( $config['endpoints'] ) || empty( $config['token'] ) ) {
			return;
		}

		$failed = false;
		foreach ( $config['endpoints'] as $endpoint ) {
			// A burst of uploads must not wait for the same dead edge every time.
			$down_key = 'manacost_edge_down_' . md5( $endpoint );
			if ( get_transient( $down_key ) ) {
				$failed = true;
				continue;
			}
			try {
				$response = self::post_reverse_proxy_purge( $endpoint, $config, '0', implode( "\n", $paths ) );
			} catch ( Throwable $error ) {
				$response = null;
			}
			if ( null === $response || is_wp_error( $response ) ) {
				$failed = true;
				set_transient( $down_key, 1, 10 * MINUTE_IN_SECONDS );
				continue;
			}
			if ( ! self::confirmed_targeted_purge( $response ) ) {
				$failed = true;
			}
		}

		// Three attempts in total.
		if ( $failed && $attempt < 2 ) {
			self::schedule_image_purge_batch( $paths, $attempt + 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Schedules one batch in the background.
	 *
	 * @param array<int, string> $paths   Validated image paths.
	 * @param int                $attempt Retry number.
	 * @param int                $delay   Delay in seconds.
	 * @return void
	 */
	private static function schedule_image_purge_batch( array $paths, int $attempt, int $delay ): void {
		$args      = array( $paths, $attempt );
		$scheduler = Manacost_Background_Job::schedule(
			'manacost_cache_purge_images',
			$args,
			'manacost-cache',
			$delay,
			static fn( int $due ): bool => true === wp_schedule_single_event( $due, 'manacost_cache_purge_images', $args )
		);
		if ( null === $scheduler ) {
			self::store_purge_results(
				array(
					array(
						'name'    => 'Image purge',
						'status'  => 'failed',
						'message' => 'Could not schedule image purge',
					),
				),
				'images'
			);
		}
	}

	/**
	 * Keeps only JPEG/PNG uploads. Names stay decoded, as in the edge cache key.
	 *
	 * @param array<int, string> $paths Site-relative paths.
	 * @return array<int, string> Safe paths.
	 */
	private static function safe_image_paths( array $paths ): array {
		return array_values(
			array_filter(
				$paths,
				static fn ( string $path ): bool => ! str_contains( $path, '..' )
					&& 1 === preg_match( '~^/wp-content/uploads/[^\x00-\x20\x7F?#*\\\\]+\.(?:jpe?g|png)$~iD', $path )
			)
		);
	}

	/**
	 * Runs the periodic purge outside WordPress installation requests.
	 *
	 * @return void
	 */
	public static function run_scheduled_purge(): void {
		if ( wp_installing() ) {
			return;
		}

		self::run_purge_and_store_results( 'scheduled' );
	}

	/**
	 * Runs the asynchronous purge from the WordPress action hook.
	 *
	 * @param string $source Purge origin.
	 * @return void
	 */
	public static function run_async_purge_hook( string $source = 'auto' ): void {
		self::run_async_purge( $source );
	}

	/**
	 * Clears the configured WordPress object cache.
	 *
	 * @return string Step diagnostic.
	 */
	private static function purge_object_cache(): string {
		return 'not invalidated globally';
	}

	/**
	 * Clears only known local cache folders below the cache root.
	 *
	 * @param bool $keep_minified Preserve the same assets skipped by the WP Rocket API.
	 * @return string Step diagnostic.
	 */
	private static function purge_local_cache_folders( bool $keep_minified ): string {
		$cache_root = WP_CONTENT_DIR . '/cache';
		$folders    = array(
			'wp-rocket',
			'busting',
			'critical-css',
			'used-css',
			'background-css',
			'perfmatters',
			'autoptimize',
			'wpfc-minified',
			'tmp',
			'tmpWpfc',
			'page_enhanced',
		);

		if ( ! $keep_minified ) {
			$folders[] = 'min';
		}

		$removed = 0;

		foreach ( $folders as $folder ) {
			$path = $cache_root . '/' . $folder;
			if ( is_dir( $path ) ) {
				self::delete_path_contents( $path );
				++$removed;
			}
		}

		return $removed . ' folders cleaned';
	}

	/**
	 * Retry only failed edges still present in the trusted configuration.
	 *
	 * @param array<int,string> $targets Endpoint fingerprints, never raw URLs or credentials.
	 * @param int               $attempt Retry number.
	 */
	public static function retry_edges( array $targets, int $attempt ): void {
		if ( ! $targets || $attempt < 1 || $attempt > 2 || wp_installing() ) {
			return;
		}
		$results = array();
		self::run_step( $results, 'Reverse proxy cache', static fn(): string => self::purge_reverse_proxy_cache( $targets, $attempt ) );
		self::store_purge_results( $results, 'edge_retry' );
	}

	/**
	 * Purge each configured edge independently and report partial failure.
	 *
	 * @param array<int,string>|null $targets Endpoint fingerprints for a retry.
	 * @param int                    $attempt Zero on the first pass.
	 * @throws RuntimeException When any selected edge fails.
	 */
	private static function purge_reverse_proxy_cache( ?array $targets = null, int $attempt = 0 ): string {
		$config = self::reverse_proxy_config();
		if ( empty( $config['endpoints'] ) || empty( $config['token'] ) ) {
			return 'not configured';
		}

		$purged  = array();
		$failed  = array();
		$cluster = count( $config['endpoints'] ) > 1 ? '0' : '1';
		foreach ( $config['endpoints'] as $index => $endpoint ) {
			$key = hash( 'sha256', $endpoint );
			if ( null !== $targets && ! in_array( $key, $targets, true ) ) {
				continue;
			}
			try {
				$response = self::post_reverse_proxy_purge( $endpoint, $config, $cluster );
			} catch ( Throwable $error ) {
				// Do not expose transport messages or stop the other regions.
				$response = null;
			}
			if ( null === $response || is_wp_error( $response ) ) {
				$failed[ $index ] = $key;
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( $code < 200 || $code >= 300 || empty( $body['ok'] ) ) {
				$failed[ $index ] = $key;
				continue;
			}
			$purged[] = wp_parse_url( $endpoint, PHP_URL_HOST ) . ' removed ' . (int) ( $body['removed'] ?? 0 );
		}

		if ( $failed ) {
			$message = 'Failed edges (configuration indices): ' . implode( ', ', array_keys( $failed ) );
			if ( $attempt < 2 ) {
				$args     = array( array_values( $failed ), $attempt + 1 );
				$queue    = Manacost_Background_Job::schedule(
					'manacost_cache_retry_edges',
					$args,
					'manacost-cache',
					( $attempt + 1 ) * MINUTE_IN_SECONDS,
					static fn( int $due ): bool => true === wp_schedule_single_event( $due, 'manacost_cache_retry_edges', $args )
				);
				$message .= null === $queue ? '. Retry scheduling failed' : '. Retry queued';
			}
			throw new RuntimeException( esc_html( $message ) );
		}

		return implode( '; ', $purged );
	}

	/**
	 * Builds the proxy purge form; a full purge keeps its original fields without a URL list.
	 *
	 * @param array  $config Proxy configuration.
	 * @param string $cluster Cluster selector.
	 * @param string $urls Newline-separated site-relative paths for a targeted purge.
	 * @phpstan-param array{endpoints:array<int,string>,token:string,host:string,tls_host:string} $config
	 * @return array<string,string> Form fields.
	 */
	private static function reverse_proxy_purge_fields( array $config, string $cluster, string $urls ): array {
		$fields = array(
			'token'   => $config['token'],
			'cluster' => $cluster,
		);
		if ( '' !== $urls ) {
			$fields['urls'] = $urls;
		}

		return $fields;
	}

	/**
	 * Sends one proxy purge request while retaining TLS verification for IP endpoints.
	 *
	 * Proxy endpoints are intentionally stored as IP addresses so each regional edge
	 * is invalidated directly. Their certificate is issued to the configured TLS host,
	 * so cURL pins that hostname to the endpoint IP instead of disabling verification.
	 *
	 * @param string $endpoint Purge endpoint.
	 * @param array  $config Proxy configuration.
	 * @param string $cluster Cluster selector.
	 * @param string $urls Newline-separated site-relative paths; empty for a full purge.
	 * @phpstan-param array{endpoints:array<int,string>,token:string,host:string,tls_host:string} $config
	 * @return array{response:array{code:int},body:string}|WP_Error HTTP response.
	 * @throws RuntimeException When the endpoint cannot be safely addressed.
	 */
	private static function post_reverse_proxy_purge( string $endpoint, array $config, string $cluster, string $urls = '' ) {
		$endpoint_host = (string) wp_parse_url( $endpoint, PHP_URL_HOST );

		if ( ! filter_var( $endpoint_host, FILTER_VALIDATE_IP ) ) {
			return wp_remote_post(
				$endpoint,
				array(
					'timeout'   => 20,
					'sslverify' => true,
					'headers'   => array(
						'Host' => $config['host'],
					),
					'body'      => self::reverse_proxy_purge_fields( $config, $cluster, $urls ),
				)
			);
		}

		if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_setopt_array' ) || ! function_exists( 'curl_exec' ) ) {
			throw new RuntimeException( 'cURL is required to verify the regional proxy certificate' );
		}

		$tls_host = $config['tls_host'];
		if ( '' === $tls_host || ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/i', $tls_host ) ) {
			throw new RuntimeException( 'Reverse proxy TLS host is not configured' );
		}

		$scheme = strtolower( (string) wp_parse_url( $endpoint, PHP_URL_SCHEME ) );
		$path   = (string) wp_parse_url( $endpoint, PHP_URL_PATH );
		$query  = (string) wp_parse_url( $endpoint, PHP_URL_QUERY );
		$port   = (int) wp_parse_url( $endpoint, PHP_URL_PORT );
		$port   = $port > 0 ? $port : 443;

		if ( 'https' !== $scheme || '' === $path ) {
			throw new RuntimeException( 'Reverse proxy endpoint must use HTTPS and a path' );
		}

		$url = 'https://' . $tls_host . ( 443 === $port ? '' : ':' . $port ) . $path;
		if ( '' !== $query ) {
			$url .= '?' . $query;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- CURLOPT_RESOLVE pins verified TLS to the configured edge IP.
		$handle = curl_init( $url );
		if ( false === $handle ) {
			throw new RuntimeException( 'Reverse proxy cURL initialization failed' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- CURLOPT_RESOLVE is not available through wp_remote_post().
		curl_setopt_array(
			$handle,
			array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => http_build_query( self::reverse_proxy_purge_fields( $config, $cluster, $urls ) ),
				CURLOPT_HTTPHEADER     => array( 'Host: ' . $config['host'] ),
				CURLOPT_RESOLVE        => array( $tls_host . ':' . $port . ':' . $endpoint_host ),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 20,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
			)
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- See CURLOPT_RESOLVE rationale above.
		$body = curl_exec( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Reads only the HTTP response code.
		$code = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- Closes the direct edge request handle.
		curl_close( $handle );

		if ( ! is_string( $body ) ) {
			throw new RuntimeException( 'Reverse proxy request failed' );
		}

		return array(
			'response' => array( 'code' => $code ),
			'body'     => $body,
		);
	}

	/**
	 * Reads the reverse-proxy purge configuration from trusted runtime sources.
	 *
	 * @return array{endpoints:array<int,string>,token:string,host:string,tls_host:string} Proxy configuration.
	 */
	private static function reverse_proxy_config(): array {
		$domain      = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$bare_domain = preg_replace( '/^www\./', '', $domain );
		if ( null !== $bare_domain ) {
			$domain = $bare_domain;
		}

		$endpoints_value = defined( 'MANACOST_REVERSE_PROXY_PURGE_ENDPOINTS' )
			? (string) MANACOST_REVERSE_PROXY_PURGE_ENDPOINTS
			: self::first_nonempty_string(
				array(
					getenv( 'MANACOST_REVERSE_PROXY_PURGE_ENDPOINTS' ),
					get_option( 'manacost_reverse_proxy_purge_endpoints', '' ),
				)
			);

		$token = defined( 'MANACOST_REVERSE_PROXY_PURGE_TOKEN' )
			? (string) MANACOST_REVERSE_PROXY_PURGE_TOKEN
			: self::first_nonempty_string(
				array(
					getenv( 'MANACOST_REVERSE_PROXY_PURGE_TOKEN' ),
					get_option( 'manacost_reverse_proxy_purge_token', '' ),
				)
			);

		$host = defined( 'MANACOST_REVERSE_PROXY_PURGE_HOST' )
			? (string) MANACOST_REVERSE_PROXY_PURGE_HOST
			: self::first_nonempty_string(
				array(
					getenv( 'MANACOST_REVERSE_PROXY_PURGE_HOST' ),
					get_option( 'manacost_reverse_proxy_purge_host', $domain ),
				)
			);

		$tls_host = defined( 'MANACOST_REVERSE_PROXY_PURGE_TLS_HOST' )
			? (string) MANACOST_REVERSE_PROXY_PURGE_TLS_HOST
			: self::first_nonempty_string(
				array(
					getenv( 'MANACOST_REVERSE_PROXY_PURGE_TLS_HOST' ),
					get_option( 'manacost_reverse_proxy_purge_tls_host', '' ),
					'job.' . $host,
				)
			);

		$endpoints = preg_split( '/[\s,]+/', $endpoints_value );
		if ( false === $endpoints ) {
			$endpoints = array();
		}
		$endpoints = array_values( array_unique( array_filter( array_map( 'esc_url_raw', $endpoints ) ) ) );
		if ( 'true' === getenv( 'MANACOST_SKIP_NOVOSIBIRSK' ) ) {
			$endpoints = array_values(
				array_filter(
					$endpoints,
					static fn ( string $endpoint ): bool => '186.246.28.244' !== (string) wp_parse_url( $endpoint, PHP_URL_HOST )
				)
			);
		}

		return array(
			'endpoints' => $endpoints,
			'token'     => $token,
			'host'      => '' !== $host ? $host : $domain,
			'tls_host'  => strtolower( trim( $tls_host ) ),
		);
	}

	/**
	 * Deletes contents only below the WordPress cache root.
	 *
	 * @param string $path Cache directory path.
	 * @return void
	 */
	private static function delete_path_contents( string $path ): void {
		$real       = realpath( $path );
		$cache_root = realpath( WP_CONTENT_DIR . '/cache' );
		if ( false === $real || false === $cache_root ) {
			return;
		}

		$cache_prefix = $cache_root . DIRECTORY_SEPARATOR;
		if ( $cache_root !== $real && ! str_starts_with( $real, $cache_prefix ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( ! $item->isDir() ) {
				wp_delete_file( $item->getPathname() );
			}
		}
	}

	/**
	 * Purges the canonical home URL through the Cloudflare API.
	 *
	 * @return string Step diagnostic.
	 * @throws RuntimeException When the configured Cloudflare purge request fails.
	 */
	private static function purge_cloudflare(): string {
		$config = self::cloudflare_config();

		if ( empty( $config['headers'] ) ) {
			return 'credentials not configured';
		}

		if ( empty( $config['zone_id'] ) ) {
			$config['zone_id'] = self::discover_cloudflare_zone_id( $config['domain'], $config['headers'] );
		}

		if ( empty( $config['zone_id'] ) ) {
			return 'zone id not configured';
		}

		$urls = array( home_url( '/' ) );
		$body = wp_json_encode( array( 'files' => $urls ) );
		if ( ! is_string( $body ) ) {
			throw new RuntimeException( 'Cloudflare purge request could not be encoded' );
		}

		$response = wp_remote_post(
			'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( $config['zone_id'] ) . '/purge_cache',
			array(
				'timeout' => 20,
				'headers' => array_merge(
					$config['headers'],
					array(
						'Content-Type' => 'application/json',
					)
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'Cloudflare purge request failed' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || empty( $body['success'] ) ) {
			throw new RuntimeException( sprintf( 'Cloudflare API rejected the purge request, HTTP %d', absint( $code ) ) );
		}

		return 'targeted URL purge via ' . $config['auth_type'];
	}

	/**
	 * Reads Cloudflare credentials and domain configuration from trusted runtime sources.
	 *
	 * @return array{zone_id:string,headers:array<string,string>,auth_type:string,domain:string} Cloudflare configuration.
	 */
	private static function cloudflare_config(): array {
		$options = get_option( 'wp_rocket_settings', array() );
		$options = is_array( $options ) ? $options : array();

		$domain      = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$bare_domain = preg_replace( '/^www\./', '', $domain );
		if ( null !== $bare_domain ) {
			$domain = $bare_domain;
		}

		$env_zone_id = getenv( 'MANACOST_CLOUDFLARE_ZONE_ID' );
		$env_token   = getenv( 'MANACOST_CLOUDFLARE_API_TOKEN' );
		$env_email   = getenv( 'MANACOST_CLOUDFLARE_EMAIL' );
		$env_key     = getenv( 'MANACOST_CLOUDFLARE_API_KEY' );

		$zone_id = defined( 'MANACOST_CLOUDFLARE_ZONE_ID' )
			? (string) MANACOST_CLOUDFLARE_ZONE_ID
			: self::first_nonempty_string(
				array(
					$env_zone_id,
					get_option( 'manacost_cloudflare_zone_id', '' ),
					$options['cloudflare_zone_id'] ?? '',
					get_option( 'cloudflare_zone_id', '' ),
				)
			);

		$email = defined( 'MANACOST_CLOUDFLARE_EMAIL' )
			? (string) MANACOST_CLOUDFLARE_EMAIL
			: self::first_nonempty_string(
				array(
					$env_email,
					get_option( 'manacost_cloudflare_email', '' ),
					$options['cloudflare_email'] ?? '',
					get_option( 'cloudflare_api_email', '' ),
				)
			);

		$key = defined( 'MANACOST_CLOUDFLARE_API_KEY' )
			? (string) MANACOST_CLOUDFLARE_API_KEY
			: self::first_nonempty_string(
				array(
					$env_key,
					get_option( 'manacost_cloudflare_api_key', '' ),
					$options['cloudflare_api_key'] ?? '',
					get_option( 'cloudflare_api_key', '' ),
				)
			);

		if ( $email && $key ) {
			return array(
				'zone_id'   => $zone_id,
				'headers'   => array(
					'X-Auth-Email' => $email,
					'X-Auth-Key'   => $key,
				),
				'auth_type' => 'api_key',
				'domain'    => $domain,
			);
		}

		$token = defined( 'MANACOST_CLOUDFLARE_API_TOKEN' )
			? (string) MANACOST_CLOUDFLARE_API_TOKEN
			: self::first_nonempty_string( array( $env_token, get_option( 'manacost_cloudflare_api_token', '' ) ) );

		if ( $token ) {
			return array(
				'zone_id'   => $zone_id,
				'headers'   => array(
					'Authorization' => 'Bearer ' . $token,
				),
				'auth_type' => 'api_token',
				'domain'    => $domain,
			);
		}

		return array(
			'zone_id'   => $zone_id,
			'headers'   => array(),
			'auth_type' => 'none',
			'domain'    => $domain,
		);
	}

	/**
	 * Returns the first non-empty scalar runtime value.
	 *
	 * @param array<int, mixed> $values Candidate values in descending priority.
	 * @return string First non-empty string value.
	 */
	private static function first_nonempty_string( array $values ): string {
		foreach ( $values as $value ) {
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				return (string) $value;
			}
		}

		return '';
	}

	/**
	 * Discovers a Cloudflare zone identifier for the canonical domain.
	 *
	 * @param string               $domain  Canonical domain.
	 * @param array<string,string> $headers Authentication headers.
	 * @return string Zone identifier when found.
	 * @throws RuntimeException When the Cloudflare API returns an invalid response.
	 */
	private static function discover_cloudflare_zone_id( string $domain, array $headers ): string {
		$bare_domain = preg_replace( '/^www\./', '', $domain );
		if ( null !== $bare_domain ) {
			$domain = $bare_domain;
		}
		$domain = trim( strtolower( $domain ) );

		if ( ! $domain ) {
			return '';
		}

		$candidates = array( $domain );
		$parts      = explode( '.', $domain );

		$part_count = count( $parts );
		while ( $part_count > 2 ) {
			array_shift( $parts );
			--$part_count;
			$candidates[] = implode( '.', $parts );
		}

		$candidates = array_values( array_unique( array_filter( $candidates ) ) );

		foreach ( $candidates as $candidate ) {
			$response = wp_remote_get(
				'https://api.cloudflare.com/client/v4/zones?name=' . rawurlencode( $candidate ) . '&per_page=1',
				array(
					'timeout' => 20,
					'headers' => array_merge(
						$headers,
						array(
							'Content-Type' => 'application/json',
						)
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				throw new RuntimeException( 'Cloudflare zone lookup request failed' );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( $code < 200 || $code >= 300 || empty( $body['success'] ) ) {
				throw new RuntimeException( sprintf( 'Cloudflare zone lookup failed, HTTP %d', absint( $code ) ) );
			}

			if ( ! empty( $body['result'][0]['id'] ) ) {
				$zone_id = (string) $body['result'][0]['id'];
				update_option( 'manacost_cloudflare_zone_id', $zone_id, false );

				return $zone_id;
			}
		}

		return '';
	}
}
