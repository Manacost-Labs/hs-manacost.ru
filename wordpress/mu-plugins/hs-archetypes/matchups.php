<?php
/**
 * Archetypes: legend matchups between archetypes.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The matchup matrix of a format, imported by the hourly job: per format the opponent shares and the
 * archetypes with a stored row, per archetype page its own row. A page reads its own row only.
 */
final class HS_Archetypes_Matchups {

	public const PREFIX = 'hs_archetypes_m_';

	/** Public format => Data API dataset of the legend archetype matchup matrix. */
	public const DATASETS = array(
		'standard' => '/datasets/hsguru_matchups_legend',
		'wild'     => '/datasets/hsguru_matchups_wild_legend',
	);

	private const TTL = 50 * MINUTE_IN_SECONDS;

	// --- Pages ----------------------------------------------------------------------

	/**
	 * Matchups of one format: opponent popularity and the archetypes (slug => English name) with a stored
	 * row; the rows themselves are read one at a time by row().
	 *
	 * @param string $format Public format value.
	 * @return array{fetched: int, checked: int, pop: array<string, float>, slugs: array<string, string>}|null
	 */
	public static function get( string $format ): ?array {
		$stored = get_option( self::PREFIX . $format );
		if ( ! is_array( $stored ) || ! is_array( $stored['pop'] ?? null ) || ! is_array( $stored['slugs'] ?? $stored['rows'] ?? null ) ) {
			return null;
		}
		return array(
			'fetched' => (int) ( $stored['fetched'] ?? 0 ),
			'checked' => (int) ( $stored['checked'] ?? 0 ),
			'pop'     => $stored['pop'],
			'slugs'   => is_array( $stored['slugs'] ?? null ) ? $stored['slugs'] : array(),
		);
	}

	/**
	 * Option of one archetype's matchup row.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	public static function row_option( string $format, string $slug ): string {
		return self::PREFIX . $format . '_' . $slug;
	}

	/**
	 * Winrates of one archetype against the others (English name => winrate): an archetype page reads its own
	 * row only, never the whole matrix.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @param string $name   English name, for a matrix stored before the rows were split.
	 * @return array<string, float>
	 */
	public static function row( string $format, string $slug, string $name = '' ): array {
		$row = get_option( self::row_option( $format, $slug ) );
		if ( is_array( $row ) ) {
			return $row;
		}
		$legacy = get_option( self::PREFIX . $format );
		return is_array( $legacy ) && ! isset( $legacy['slugs'] ) && is_array( $legacy['rows'][ $name ] ?? null ) ? $legacy['rows'][ $name ] : array();
	}

	// --- Import -----------------------------------------------------------------------

	/**
	 * Import the matchup matrix of a format (hourly job, through the asset sync) when the stored one is old; a bad answer keeps it.
	 *
	 * @param string               $format   Public format value.
	 * @param array<string, mixed> $snapshot Saved snapshot: the archetypes with a page.
	 * @return list<string> Paths of the archetype pages whose matchups changed.
	 */
	public static function import( string $format, array $snapshot ): array {
		$stored = self::get( $format );
		if ( null !== $stored && time() - $stored['checked'] < self::TTL ) {
			return array();
		}
		$result = Manacost_Koloda_API::get( self::DATASETS[ $format ], array(), 300 );
		if ( is_wp_error( $result ) || ! empty( $result['stale'] ) ) {
			return array();
		}
		$parsed = self::parse( $result['data'] ?? null );
		if ( null === $parsed || ( null !== $stored && $parsed['fetched'] < $stored['fetched'] ) ) {
			return array();
		}
		// Only archetypes with a page: an archetype page reads its own row, not the whole matrix.
		$slugs = array();
		foreach ( (array) ( $snapshot['formats'][ $format ]['items'] ?? array() ) as $slug => $item ) {
			$slugs[ (string) ( $item['en'] ?? '' ) ] = (string) $slug;
		}
		unset( $slugs[''] );
		$rows                 = array_map( static fn( array $row ): array => array_intersect_key( $row, $slugs ), array_intersect_key( $parsed['rows'], $slugs ) );
		list( $kept, $paths ) = self::store_rows( $format, $slugs, $rows );
		// Rows of archetypes that left the catalogue.
		foreach ( array_diff_key( null !== $stored ? $stored['slugs'] : array(), $kept ) as $slug => $name ) {
			delete_option( self::row_option( $format, (string) $slug ) );
		}
		update_option(
			self::PREFIX . $format,
			array(
				'fetched' => $parsed['fetched'],
				'checked' => time(),
				'pop'     => array_intersect_key( $parsed['pop'], $slugs ),
				'slugs'   => $kept,
			),
			false
		);
		return $paths;
	}

	/**
	 * Store one option per archetype row. Only pages whose own row changed are purged; shares alone wait for
	 * the next row change or cache expiry.
	 *
	 * @param string                              $format Public format value.
	 * @param array<string, string>               $slugs  English name => slug of the archetypes with a page.
	 * @param array<string, array<string, float>> $rows   Rows by English name.
	 * @return array{0: array<string, string>, 1: list<string>} Stored archetypes (slug => name) and changed page paths.
	 */
	private static function store_rows( string $format, array $slugs, array $rows ): array {
		$kept  = array();
		$paths = array();
		foreach ( $slugs as $name => $slug ) {
			$option = self::row_option( $format, $slug );
			$before = get_option( $option );
			$row    = $rows[ $name ] ?? null;
			if ( null !== $row ) {
				$kept[ $slug ] = $name;
				if ( $before !== $row ) {
					update_option( $option, $row, false );
				}
			} elseif ( false !== $before ) {
				delete_option( $option );
			}
			if ( ( is_array( $before ) ? $before : null ) !== $row ) {
				$paths[] = HS_Archetypes_Page::detail_path( $format, $slug );
			}
		}
		return array( $kept, $paths );
	}

	/**
	 * Validate the matrix: header names, a popularity row, then «winrate, archetype, cells…».
	 *
	 * @param mixed $payload Dataset body.
	 * @return array{fetched: int, pop: array<string, float>, rows: array<string, array<string, float>>}|null
	 */
	public static function parse( $payload ): ?array {
		$table = is_array( $payload ) ? ( $payload['data']['tables'][0] ?? null ) : null;
		if ( ! is_array( $table ) || ! is_array( $table['headers'] ?? null ) || ! is_array( $table['rows'] ?? null ) || count( $table['rows'] ) < 3 ) {
			return null;
		}
		$names = array_map( array( HS_Archetypes_Data::class, 'name' ), array_slice( $table['headers'], 2, 200 ) );
		$pop   = self::shares( (array) $table['rows'][0], $names );
		$rows  = array();
		foreach ( array_slice( $table['rows'], 1, 200 ) as $row ) {
			$name = is_array( $row ) ? HS_Archetypes_Data::name( $row[1] ?? null ) : '';
			if ( '' !== $name ) {
				$rows[ $name ] = self::rates( $row, $names, $name );
			}
		}
		$rows = array_filter( $rows );
		if ( count( $rows ) < 2 ) {
			return null;
		}
		return array(
			'fetched' => max( HS_Archetypes_Data::time( $payload['fetched_at'] ?? $payload['data']['fetched_at'] ?? null ), 1 ),
			'pop'     => $pop,
			'rows'    => $rows,
		);
	}

	/**
	 * Popularity row: a label cell, then the share of every column archetype.
	 *
	 * @param array<int, mixed> $row   First row.
	 * @param string[]          $names Column archetypes.
	 * @return array<string, float>
	 */
	private static function shares( array $row, array $names ): array {
		$pop = array();
		foreach ( array_slice( array_values( $row ), 1 ) as $index => $value ) {
			$share = HS_Archetypes_Data::number( str_replace( '%', '', (string) $value ), 0, 100 );
			if ( '' !== ( $names[ $index ] ?? '' ) && null !== $share ) {
				$pop[ $names[ $index ] ] = $share;
			}
		}
		return $pop;
	}

	/**
	 * Winrates of one archetype against the column archetypes; empty and invalid cells are left out.
	 *
	 * @param array<int, mixed> $row   «winrate, archetype, cells…».
	 * @param string[]          $names Column archetypes.
	 * @param string            $own   The row's archetype.
	 * @return array<string, float>
	 */
	private static function rates( array $row, array $names, string $own ): array {
		$rates = array();
		foreach ( array_slice( array_values( $row ), 2 ) as $index => $value ) {
			$rate = '' === (string) $value ? null : HS_Archetypes_Data::number( $value, 0, 100 );
			if ( null !== $rate && '' !== ( $names[ $index ] ?? '' ) && $names[ $index ] !== $own ) {
				$rates[ $names[ $index ] ] = $rate;
			}
		}
		return $rates;
	}
}
