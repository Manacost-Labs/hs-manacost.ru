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
}
