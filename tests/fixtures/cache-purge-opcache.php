<?php
/**
 * Isolated WordPress surface for manacost-cache-purge regression tests.
 *
 * Run with: php -d disable_functions=opcache_reset fixture.php plugin.php scenario content-dir
 */
declare( strict_types=1 );

if ( $argc < 4 ) {
	fwrite( STDERR, "usage: fixture.php plugin.php scenario content-dir\n" );
	exit( 2 );
}

define( 'ABSPATH', '/fixture/' );
define( 'WP_CONTENT_DIR', $argv[3] );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
$scenario = $argv[2];
$regional_config_scenario = in_array(
	$scenario,
	[ 'reverse_config_both_edges', 'reverse_config_novosibirsk_maintenance' ],
	true
);
define(
	'MANACOST_REVERSE_PROXY_PURGE_ENDPOINTS',
	match ( true ) {
		$regional_config_scenario => 'https://57.129.183.118/purge https://186.246.28.244/purge',
		str_starts_with( $scenario, 'partial_' ) => 'https://dead.fixture/purge https://edge.fixture/purge https://bad.fixture/purge',
		str_starts_with( $scenario, 'images' ) => 'https://dead.fixture/purge https://edge.fixture/purge',
		str_starts_with( $scenario, 'edits_' ) => 'https://first.fixture/purge https://second.fixture/purge',
		default => 'https://edge.fixture/purge',
	}
);
if ( 'reverse_config_novosibirsk_maintenance' === $scenario ) {
	putenv( 'MANACOST_SKIP_NOVOSIBIRSK=true' );
}
define( 'MANACOST_REVERSE_PROXY_PURGE_TOKEN', 'fixture-token' );
define( 'MANACOST_REVERSE_PROXY_PURGE_HOST', 'example.test' );
define( 'MANACOST_CLOUDFLARE_ZONE_ID', 'fixture-zone' );
define( 'MANACOST_CLOUDFLARE_API_TOKEN', 'fixture-token' );

final class WP_Post {
	public function __construct( public string $post_type, public string $post_status ) {}
}

$GLOBALS['fixture'] = [
	'opcache' => 0,
	'object_cache' => 0,
	'rocket' => [],
	'actions' => [],
	'remote_posts' => [],
	'remote_post_args' => [],
	'reverse_should_fail' => false,
	'registered_actions' => [],
	'scheduled_events' => [],
	'transient_active' => false,
	'allow_schedule' => false,
	'options' => [],
	'posts' => [],
	'reverse_endpoints' => [],
	'targeted_unsupported' => false,
	'dead_edge' => false,
	'transients' => [],
	'ci_assets_error' => null,
];

function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['callbacks'][ $hook ] = $callback;
	$GLOBALS['fixture']['registered_actions'][] = [ $hook, $priority, $accepted_args ];
}
function add_filter( ...$args ): void {}
function do_action( string $action, ...$args ): void { $GLOBALS['fixture']['actions'][] = $action; }
function wp_installing(): bool { return false; }
function get_transient( string $key ) { return $GLOBALS['fixture']['transients'][ $key ] ?? $GLOBALS['fixture']['transient_active']; }
function set_transient( string $key, $value, int $ttl = 0 ): bool { $GLOBALS['fixture']['transients'][ $key ] = $value; return true; }
function delete_transient( string $key ): bool {
	$exists = isset( $GLOBALS['fixture']['transients'][ $key ] );
	unset( $GLOBALS['fixture']['transients'][ $key ] );
	return $exists;
}
function wp_get_upload_dir(): array { return [ 'basedir' => '/srv/site/wp-content/uploads', 'baseurl' => 'https://example.test/wp-content/uploads' ]; }
function wp_schedule_single_event( int $timestamp, string $hook, array $args ): bool {
	if ( empty( $GLOBALS['fixture']['allow_cron'] ) ) {
		return false;
	}
	$GLOBALS['fixture']['cron'][] = [ $timestamp - time(), $hook, $args ];
	return true;
}
function as_get_scheduled_actions( array $params, string $format ): array {
	foreach ( $GLOBALS['fixture']['scheduled_events'] as [ , $hook, $args ] ) {
		if ( $params['hook'] === $hook && $params['args'] === $args && 'pending' === $params['status'] ) {
			return [ 42 ];
		}
	}
	return [];
}
function as_has_scheduled_action( $hook, $args, $group ): bool {
	return (bool) as_get_scheduled_actions( [ 'hook' => $hook, 'args' => $args, 'status' => 'pending' ], 'ids' );
}
function as_enqueue_async_action( string $hook, array $args, ...$rest ): int {
	if ( ! str_starts_with( $GLOBALS['scenario'], 'edits_' ) ) {
		return 0;
	}
	$GLOBALS['fixture']['scheduled_events'][] = [ 0, $hook, $args ];
	return 1;
}
function as_schedule_single_action( int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false ): int {
	if ( 'images_exception' === $GLOBALS['scenario'] ) {
		throw new RuntimeException( 'private scheduler error' );
	}
	if ( ! $GLOBALS['fixture']['allow_schedule'] ) {
		return 0;
	}
	$GLOBALS['fixture']['scheduled_events'][] = [ $timestamp - time(), $hook, $args ];
	return 1;
}
function wp_next_scheduled( $hook, $args ): int|false {
	foreach ( $GLOBALS['fixture']['cron'] ?? [] as [ $delay, $event, $arguments ] ) {
		if ( $hook === $event && $args === $arguments ) {
			return time() + $delay;
		}
	}
	return false;
}
function sanitize_key( string $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $value ) ?? '' ); }
function wp_is_post_revision( int $post_id ): bool { return false; }
function wp_is_post_autosave( int $post_id ): bool { return false; }
function get_post( int $post_id ): ?WP_Post { return $GLOBALS['fixture']['posts'][ $post_id ] ?? null; }
function get_post_type( int $post_id ): string|false { return isset( $GLOBALS['fixture']['posts'][ $post_id ] ) ? $GLOBALS['fixture']['posts'][ $post_id ]->post_type : false; }
function update_option( string $key, $value, bool $autoload = false ): bool { $GLOBALS['fixture']['options'][ $key ] = $value; return true; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
function trailingslashit( string $path ): string { return rtrim( $path, '/' ) . '/'; }
function esc_html( string $text ): string { return htmlspecialchars( $text ); }
function esc_url_raw( string $url ): string { return $url; }
function wp_json_encode( $value ): string { return json_encode( $value, JSON_THROW_ON_ERROR ); }
function wp_cache_flush(): bool { $GLOBALS['fixture']['object_cache']++; return true; }
function wp_delete_file( string $file ): bool { return unlink( $file ); }
function rocket_clean_minify(): void { $GLOBALS['fixture']['rocket'][] = 'minify'; }
function rocket_clean_cache_busting(): void { $GLOBALS['fixture']['rocket'][] = 'cache-busting'; }
function rocket_clean_used_css(): void { $GLOBALS['fixture']['rocket'][] = 'used-css'; }
function opcache_reset(): bool { $GLOBALS['fixture']['opcache']++; return true; }
function wp_remote_post( string $url, array $args ): array {
	$GLOBALS['fixture']['remote_posts'][] = $url;
	$GLOBALS['fixture']['remote_post_args'][] = $args;
	if ( str_contains( $url, 'cloudflare.com' ) ) {
		return [ 'code' => 200, 'body' => '{"success":true}' ];
	}
	if ( isset( $GLOBALS['revision'] ) ) {
		$GLOBALS['fixture']['updates'][ $url ][] = $GLOBALS['revision'];
	}
	if ( $GLOBALS['fixture']['reverse_should_fail'] || ( $GLOBALS['fixture']['dead_edge'] && str_contains( $url, 'bad.fixture' ) ) ) {
		return [ 'code' => 502, 'body' => '{"ok":false,"error":"fixture failure"}' ];
	}
	if ( $GLOBALS['fixture']['dead_edge'] && str_contains( $url, 'dead.fixture' ) ) {
		throw new RuntimeException( 'Reverse proxy request failed' );
	}
	if ( isset( $args['body']['urls'] ) && ! $GLOBALS['fixture']['targeted_unsupported'] ) {
		return [ 'code' => 200, 'body' => '{"ok":true,"mode":"targeted","removed":1}' ];
	}
	return [ 'code' => 200, 'body' => '{"ok":true,"removed":2}' ];
}
function is_wp_error( $value ): bool { return false; }
function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
function get_option( string $key, $default = false ) { return $default; }
function absint( $value ): int { return abs( (int) $value ); }

foreach ( [ 'wp-rocket', 'min', 'busting', 'critical-css', 'used-css', 'background-css', 'perfmatters', 'autoptimize', 'wpfc-minified', 'tmp', 'tmpWpfc', 'page_enhanced' ] as $folder ) {
	$path = WP_CONTENT_DIR . '/cache/' . $folder;
	mkdir( $path, 0777, true );
	file_put_contents( $path . '/marker', 'fixture' );
}

require $argv[1];

$published_post = new WP_Post( 'post', 'publish' );
$published_page = new WP_Post( 'page', 'publish' );
$published_custom = new WP_Post( 'event', 'publish' );
$draft_post = new WP_Post( 'post', 'draft' );
$direct_results = null;

switch ( $scenario ) {
	case 'deck_publish':
		Manacost_Cache_Purge::purge_after_status_transition( 'publish', 'draft', new WP_Post( 'hs_deck', 'publish' ) );
		break;
	case 'deck_update':
		Manacost_Cache_Purge::purge_after_post_update( 21, new WP_Post( 'hs_deck', 'publish' ), new WP_Post( 'hs_deck', 'publish' ) );
		break;
	case 'partial_recovered':
	case 'partial_exhausted':
	case 'partial_content':
	case 'partial_assets':
		$GLOBALS['fixture']['dead_edge'] = true;
		$GLOBALS['fixture']['allow_schedule'] = true;
		if ( 'partial_assets' === $scenario ) {
			define( 'WP_CLI', true );
			try {
				Manacost_Cache_Purge::ci_assets( base64_encode( '["/pwa-icons/a.svg"]' ) );
			} catch ( RuntimeException $error ) {
				$GLOBALS['fixture']['ci_assets_error'] = $error->getMessage();
			}
		} else {
			Manacost_Cache_Purge::run_async_purge( 'content_post' );
			if ( 'partial_content' !== $scenario ) {
				$GLOBALS['fixture']['dead_edge'] = 'partial_exhausted' === $scenario;
				for ( $i = 0; $i < 5; ++$i ) {
					$event = $GLOBALS['fixture']['scheduled_events'][ $i ] ?? null;
					if ( ! $event ) {
						break;
					}
					[ , $hook, $args ] = $event;
					$callback = $GLOBALS['callbacks'][ $hook ];
					$callback( ...$args );
				}
			}
		}
		break;
	case 'edits_2':
	case 'edits_10':
		$GLOBALS['fixture']['allow_schedule'] = true;
		$revision = 1;
		Manacost_Cache_Purge::purge_after_post_update( 11, $published_post, $published_post );
		Manacost_Cache_Purge::purge_after_content_change( 11, $published_post, true );
		[ , $hook, $args ] = array_shift( $GLOBALS['fixture']['scheduled_events'] );
		$GLOBALS['callbacks'][ $hook ]( ...$args );
		// The first job finished. A reader warmed both edges ten seconds before this edit.
		$GLOBALS['fixture']['transients']['manacost_cache_auto_purge_throttle']['until'] = time() + 20;
		$last_edit = 'edits_2' === $scenario ? 2 : 10;
		while ( $revision < $last_edit ) {
			++$revision;
			Manacost_Cache_Purge::purge_after_post_update( 11, $published_post, $published_post );
		}
		foreach ( $GLOBALS['fixture']['scheduled_events'] as [ , $hook, $args ] ) {
			$GLOBALS['callbacks'][ $hook ]( ...$args );
		}
		break;
	case 'burst_posts':
	case 'burst_cron':
	case 'burst_menu':
	case 'burst_mixed':
		Manacost_Cache_Purge::purge_after_content_change( 11, $published_post, true );
		file_put_contents( WP_CONTENT_DIR . '/cache/wp-rocket/marker', 'older text' );
		$GLOBALS['fixture']['allow_schedule'] = 'burst_cron' !== $scenario;
		$GLOBALS['fixture']['allow_cron'] = true;
		for ( $i = 1; $i < 10; ++$i ) {
			if ( 'burst_menu' === $scenario ) {
				Manacost_Cache_Purge::purge_after_menu_change();
			} elseif ( 'burst_mixed' === $scenario && 5 === $i ) {
				Manacost_Cache_Purge::purge_after_newspaper_options_change( 'a', 'b' );
			} else {
				Manacost_Cache_Purge::purge_after_post_update( 11, $published_post, $published_post );
			}
		}
		foreach ( array_merge( $GLOBALS['fixture']['scheduled_events'], $GLOBALS['fixture']['cron'] ?? [] ) as [ , $hook, $args ] ) {
			Manacost_Cache_Purge::run_async_purge_hook( ...$args );
		}
		break;
	case 'content_post':
		Manacost_Cache_Purge::purge_after_content_change( 11, $published_post, true );
		break;
	case 'content_post_reverse_failure':
		$GLOBALS['fixture']['reverse_should_fail'] = true;
		Manacost_Cache_Purge::purge_after_content_change( 11, $published_post, true );
		break;
	case 'updated_post':
		Manacost_Cache_Purge::purge_after_post_update( 11, $published_post, $draft_post );
		break;
	case 'status_post_publish_to_draft':
		Manacost_Cache_Purge::purge_after_status_transition( 'draft', 'publish', $draft_post );
		break;
	case 'after_update_post':
		Manacost_Cache_Purge::purge_after_inserted_post( 11, $published_post, true, $published_post );
		break;
	case 'after_publish_post':
		Manacost_Cache_Purge::purge_after_inserted_post( 11, $published_post, false, null );
		break;
	case 'delete_post':
		Manacost_Cache_Purge::purge_after_post_delete( 11, $published_post );
		break;
	case 'status_post':
		$GLOBALS['fixture']['posts'][11] = $published_post;
		Manacost_Cache_Purge::purge_after_post_id_change( 11 );
		break;
	case 'content_page':
		Manacost_Cache_Purge::purge_after_content_change( 12, $published_page, true );
		break;
	case 'content_custom':
		Manacost_Cache_Purge::purge_after_content_change( 13, $published_custom, true );
		break;
	case 'theme_options_changed':
		Manacost_Cache_Purge::purge_after_newspaper_options_change(
			[ 'tds_site_background_image' => 'old.png' ],
			[ 'tds_site_background_image' => 'new.png' ],
			'td_011'
		);
		break;
	case 'theme_options_unchanged':
		$options = [ 'tds_site_background_image' => 'same.png' ];
		Manacost_Cache_Purge::purge_after_newspaper_options_change( $options, $options, 'td_011' );
		break;
	case 'theme_options_throttled':
		$GLOBALS['fixture']['transient_active'] = true;
		$GLOBALS['fixture']['allow_schedule'] = true;
		Manacost_Cache_Purge::purge_after_newspaper_options_change(
			[ 'tds_site_background_image' => 'old.png' ],
			[ 'tds_site_background_image' => 'new.png' ],
			'td_011'
		);
		break;
	case 'async_ci_deploy':
		$direct_results = Manacost_Cache_Purge::run_async_purge( 'ci_deploy' );
		break;
	case 'async_ci_deploy_reverse_failure':
		$GLOBALS['fixture']['reverse_should_fail'] = true;
		$direct_results = Manacost_Cache_Purge::run_async_purge( 'ci_deploy' );
		break;
	case 'reverse_config_both_edges':
	case 'reverse_config_novosibirsk_maintenance':
		$method = new ReflectionMethod( Manacost_Cache_Purge::class, 'reverse_proxy_config' );
		$method->setAccessible( true );
		$config = $method->invoke( null );
		$GLOBALS['fixture']['reverse_endpoints'] = $config['endpoints'];
		break;
	case 'async_unknown':
		Manacost_Cache_Purge::run_async_purge( 'unrecognised_origin' );
		break;
	case 'async_default':
		Manacost_Cache_Purge::run_async_purge();
		break;
	case 'scheduled':
		Manacost_Cache_Purge::run_scheduled_purge();
		break;
	case 'decks_listing':
		foreach ( [ 'hs-manacost.ru', 'www.hs-manacost.ru', 'hs-manacost.com', 'www.hs-manacost.com' ] as $listing_host ) {
			$listing_path = WP_CONTENT_DIR . '/cache/wp-rocket/' . $listing_host . '/hearthstone-top-decks';
			mkdir( $listing_path, 0777, true );
			file_put_contents( $listing_path . '/index-https-webp.html', 'fixture' );
		}
		mkdir( WP_CONTENT_DIR . '/cache/wp-rocket/hs-manacost.com/news', 0777, true );
		file_put_contents( WP_CONTENT_DIR . '/cache/wp-rocket/hs-manacost.com/news/index-https-webp.html', 'fixture' );
		Manacost_Cache_Purge::purge_decks_listing_cache( 21, new WP_Post( 'hs_deck', 'publish' ), true );
		break;
	case 'decks_meta_engagement_counter':
		$GLOBALS['fixture']['posts'][21] = new WP_Post( 'hs_deck', 'publish' );
		$listing_path = WP_CONTENT_DIR . '/cache/wp-rocket/hs-manacost.ru/hearthstone-top-decks';
		mkdir( $listing_path, 0777, true );
		file_put_contents( $listing_path . '/index-https-webp.html', 'fixture' );
		foreach ( [ '_deck_copies', '_deck_likes', '_deck_dislikes' ] as $counter_key ) {
			Manacost_Cache_Purge::purge_after_deck_meta_change( 1, 21, $counter_key, '42' );
		}
		break;
	case 'decks_meta_content_change':
	case 'decks_meta_archetype_change':
		$GLOBALS['fixture']['posts'][21] = new WP_Post( 'hs_deck', 'publish' );
		$listing_path = WP_CONTENT_DIR . '/cache/wp-rocket/hs-manacost.ru/hearthstone-top-decks';
		mkdir( $listing_path, 0777, true );
		file_put_contents( $listing_path . '/index-https-webp.html', 'fixture' );
		Manacost_Cache_Purge::purge_after_deck_meta_change( 1, 21, 'decks_meta_content_change' === $scenario ? '_deck_winrate' : '_hs_morph_archetype', '61.5' );
		break;
	case 'ci_assets':
	case 'ci_assets_invalid_path':
	case 'ci_assets_untargeted_edge':
	case 'ci_assets_outside_cli':
	case 'ci_assets_object_batch':
	case 'ci_assets_numeric_object_batch':
	case 'ci_assets_oversized_batch':
		if ( 'ci_assets_outside_cli' !== $scenario ) {
			define( 'WP_CLI', true );
		}
		$GLOBALS['fixture']['targeted_unsupported'] = 'ci_assets_untargeted_edge' === $scenario;
		$asset_paths = match ( $scenario ) {
			'ci_assets_invalid_path' => [ '/wp-content/uploads/../wp-config.php' ],
			'ci_assets_object_batch' => [ 'first' => '/wp-content/themes/Newspaper_new/style.css' ],
			'ci_assets_oversized_batch' => array_fill( 0, 11, '/pwa-icons/icon.svg' ),
			default => [ '/wp-content/mu-plugins/hs-manacost-site-header/site-header.css?ver=0.2.0-a9596133', '/wp-content/themes/Newspaper_new/style.css' ],
		};
		// A JSON object with key "0" must stay an object, not become a PHP list.
		$batch_json = 'ci_assets_numeric_object_batch' === $scenario
			? '{"0":"/pwa-icons/a.svg"}'
			: json_encode( $asset_paths, JSON_THROW_ON_ERROR );
		try {
			Manacost_Cache_Purge::ci_assets( base64_encode( $batch_json ) );
		} catch ( RuntimeException $error ) {
			$GLOBALS['fixture']['ci_assets_error'] = $error->getMessage();
		}
		break;
	case 'images_zero':
	case 'images_exception':
	case 'images_lost':
		$GLOBALS['fixture']['allow_cron'] = 'images_lost' !== $scenario;
		try {
			Manacost_Cache_Purge::schedule_image_purge( 42, [ '/srv/site/wp-content/uploads/2027/a.jpg' ] );
		} catch ( Throwable $error ) {
			$GLOBALS['fixture']['exception'] = 'exception escaped';
		}
		break;
	case 'images_ready':
		$GLOBALS['fixture']['allow_schedule'] = true;
		$uploads = '/srv/site/wp-content/uploads/2026/12/';
		Manacost_Cache_Purge::schedule_image_purge(
			42,
			array_merge(
				array_map( static fn( int $size ): string => "{$uploads}cover-{$size}.jpg", range( 1, 10 ) ),
				[ $uploads . 'Квест-Воин.png', $uploads . 'x/../../../wp-config.png', $uploads . 'all*.png', '/srv/site/private.png' ]
			)
		);
		break;
	case 'images_all_edges':
	case 'images_dead_edge':
	case 'images_dead_edge_last_attempt':
	case 'images_rejected':
	case 'images_untargeted':
		$GLOBALS['fixture']['allow_schedule'] = true;
		$GLOBALS['fixture']['dead_edge'] = str_starts_with( $scenario, 'images_dead_edge' );
		$GLOBALS['fixture']['reverse_should_fail'] = 'images_rejected' === $scenario;
		$GLOBALS['fixture']['targeted_unsupported'] = 'images_untargeted' === $scenario;
		$attempt = 'images_dead_edge_last_attempt' === $scenario ? 2 : 0;
		Manacost_Cache_Purge::purge_images( [ '/wp-content/uploads/2026/12/a.jpg' ], $attempt );
		if ( in_array( $scenario, [ 'images_dead_edge', 'images_rejected' ], true ) ) {
			Manacost_Cache_Purge::purge_images( [ '/wp-content/uploads/2026/12/b.jpg' ], 0 );
		}
		break;
	case 'images_unsafe':
		Manacost_Cache_Purge::purge_images( [ '/', '/wp-content/uploads/../a.jpg', '/wp-content/uploads/a.php' ], 0 );
		break;
	case 'manual':
		$method = new ReflectionMethod( Manacost_Cache_Purge::class, 'purge_all' );
		$method->setAccessible( true );
		$results = $method->invoke( null );
		$GLOBALS['fixture']['options']['manual_results'] = $results;
		break;
	default:
		throw new InvalidArgumentException( 'Unknown scenario: ' . $scenario );
}

$last = $GLOBALS['fixture']['options']['manacost_cache_purge_last_results'] ?? [];
$results = $last['results'] ?? $GLOBALS['fixture']['options']['manual_results'] ?? [];
echo json_encode( [
	'opcache' => $GLOBALS['fixture']['opcache'],
	'object_cache' => $GLOBALS['fixture']['object_cache'],
	'rocket' => $GLOBALS['fixture']['rocket'],
	'actions' => $GLOBALS['fixture']['actions'],
	'remote_posts' => $GLOBALS['fixture']['remote_posts'],
	'remote_post_args' => $GLOBALS['fixture']['remote_post_args'],
	'result_names' => array_column( $results, 'name' ),
	'results' => $results,
	'updates' => $GLOBALS['fixture']['updates'] ?? [],
	'cron' => $GLOBALS['fixture']['cron'] ?? [],
	'exception' => $GLOBALS['fixture']['exception'] ?? null,
	'failed' => $last['failed'] ?? 0,
	'direct_failed' => is_array( $direct_results )
		? count( array_filter( $direct_results, static fn( array $result ): bool => ( $result['status'] ?? '' ) !== 'ok' ) )
		: null,
	'registered_actions' => $GLOBALS['fixture']['registered_actions'],
	'scheduled_events' => $GLOBALS['fixture']['scheduled_events'],
	'min_marker_exists' => file_exists( WP_CONTENT_DIR . '/cache/min/marker' ),
	'local_cache_marker_exists' => file_exists( WP_CONTENT_DIR . '/cache/wp-rocket/marker' ),
	'reverse_endpoints' => $GLOBALS['fixture']['reverse_endpoints'],
	'ci_assets_error' => $GLOBALS['fixture']['ci_assets_error'],
	'page_cache_files' => array_values( array_map(
		static fn( string $file ): string => substr( $file, strlen( WP_CONTENT_DIR . '/cache/wp-rocket/' ) ),
		glob( WP_CONTENT_DIR . '/cache/wp-rocket/*/*/*.html' ) ?: []
	) ),
], JSON_THROW_ON_ERROR );
