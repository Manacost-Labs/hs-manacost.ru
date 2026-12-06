<?php
/**
 * Deterministic test harness for HS_Editor_Cloudflare_Deferred_Purge,
 * HS_CF_Zone_Meta_Cache, and HS_CF_Deleted_URL_Purger.
 */

declare(strict_types=1);

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	// Test-controlled runtime flags.
	$GLOBALS['test_is_admin']       = true;
	$GLOBALS['test_logged_in']      = true;
	$GLOBALS['test_doing_ajax']     = false;
	$GLOBALS['test_doing_cron']     = false;
	$GLOBALS['test_as_locked']      = false;
	$GLOBALS['test_fastcgi_called'] = 0;
	$GLOBALS['test_events']         = array();
	$GLOBALS['test_cache']          = array();
	$GLOBALS['test_posts']          = array();
	$GLOBALS['test_taxonomies']     = array();
	$GLOBALS['test_post_types']     = array();
	$GLOBALS['wp_filter']           = array();

	class WP_Error {
		public string $message;
		public function __construct( string $message = 'error' ) {
			$this->message = $message;
		}
	}

	class WP_Post {
		public int $ID;
		public string $post_type;
		public string $post_status;
		public string $post_name;
		public string $permalink;
		public function __construct( int $id, string $type, string $status, string $permalink, string $post_name = '' ) {
			$this->ID          = $id;
			$this->post_type   = $type;
			$this->post_status = $status;
			$this->permalink   = $permalink;
			$this->post_name   = '' !== $post_name ? $post_name : 'post-' . $id;
		}
	}

	class WP_Post_Type {
		public bool $public;
		public bool $publicly_queryable;
		public function __construct( bool $public = true, bool $queryable = true ) {
			$this->public             = $public;
			$this->publicly_queryable = $queryable;
		}
	}

	class WP_Taxonomy {
		public bool $public;
		public bool $publicly_queryable;
		public function __construct( bool $public = true, bool $queryable = true ) {
			$this->public             = $public;
			$this->publicly_queryable = $queryable;
		}
	}

	class WP_Hook {
		/** @var array<int, array<string, array{function:callable,accepted_args:int}>> */
		public array $callbacks = array();

		public function add_filter( string $tag, callable $cb, int $priority = 10, int $accepted_args = 1 ): void {
			$id = self::cb_id( $cb );
			$this->callbacks[ $priority ][ $id ] = array(
				'function'      => $cb,
				'accepted_args' => $accepted_args,
			);
			ksort( $this->callbacks, SORT_NUMERIC );
		}

		public function remove_filter( string $tag, callable $cb, int $priority = 10 ): bool {
			$id = self::cb_id( $cb );
			if ( isset( $this->callbacks[ $priority ][ $id ] ) ) {
				unset( $this->callbacks[ $priority ][ $id ] );
				return true;
			}
			return false;
		}

		public static function cb_id( callable $cb ): string {
			if ( is_string( $cb ) ) {
				return $cb;
			}
			if ( is_array( $cb ) ) {
				$obj = is_object( $cb[0] ) ? spl_object_id( $cb[0] ) : (string) $cb[0];
				return $obj . '::' . (string) $cb[1];
			}
			return spl_object_hash( $cb );
		}
	}

	function fastcgi_finish_request(): bool {
		++$GLOBALS['test_fastcgi_called'];
		$GLOBALS['test_events'][] = 'fastcgi_finish_request';
		return true;
	}

	function add_action( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_filter( $hook, $cb, $priority, $accepted_args );
	}

	function add_filter( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
		}
		$GLOBALS['wp_filter'][ $hook ]->add_filter( $hook, $cb, $priority, $accepted_args );
		return true;
	}

	function remove_action( string $hook, callable $cb, int $priority = 10 ): bool {
		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			return false;
		}
		return $GLOBALS['wp_filter'][ $hook ]->remove_filter( $hook, $cb, $priority );
	}

	function do_action( string $hook, ...$args ): void {
		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			return;
		}
		$done_priorities = array();
		while ( true ) {
			$next_priority = null;
			foreach ( array_keys( $GLOBALS['wp_filter'][ $hook ]->callbacks ) as $prio ) {
				if ( ! isset( $done_priorities[ $prio ] ) ) {
					$next_priority = $prio;
					break;
				}
			}
			if ( null === $next_priority ) {
				break;
			}
			$done_priorities[ $next_priority ] = true;
			$cbs                               = $GLOBALS['wp_filter'][ $hook ]->callbacks[ $next_priority ] ?? array();
			foreach ( $cbs as $entry ) {
				$slice = array_slice( $args, 0, $entry['accepted_args'] );
				call_user_func_array( $entry['function'], $slice );
			}
		}
	}

	function apply_filters( string $hook, $value, ...$args ) {
		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			return $value;
		}
		$priorities = array_keys( $GLOBALS['wp_filter'][ $hook ]->callbacks );
		foreach ( $priorities as $priority ) {
			$cbs = $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? array();
			foreach ( $cbs as $entry ) {
				$call_args = array_merge( array( $value ), $args );
				$slice     = array_slice( $call_args, 0, $entry['accepted_args'] );
				$value     = call_user_func_array( $entry['function'], $slice );
			}
		}
		return $value;
	}

	function is_admin(): bool {
		return (bool) $GLOBALS['test_is_admin'];
	}
	function is_user_logged_in(): bool {
		return (bool) $GLOBALS['test_logged_in'];
	}
	function wp_doing_ajax(): bool {
		return (bool) $GLOBALS['test_doing_ajax'];
	}
	function wp_doing_cron(): bool {
		return (bool) $GLOBALS['test_doing_cron'];
	}
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
	function wp_unslash( $value ) {
		return $value;
	}
	function sanitize_key( string $key ): string {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? '';
	}
	function current_user_can( string $cap, ...$args ): bool {
		return (bool) $GLOBALS['test_logged_in'];
	}
	function wp_is_post_autosave( int $post_id ): bool {
		return false;
	}
	function wp_is_post_revision( int $post_id ): bool {
		return isset( $GLOBALS['test_posts'][ $post_id ] ) && 'revision' === $GLOBALS['test_posts'][ $post_id ]->post_type;
	}
	function get_post( int $post_id ): ?WP_Post {
		return $GLOBALS['test_posts'][ $post_id ] ?? null;
	}
	function get_post_type_object( string $type ): ?WP_Post_Type {
		return $GLOBALS['test_post_types'][ $type ] ?? null;
	}
	function is_post_type_viewable( ?WP_Post_Type $obj ): bool {
		return $obj instanceof WP_Post_Type && $obj->public && $obj->publicly_queryable;
	}
	function get_permalink( int $post_id ): string {
		return $GLOBALS['test_posts'][ $post_id ]->permalink ?? '';
	}
	function home_url( string $path = '/' ): string {
		return 'https://hs-manacost.ru' . $path;
	}
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
	function get_taxonomy( string $name ) {
		return $GLOBALS['test_taxonomies'][ $name ] ?? false;
	}
	function get_option( string $name, $default = false ) {
		return $default;
	}
	function wp_remote_retrieve_response_code( $response ): int {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
	}
	function wp_remote_retrieve_body( $response ): string {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}
	function wp_cache_get( string $key, string $group = '' ) {
		return $GLOBALS['test_cache'][ $group ][ $key ] ?? false;
	}
	function wp_cache_set( string $key, $value, string $group = '', int $ttl = 0 ): bool {
		$GLOBALS['test_cache'][ $group ][ $key ] = $value;
		return true;
	}
	function wp_cache_delete( string $key, string $group = '' ): bool {
		unset( $GLOBALS['test_cache'][ $group ][ $key ] );
		return true;
	}
	function rocket_is_importing(): bool {
		return false;
	}
	function rocket_clean_domain(): void {
		$GLOBALS['test_events'][] = 'rocket_clean_domain';
		do_action( 'rocket_after_clean_domain' );
	}

	class ActionScheduler {
		public static function lock(): object {
			return new class() {
				public function is_locked( string $type ): bool {
					return (bool) $GLOBALS['test_as_locked'];
				}
			};
		}
	}

	class ActionScheduler_QueueRunner {
		public function maybe_dispatch_async_request(): void {
			$GLOBALS['test_events'][] = 'action_scheduler_dispatch';
		}
	}
}

namespace WP_Rocket\ThirdParty\Plugins\CDN {
	class Cloudflare {
		public function purge_cloudflare(): void {
			$GLOBALS['test_events'][] = 'rocket_cf:purge_everything';
		}
		public function purge_cloudflare_partial( array $urls ): void {
			$GLOBALS['test_events'][] = array( 'rocket_cf:partial', array_values( $urls ) );
		}
		public function purge_cloudflare_home( string $lang = '' ): void {
			$GLOBALS['test_events'][] = 'rocket_cf:home:' . $lang;
		}
		public function purge_cloudflare_after_automatic_purge( $deleted ): void {
			$GLOBALS['test_events'][] = array( 'rocket_cf:auto', $deleted );
		}
	}
}

namespace WP_Rocket\Engine\Cache {
	class PurgeActionsSubscriber {
		public function maybe_purge_cache_on_term_change( $term_id, $tt_id, $taxonomy ): void {
			\rocket_clean_domain();
		}
	}
}

namespace WP_Rocket\Engine\Common\Queue {
	class RUCSSQueueRunner {
		public function maybe_dispatch_async_request(): void {
			$GLOBALS['test_events'][] = 'rucss_dispatch';
		}
	}
}

namespace Cloudflare\APO\WordPress {
	class Hooks {
		public function purgeCacheByRelevantURLs( $post_ids ): void {
			$GLOBALS['test_events'][] = array( 'cf_hooks:relevant', (array) $post_ids );
		}
		public function purgeCacheOnPostStatusChange( $new_status, $old_status, $post ): void {
			$GLOBALS['test_events'][] = array( 'cf_hooks:status', $post->ID ?? 0 );
		}
		public function purgeCacheOnCommentStatusChange( $new_status, $old_status, $comment ): void {
			$GLOBALS['test_events'][] = array( 'cf_hooks:comment_status', $comment->comment_post_ID ?? 0 );
		}
		public function purgeCacheOnNewComment( $comment_id, $comment_approved, $comment_data ): void {
			$GLOBALS['test_events'][] = array( 'cf_hooks:comment_new', $comment_data['comment_post_ID'] ?? 0 );
		}
		public function purgeCacheEverything(): void {
			$GLOBALS['test_events'][] = 'cf_hooks:everything';
		}
		public function getPostRelatedLinks( int $post_id ): array {
			$post = \get_post( $post_id );
			if ( ! $post ) {
				return array();
			}
			return array(
				$post->permalink,
				str_replace( 'https://', 'http://', $post->permalink ),
				'https://hs-manacost.ru/',
				'https://hs-manacost.ru/feed/',
				'https://evil.example.com/outside-zone/',
			);
		}
	}
}

namespace {
	require_once __DIR__ . '/../../wordpress/mu-plugins/hs-editor-cloudflare-deferred-purge.php';

	$GLOBALS['test_post_types'] = array(
		'post'       => new WP_Post_Type( true, true ),
		'page'       => new WP_Post_Type( true, true ),
		'hs_deck'    => new WP_Post_Type( true, true ),
		'attachment' => new WP_Post_Type( true, true ),
		'revision'   => new WP_Post_Type( false, false ),
	);
	$GLOBALS['test_taxonomies'] = array(
		'post_tag'       => new WP_Taxonomy( true, true ),
		'category'       => new WP_Taxonomy( true, true ),
		'deck_archetype' => new WP_Taxonomy( true, true ),
		'internal_meta'  => new WP_Taxonomy( false, false ),
	);

	function setup_env(): array {
		$GLOBALS['wp_filter']           = array();
		$GLOBALS['test_events']         = array();
		$GLOBALS['test_cache']          = array();
		$GLOBALS['test_posts']          = array();
		$GLOBALS['test_fastcgi_called'] = 0;
		$GLOBALS['test_is_admin']       = true;
		$GLOBALS['test_logged_in']      = true;
		$GLOBALS['test_doing_ajax']     = false;
		$GLOBALS['test_doing_cron']     = false;
		$GLOBALS['test_as_locked']      = false;
		$_REQUEST                       = array();

		HS_Editor_Cloudflare_Deferred_Purge::reset();
		HS_Editor_Cloudflare_Deferred_Purge::boot();

		$rocket_cf    = new \WP_Rocket\ThirdParty\Plugins\CDN\Cloudflare();
		$rocket_purge = new \WP_Rocket\Engine\Cache\PurgeActionsSubscriber();
		$cf_hooks     = new \Cloudflare\APO\WordPress\Hooks();
		$as_runner    = new ActionScheduler_QueueRunner();
		$rucss_runner = new \WP_Rocket\Engine\Common\Queue\RUCSSQueueRunner();

		add_action( 'rocket_after_clean_domain', array( $rocket_cf, 'purge_cloudflare' ), 10, 0 );
		add_action( 'after_rocket_clean_files', array( $rocket_cf, 'purge_cloudflare_partial' ), 10, 1 );
		add_action( 'after_rocket_clean_home', array( $rocket_cf, 'purge_cloudflare_home' ), 10, 1 );
		add_action( 'rocket_after_automatic_cache_purge', array( $rocket_cf, 'purge_cloudflare_after_automatic_purge' ), 10, 1 );

		add_action( 'create_term', array( $rocket_purge, 'maybe_purge_cache_on_term_change' ), 10, 3 );
		add_action( 'edit_term', array( $rocket_purge, 'maybe_purge_cache_on_term_change' ), 10, 3 );
		add_action( 'delete_term', array( $rocket_purge, 'maybe_purge_cache_on_term_change' ), 10, 3 );

		add_action( 'deleted_post', array( $cf_hooks, 'purgeCacheByRelevantURLs' ), PHP_INT_MAX, 1 );
		add_action( 'delete_attachment', array( $cf_hooks, 'purgeCacheByRelevantURLs' ), PHP_INT_MAX, 1 );
		add_action( 'transition_post_status', array( $cf_hooks, 'purgeCacheOnPostStatusChange' ), PHP_INT_MAX, 3 );
		add_action( 'transition_comment_status', array( $cf_hooks, 'purgeCacheOnCommentStatusChange' ), PHP_INT_MAX, 3 );
		add_action( 'comment_post', array( $cf_hooks, 'purgeCacheOnNewComment' ), PHP_INT_MAX, 3 );
		add_action( 'switch_theme', array( $cf_hooks, 'purgeCacheEverything' ), PHP_INT_MAX, 0 );

		add_action( 'shutdown', array( $as_runner, 'maybe_dispatch_async_request' ), 10, 0 );
		add_action( 'shutdown', array( $rucss_runner, 'maybe_dispatch_async_request' ), 10, 0 );

		$fake_api = new class() {
			public array $purged_batches = array();
			public function getPageRules( string $zone, string $status ): array {
				return array();
			}
			public function getZoneSetting( string $zone, string $name ): array {
				return array( 'value' => 'on' );
			}
			public function zonePurgeFiles( string $zone, array $files ): bool {
				$this->purged_batches[]   = $files;
				$GLOBALS['test_events'][] = array( 'cf_api:purge_files', count( $files ) );
				return true;
			}
		};

		HS_CF_Deleted_URL_Purger::set_context_factory(
			static fn (): array => array(
				'domain'          => 'hs-manacost.ru',
				'zone_tag'        => '0123456789abcdef0123456789abcdef',
				'api'             => $fake_api,
				'apo_enabled'     => true,
				'apo_device_type' => true,
			)
		);

		return array(
			'api'       => $fake_api,
			'as_runner' => $as_runner,
		);
	}

	$results = array();

	// Scenario 1: Bulk delete 3 published/trashed decks + 1 draft deck + 1 attachment + deferred local callable + plugin PHP_INT_MAX probe runs BEFORE fastcgi_finish_request.
	$env = setup_env();
	add_action(
		'shutdown',
		static function (): void {
			$GLOBALS['test_events'][] = 'plugin_probe_php_int_max';
		},
		PHP_INT_MAX
	);
	do_action( 'admin_init' );
	$GLOBALS['test_posts'][101] = new WP_Post( 101, 'hs_deck', 'publish', 'https://hs-manacost.ru/decks/deck-1/' );
	$GLOBALS['test_posts'][102] = new WP_Post( 102, 'hs_deck', 'publish', 'https://hs-manacost.ru/decks/deck-2/' );
	$GLOBALS['test_posts'][103] = new WP_Post( 103, 'hs_deck', 'trash', 'https://hs-manacost.ru/decks/deck-3/' );
	$GLOBALS['test_posts'][104] = new WP_Post( 104, 'hs_deck', 'draft', 'https://hs-manacost.ru/decks/draft-4/' );
	$GLOBALS['test_posts'][105] = new WP_Post( 105, 'attachment', 'inherit', 'https://hs-manacost.ru/wp-content/uploads/pic.webp' );

	$deferred_local = HS_Editor_Cloudflare_Deferred_Purge::defer_callable(
		static function (): void {
			$GLOBALS['test_events'][] = 'local_decks_cache_cleanup';
		}
	);
	foreach ( array( 101, 102, 103, 104 ) as $id ) {
		do_action( 'before_delete_post', $id, $GLOBALS['test_posts'][ $id ] );
		$post_snapshot = $GLOBALS['test_posts'][ $id ];
		unset( $GLOBALS['test_posts'][ $id ] );
		do_action( 'after_rocket_clean_files', array( $post_snapshot->permalink, 'https://hs-manacost.ru/hearthstone-top-decks/' ) );
		do_action( 'after_rocket_clean_home', '' );
		do_action( 'deleted_post', $id, $post_snapshot );
	}
	do_action( 'delete_attachment', 105 );
	unset( $GLOBALS['test_posts'][105] );

	$events_before_shutdown = $GLOBALS['test_events'];
	$purged_hook_ids        = array();
	add_action(
		'cloudflare_purged_urls',
		static function ( array $urls, array $ids ) use ( &$purged_hook_ids ): void {
			$purged_hook_ids = $ids;
		},
		10,
		2
	);
	do_action( 'shutdown' );

	$results['bulk_delete'] = array(
		'deferred_local'         => $deferred_local,
		'events_before_shutdown' => $events_before_shutdown,
		'events_after_shutdown'  => $GLOBALS['test_events'],
		'fastcgi_calls'          => $GLOBALS['test_fastcgi_called'],
		'desktop_batch'          => $env['api']->purged_batches[0] ?? array(),
		'mobile_batch_count'     => count( $env['api']->purged_batches[1] ?? array() ),
		'purged_hook_ids'        => $purged_hook_ids,
	);

	// Scenario 2: Trash, Unpublish (publish -> draft), and Slug Rename capture pre-mutation URLs so Cloudflare never stays stale.
	$env = setup_env();
	do_action( 'admin_init' );
	$GLOBALS['test_posts'][201] = new WP_Post( 201, 'post', 'publish', 'https://hs-manacost.ru/trashed-article/', 'trashed-article' );
	$GLOBALS['test_posts'][202] = new WP_Post( 202, 'page', 'publish', 'https://hs-manacost.ru/unpublished-page/', 'unpublished-page' );
	$GLOBALS['test_posts'][203] = new WP_Post( 203, 'hs_deck', 'publish', 'https://hs-manacost.ru/decks/old-slug/', 'old-slug' );

	// Trash 201 (simulate WP mutating status to trash + __trashed slug after wp_trash_post).
	do_action( 'wp_trash_post', 201 );
	$GLOBALS['test_posts'][201]->post_status = 'trash';
	$GLOBALS['test_posts'][201]->post_name   = 'trashed-article__trashed';
	$GLOBALS['test_posts'][201]->permalink   = 'https://hs-manacost.ru/?p=201';

	// Unpublish 202 (publish -> draft).
	do_action( 'pre_post_update', 202, array( 'post_status' => 'draft', 'post_name' => 'unpublished-page' ) );
	$GLOBALS['test_posts'][202]->post_status = 'draft';
	$GLOBALS['test_posts'][202]->permalink   = 'https://hs-manacost.ru/?p=202';

	// Rename slug on 203 (old-slug -> new-slug).
	do_action( 'pre_post_update', 203, array( 'post_status' => 'publish', 'post_name' => 'new-slug' ) );
	$GLOBALS['test_posts'][203]->post_name = 'new-slug';
	$GLOBALS['test_posts'][203]->permalink = 'https://hs-manacost.ru/decks/new-slug/';

	do_action( 'shutdown' );
	$results['pre_mutation_capture'] = array(
		'desktop_batch' => $env['api']->purged_batches[0] ?? array(),
	);

	// Scenario 3: Bulk delete 5 public tags -> single deferred rocket_clean_domain + cf_hooks:everything supersedes partials!
	setup_env();
	do_action( 'admin_init' );
	do_action( 'after_rocket_clean_files', array( 'https://hs-manacost.ru/some-post/' ) );
	do_action( 'after_rocket_clean_home', '' );
	for ( $i = 1; $i <= 5; $i++ ) {
		do_action( 'delete_term', $i, $i, 'post_tag' );
	}
	do_action( 'edit_term', 99, 99, 'deck_archetype' );
	$before_term_shutdown = $GLOBALS['test_events'];
	do_action( 'shutdown' );
	$results['bulk_terms'] = array(
		'events_before_shutdown' => $before_term_shutdown,
		'events_after_shutdown'  => $GLOBALS['test_events'],
	);

	// Scenario 4: Read-only admin GET when ActionScheduler is locked does NOT call fastcgi_finish_request().
	setup_env();
	$GLOBALS['test_as_locked'] = true;
	do_action( 'admin_init' );
	do_action( 'shutdown' );
	$results['readonly_locked_get'] = array(
		'fastcgi_calls' => $GLOBALS['test_fastcgi_called'],
	);

	// Scenario 5: unhook_dispatch_async_request() is respected and ActionScheduler does NOT run.
	$env = setup_env();
	do_action( 'admin_init' );
	remove_action( 'shutdown', array( $env['as_runner'], 'maybe_dispatch_async_request' ), 10 );
	do_action( 'shutdown' );
	$results['unhooked_as'] = array(
		'events'        => $GLOBALS['test_events'],
		'fastcgi_calls' => $GLOBALS['test_fastcgi_called'],
	);

	// Scenario 6: Excluded actions (manacost_purge_cache, as_async_request_queue_runner, rocket_purge_cloudflare) and unauthenticated stay synchronous.
	setup_env();
	$_REQUEST['action'] = 'as_async_request_queue_runner';
	do_action( 'admin_init' );
	do_action( 'rocket_after_clean_domain' );
	$as_worker_events = $GLOBALS['test_events'];

	setup_env();
	$_REQUEST['action'] = 'manacost_purge_cache';
	do_action( 'admin_init' );
	do_action( 'rocket_after_clean_domain' );
	$manual_purge_events = $GLOBALS['test_events'];

	setup_env();
	$GLOBALS['test_logged_in'] = false;
	do_action( 'admin_init' );
	do_action( 'after_rocket_clean_home', '' );
	$unauth_events = $GLOBALS['test_events'];

	$results['bypasses'] = array(
		'as_worker'    => $as_worker_events,
		'manual_purge' => $manual_purge_events,
		'unauth'       => $unauth_events,
	);

	// Scenario 7: Zone metadata cache (GET hit/miss, null URL safety, DELETE bypass, non-200 bypass, proxy bypass, invalidation on PATCH).
	setup_env();
	$zone        = 'c7af4769b4230cfdea6838af14f359e6';
	$url_rules   = "https://api.cloudflare.com/client/v4/zones/{$zone}/pagerules?status=active";
	$url_https   = "https://api.cloudflare.com/client/v4/zones/{$zone}/settings/always_use_https";
	$url_purge   = "https://api.cloudflare.com/client/v4/zones/{$zone}/purge_cache";
	$ok_response = array(
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'body'     => '{"success":true,"result":[]}',
	);
	$err_500     = array(
		'response' => array( 'code' => 500, 'message' => 'Error' ),
		'body'     => '{"success":false}',
	);

	$null_url_safe     = false === apply_filters( 'pre_http_request', false, array( 'method' => 'GET' ), null );
	$non_arr_args_safe = false === apply_filters( 'pre_http_request', false, 'invalid', $url_rules );
	$null_resp_safe    = $ok_response === apply_filters( 'http_response', $ok_response, 'invalid', null );

	$miss_before_store = apply_filters( 'pre_http_request', false, array( 'method' => 'GET' ), $url_rules );
	apply_filters( 'http_response', $err_500, array( 'method' => 'GET' ), $url_rules );
	$miss_after_500 = apply_filters( 'pre_http_request', false, array( 'method' => 'GET' ), $url_rules );
	apply_filters( 'http_response', $ok_response, array( 'method' => 'GET' ), $url_rules );
	$hit_after_200 = apply_filters( 'pre_http_request', false, array( 'method' => 'GET' ), $url_rules );

	apply_filters( 'http_response', $ok_response, array( 'method' => 'DELETE' ), $url_purge );
	$delete_bypass = apply_filters( 'pre_http_request', false, array( 'method' => 'DELETE' ), $url_purge );

	$GLOBALS['test_doing_ajax'] = true;
	$_REQUEST['action']         = 'cloudflare_proxy';
	$proxy_bypass               = apply_filters( 'pre_http_request', false, array( 'method' => 'GET' ), $url_rules );
	$GLOBALS['test_doing_ajax'] = false;
	$_REQUEST                   = array();

	apply_filters( 'http_response', array( 'response' => array( 'code' => 200 ), 'body' => '{"success":true,"result":{"value":"on"}}' ), array( 'method' => 'GET' ), $url_https );
	$https_hit_before_patch = apply_filters( 'pre_http_request', false, array( 'method' => 'GET' ), $url_https );
	apply_filters( 'http_response', $ok_response, array( 'method' => 'PATCH' ), $url_https );
	$https_miss_after_patch = apply_filters( 'pre_http_request', false, array( 'method' => 'GET' ), $url_https );

	$results['zone_meta_cache'] = array(
		'null_url_safe'          => $null_url_safe,
		'non_arr_args_safe'      => $non_arr_args_safe,
		'null_resp_safe'         => $null_resp_safe,
		'miss_before_store'      => false === $miss_before_store,
		'miss_after_500'         => false === $miss_after_500,
		'hit_after_200_code'     => is_array( $hit_after_200 ) ? (int) ( $hit_after_200['response']['code'] ?? 0 ) : 0,
		'hit_after_200_body'     => is_array( $hit_after_200 ) ? (string) ( $hit_after_200['body'] ?? '' ) : '',
		'delete_bypass'          => false === $delete_bypass,
		'proxy_bypass'           => false === $proxy_bypass,
		'https_hit_before_patch' => is_array( $https_hit_before_patch ),
		'https_miss_after_patch' => false === $https_miss_after_patch,
	);

	echo json_encode( $results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
}
