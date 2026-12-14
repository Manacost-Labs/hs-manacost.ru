<?php
/**
 * Hourly strategy rankings and Firestone placement samples.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Only verified numbers and enum values from the feeds can override editorial data. */
final class HS_BG_Strategies_Sync {
	public const HOOK     = 'hs_bg_strategies_sync';
	private const OPTION  = 'hs_bg_strategies_stats';
	private const LOCK    = 'hs_bg_strategies_lock';
	private const PERIODS = array(
		'patch' => 'last-patch',
		3       => 'past-three',
		7       => 'past-seven',
	);
	private const FIRE    = '/v1/battlegrounds/firestone/';
	private const HS      = 'hsreplay_battlegrounds_comps';

	/** Register the job without loading strategy data on unrelated pages. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/** Keep disposable sites offline. */
	private static function enabled(): bool {
		return ! ( defined( 'HS_BG_STRATEGIES_SYNC_DISABLED' ) && HS_BG_STRATEGIES_SYNC_DISABLED )
			&& ! ( defined( 'MANACOST_KOLODA_API_ENABLED' ) && ! MANACOST_KOLODA_API_ENABLED )
			&& ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/** Schedule once on first use after deployment. */
	public static function schedule(): void {
		if ( self::enabled() && false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * Join by stable provider ID, never by position, translated title or creature type.
	 *
	 * @param array<string, mixed> $data Bundled catalog.
	 * @return array<string, mixed>
	 */
	public static function apply( array $data ): array {
		$snapshot = get_option( self::OPTION, array() );
		foreach ( $data['rows'] as $slug => $row ) {
			foreach ( $row['sources'] as $key => $source ) {
				$id = $source['id'];
				if ( isset( $snapshot[ $key ]['rows'][ $id ] ) ) {
					$source = $snapshot[ $key ]['rows'][ $id ] + $source;
				}
				if ( 'fs' === $key ) {
					foreach ( self::PERIODS as $period => $name ) {
						if ( isset( $snapshot[ $period ]['rows'][ $id ] ) ) {
							$source['stats'][ $period ] = $snapshot[ $period ]['rows'][ $id ];
						}
					}
				}
				$data['rows'][ $slug ]['sources'][ $key ] = $source;
			}
		}
		foreach ( $snapshot as $key => $slice ) {
			$data['dates'][ $key ] = $slice['at'];
		}
		return $data;
	}

	/** Update each provider ranking and each complete five-bracket period independently. */
	public static function run(): void {
		if ( ! self::enabled() ) {
			wp_clear_scheduled_hook( self::HOOK );
			return;
		}
		if ( ! class_exists( 'Manacost_Koloda_API' ) || false !== get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, time(), 300 );
		try {
			$deadline = time() + 40;
			$rows     = HS_BG_Strategies::catalog()['rows'];
			$ids      = self::source_ids( $rows );
			$stored   = get_option( self::OPTION, array() );
			$next     = $stored;
			$slices   = array(
				'hs' => self::ratings( 'hs', $ids['hs'] ),
				'fs' => self::ratings( 'fs', $ids['fs'] ),
			);
			foreach ( self::PERIODS as $key => $period ) {
				$slices[ $key ] = self::period( $period, $slices['fs']['rows'] ?? $ids['fs'], $deadline );
			}
			foreach ( $slices as $key => $slice ) {
				if ( null !== $slice && $slice['at'] >= ( $stored[ $key ]['at'] ?? 0 ) ) {
					$slice['rows'] += $stored[ $key ]['rows'] ?? array();
					$next[ $key ]   = $slice;
				}
			}
			if ( $stored !== $next && update_option( self::OPTION, $next, false ) ) {
				$details = ( $stored['hs']['rows'] ?? null ) !== ( $next['hs']['rows'] ?? null )
					|| ( $stored['fs']['rows'] ?? null ) !== ( $next['fs']['rows'] ?? null );
				self::purge( $details, array_map( 'strval', array_keys( $rows ) ) );
			}
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Index published builds by provider for the ratings and MMR feeds.
	 *
	 * @param array<string,mixed> $rows Published strategies.
	 * @return array<string,array<int|string,bool>>
	 */
	private static function source_ids( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			foreach ( $row['sources'] as $key => $source ) {
				$ids[ $key ][ $source['id'] ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Read a fresh JSON resource only.
	 *
	 * @param string               $path  Allowlisted path.
	 * @param array<string, mixed> $query Fixed feed filters.
	 * @return array<string, mixed>
	 */
	public static function fetch( string $path, array $query = array() ): array {
		$response = Manacost_Koloda_API::get( $path, $query, 300 );
		return is_wp_error( $response ) || $response['stale'] ? array() : $response['data'];
	}

	/**
	 * Provider publication time, independent of the cron run time.
	 *
	 * @param mixed $value ISO timestamp.
	 */
	public static function stamp( $value ): int {
		$at = is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}T/', $value ) ? strtotime( $value ) : false;
		return $at && $at >= time() - 3 * DAY_IN_SECONDS && $at <= time() + 300 ? $at : 0;
	}

	/**
	 * HSReplay compositions, never tribe statistics.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function hs_ratings(): ?array {
		$data = self::fetch( '/datasets/' . self::HS );
		$list = $data['data']['structured'] ?? array();
		if ( self::HS !== ( $data['source_id'] ?? null ) || 'bg_comps' !== ( $list['type'] ?? null ) || false !== ( $list['blocked'] ?? true ) ) {
			return null;
		}
		return array(
			'items' => $list['comps'] ?? null,
			'at'    => self::stamp( $data['fetched_at'] ?? null ),
		);
	}

	/**
	 * Firestone ratings, independent of sample filters.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function fs_ratings(): ?array {
		$data = self::fetch( self::FIRE . 'composition-strategies' );
		$meta = $data['meta'] ?? array();
		if ( 'firestone_bg_composition_strategies' !== ( $meta['source_id'] ?? null ) || false !== ( $meta['stale'] ?? true ) ) {
			return null;
		}
		return array(
			'items' => $data['data'] ?? null,
			'at'    => self::stamp( $meta['fetched_at'] ?? null ),
		);
	}

	/**
	 * A retired ID must not stop updates for other compositions. Keep the last stats for missing IDs.
	 *
	 * @param string                  $key Provider.
	 * @param array<int|string, bool> $ids Expected compositions.
	 * @return array<string, mixed>|null
	 */
	private static function ratings( string $key, array $ids ): ?array {
		$hs    = 'hs' === $key;
		$feed  = $hs ? self::hs_ratings() : self::fs_ratings();
		$at    = $feed['at'] ?? 0;
		$items = $feed['items'] ?? null;
		if ( ! $at || ! is_array( $items ) ) {
			return null;
		}
		$rows = array();
		foreach ( $items as $item ) {
			$id = $item[ $hs ? 'comp_id' : 'id' ] ?? null;
			if ( ! is_int( $id ) && ! is_string( $id ) ) {
				return null;
			}
			if ( ! isset( $ids[ $id ] ) ) {
				continue;
			}
			$rating = self::rating( $item, $hs );
			if ( isset( $rows[ $id ] ) || null === $rating ) {
				return null;
			}
			$rows[ $id ] = $rating;
		}
		ksort( $rows );
		return $rows ? compact( 'at', 'rows' ) : null;
	}

	/**
	 * Normalize only values understood by the tier badges and filters.
	 *
	 * @param array<string, mixed> $item Provider record.
	 * @param bool                 $hs   Whether to use the HSReplay format.
	 * @return array<string, string>|null
	 */
	public static function rating( array $item, bool $hs ): ?array {
		$rating = $hs ? $item : ( $item['metrics'] ?? array() );
		$tier   = $rating[ $hs ? 'tier' : 'power_level' ] ?? null;
		$diff   = $rating['difficulty'] ?? null;
		if ( ( $hs && 'hsreplay' !== ( $item['source'] ?? null ) )
			|| ! in_array( $tier, array( 'S', 'A', 'B', 'C' ), true ) || ! in_array( $diff, array( 'Easy', 'Medium', 'Hard' ), true ) ) {
			return null;
		}
		return compact( 'tier', 'diff' );
	}

	/**
	 * Fetch a single solo bracket with matching upstream filter metadata.
	 *
	 * @param string $period API period.
	 * @param int    $mmr    Percentile.
	 * @return array<string, mixed>|null
	 */
	private static function bracket( string $period, int $mmr ): ?array {
		$query = compact( 'period', 'mmr' ) + array(
			'mode'  => 'solo',
			'limit' => 100,
		);
		$data  = self::fetch( self::FIRE . 'compositions', $query );
		$meta  = $data['meta'] ?? array();
		$at    = self::stamp( $meta['updated_at'] ?? null );
		if ( ! $at || false !== ( $meta['stale'] ?? true )
			|| 'firestone_bg_compositions_' . str_replace( '-', '_', $period ) !== ( $meta['source_id'] ?? null )
			|| 'solo' !== ( $meta['mode'] ?? null ) || ( $meta['period'] ?? null ) !== $period
			|| ( $meta['mmr_percentile'] ?? null ) !== $mmr || ! is_array( $data['data'] ?? null ) ) {
			return null;
		}
		return array(
			'at'    => $at,
			'items' => $data['data'],
		);
	}

	/**
	 * Never mix MMR brackets from separate upstream publications.
	 *
	 * @param string                   $period   API period.
	 * @param array<int|string, mixed> $ids      Active compositions.
	 * @param int                      $deadline Stop starting requests after this time.
	 * @return array<string, mixed>|null
	 */
	private static function period( string $period, array $ids, int $deadline ): ?array {
		$rows = array();
		$at   = 0;
		foreach ( array( 100, 50, 25, 10, 1 ) as $mmr ) {
			if ( time() >= $deadline ) {
				return null;
			}
			$bracket = self::bracket( $period, $mmr );
			if ( ! $bracket || ( $at && $bracket['at'] !== $at ) ) {
				return null;
			}
			$at    = $bracket['at'];
			$count = 0;
			foreach ( $bracket['items'] as $item ) {
				$id = $item['id'] ?? null;
				if ( ! is_string( $id ) || ! isset( $ids[ $id ] ) ) {
					continue;
				}
				$place = $item['average_placement'] ?? null;
				$games = $item['sample_size'] ?? null;
				if ( isset( $rows[ $id ][ $mmr ] ) || ! is_int( $games ) || $games < 1 || ! is_numeric( $place ) || $place < 1 || $place > 8 ) {
					return null;
				}
				$rows[ $id ][ $mmr ] = array( round( (float) $place, 2 ), $games );
				++$count;
			}
			if ( count( $ids ) !== $count ) {
				return null;
			}
		}
		ksort( $rows );
		return compact( 'at', 'rows' );
	}

	/**
	 * Detail pages contain rankings but no placement samples.
	 *
	 * @param bool               $details Whether ranks or difficulties changed.
	 * @param array<int, string> $slugs   Editorial routes.
	 */
	public static function purge( bool $details, array $slugs ): void {
		if ( ! function_exists( 'rocket_clean_files' ) ) {
			return;
		}
		$hosts = array( home_url( HS_BG_Strategies::PATH ) );
		if ( 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			$hosts[] = 'https://hs-manacost.com' . HS_BG_Strategies::PATH;
		}
		$urls = $hosts;
		if ( $details ) {
			foreach ( $hosts as $host ) {
				foreach ( $slugs as $slug ) {
					$urls[] = $host . $slug . '.html';
				}
			}
		}
		rocket_clean_files( $urls );
	}
}
