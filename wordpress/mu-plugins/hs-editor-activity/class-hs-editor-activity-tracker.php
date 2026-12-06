<?php
/**
 * Admin-only active-work tracker script registration and AJAX ping handler.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues the lightweight wp-admin activity tracker and validates AJAX heartbeat pings.
 */
final class HS_Editor_Activity_Tracker {

	public const AJAX_ACTION   = 'hs_editor_activity_ping';
	public const NONCE_ACTION  = 'hs_editor_activity_ping_nonce';
	public const SCRIPT_HANDLE = 'hs-editor-activity-tracker';

	public const IDLE_CUTOFF_SEC    = 60;
	public const FLUSH_INTERVAL_SEC = 60;
	public const MIN_HIDE_FLUSH_SEC = 5;

	/**
	 * Registers admin script, heartbeat nonce refresh and authenticated AJAX endpoint.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_tracker' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'handle_ping' ) );
		add_filter( 'heartbeat_send', array( self::class, 'refresh_heartbeat_nonce' ), 10, 1 );
		add_filter( 'heartbeat_received', array( self::class, 'refresh_heartbeat_nonce' ), 10, 1 );
		add_filter( 'wp_refresh_nonces', array( self::class, 'refresh_heartbeat_nonce' ), 10, 1 );
	}

	/**
	 * Enqueues tracker.js in wp-admin for editorial users (`edit_posts`) only.
	 */
	public static function enqueue_tracker(): void {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$file    = __DIR__ . '/tracker.js';
		$version = file_exists( $file ) ? (string) filemtime( $file ) : '1.0.0';
		wp_enqueue_script( self::SCRIPT_HANDLE, plugins_url( 'tracker.js', __FILE__ ), array(), $version, true );
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'hsEditorActivityConfig',
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'action'           => self::AJAX_ACTION,
				'nonce'            => wp_create_nonce( self::NONCE_ACTION ),
				'idleCutoffSec'    => self::IDLE_CUTOFF_SEC,
				'flushIntervalSec' => self::FLUSH_INTERVAL_SEC,
				'minHideFlushSec'  => self::MIN_HIDE_FLUSH_SEC,
			)
		);
	}

	/**
	 * Handles `wp_ajax_hs_editor_activity_ping` requests.
	 */
	public static function handle_ping(): void {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		if ( false === check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'invalid_nonce' ), 403 );
		}

		$raw_seconds = filter_input( INPUT_POST, 'seconds', FILTER_VALIDATE_INT );
		$seconds     = is_int( $raw_seconds ) && $raw_seconds > 0 ? $raw_seconds : 0;

		$result          = HS_Editor_Activity_Store::record_ping( get_current_user_id(), $seconds );
		$result['nonce'] = wp_create_nonce( self::NONCE_ACTION );
		wp_send_json_success( $result );
	}

	/**
	 * Attaches a fresh activity nonce to WordPress Heartbeat responses for long editing sessions.
	 *
	 * @param mixed $response Heartbeat response payload.
	 * @return mixed
	 */
	public static function refresh_heartbeat_nonce( $response ) {
		if ( ! is_array( $response ) || ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return $response;
		}
		$response['hs_editor_activity_nonce'] = wp_create_nonce( self::NONCE_ACTION );
		return $response;
	}
}
