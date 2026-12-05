<?php
/**
 * Plugin Name: Manacost Firestone Match Receiver
 * Description: Receives signed ranked Standard and Wild match events.
 *
 * @package HS_Manacost
 */

namespace Manacost\Firestone;

defined( 'ABSPATH' ) || exit;

use Exception;
use SQLite3;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/** Inbound transport for Firestone's per-match Constructed data. */
final class Match_Receiver {
	private const MAX_BYTES                = 524288;
	private const SIGNATURE_WINDOW_SECONDS = 300;

	/** Register the POST-only WordPress endpoint. */
	public static function register(): void {
		register_rest_route(
			'manacost/v1',
			'/game',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( self::class, 'authorize' ),
				'callback'            => array( self::class, 'receive' ),
			)
		);
	}

	/**
	 * Verify the signature over the unmodified body before processing.
	 *
	 * @param WP_REST_Request $request Incoming webhook request.
	 * @return true|WP_Error
	 */
	public static function authorize( WP_REST_Request $request ): true|WP_Error {
		$secret = self::configuration( 'MANACOST_FIRESTONE_WEBHOOK_SECRET' );
		if ( ! is_string( $secret ) || '' === $secret ) {
			return self::unavailable();
		}
		$body = $request->get_body();
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return new WP_Error( 'firestone_body_too_large', __( 'Match body is too large.', 'hs-manacost' ), array( 'status' => 413 ) );
		}
		$timestamp = $request->get_header( 'x-firestone-timestamp' ) ?? '';
		$signature = $request->get_header( 'x-firestone-signature' ) ?? '';
		if (
			preg_match( '/\A[0-9]{10}\z/', $timestamp )
			&& abs( time() - (int) $timestamp ) <= self::SIGNATURE_WINDOW_SECONDS
			&& hash_equals( 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret ), $signature )
		) {
			return true;
		}
		return new WP_Error( 'firestone_unauthorized', __( 'Invalid delivery signature.', 'hs-manacost' ), array( 'status' => 401 ) );
	}

	/**
	 * Validate and durably queue a partner event.
	 *
	 * @param WP_REST_Request $request Authenticated webhook request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function receive( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$content_type = explode( ';', $request->get_header( 'content-type' ) ?? '', 2 );
		if ( 'application/json' !== strtolower( trim( $content_type[0] ) ) ) {
			return new WP_Error( 'firestone_content_type', __( 'Expected application/json.', 'hs-manacost' ), array( 'status' => 415 ) );
		}
		$body = $request->get_body();
		$game = json_decode( $body, false, 16 );
		if ( ! $game instanceof \stdClass || ! self::matches( $game, self::schema() ) ) {
			return new WP_Error( 'firestone_invalid_game', __( 'Invalid match data.', 'hs-manacost' ), array( 'status' => 400 ) );
		}
		$fields    = get_object_vars( $game );
		$game_id   = $fields['gameId'] ?? null;
		$game_meta = $fields['gameMeta'] ?? null;
		if ( ! is_string( $game_id ) || '' === $game_id || ! $game_meta instanceof \stdClass ) {
			return new WP_Error( 'firestone_invalid_game', __( 'Invalid match data.', 'hs-manacost' ), array( 'status' => 400 ) );
		}
		$meta = get_object_vars( $game_meta );
		// Hearthstone enums: GT_RANKED=7, FT_WILD=1, FT_STANDARD=2.
		if ( 7 !== ( $meta['gameType'] ?? null ) || ! in_array( $meta['formatType'] ?? null, array( 1, 2 ), true ) ) {
			return new WP_Error( 'firestone_unsupported_game', __( 'Only ranked Standard and Wild matches are accepted.', 'hs-manacost' ), array( 'status' => 422 ) );
		}
		// Re-encode validated fields rather than retaining the original transport bytes.
		$record = wp_json_encode( $game, JSON_UNESCAPED_UNICODE );
		$stored = is_string( $record ) ? self::archive( hash( 'sha256', $game_id ), $record ) : null;
		if ( null === $stored ) {
			return self::unavailable();
		}
		return new WP_REST_Response( array( 'status' => $stored ? 'accepted' : 'duplicate' ), $stored ? 201 : 200 );
	}

	/**
	 * Declare the JSON payload offered by Firestone.
	 *
	 * @return array<string, mixed>
	 */
	private static function schema(): array {
		$played = array(
			'cardId'    => 'string',
			'turn'      => 'int',
			'entityId'  => 'int',
			'createdBy' => 'nullable-string',
		);
		$player = array(
			'playerId'   => 'string',
			'class'      => 'string',
			'rank'       => 'int',
			'legendRank' => 'int',
			'deckcode'   => 'null',
			'cards'      => array( $played ),
		);
		return array(
			'gameId'                => 'string',
			'timestamp'             => 'number',
			'gameDurationInSeconds' => 'number',
			'gameDurationInTurns'   => 'int',
			'patchNumber'           => 'int',
			'firestone_version'     => 'string',
			'result'                => 'string',
			'gameMeta'              => array(
				'buildNumber' => 'int',
				'formatType'  => 'int',
				'gameType'    => 'int',
				'scenarioId'  => 'int',
				'bnetRegion'  => 'int',
			),
			'friendlyPlayer'        => array_replace(
				$player,
				array(
					'deckcode'                 => 'string',
					'cardsInHandAfterMulligan' => array(
						array(
							'cardId' => 'string',
							'kept'   => 'bool',
						),
					),
					'cardsBeforeMulligan'      => array( 'string' ),
					'hasCoin'                  => 'bool',
				)
			),
			'opposing_player'       => $player,
		);
	}

	/**
	 * Match JSON values without coercion or unrecognized fields.
	 *
	 * @param mixed $value Decoded value.
	 * @param mixed $schema Field type or nested schema.
	 * @return bool
	 */
	private static function matches( mixed $value, mixed $schema ): bool {
		if ( is_string( $schema ) ) {
			return match ( $schema ) {
				'string' => is_string( $value ) && strlen( $value ) <= 1024,
				'int' => is_int( $value ),
				'number' => is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ),
				'bool' => is_bool( $value ),
				'null' => null === $value,
				'nullable-string' => null === $value || self::matches( $value, 'string' ),
				default => false,
			};
		}
		if ( ! is_array( $schema ) ) {
			return false;
		}
		if ( array_is_list( $schema ) ) {
			return is_array( $value ) && array_is_list( $value ) && self::matches_items( $value, $schema[0] );
		}
		if ( ! $value instanceof \stdClass ) {
			return false;
		}
		$fields = get_object_vars( $value );
		if ( count( $fields ) !== count( $schema ) ) {
			return false;
		}
		foreach ( $schema as $field => $rule ) {
			if ( ! array_key_exists( $field, $fields ) || ! self::matches( $fields[ $field ], $rule ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate every item in a JSON list.
	 *
	 * @param array $values List of decoded items.
	 * @param mixed $rule   Schema for an item.
	 * @phpstan-param list<mixed> $values
	 * @return bool
	 */
	private static function matches_items( array $values, mixed $rule ): bool {
		foreach ( $values as $value ) {
			if ( ! self::matches( $value, $rule ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Atomically store a new match without replacing an earlier delivery.
	 *
	 * @param string $key Hash of the Firestone game ID.
	 * @param string $body Validated JSON.
	 * @return bool|null True for a new record, false for a duplicate, null on failure.
	 */
	private static function archive( string $key, string $body ): ?bool {
		$dir = self::archive_directory();
		if ( null === $dir || ! class_exists( SQLite3::class ) ) {
			return null;
		}

		$db = null;
		try {
			$db = new SQLite3( $dir . '/matches.sqlite3' );
			$db->enableExceptions( true );
			$db->busyTimeout( 1000 );
			return self::insert_match( $db, $key, $body );
		} catch ( Exception $failure ) {
			// A temporary archive error is retryable. Never expose the payload or path.
			return null;
		} finally {
			if ( null !== $db ) {
				$db->close();
			}
		}
	}

	/**
	 * Initialize the independent pilot archive and insert one delivery.
	 *
	 * @param SQLite3 $db   Open archive database.
	 * @param string  $key  Hash of the Firestone game ID.
	 * @param string  $body Validated JSON.
	 * @return bool|null
	 */
	private static function insert_match( SQLite3 $db, string $key, string $body ): ?bool {
		if ( ! $db->exec( 'CREATE TABLE IF NOT EXISTS matches (match_key TEXT PRIMARY KEY NOT NULL, received_at INTEGER NOT NULL, payload TEXT NOT NULL)' ) ) {
			return null;
		}
		$insert = $db->prepare( 'INSERT INTO matches (match_key, received_at, payload) VALUES (:key, :received_at, :payload) ON CONFLICT (match_key) DO NOTHING' );
		if ( false === $insert ) {
			return null;
		}
		try {
			$insert->bindValue( ':key', $key, SQLITE3_TEXT );
			$insert->bindValue( ':received_at', time(), SQLITE3_INTEGER );
			$insert->bindValue( ':payload', $body, SQLITE3_TEXT );
			$result = $insert->execute();
			if ( false === $result ) {
				return null;
			}
			$result->finalize();
			return 1 === $db->changes();
		} finally {
			$insert->close();
		}
	}

	/** Locate the private archive outside the WordPress document root. */
	private static function archive_directory(): ?string {
		$configured = self::configuration( 'MANACOST_FIRESTONE_INBOX_DIR' );
		$dir        = is_string( $configured ) && str_starts_with( $configured, '/' ) ? realpath( $configured ) : false;
		$resolved   = realpath( ABSPATH );
		$wordpress  = false === $resolved ? rtrim( ABSPATH, '/' ) : $resolved;
		if ( ! is_string( $dir ) || '/' === $dir || ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			return null;
		}
		$mode = fileperms( $dir );
		if ( false === $mode || 0 !== ( $mode & 0077 ) || str_starts_with( $dir . '/', $wordpress . '/' ) ) {
			return null;
		}
		return $dir;
	}

	/**
	 * Select isolated credentials and storage even when both sites share a PHP pool.
	 *
	 * @param string $name Base environment variable name.
	 * @return string|false
	 */
	private static function configuration( string $name ): string|false {
		return match ( wp_get_environment_type() ) {
			'production' => getenv( $name, true ),
			'staging' => getenv( $name . '_STAGING', true ),
			default => false,
		};
	}

	/** Report a retryable failure without revealing configuration. */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'firestone_unavailable', __( 'Match receiver unavailable.', 'hs-manacost' ), array( 'status' => 503 ) );
	}
}

add_action( 'rest_api_init', array( Match_Receiver::class, 'register' ) );
