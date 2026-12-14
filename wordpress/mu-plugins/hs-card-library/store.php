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
