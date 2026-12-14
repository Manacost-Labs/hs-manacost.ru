<?php
/**
 * Card library: checked writes of the stored snapshots.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every snapshot is a non-autoloaded option far below the smallest database packet limit. A write
 * that is refused or does not stick is recorded, so the import can report it instead of leaving the
 * library on its previous data without a trace.
 */
final class HS_Card_Library_Store {

	/** Largest serialized option the library writes (database packets are 4 MB at the least). */
	public const MAX_BYTES = 786432;

	/**
	 * Failed writes of this request.
	 *
	 * @var list<string>
	 */
	private static $errors = array();

	/**
	 * Store one non-autoloaded option and confirm it.
	 *
	 * @param string                   $name  Option name.
	 * @param array<int|string, mixed> $value Value.
	 */
	public static function put( string $name, array $value ): bool {
		$size = strlen( maybe_serialize( $value ) );
		if ( $size > self::MAX_BYTES ) {
			self::$errors[] = 'too large: ' . $name . ' (' . $size . ' bytes)';
			return false;
		}
		if ( update_option( $name, $value, false ) || get_option( $name, null ) === $value ) {
			return true;
		}
		self::$errors[] = 'not saved: ' . $name . ' (' . $size . ' bytes)';
		return false;
	}

	/**
	 * Remove options that are no longer referenced.
	 *
	 * @param string[] $names Option names.
	 */
	public static function drop( array $names ): void {
		foreach ( array_unique( $names ) as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * Record a failure found outside put().
	 *
	 * @param string $message Short reason without payloads.
	 */
	public static function fail( string $message ): void {
		self::$errors[] = $message;
	}

	/**
	 * Take a named lock atomically: one INSERT IGNORE either creates the row or finds it held. A lock
	 * older than its lifetime (a crashed run) is removed only if it still holds the stale token.
	 * The lock row is only ever read and written here, with SQL: never through get_option() or
	 * update_option(), whose caches (alloptions, notoptions, a persistent object cache) would hold a
	 * stale copy and break the mutual exclusion.
	 *
	 * @param string $name Option name.
	 * @param int    $ttl  Lifetime in seconds.
	 * @return string Token to release with, or '' when another run holds the lock.
	 */
	public static function lock( string $name, int $ttl ): string {
		global $wpdb;
		$token = time() . ':' . wp_generate_password( 12, false );
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock cannot go through the option cache.
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) ) ) {
				return $token;
			}
			$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above.
			if ( '' !== $held && time() - (int) $held < $ttl ) {
				return '';
			}
			self::unlock( $name, $held );
		}
		return '';
	}

	/**
	 * Release a lock if it still holds this token.
	 *
	 * @param string $name  Option name.
	 * @param string $token Token from lock().
	 */
	public static function unlock( string $name, string $token ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see lock().
	}

	/** Drop the request's in-memory copies of options read so far (not the persistent cache). */
	public static function release(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Failures recorded since the last call, which clears them.
	 *
	 * @return list<string>
	 */
	public static function take_errors(): array {
		$errors       = self::$errors;
		self::$errors = array();
		return $errors;
	}

	/**
	 * Point the statistics manifest at the new generations; the replaced parts are retired, and new
	 * parts are removed again when the manifest cannot be written.
	 *
	 * @param array<int|string, mixed> $previous Stored manifest.
	 * @param array<int|string, mixed> $manifest New manifest.
	 * @param int                      $updated  Slices with a new generation.
	 * @return array{0: list<string>, 1: int} Retired parts and the slices actually published.
	 */
	public static function swap_stats( array $previous, array $manifest, int $updated ): array {
		$new = array();
		$old = array();
		foreach ( $manifest as $key => $info ) {
			$was = $previous[ $key ]['gen'] ?? null;
			if ( ! is_array( $info ) || ! is_string( $info['gen'] ?? null ) || $info['gen'] === $was ) {
				continue;
			}
			for ( $part = 0; $part < HS_Card_Library_Snapshot::STATS_PARTS; $part++ ) {
				$new[] = HS_Card_Library_Snapshot::stats_part( (string) $key, $info['gen'], $part );
				if ( is_string( $was ) ) {
					$old[] = HS_Card_Library_Snapshot::stats_part( (string) $key, $was, $part );
				}
			}
		}
		if ( array() === $new ) {
			return array( array(), $updated );
		}
		if ( ! self::put( HS_Card_Library_Snapshot::STATS_OPTION, $manifest ) ) {
			self::drop( $new );
			return array( array(), 0 );
		}
		return array( $old, $updated );
	}

	/**
	 * Write a new generation of one statistics slice; a part that fails removes the whole generation.
	 *
	 * @param string                           $key  Slice key format:rank.
	 * @param array<int, array<string, mixed>> $rows Rows keyed by dbf.
	 * @return string Generation, or '' when it was not written.
	 */
	public static function slice( string $key, array $rows ): string {
		$gen   = substr( md5( uniqid( '', true ) ), 0, 10 );
		$parts = array_fill( 0, HS_Card_Library_Snapshot::STATS_PARTS, array() );
		foreach ( $rows as $dbf => $row ) {
			$parts[ $dbf % HS_Card_Library_Snapshot::STATS_PARTS ][ $dbf ] = $row;
		}
		$names = array();
		foreach ( $parts as $part => $chunk ) {
			$name    = HS_Card_Library_Snapshot::stats_part( $key, $gen, $part );
			$names[] = $name;
			if ( ! self::put( $name, $chunk ) ) {
				self::drop( $names );
				return '';
			}
		}
		return $gen;
	}
}
