<?php
/**
 * Local index and the most common base of each card, updated hourly.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A detail read is allowed only for a base in a previously verified snapshot. */
final class HS_Assemble_Sync {
	public const HOOK = 'hs_assemble_sync';

	private const INDEX = 'hs_assemble_index';
	private const PATH  = '/v1/hsreplay/assemble';

	/** Register the import once. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) && ! HS_Assemble_Page::disabled() ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * Read the per-format local catalogue.
	 *
	 * @param string $format Format.
	 * @return array<string, array<string, mixed>>
	 */
	public static function catalog( string $format ): array {
		$index = get_option( self::INDEX, array() );
		return is_array( $index[ $format ] ?? null ) ? $index[ $format ] : array();
	}

	/**
	 * Load the most frequently offered base without making a network request.
	 *
	 * @param string $format Format.
	 * @param string $id     Card id.
	 * @return array<string, mixed>|null
	 */
	public static function stored( string $format, string $id ): ?array {
		$tree = get_option( 'hs_assemble_top_' . $format . '_' . $id );
		return is_array( $tree ) && ( $tree['id'] ?? null ) === $id && ( $tree['format'] ?? null ) === $format
			&& is_array( $tree['bases'] ?? null ) && is_array( $tree['donors'] ?? null ) ? $tree : null;
	}

	/**
	 * Exclude stale HTTP fallback responses from the importer.
	 *
	 * @param string                $path  Koloda route.
	 * @param array<string, string> $args  Validated query.
	 * @return array<string, mixed>|null
	 */
	private static function read( string $path, array $args ): ?array {
		if ( ! class_exists( 'Manacost_Koloda_API' ) ) {
			return null;
		}
		$result = Manacost_Koloda_API::get( $path, $args, 300 );
		return ! is_wp_error( $result ) && empty( $result['stale'] ) && is_array( $result['data'] ?? null ) ? $result['data'] : null;
	}

	/**
	 * Load a single branch through the shared client.
	 *
	 * @param string $format Standard or Wild.
	 * @param string $id     Provider card id.
	 * @param string $base   Top or a dbf id.
	 * @return array<string, mixed>|null
	 */
	private static function fetch( string $format, string $id, string $base ): ?array {
		$args = array(
			'format' => $format,
			'card'   => $id,
			'base'   => $base,
		);
		return HS_Assemble_Data::detail( self::read( self::PATH, $args ), $format, $id, $base );
	}

	/**
	 * Avoid duplicate requests for the same resource.
	 *
	 * @param string $key Resource id.
	 * @param int    $ttl Abandoned lock lifetime.
	 */
	private static function lock( string $key, int $ttl ): bool {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $key, 1, 'hs_assemble', $ttl );
		}
		if ( false !== get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, $ttl );
		return true;
	}

	/**
	 * Release a completed request.
	 *
	 * @param string $key Resource id.
	 */
	private static function unlock( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, 'hs_assemble' );
		} else {
			delete_transient( $key );
		}
	}

	/**
	 * Look up a card and allow only bases already known locally.
	 *
	 * @param string $format Format.
	 * @param string $id     Allowlisted card.
	 * @param string $base   Top or the requested dbf id.
	 * @return array<string, mixed>|null
	 */
	public static function selection( string $format, string $id, string $base ): ?array {
		if ( ! isset( self::catalog( $format )[ $id ] ) ) {
			return null;
		}
		$top = self::stored( $format, $id );
		if ( null === $top || 'top' === $base || (string) $top['base'] === $base ) {
			return $top;
		}
		if ( ! in_array( (int) $base, array_column( $top['bases'], 'dbf' ), true ) || (string) (int) $base !== $base ) {
			return null;
		}
		$key    = 'hs_assemble_' . $format . '_' . $id . '_' . $base;
		$cached = get_transient( $key );
		$last   = is_array( $cached ) ? $cached : null;
		if ( null !== $last && $last['time'] >= $top['time'] ) {
			return $last;
		}
		if ( null !== $last ) {
			// This branch predates the catalogue. Label any fallback without rewriting the cache.
			$last['stale'] = true;
		}
		if ( ! self::lock( $key . '_lock', 15 ) ) {
			return $last;
		}
		try {
			// Limit uncached reader requests across cards, independently of the cron import.
			if ( wp_using_ext_object_cache() ) {
				$window = 'reads_' . (string) intdiv( time(), MINUTE_IN_SECONDS );
				wp_cache_add( $window, 0, 'hs_assemble', 2 * MINUTE_IN_SECONDS );
				$reads = wp_cache_incr( $window, 1, 'hs_assemble' );
				if ( false === $reads || $reads > 60 ) {
					return $last;
				}
			}
			$tree = self::fetch( $format, $id, $base );
			if ( null === $tree || $tree['time'] < $top['time'] ) {
				return $last;
			}
			set_transient( $key, $tree, DAY_IN_SECONDS );
			return $tree;
		} finally {
			self::unlock( $key . '_lock' );
		}
	}

	/**
	 * Import each card separately so one provider failure cannot clear the rest.
	 *
	 * @return array<string, int>
	 */
	public static function run(): array {
		$stats = array(
			'updated' => 0,
			'failed'  => 0,
		);
		if ( HS_Assemble_Page::disabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
			return $stats;
		}
		if ( ! self::lock( self::HOOK, 120 ) ) {
			return $stats;
		}
		try {
			// Reserve time for Wild even during a slow Standard import.
			$start   = time();
			$hour    = intdiv( $start, HOUR_IN_SECONDS );
			$index   = array(
				'standard' => self::refresh( 'standard', $stats, $start + 20, $hour ),
				'wild'     => self::refresh( 'wild', $stats, $start + 40, $hour ),
			);
			$changed = update_option( self::INDEX, $index, false );
			if ( $stats['updated'] || $changed ) {
				HS_Assemble_Page::purge();
			}
		} finally {
			self::unlock( self::HOOK );
		}
		do_action( 'hs_assemble_sync_result', $stats );
		return $stats;
	}

	/**
	 * Keep the last usable result for each card if a request fails.
	 *
	 * @param string             $format Game format.
	 * @param array<string, int> $stats  Counts for the operator.
	 * @param int                $until  Time budget.
	 * @param int                $hour   Hourly rotation of the first card to fetch.
	 * @return array<string, array<string, mixed>>
	 */
	private static function refresh( string $format, array &$stats, int $until, int $hour ): array {
		$old   = self::catalog( $format );
		$raw   = self::read( self::PATH . '/cards', array( 'format' => $format ) );
		$cards = HS_Assemble_Data::catalog( $raw, $format );
		if ( ! $cards ) {
			++$stats['failed'];
			return $old;
		}
		// If we run out of time, a different card gets the first request next hour.
		$offset = $hour % count( $cards );
		$queue  = array_slice( $cards, $offset ) + array_slice( $cards, 0, $offset );
		$list   = array();
		foreach ( $queue as $id => $card ) {
			$prev = self::stored( $format, $id );
			$tree = $card['count'] && time() < $until ? self::fetch( $format, $id, 'top' ) : null;
			if ( null !== $tree && $tree['stale'] && null !== $prev && $tree['time'] === $prev['time'] ) {
				$tree = $prev;
			}
			if ( null === $tree || count( $tree['bases'] ) !== $card['count'] || $tree['time'] < ( $prev['time'] ?? 0 ) ) {
				++$stats['failed'];
				$list[ $id ] = $old[ $id ] ?? array_merge(
					$card,
					array(
						'count' => 0,
						'win'   => null,
					)
				);
				continue;
			}
			if ( $tree !== $prev ) {
				if ( ! update_option( 'hs_assemble_top_' . $format . '_' . $id, $tree, false ) ) {
					++$stats['failed'];
					continue;
				}
				++$stats['updated'];
			}
			$list[ $id ] = $card + array(
				'win'  => $tree['win'],
				'time' => $tree['time'],
			);
		}
		// Restore the provider's order independently of the import schedule.
		$ordered = array_replace( array_intersect_key( $cards, $list ), $list );
		// A partial list may also contain new cards. Only fill the missing slots.
		return count( $list ) < count( $old ) ? array_slice( $ordered + $old, 0, count( $old ), true ) : $ordered;
	}
}
