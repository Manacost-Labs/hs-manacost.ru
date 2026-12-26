<?php
/**
 * Plugin Name: HS Admin Ajax Guard
 * Description: Short-circuits noisy public AJAX actions and audits admin-ajax load safely.
 * Version: 1.1.7
 * Author: Manacost
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Rate limits public endpoints and serves cached clients without incrementing page views. */
final class HS_Admin_Ajax_Guard {
	private const AUDIT_LOG             = '/var/log/hs-manacost-admin-ajax.log';
	private const SLOW_MS               = 1000;
	private const SEARCH_MIN_CHARS      = 3;
	private const SEARCH_MAX_PER_MINUTE = 30;

	/**
	 * Request start in seconds.
	 *
	 * @var float
	 */
	private static float $started_at = 0.0;

	/**
	 * Reason for skipping or forwarding the request.
	 *
	 * @var string
	 */
	private static string $guard_result = '';

	/** Attach the compatibility handlers before the theme handles the request. */
	public static function boot(): void {
		self::$started_at = microtime( true );

		if ( wp_doing_ajax() ) {
			register_shutdown_function( array( __CLASS__, 'audit_shutdown' ) );
		}

		add_action( 'admin_init', array( __CLASS__, 'short_circuit_noisy_ajax' ), 0 );
		add_action( 'wp_ajax_td_ajax_update_post_views', array( __CLASS__, 'lightweight_newspaper_view_json' ), 0 );
		add_action( 'wp_ajax_nopriv_td_ajax_update_post_views', array( __CLASS__, 'lightweight_newspaper_view_json' ), 0 );
		add_action( 'wp_ajax_td_ajax_update_views', array( __CLASS__, 'lightweight_newspaper_view_json' ), 0 );
		add_action( 'wp_ajax_nopriv_td_ajax_update_views', array( __CLASS__, 'lightweight_newspaper_view_json' ), 0 );
		add_action( 'wp_ajax_td_ajax_get_views', array( __CLASS__, 'newspaper_views_json' ), 0 );
		add_action( 'wp_ajax_nopriv_td_ajax_get_views', array( __CLASS__, 'newspaper_views_json' ), 0 );
	}

	/** Stop duplicate or invalid public requests before expensive handlers run. */
	public static function short_circuit_noisy_ajax(): void {
		if ( ! wp_doing_ajax() ) {
			return;
		}

		$action = self::action();

		if ( in_array( $action, array( 'td_ajax_update_post_views', 'td_ajax_update_views' ), true ) ) {
			self::lightweight_newspaper_view_json();
		}

		self::short_circuit_public_deck_analytics( $action );
		self::short_circuit_public_monitoring_hit( $action );
		self::short_circuit_public_action_scheduler_runner( $action );
		self::short_circuit_public_newspaper_search( $action );

		if ( ! self::is_logged_in() && 'td_ajax_get_views' === $action ) {
			self::newspaper_views_json();
		}

		if ( ! self::is_logged_in() && self::is_public_newspaper_ping( $action ) ) {
			self::no_content();
		}
	}

	/**
	 * Recognize actionless pings from cached Newspaper clients.
	 *
	 * @param string $action Requested AJAX action.
	 */
	private static function is_public_newspaper_ping( string $action ): bool {
		if ( '' !== $action ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A public ping only receives a 204.
		$theme_name = isset( $_REQUEST['td_theme_name'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['td_theme_name'] ) ) : '';

		return strcasecmp( $theme_name, 'Newspaper' ) === 0;
	}

	/** Finish a legacy ping without a cacheable response. */
	public static function no_content(): void {
		http_response_code( 204 );
		status_header( 204 );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		exit;
	}

	/** Send an empty response for older integrations. */
	public static function empty_json(): void {
		wp_send_json( array() );
	}

	/** Classify the request for auditing and return totals without counting another view. */
	public static function lightweight_newspaper_view_json(): void {
		$post_ids = self::request_post_ids();
		self::classify_newspaper_view( $post_ids[0] ?? 0 );
		self::send_view_totals( $post_ids );
	}

	/** Read all requested totals with a single bounded query. */
	public static function newspaper_views_json(): void {
		self::send_view_totals( self::request_post_ids() );
	}

	/**
	 * Serve both legacy view actions with the same bounded read.
	 *
	 * @param array<int,int> $post_ids Validated article IDs.
	 */
	private static function send_view_totals( array $post_ids ): void {
		if ( empty( $post_ids ) ) {
			self::send_legacy_json( array() );
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$sql          = $wpdb->prepare(
			"SELECT post_id, meta_value
			FROM {$wpdb->postmeta}
			WHERE meta_key = %s AND post_id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated %d placeholders only.
			array_merge( array( 'post_views_count' ), $post_ids )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One prepared read of live totals updated outside the WordPress object cache.
		$rows  = $wpdb->get_results( $sql, OBJECT_K );
		$views = array();

		foreach ( $post_ids as $post_id ) {
			$views[ $post_id ] = isset( $rows[ $post_id ] ) ? (int) $rows[ $post_id ]->meta_value : 0;
		}

		self::send_legacy_json( $views );
	}

	/**
	 * Keep the content type expected by the legacy client.
	 *
	 * @param array<int,int> $payload View counts by post ID.
	 */
	private static function send_legacy_json( array $payload ): void {
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ), true );
		echo wp_json_encode( $payload );
		exit;
	}

	/** Write the final response status, timing and request category. */
	public static function audit_shutdown(): void {
		if ( ! wp_doing_ajax() ) {
			return;
		}

		$elapsed_ms = (int) round( ( microtime( true ) - self::$started_at ) * 1000 );
		$action     = self::action();
		$status     = http_response_code();
		$status     = $status ? (int) $status : 200;

		$entry = array(
			'ts'         => gmdate( 'c' ),
			'action'     => '' !== $action ? $action : '-',
			'class'      => self::classify_action( $action ),
			'method'     => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '-',
			'status'     => $status,
			'elapsed_ms' => $elapsed_ms,
			'logged_in'  => self::is_logged_in() ? 1 : 0,
			'role'       => self::current_user_role(),
			'bytes_in'   => isset( $_SERVER['CONTENT_LENGTH'] ) ? min( (int) $_SERVER['CONTENT_LENGTH'], 104857600 ) : 0,
			'referer'    => self::referer_path(),
			'ip_hash'    => self::client_ip_hash(),
			'ua_hash'    => self::user_agent_hash(),
		);

		if ( '' !== self::$guard_result ) {
			$entry['guard'] = self::$guard_result;
		}

		if ( $elapsed_ms >= self::SLOW_MS || $status >= 400 ) {
			$entry['flag'] = $elapsed_ms >= self::SLOW_MS ? 'slow' : 'error';
		}

		self::write_audit_log( $entry );
	}

	/** Read the same action for dispatch and audit. */
	private static function action(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public dispatch and logging only. Deck events verify their own nonce.
		return isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	}

	/**
	 * Read a text field from a public POST request.
	 *
	 * @param string $name Field name.
	 */
	private static function post_text( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public, read-only search and deduplication inputs.
		return isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
	}

	/**
	 * Group related operations for the access report.
	 *
	 * @param string $action Requested AJAX action.
	 */
	private static function classify_action( string $action ): string {
		if ( in_array( $action, array( 'td_ajax_update_post_views', 'td_ajax_update_views', 'td_ajax_get_views', 'manacost_monitoring_hit', 'manacost_monitoring_unique' ), true ) ) {
			return 'views';
		}

		if ( in_array( $action, array( 'hs_decks_filter', 'hs_decks_track_event', 'hs_decks_ad_impression', 'hs_deck_manager_track', 'copy_deck_code', 'vote_deck' ), true ) ) {
			return 'deck';
		}

		if ( str_starts_with( $action, 'tdc_' ) || str_starts_with( $action, 'tdb_' ) || in_array( $action, array( 'heartbeat', 'td_ajax_block', 'td_ajax_search', 'td_ajax_loop' ), true ) ) {
			return 'theme';
		}

		if ( str_starts_with( $action, 'wordfence' ) ) {
			return 'security';
		}

		if ( in_array( $action, array( 'upload-attachment', 'query-attachments', 'imagify_optimize_media', 'imagifybeat' ), true ) ) {
			return 'media';
		}

		if ( 'rocket_beacon' === $action ) {
			return 'performance';
		}

		if ( 'as_async_request_queue_runner' === $action ) {
			return 'scheduler';
		}

		return '' === $action ? 'empty' : 'other';
	}

	/**
	 * Forward only the first eligible anonymous visit to the monitoring plugin.
	 *
	 * @param string $action Requested AJAX action.
	 */
	private static function short_circuit_public_monitoring_hit( string $action ): void {
		if ( 'manacost_monitoring_hit' !== $action || self::is_logged_in() ) {
			return;
		}

		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			return;
		}

		if ( '' === self::monitoring_uid() ) {
			self::$guard_result = 'monitoring_bad_uid';
			wp_send_json_success( array( 'stored' => 0 ) );
		}

		if ( ! self::submitted_post_id() ) {
			self::$guard_result = 'monitoring_nonpost_skipped';
			wp_send_json_success( array( 'stored' => 0 ) );
		}

		self::$guard_result = 'monitoring_view_not_counted_go_primary';

		$post_key = self::monitoring_post_dedupe_key();
		if ( '' !== $post_key && ! wp_cache_add( $post_key, 1, 'hs_ajax_guard', 300 ) ) {
			self::$guard_result = 'monitoring_post_deduped';
			wp_send_json_success( array( 'stored' => 0 ) );
		}

		$event_key = self::monitoring_event_dedupe_key();
		if ( '' !== $event_key && ! wp_cache_add( $event_key, 1, 'hs_ajax_guard', 120 ) ) {
			self::$guard_result = 'monitoring_event_deduped';
			wp_send_json_success( array( 'stored' => 0 ) );
		}

		if ( self::monitoring_minute_budget_exceeded() ) {
			self::$guard_result = 'monitoring_budget_skipped';
			wp_send_json_success( array( 'stored' => 0 ) );
		}
	}

	/** Identify retries of one event from one visitor. */
	private static function monitoring_event_dedupe_key(): string {
		$uid      = self::monitoring_uid();
		$event_id = self::post_text( 'event_id' );
		$event_id = preg_replace( '/[^a-zA-Z0-9_.:-]/', '', (string) $event_id );

		if ( '' === $uid || strlen( $event_id ) < 12 ) {
			return '';
		}

		return 'monitoring_event_' . md5( $uid . '|' . $event_id );
	}

	/** Group repeated hits for this visitor and article. */
	private static function monitoring_post_dedupe_key(): string {
		$uid     = self::monitoring_uid();
		$post_id = self::submitted_post_id();

		if ( '' === $uid || ! $post_id ) {
			return '';
		}

		return 'monitoring_post_' . md5( $uid . '|' . $post_id );
	}

	/** Read the post identifier shared by hit and event requests. */
	private static function submitted_post_id(): int {
		return absint( self::post_text( 'post_id' ) );
	}

	/** Read the anonymous identifier submitted by monitoring. */
	private static function monitoring_uid(): string {
		$uid = self::post_text( 'uid' );
		return self::normalize_monitoring_uid( $uid );
	}

	/** Reuse the visitor cookie for deduplication when available. */
	private static function monitoring_cookie_uid(): string {
		$uid = isset( $_COOKIE['mm_uid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['mm_uid'] ) ) : '';
		return self::normalize_monitoring_uid( $uid );
	}

	/**
	 * Reject identifiers outside the monitoring format.
	 *
	 * @param string $uid Submitted visitor identifier.
	 */
	private static function normalize_monitoring_uid( string $uid ): string {
		$uid = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $uid );

		if ( strlen( $uid ) < 16 || strlen( $uid ) > 96 ) {
			return '';
		}

		return $uid;
	}

	/** Bound monitoring traffic in the shared object cache. */
	private static function monitoring_minute_budget_exceeded(): bool {
		$key   = 'monitoring_budget_' . gmdate( 'YmdHi' );
		$count = wp_cache_incr( $key, 1, 'hs_ajax_guard' );

		if ( false === $count ) {
			wp_cache_add( $key, 1, 'hs_ajax_guard', 90 );
			return false;
		}

		return (int) $count > 120;
	}

	/**
	 * Verify guest event nonces before allowing any cache write.
	 *
	 * @param string $action Requested AJAX action.
	 */
	private static function short_circuit_public_deck_analytics( string $action ): void {
		if ( self::is_logged_in() || ! in_array( $action, array( 'hs_decks_track_event', 'hs_decks_ad_impression' ), true ) ) {
			return;
		}

		if ( ! self::has_valid_hs_decks_nonce() ) {
			self::$guard_result = 'deck_bad_nonce';
			wp_send_json_error( array( 'message' => 'bad_nonce' ), 403 );
		}

		$key = 'hs_decks_ad_impression' === $action
			? self::deck_ad_dedupe_key()
			: self::deck_event_dedupe_key();

		if ( '' === $key ) {
			return;
		}

		$ttl = 'hs_decks_ad_impression' === $action ? 120 : self::deck_event_dedupe_ttl();
		if ( ! wp_cache_add( $key, 1, 'hs_ajax_guard', $ttl ) ) {
			self::$guard_result = 'deck_deduped';
			wp_send_json_success();
		}
	}

	/**
	 * Leave background work to the scheduled CLI runner.
	 *
	 * @param string $action Requested AJAX action.
	 */
	private static function short_circuit_public_action_scheduler_runner( string $action ): void {
		if ( 'as_async_request_queue_runner' !== $action ) {
			return;
		}

		self::$guard_result = 'scheduler_cli_only';
		wp_send_json_success( array( 'queued' => 0 ) );
	}

	/**
	 * Handle short or throttled searches without querying the theme.
	 *
	 * @param string $action Requested AJAX action.
	 */
	private static function short_circuit_public_newspaper_search( string $action ): void {
		if ( 'td_ajax_search' !== $action || self::is_logged_in() ) {
			return;
		}

		$query = self::newspaper_search_query();

		if ( self::string_length( $query ) < self::SEARCH_MIN_CHARS ) {
			self::$guard_result = 'search_short_query';
			self::send_newspaper_search_json( $query );
		}

		if ( self::newspaper_search_rate_limited() ) {
			self::$guard_result = 'search_rate_limited';
			self::send_newspaper_search_json( $query );
		}
	}

	/** Normalize whitespace before applying search limits. */
	private static function newspaper_search_query(): string {
		$query = self::post_text( 'td_string' );
		$query = preg_replace( '/\s+/u', ' ', trim( (string) $query ) );

		return is_string( $query ) ? $query : '';
	}

	/** Count anonymous searches in a per-minute cache bucket. */
	private static function newspaper_search_rate_limited(): bool {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
			return false;
		}

		$key   = 'newspaper_search_' . gmdate( 'YmdHi' ) . '_' . self::client_ip_hash();
		$count = wp_cache_incr( $key, 1, 'hs_ajax_guard' );

		if ( false === $count ) {
			wp_cache_add( $key, 1, 'hs_ajax_guard', 90 );
			return false;
		}

		return (int) $count > self::SEARCH_MAX_PER_MINUTE;
	}

	/**
	 * Return an empty result in the format expected by Newspaper.
	 *
	 * @param string $query Normalized query.
	 */
	private static function send_newspaper_search_json( string $query ): void {
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ), true );
		echo wp_json_encode(
			array(
				'td_data'          => '',
				'td_total_results' => 0,
				'td_total_in_list' => 0,
				'td_search_query'  => esc_attr( $query ),
			)
		);
		exit;
	}

	/**
	 * Measure UTF-8 input where multibyte support is available.
	 *
	 * @param string $value Submitted value.
	 */
	private static function string_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $value );
		}

		return strlen( $value );
	}

	/** Check the nonce issued by the decks plugin. */
	private static function has_valid_hs_decks_nonce(): bool {
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';

		return '' !== $nonce && (bool) wp_verify_nonce( $nonce, 'hs_decks_nonce' );
	}

	/**
	 * Normalize an event field for the deduplication key.
	 *
	 * @param string $name Field name.
	 * @param string $fallback Default for a missing field.
	 */
	private static function deck_field( string $name, string $fallback = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read only after has_valid_hs_decks_nonce().
		return isset( $_POST[ $name ] ) ? sanitize_key( wp_unslash( $_POST[ $name ] ) ) : $fallback;
	}

	/** Fingerprint a deck interaction without retaining the request body. */
	private static function deck_event_dedupe_key(): string {
		$event_type = self::deck_field( 'event_type' );

		if ( '' === $event_type ) {
			return '';
		}

		$parts = array(
			'action'     => 'hs_decks_track_event',
			'event_type' => $event_type,
			'post_id'    => self::submitted_post_id(),
			'post_ids'   => self::deck_event_post_ids(),
			'source'     => self::deck_field( 'source' ),
			'referer'    => self::referer_path(),
			'ip'         => self::client_ip_hash(),
			'ua'         => self::user_agent_hash(),
		);

		$json = wp_json_encode( $parts );
		return false === $json ? '' : 'deck_event_' . md5( $json );
	}

	/**
	 * Canonicalize the event's deck set to keep retries order-independent.
	 *
	 * @return list<int>
	 */
	private static function deck_event_post_ids(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller verified hs_decks_nonce before computing the event key.
		$ids = isset( $_POST['post_ids'] ) && is_array( $_POST['post_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['post_ids'] ) ) : array();
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( empty( $ids ) ) {
			$id = self::submitted_post_id();
			return $id ? array( $id ) : array();
		}

		sort( $ids, SORT_NUMERIC );

		return array_slice( $ids, 0, 30 );
	}

	/** Use separate windows for views and short interactions. */
	private static function deck_event_dedupe_ttl(): int {
		$event_type = self::deck_field( 'event_type' );

		if ( 'deck_view' === $event_type ) {
			return HOUR_IN_SECONDS;
		}

		if ( in_array( $event_type, array( 'image_open', 'proof_open', 'source_click', 'archetype_open' ), true ) ) {
			return 30;
		}

		return 60;
	}

	/** Distinguish placements and pages for impression deduplication. */
	private static function deck_ad_dedupe_key(): string {
		$ad_key = self::deck_field( 'ad', 'boosty_feed' );

		if ( '' === $ad_key ) {
			return '';
		}

		$parts = array(
			'action'  => 'hs_decks_ad_impression',
			'ad'      => $ad_key,
			'referer' => self::referer_path(),
			'ip'      => self::client_ip_hash(),
			'ua'      => self::user_agent_hash(),
		);

		$json = wp_json_encode( $parts );
		return false === $json ? '' : 'deck_ad_' . md5( $json );
	}

	/**
	 * Record only the audit outcome. The views service owns the total.
	 *
	 * @param int $post_id First requested article or zero.
	 */
	private static function classify_newspaper_view( int $post_id ): void {
		if ( self::is_logged_in() && function_exists( 'current_user_can' ) && current_user_can( 'edit_posts' ) ) {
			return;
		}

		if ( ! $post_id || 'publish' !== get_post_status( $post_id ) || 'attachment' === get_post_type( $post_id ) ) {
			return;
		}

		self::$guard_result = self::should_record_newspaper_view( $post_id, self::monitoring_cookie_uid() )
			? 'newspaper_view_go_primary'
			: 'newspaper_view_deduped';
	}

	/**
	 * Claim the primary cache key before registering secondary identifiers.
	 *
	 * @param int    $post_id Published article ID.
	 * @param string $visitor_uid Optional visitor identifier.
	 */
	private static function should_record_newspaper_view( int $post_id, string $visitor_uid = '' ): bool {
		$keys = self::newspaper_view_dedupe_keys( $post_id, $visitor_uid );

		foreach ( $keys as $key ) {
			if ( wp_cache_get( $key, 'hs_ajax_guard' ) ) {
				return false;
			}
		}

		$primary_key = $keys[0] ?? '';
		if ( '' === $primary_key || ! wp_cache_add( $primary_key, 1, 'hs_ajax_guard', 60 ) ) {
			return false;
		}

		foreach ( array_slice( $keys, 1 ) as $key ) {
			wp_cache_add( $key, 1, 'hs_ajax_guard', 60 );
		}

		return true;
	}

	/**
	 * Prefer the visitor cookie and keep a fallback for older clients.
	 *
	 * @param int    $post_id Published article ID.
	 * @param string $visitor_uid Optional visitor identifier.
	 * @return list<string>
	 */
	private static function newspaper_view_dedupe_keys( int $post_id, string $visitor_uid = '' ): array {
		$keys = array();

		if ( '' !== $visitor_uid ) {
			$keys[] = 'newspaper_view_uid_' . md5( $post_id . '|' . $visitor_uid );
		}

		$keys[] = 'newspaper_view_' . md5( $post_id . '|' . self::client_ip_hash() . '|' . self::user_agent_hash() );

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Accept positive decimal IDs without casting nested data to post 1.
	 *
	 * @param mixed $value Submitted value.
	 */
	private static function view_id( mixed $value ): int {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || ! ctype_digit( $value ) ) ) {
			return 0;
		}

		$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false === $id ? 0 : $id;
	}

	/**
	 * Limit metadata reads to thirty distinct articles.
	 *
	 * @return list<int>
	 */
	private static function request_post_ids(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only compatibility request for public totals.
		if ( ! empty( $_REQUEST['post_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Legacy clients send either one ID or a JSON array.
			$post_id = is_string( $_REQUEST['post_id'] ) || is_int( $_REQUEST['post_id'] ) ? self::view_id( sanitize_text_field( (string) wp_unslash( $_REQUEST['post_id'] ) ) ) : 0;
			return $post_id ? array( $post_id ) : array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only. Only bounded integer IDs reach the prepared query.
		$raw     = isset( $_REQUEST['td_post_ids'] ) && is_string( $_REQUEST['td_post_ids'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['td_post_ids'] ) ) : '';
		$decoded = json_decode( stripslashes( $raw ), true );

		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) {
			return array();
		}

		$post_ids = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'view_id' ), $decoded ) ) ) );

		return array_slice( $post_ids, 0, 30 );
	}

	/** Report the first role without identifying the account. */
	private static function current_user_role(): string {
		if ( ! self::is_logged_in() ) {
			return 'guest';
		}

		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( ! $user ) {
			return 'logged_in';
		}

		$role = ! empty( $user->roles[0] ) ? $user->roles[0] : 'logged_in';

		return sanitize_key( $role );
	}

	/** Handle requests that exit before pluggable functions are loaded. */
	private static function is_logged_in(): bool {
		return function_exists( 'is_user_logged_in' ) && is_user_logged_in();
	}

	/** Omit query parameters and fragments from the audit trail. */
	private static function referer_path(): string {
		$referer = wp_get_referer();

		if ( ! $referer ) {
			return '-';
		}

		$path = wp_parse_url( $referer, PHP_URL_PATH );

		if ( ! is_string( $path ) || '' === $path ) {
			return '/';
		}

		return substr( $path, 0, 160 );
	}

	/** Use a keyed, truncated digest for the address. */
	private static function client_ip_hash(): string {
		$ip = '';
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $key ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}

			$value = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			$first = trim( explode( ',', $value )[0] );
			if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
				$ip = $first;
				break;
			}
		}

		return '' !== $ip ? substr( hash_hmac( 'sha256', $ip, self::audit_salt() ), 0, 16 ) : '-';
	}

	/** Resolve the audit key during both normal and partial bootstrap. */
	private static function audit_salt(): string {
		if ( function_exists( 'wp_salt' ) ) {
			return wp_salt( 'auth' );
		}

		if ( defined( 'AUTH_SALT' ) ) {
			return (string) AUTH_SALT;
		}

		return __FILE__;
	}

	/** Group requests without logging raw browser details. */
	private static function user_agent_hash(): string {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		return '' !== $ua ? substr( hash( 'sha256', $ua ), 0, 12 ) : '-';
	}

	/**
	 * Append one encoded entry to the dedicated log.
	 *
	 * @param array<string,int|string> $entry Sanitized audit fields.
	 */
	private static function write_audit_log( array $entry ): void {
		$line = wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( false === $line ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Dedicated operational log outside the web root, no raw IP, user agent or query string.
		error_log( $line . PHP_EOL, 3, self::AUDIT_LOG );
	}
}

HS_Admin_Ajax_Guard::boot();
