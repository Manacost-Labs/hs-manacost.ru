<?php
/**
 * Initial IndexPilot import v1. The sole supported backup is verified absence.
 *
 * wp --path=<site> --skip-plugins --skip-themes --user=<admin-id> eval-file \
 *   ops/seo/indexpilot-dictionary.php dry-run <home-host> <raw-sha256> < private.json
 * Repeat with apply and retain the receipt from that write. To restore absence,
 * set HS_INDEXPILOT_RECEIPT to that receipt and repeat with rollback and the same input.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) && defined( 'WP_CLI' ) && WP_CLI || exit( 1 );

final class HS_IndexPilot_Initial_Import {
	private const MAX_BYTES = 524288;
	private const OPTION    = 'hs_indexpilot_dictionary';

	public static function run( array $args ): string {
		if ( 2 === count( $args ) ) {
			array_unshift( $args, 'dry-run' );
		}
		if ( 3 !== count( $args ) || ! in_array( $args[0], array( 'dry-run', 'apply', 'rollback' ), true ) ) {
			throw new RuntimeException( 'Expected [dry-run|apply|rollback] home-host raw-sha256.' );
		}
		[ $mode, $host, $digest ] = $args;
		if ( '' === $host || wp_parse_url( home_url(), PHP_URL_HOST ) !== $host ) {
			throw new RuntimeException( 'Unexpected home host.' );
		}
		if ( ! get_current_user_id() || ! current_user_can( 'manage_options' ) ) {
			throw new RuntimeException( 'Administrator required.' );
		}
		foreach ( array( 'category', 'post_tag' ) as $name ) {
			$taxonomy = get_taxonomy( $name );
			if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->manage_terms ) ) {
				throw new RuntimeException( 'Taxonomy permission required.' );
			}
		}
		$raw = stream_get_contents( STDIN, self::MAX_BYTES + 1 );
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_BYTES || ! hash_equals( hash( 'sha256', $raw ), $digest ) ) {
			throw new RuntimeException( 'Check input size and SHA-256.' );
		}
		if ( ! is_callable( array( 'HS_IndexPilot_Dictionary', 'validated_json' ) ) ) {
			throw new RuntimeException( 'Install the IndexPilot dictionary validator first.' );
		}
		try {
			$json = HS_IndexPilot_Dictionary::validated_json( $raw );
		} catch ( InvalidArgumentException ) {
			throw new RuntimeException( 'Dictionary validation failed.' );
		}
		$rules = json_decode( $json );
		if ( ! is_array( $rules ) || ! $rules || strlen( $json ) > self::MAX_BYTES ) {
			throw new RuntimeException( 'Expected a nonempty dictionary within the storage limit.' );
		}

		$row    = self::read();
		$report = 'v1 rules=' . count( $rules ) . ' ';
		if ( ! $row ) {
			if ( 'apply' !== $mode ) {
				return $report . 'absent changed=0';
			}
			$row = self::insert( self::snapshot( $json, current_time( 'mysql' ) ) );
			return $report . 'backup=absent changed=1 receipt=' . self::receipt( $row, $host, $digest );
		}

		// Compare the entire serialized snapshot, including reviewer, version and history.
		$stored = @unserialize( $row->option_value, array( 'allowed_classes' => false, 'max_depth' => 3 ) );
		$date   = is_array( $stored ) && is_array( $stored['current'] ?? null ) ? $stored['current']['date'] ?? null : null;
		if ( 'off' !== $row->autoload || ! is_string( $date ) || '' === $date || maybe_serialize( self::snapshot( $json, $date ) ) !== $row->option_value ) {
			throw new RuntimeException( 'Existing dictionary differs. Refusing to modify it.' );
		}
		if ( 'rollback' !== $mode ) {
			return $report . 'identical changed=0';
		}
		if ( ! hash_equals( self::receipt( $row, $host, $digest ), (string) getenv( 'HS_INDEXPILOT_RECEIPT' ) ) ) {
			throw new RuntimeException( 'Missing or stale HS_INDEXPILOT_RECEIPT.' );
		}
		self::remove( $row );
		return $report . 'restored=absent changed=1';
	}

	private static function snapshot( string $json, string $date ): array {
		return array(
			'current'  => array(
				'version' => 1,
				'owner'   => get_current_user_id(),
				'date'    => $date,
				'json'    => $json,
			),
			'previous' => array(
				'version' => 0,
				'owner'   => 0,
				'date'    => '',
				'json'    => '[]',
			),
		);
	}

	private static function receipt( object $row, string $host, string $digest ): string {
		return hash( 'sha256', implode( "\0", array( self::OPTION, $host, $digest, $row->option_id, $row->option_value ) ) );
	}

	private static function read( bool $lock = false ): ?object {
		global $wpdb;
		$sql = 'SELECT option_id, option_value, autoload FROM %i WHERE option_name = %s';
		$row = $wpdb->get_row( $wpdb->prepare( $lock ? $sql . ' FOR UPDATE' : $sql, $wpdb->options, self::OPTION ) );
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Could not verify dictionary state.' );
		}
		return $row;
	}

	private static function insert( array $snapshot ): object {
		global $wpdb;
		// Core add_option uses ON DUPLICATE KEY UPDATE. Lock the missing unique
		// key under InnoDB repeatable read before allowing that statement.
		$engine = $wpdb->get_var(
			$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->options )
		);
		if ( 'InnoDB' !== $engine ) {
			throw new RuntimeException( 'Cannot verify InnoDB locking support.' );
		}
		if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) ||
			false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Cannot start dictionary transaction.' );
		}
		try {
			if ( self::read( true ) || ! add_option( self::OPTION, $snapshot, '', false ) ) {
				throw new RuntimeException( 'Dictionary changed or insert failed.' );
			}
			$row = self::read();
			if ( ! $row || 'off' !== $row->autoload || maybe_serialize( $snapshot ) !== $row->option_value ||
				false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Cannot verify dictionary insert.' );
			}
			return $row;
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		} finally {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	private static function remove( object $row ): void {
		global $wpdb;
		// delete_option cannot condition deletion on the exact bytes reviewed.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE option_name = %s AND option_id = %d AND BINARY option_value = %s AND autoload = 'off'",
				$wpdb->options,
				self::OPTION,
				$row->option_id,
				$row->option_value
			)
		);
		if ( 1 !== $deleted ) {
			throw new RuntimeException( 'Dictionary changed or rollback failed.' );
		}
		wp_cache_delete( self::OPTION, 'options' );
		if ( self::read() ) {
			throw new RuntimeException( 'Cannot verify restored absence.' );
		}
	}
}

global $wpdb;
// Keep database diagnostics containing the private payload out of CLI output.
$previous_errors = $wpdb->suppress_errors();
try {
	WP_CLI::success( HS_IndexPilot_Initial_Import::run( $args ) );
} catch ( RuntimeException $error ) {
	WP_CLI::error( $error->getMessage() );
} finally {
	$wpdb->suppress_errors( $previous_errors );
}
