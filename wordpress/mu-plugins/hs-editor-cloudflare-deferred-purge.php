<?php
/**
 * Plugin Name: HS Editor Cloudflare Deferred Purge
 * Description: Defers and deduplicates blocking Cloudflare, WP Rocket term-change, and background queue work in wp-admin until after fastcgi_finish_request().
 *
 * @package HSEditorCloudflareDeferredPurge
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-editor-cloudflare-deferred-purge/class-cf-zone-meta-cache.php';
require_once __DIR__ . '/hs-editor-cloudflare-deferred-purge/class-cf-deleted-url-purger.php';

/**
 * Keeps WordPress database mutations synchronous while completing blocking cache
 * purges and async queue dispatches after FastCGI has sent the admin response.
 */
final class HS_Editor_Cloudflare_Deferred_Purge {
	private const ROCKET_CF_CLASS        = 'WP_Rocket\\ThirdParty\\Plugins\\CDN\\Cloudflare';
	private const ROCKET_PURGE_CLASS     = 'WP_Rocket\\Engine\\Cache\\PurgeActionsSubscriber';
	private const CF_HOOKS_CLASSES       = array(
		'Cloudflare\\APO\\WordPress\\Hooks',
		'CF\\WordPress\\Hooks',
	);
	private const ASYNC_SHUTDOWN_HOOKS   = array(
		'ActionScheduler_QueueRunner' => 'maybe_dispatch_async_request',
		'WP_Rocket\\Engine\\Common\\Queue\\RUCSSQueueRunner' => 'maybe_dispatch_async_request',
	);
	private const EXPLICIT_PURGE_ACTIONS = array(
		'cloudflare_proxy',
		'manacost_purge_cache',
		'purge_cache',
	);

	/**
	 * Whether hooks have been wrapped for the current request.
	 *
	 * @var bool
	 */
	private static bool $prepared = false;

	/**
	 * Whether we are currently flushing post-response tasks.
	 *
	 * @var bool
	 */
	private static bool $flushing = false;

	/**
	 * Registered Cloudflare Hooks instance captured during wrapping.
	 *
	 * @var object|null
	 */
	private static ?object $cf_hooks_instance = null;

	/**
	 * Whether a full-zone purge was requested (supersedes partial and home purges).
	 *
	 * @var bool
	 */
	private static bool $purge_everything = false;

	/**
	 * Original WP Rocket Cloudflare full-zone purge callback.
	 *
	 * @var callable|null
	 */
	private static $rocket_purge_everything_cb = null;

	/**
	 * Original Cloudflare plugin full-zone purge callback.
	 *
	 * @var callable|null
	 */
	private static $cf_purge_everything_cb = null;

	/**
	 * Original WP Rocket Cloudflare partial URL purge callback.
	 *
	 * @var callable|null
	 */
	private static $rocket_partial_cb = null;

	/**
	 * Deduplicated URLs queued for WP Rocket partial Cloudflare purge.
	 *
	 * @var array<string, bool>
	 */
	private static array $pending_rocket_partial_urls = array();

	/**
	 * Original WP Rocket Cloudflare homepage purge callback.
	 *
	 * @var callable|null
	 */
	private static $rocket_home_cb = null;

	/**
	 * Deduplicated languages queued for WP Rocket homepage Cloudflare purge.
	 *
	 * @var array<string, bool>
	 */
	private static array $pending_home_langs = array();

	/**
	 * Original WP Rocket automatic cache purge callback.
	 *
	 * @var callable|null
	 */
	private static $rocket_auto_purge_cb = null;

	/**
	 * Deleted cache batches queued for WP Rocket automatic purge.
	 *
	 * @var array<int, mixed>
	 */
	private static array $pending_rocket_auto_deleted = array();

	/**
	 * Original Cloudflare Hooks purgeCacheByRelevantURLs callback.
	 *
	 * @var callable|null
	 */
	private static $cf_relevant_urls_cb = null;

	/**
	 * Deduplicated surviving post IDs queued for Cloudflare Hooks purge.
	 *
	 * @var array<int, bool>
	 */
	private static array $pending_cf_post_ids = array();

	/**
	 * Deduplicated URLs captured before permanent post or attachment deletion.
	 *
	 * @var array<string, bool>
	 */
	private static array $pending_deleted_urls = array();

	/**
	 * Post or attachment IDs whose pre-delete URLs will be purged.
	 *
	 * @var array<int, bool>
	 */
	private static array $pending_deleted_post_ids = array();

	/**
	 * Post or attachment IDs already inspected during deletion in this request.
	 *
	 * @var array<int, bool>
	 */
	private static array $seen_deleted_post_ids = array();

	/**
	 * Whether a public term change requested rocket_clean_domain().
	 *
	 * @var bool
	 */
	private static bool $pending_rocket_clean_domain = false;

	/**
	 * Deferred first-party local cleanup callables.
	 *
	 * @var array<int, callable>
	 */
	private static array $pending_callables = array();

	/**
	 * Deferred shutdown async queue dispatchers.
	 *
	 * @var array<int, callable>
	 */
	private static array $pending_async_dispatchers = array();

	/**
	 * Registers handlers for zone metadata caching, wp-admin deferral, and shutdown flushing.
	 *
	 * @return void
	 */
	public static function boot(): void {
		HS_CF_Zone_Meta_Cache::boot();

		add_action( 'admin_init', array( __CLASS__, 'prepare_admin_request' ), PHP_INT_MAX );
		add_action( 'pre_post_update', array( __CLASS__, 'prepare_editor_save' ), 1, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'capture_post_urls_before_delete' ), 1, 2 );
		add_action( 'delete_attachment', array( __CLASS__, 'capture_attachment_urls_before_delete' ), 1, 1 );
		// Complete other WordPress shutdown work before finishing the response and flushing purges.
		add_action( 'shutdown', array( __CLASS__, 'finish_after_response' ), PHP_INT_MAX );
	}

	/**
	 * Resets static state (used by unit tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$prepared                    = false;
		self::$flushing                    = false;
		self::$cf_hooks_instance           = null;
		self::$purge_everything            = false;
		self::$rocket_purge_everything_cb  = null;
		self::$cf_purge_everything_cb      = null;
		self::$rocket_partial_cb           = null;
		self::$pending_rocket_partial_urls = array();
		self::$rocket_home_cb              = null;
		self::$pending_home_langs          = array();
		self::$rocket_auto_purge_cb        = null;
		self::$pending_rocket_auto_deleted = array();
		self::$cf_relevant_urls_cb         = null;
		self::$pending_cf_post_ids         = array();
		self::$pending_deleted_urls        = array();
		self::$pending_deleted_post_ids    = array();
		self::$seen_deleted_post_ids       = array();
		self::$pending_rocket_clean_domain = false;
		self::$pending_callables           = array();
		self::$pending_async_dispatchers   = array();
		HS_CF_Zone_Meta_Cache::reset();
		HS_CF_Deleted_URL_Purger::set_context_factory( null );
	}

	/**
	 * Allows first-party MU-plugins (e.g. Manacost_Cache_Purge) to defer a side-effect-safe
	 * local cache cleanup callable until right after fastcgi_finish_request().
	 *
	 * @param callable $callback Zero-arg cleanup callable.
	 * @return bool True if deferred, false if caller should execute synchronously.
	 */
	public static function defer_callable( callable $callback ): bool {
		if ( self::$flushing || ! self::can_defer_admin_request() ) {
			return false;
		}

		self::prepare_admin_request();
		self::$pending_callables[] = $callback;
		return true;
	}

	/**
	 * Wraps blocking purge and async queue hooks for authenticated wp-admin requests.
	 *
	 * @return void
	 */
	public static function prepare_admin_request(): void {
		if ( self::$prepared || ! self::can_defer_admin_request() ) {
			return;
		}
		self::$prepared = true;

		self::wrap_wp_rocket_cloudflare_hooks();
		self::wrap_official_cloudflare_hooks();
		self::wrap_wp_rocket_term_purge_hooks();
		self::wrap_shutdown_async_dispatchers();
	}

	/**
	 * Backwards-compatible entry point ensuring editor saves always have hooks wrapped.
	 *
	 * @param int                  $post_id Post being updated.
	 * @param array<string, mixed> $data    New post fields.
	 * @return void
	 */
	public static function prepare_editor_save( int $post_id, array $data ): void {
		unset( $data );

		if ( $post_id <= 0
			|| ! current_user_can( 'edit_post', $post_id )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
		) {
			return;
		}

		self::prepare_admin_request();
	}

	/**
	 * Captures related URLs before WordPress deletes the post row and term relationships.
	 *
	 * @param int          $post_id Post ID being permanently deleted.
	 * @param WP_Post|null $post    Post object when passed by WordPress core.
	 * @return void
	 */
	public static function capture_post_urls_before_delete( int $post_id, $post = null ): void {
		if ( self::$flushing || ! self::can_defer_admin_request() ) {
			return;
		}

		self::prepare_admin_request();
		$post_obj = $post instanceof WP_Post ? $post : null;
		$urls     = HS_CF_Deleted_URL_Purger::capture_post_urls( $post_id, $post_obj, self::$cf_hooks_instance );
		self::record_deleted_urls( $post_id, $urls );
	}

	/**
	 * Captures attachment image URLs before WordPress deletes the attachment record.
	 *
	 * @param int $post_id Attachment ID being deleted.
	 * @return void
	 */
	public static function capture_attachment_urls_before_delete( int $post_id ): void {
		if ( self::$flushing || ! self::can_defer_admin_request() ) {
			return;
		}

		self::prepare_admin_request();
		$urls = HS_CF_Deleted_URL_Purger::capture_post_urls( $post_id, null, self::$cf_hooks_instance );
		self::record_deleted_urls( $post_id, $urls );
	}

	/**
	 * Finishes the FastCGI response to the browser, then flushes deduplicated purges and queues.
	 *
	 * @return void
	 */
	public static function finish_after_response(): void {
		if ( ! self::has_pending_work() ) {
			return;
		}

		self::$flushing = true;

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		// 1. First-party deferred local cache cleanups (e.g. decks listing cache).
		$callables               = self::$pending_callables;
		self::$pending_callables = array();
		foreach ( $callables as $callable ) {
			call_user_func( $callable );
		}

		// 2. WP Rocket full-domain clean from public term changes (at most once per request).
		$run_domain_clean                  = self::$pending_rocket_clean_domain;
		self::$pending_rocket_clean_domain = false;
		if ( $run_domain_clean && function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}

		// 3. Deduplicated Cloudflare purges.
		self::flush_cloudflare_purges();

		// 4. Deferred background queue dispatchers (ActionScheduler, RUCSS).
		$dispatchers                     = self::$pending_async_dispatchers;
		self::$pending_async_dispatchers = array();
		foreach ( $dispatchers as $dispatcher ) {
			call_user_func( $dispatcher );
		}

		self::$flushing = false;
	}

	/**
	 * Checks whether the current request is eligible for post-response deferral.
	 *
	 * @return bool
	 */
	private static function can_defer_admin_request(): bool {
		if ( ! function_exists( 'fastcgi_finish_request' )
			|| ! is_admin()
			|| ! is_user_logged_in()
			|| wp_doing_cron()
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		) {
			return false;
		}

		return ! self::is_explicit_cache_purge_request();
	}

	/**
	 * Keeps explicit manual cache-purge actions synchronous so admins see live results.
	 *
	 * @return bool
	 */
	private static function is_explicit_cache_purge_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Action name routing only.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		return '' !== $action && in_array( $action, self::EXPLICIT_PURGE_ACTIONS, true );
	}

	/**
	 * Checks whether any deferred work is queued for shutdown.
	 *
	 * @return bool
	 */
	private static function has_pending_work(): bool {
		return self::$purge_everything
			|| self::$pending_rocket_clean_domain
			|| ! empty( self::$pending_rocket_partial_urls )
			|| ! empty( self::$pending_home_langs )
			|| ! empty( self::$pending_rocket_auto_deleted )
			|| ! empty( self::$pending_cf_post_ids )
			|| ! empty( self::$pending_deleted_urls )
			|| ! empty( self::$pending_callables )
			|| ! empty( self::$pending_async_dispatchers );
	}

	/**
	 * Wraps WP Rocket's Cloudflare CDN integration hooks.
	 *
	 * @return void
	 */
	private static function wrap_wp_rocket_cloudflare_hooks(): void {
		$full = self::find_callback( 'rocket_after_clean_domain', array( self::ROCKET_CF_CLASS ), 'purge_cloudflare' );
		if ( null !== $full && remove_action( 'rocket_after_clean_domain', $full['callback'], $full['priority'] ) ) {
			self::$rocket_purge_everything_cb = $full['callback'];
			add_action(
				'rocket_after_clean_domain',
				static function (): void {
					self::$purge_everything = true;
				},
				$full['priority'],
				$full['accepted_args']
			);
		}

		$partial = self::find_callback( 'after_rocket_clean_files', array( self::ROCKET_CF_CLASS ), 'purge_cloudflare_partial' );
		if ( null !== $partial && remove_action( 'after_rocket_clean_files', $partial['callback'], $partial['priority'] ) ) {
			self::$rocket_partial_cb = $partial['callback'];
			add_action(
				'after_rocket_clean_files',
				static function ( $urls = array() ): void {
					if ( ! is_array( $urls ) ) {
						return;
					}
					foreach ( $urls as $url ) {
						if ( is_string( $url ) && '' !== $url ) {
							self::$pending_rocket_partial_urls[ $url ] = true;
						}
					}
				},
				$partial['priority'],
				$partial['accepted_args']
			);
		}

		$home = self::find_callback( 'after_rocket_clean_home', array( self::ROCKET_CF_CLASS ), 'purge_cloudflare_home' );
		if ( null !== $home && remove_action( 'after_rocket_clean_home', $home['callback'], $home['priority'] ) ) {
			self::$rocket_home_cb = $home['callback'];
			add_action(
				'after_rocket_clean_home',
				static function ( $lang = '' ): void {
					self::$pending_home_langs[ (string) $lang ] = true;
				},
				$home['priority'],
				$home['accepted_args']
			);
		}

		$auto = self::find_callback( 'rocket_after_automatic_cache_purge', array( self::ROCKET_CF_CLASS ), 'purge_cloudflare_after_automatic_purge' );
		if ( null !== $auto && remove_action( 'rocket_after_automatic_cache_purge', $auto['callback'], $auto['priority'] ) ) {
			self::$rocket_auto_purge_cb = $auto['callback'];
			add_action(
				'rocket_after_automatic_cache_purge',
				static function ( $deleted = array() ): void {
					if ( ! empty( $deleted ) ) {
						self::$pending_rocket_auto_deleted[] = $deleted;
					}
				},
				$auto['priority'],
				$auto['accepted_args']
			);
		}
	}

	/**
	 * Wraps the official Cloudflare plugin hooks (including deleted_post which WP Rocket fails to unregister at PHP_INT_MAX).
	 *
	 * @return void
	 */
	private static function wrap_official_cloudflare_hooks(): void {
		foreach ( array( 'deleted_post', 'delete_attachment' ) as $delete_hook ) {
			$found = self::find_callback( $delete_hook, self::CF_HOOKS_CLASSES, 'purgeCacheByRelevantURLs' );
			if ( null === $found || ! remove_action( $delete_hook, $found['callback'], $found['priority'] ) ) {
				continue;
			}
			self::remember_cf_hooks( $found['callback'] );
			add_action(
				$delete_hook,
				static function ( $post_id = 0, $post = null ): void {
					$id = (int) $post_id;
					if ( $id <= 0 || isset( self::$seen_deleted_post_ids[ $id ] ) ) {
						return;
					}
					$post_obj = $post instanceof WP_Post ? $post : null;
					$urls     = HS_CF_Deleted_URL_Purger::capture_post_urls( $id, $post_obj, self::$cf_hooks_instance );
					self::record_deleted_urls( $id, $urls );
				},
				$found['priority'],
				max( 2, $found['accepted_args'] )
			);
		}

		$status = self::find_callback( 'transition_post_status', self::CF_HOOKS_CLASSES, 'purgeCacheOnPostStatusChange' );
		if ( null !== $status && remove_action( 'transition_post_status', $status['callback'], $status['priority'] ) ) {
			self::remember_cf_hooks( $status['callback'] );
			add_action(
				'transition_post_status',
				static function ( $new_status, $old_status, $post ): void {
					if ( ( 'publish' === $new_status || 'publish' === $old_status ) && $post instanceof WP_Post ) {
						self::$pending_cf_post_ids[ (int) $post->ID ] = true;
					}
				},
				$status['priority'],
				$status['accepted_args']
			);
		}

		$comment_status = self::find_callback( 'transition_comment_status', self::CF_HOOKS_CLASSES, 'purgeCacheOnCommentStatusChange' );
		if ( null !== $comment_status && remove_action( 'transition_comment_status', $comment_status['callback'], $comment_status['priority'] ) ) {
			self::remember_cf_hooks( $comment_status['callback'] );
			add_action(
				'transition_comment_status',
				static function ( $new_status, $old_status, $comment ): void {
					if ( $old_status !== $new_status
						&& ( 'approved' === $old_status || 'approved' === $new_status )
						&& is_object( $comment )
						&& ! empty( $comment->comment_post_ID )
					) {
						self::$pending_cf_post_ids[ (int) $comment->comment_post_ID ] = true;
					}
				},
				$comment_status['priority'],
				$comment_status['accepted_args']
			);
		}

		$comment_new = self::find_callback( 'comment_post', self::CF_HOOKS_CLASSES, 'purgeCacheOnNewComment' );
		if ( null !== $comment_new && remove_action( 'comment_post', $comment_new['callback'], $comment_new['priority'] ) ) {
			self::remember_cf_hooks( $comment_new['callback'] );
			add_action(
				'comment_post',
				static function ( $comment_id, $comment_approved, $comment_data = array() ): void {
					unset( $comment_id );
					if ( 1 === (int) $comment_approved && is_array( $comment_data ) && ! empty( $comment_data['comment_post_ID'] ) ) {
						self::$pending_cf_post_ids[ (int) $comment_data['comment_post_ID'] ] = true;
					}
				},
				$comment_new['priority'],
				$comment_new['accepted_args']
			);
		}

		foreach ( array( 'switch_theme', 'customize_save_after', 'autoptimize_action_cachepurged' ) as $everything_hook ) {
			$found = self::find_callback( $everything_hook, self::CF_HOOKS_CLASSES, 'purgeCacheEverything' );
			if ( null === $found || ! remove_action( $everything_hook, $found['callback'], $found['priority'] ) ) {
				continue;
			}
			self::remember_cf_hooks( $found['callback'] );
			self::$cf_purge_everything_cb = $found['callback'];
			add_action(
				$everything_hook,
				static function (): void {
					self::$purge_everything = true;
				},
				$found['priority'],
				$found['accepted_args']
			);
		}
	}

	/**
	 * Wraps WP Rocket's synchronous full-domain term-change purge so tag/category/archetype
	 * CRUD and bulk deletes finish instantly and clean the domain once after response.
	 *
	 * @return void
	 */
	private static function wrap_wp_rocket_term_purge_hooks(): void {
		foreach ( array( 'create_term', 'edit_term', 'delete_term' ) as $term_hook ) {
			$found = self::find_callback( $term_hook, array( self::ROCKET_PURGE_CLASS ), 'maybe_purge_cache_on_term_change' );
			if ( null === $found || ! remove_action( $term_hook, $found['callback'], $found['priority'] ) ) {
				continue;
			}
			add_action(
				$term_hook,
				static function ( $term_id, $tt_id, $taxonomy ): void {
					unset( $term_id, $tt_id );
					if ( function_exists( 'rocket_is_importing' ) && rocket_is_importing() ) {
						return;
					}
					$tax_obj = get_taxonomy( (string) $taxonomy );
					if ( $tax_obj instanceof WP_Taxonomy && $tax_obj->public && $tax_obj->publicly_queryable ) {
						self::$pending_rocket_clean_domain = true;
					}
				},
				$found['priority'],
				$found['accepted_args']
			);
		}
	}

	/**
	 * Moves non-blocking loopback queue dispatchers (ActionScheduler, RUCSS) past fastcgi_finish_request().
	 *
	 * @return void
	 */
	private static function wrap_shutdown_async_dispatchers(): void {
		foreach ( self::ASYNC_SHUTDOWN_HOOKS as $class_name => $method ) {
			$found = self::find_callback( 'shutdown', array( $class_name ), $method );
			if ( null === $found || ! remove_action( 'shutdown', $found['callback'], $found['priority'] ) ) {
				continue;
			}
			self::$pending_async_dispatchers[] = $found['callback'];
		}
	}

	/**
	 * Flushes all queued Cloudflare purges in deduplicated batches.
	 *
	 * @return void
	 */
	private static function flush_cloudflare_purges(): void {
		$purge_everything = self::$purge_everything;
		$partial_urls     = array_keys( self::$pending_rocket_partial_urls );
		$home_langs       = array_keys( self::$pending_home_langs );
		$auto_deleted     = self::$pending_rocket_auto_deleted;
		$cf_post_ids      = array_keys( self::$pending_cf_post_ids );
		$deleted_urls     = array_keys( self::$pending_deleted_urls );
		$deleted_post_ids = array_keys( self::$pending_deleted_post_ids );

		self::$purge_everything            = false;
		self::$pending_rocket_partial_urls = array();
		self::$pending_home_langs          = array();
		self::$pending_rocket_auto_deleted = array();
		self::$pending_cf_post_ids         = array();
		self::$pending_deleted_urls        = array();
		self::$pending_deleted_post_ids    = array();
		self::$seen_deleted_post_ids       = array();

		if ( $purge_everything ) {
			if ( is_callable( self::$rocket_purge_everything_cb ) ) {
				call_user_func( self::$rocket_purge_everything_cb );
			} elseif ( is_callable( self::$cf_purge_everything_cb ) ) {
				call_user_func( self::$cf_purge_everything_cb );
			}
			return;
		}

		if ( ! empty( $partial_urls ) && is_callable( self::$rocket_partial_cb ) ) {
			call_user_func( self::$rocket_partial_cb, $partial_urls );
		}

		if ( ! empty( $home_langs ) && is_callable( self::$rocket_home_cb ) ) {
			foreach ( $home_langs as $lang ) {
				call_user_func( self::$rocket_home_cb, $lang );
			}
		}

		if ( ! empty( $auto_deleted ) && is_callable( self::$rocket_auto_purge_cb ) ) {
			foreach ( $auto_deleted as $deleted_batch ) {
				call_user_func( self::$rocket_auto_purge_cb, $deleted_batch );
			}
		}

		if ( ! empty( $cf_post_ids ) && is_callable( self::$cf_relevant_urls_cb ) ) {
			call_user_func( self::$cf_relevant_urls_cb, $cf_post_ids );
		}

		if ( ! empty( $deleted_urls ) ) {
			HS_CF_Deleted_URL_Purger::purge_urls( $deleted_urls, $deleted_post_ids );
		}
	}

	/**
	 * Records captured URLs for a post or attachment being permanently deleted.
	 *
	 * @param int                $post_id Post or attachment ID.
	 * @param array<int, string> $urls    Pre-captured URLs.
	 * @return void
	 */
	private static function record_deleted_urls( int $post_id, array $urls ): void {
		if ( $post_id > 0 ) {
			self::$seen_deleted_post_ids[ $post_id ] = true;
		}
		$added = false;
		foreach ( $urls as $url ) {
			if ( '' !== $url ) {
				self::$pending_deleted_urls[ $url ] = true;
				$added                              = true;
			}
		}
		if ( $added && $post_id > 0 ) {
			self::$pending_deleted_post_ids[ $post_id ] = true;
		}
	}

	/**
	 * Remembers the registered Cloudflare Hooks instance and its purgeCacheByRelevantURLs callback.
	 *
	 * @param callable $callback Object callback array.
	 * @return void
	 */
	private static function remember_cf_hooks( callable $callback ): void {
		if ( ! is_array( $callback ) || ! is_object( $callback[0] ) ) {
			return;
		}
		self::$cf_hooks_instance = $callback[0];
		if ( null === self::$cf_relevant_urls_cb && is_callable( array( $callback[0], 'purgeCacheByRelevantURLs' ) ) ) {
			self::$cf_relevant_urls_cb = array( $callback[0], 'purgeCacheByRelevantURLs' );
		}
	}

	/**
	 * Finds a registered object callback matching one of the expected classes and method name.
	 *
	 * @param string             $hook        WordPress action name.
	 * @param array<int, string> $class_names Allowed class names.
	 * @param string             $method      Callback method name.
	 * @return array{callback:callable,priority:int,accepted_args:int}|null
	 */
	private static function find_callback( string $hook, array $class_names, string $method ): ?array {
		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
			return null;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$callback = $entry['function'] ?? null;
				if ( ! is_array( $callback )
					|| ! isset( $callback[0], $callback[1] )
					|| ! is_object( $callback[0] )
					|| $callback[1] !== $method
					|| ! is_callable( $callback )
				) {
					continue;
				}
				foreach ( $class_names as $class_name ) {
					if ( is_a( $callback[0], $class_name ) ) {
						return array(
							'callback'      => $callback,
							'priority'      => (int) $priority,
							'accepted_args' => (int) ( $entry['accepted_args'] ?? 1 ),
						);
					}
				}
			}
		}

		return null;
	}
}

HS_Editor_Cloudflare_Deferred_Purge::boot();
