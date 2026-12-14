<?php
/**
 * Matchup validation and projections.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** The dataset has win rates per pair, but game counts are available only per archetype. */
final class HS_Matchups_Data {
	public const RANKS    = array(
		'legend'  => 'Легенда',
		'diamond' => 'Алмаз 4–1',
	);
	public const PERIODS  = array(
		'patch' => 'Патч',
		'week'  => 'Неделя',
		'day'   => 'Сутки',
	);
	public const MINIMUMS = array(
		100  => '100',
		500  => '500',
		1000 => '1 000',
		5000 => '5 000',
	);
	public const COLUMNS  = 10;
	public const ROWS     = 20;

	/**
	 * Validate the square table, keeping the axes independent of the order of its rows.
	 *
	 * @param mixed  $payload Decoded dataset.
	 * @param string $source Requested source.
	 * @return array<string,mixed>|null
	 */
	public static function parse( $payload, string $source ): ?array {
		$table   = $payload['data']['tables'][0] ?? null;
		$fetched = HS_Archetypes_Data::time( $payload['fetched_at'] ?? $payload['data']['fetched_at'] ?? null );
		$id      = $payload['data']['source_id'] ?? $source;
		if ( ! $fetched || $fetched > time() + 300 || 'ok' !== ( $payload['state'] ?? 'ok' ) || $source !== $id ) {
			return null;
		}
		if ( ! is_array( $table['headers'] ?? null ) || ! is_array( $table['rows'] ?? null ) || ! array_is_list( $table['rows'] ) ) {
			return null;
		}
		$names = array_slice( $table['headers'], 2 );
		$count = count( $names );
		if ( $count < 2 || $count > 200 || count( $table['rows'] ) !== $count + 1 ) {
			return null;
		}
		$shares = array_shift( $table['rows'] );
		$pop    = is_array( $shares ) ? self::shares( $names, $shares ) : null;
		if ( null === $pop ) {
			return null;
		}
		return self::matrix( $table['rows'], $pop, $fetched );
	}

	/**
	 * Some exports include an extra label before the first share.
	 *
	 * @param array<mixed> $names Column names.
	 * @param array<mixed> $shares Popularity row.
	 * @return array<string,float>|null
	 */
	private static function shares( array $names, array $shares ): ?array {
		if ( count( $shares ) === count( $names ) + 1 ) {
			array_shift( $shares );
		}
		if ( count( $shares ) !== count( $names ) || ! array_is_list( $names ) ) {
			return null;
		}
		$pop = array();
		foreach ( $names as $i => $value ) {
			$name   = HS_Archetypes_Data::name( $value );
			$slug   = HS_Archetypes_Data::slug( $name );
			$share  = $shares[ $i ] ?? null;
			$number = is_scalar( $share ) ? HS_Archetypes_Data::number( rtrim( (string) $share, '%' ), 0, 100 ) : null;
			if ( '' === $name || isset( $pop[ $slug ] ) || null === $number ) {
				return null;
			}
			$pop[ $slug ] = $number;
		}
		return $pop;
	}

	/**
	 * Keep sparse cells distinct from a measured zero. A truncated row invalidates the response.
	 *
	 * @param array<mixed>        $raw     Provider rows.
	 * @param array<string,float> $pop     Column order.
	 * @param int                 $fetched Snapshot timestamp.
	 * @return array<string,mixed>|null
	 */
	private static function matrix( array $raw, array $pop, int $fetched ): ?array {
		$rows    = array();
		$totals  = array();
		$columns = array_keys( $pop );
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || ! array_is_list( $row ) || count( $row ) !== count( $columns ) + 2 ) {
				return null;
			}
			$slug  = HS_Archetypes_Data::slug( HS_Archetypes_Data::name( $row[1] ) );
			$total = HS_Archetypes_Data::number( $row[0], 0, 100 );
			if ( ! isset( $pop[ $slug ] ) || isset( $rows[ $slug ] ) || null === $total ) {
				return null;
			}
			$totals[ $slug ] = $total;
			$rows[ $slug ]   = array();
			foreach ( $columns as $i => $opponent ) {
				$value = $row[ $i + 2 ];
				if ( $opponent === $slug || '' === $value || null === $value ) {
					continue;
				}
				$rate = HS_Archetypes_Data::number( $value, 0, 100 );
				if ( null === $rate ) {
					return null;
				}
				$rows[ $slug ][ $opponent ] = $rate;
			}
		}
		return count( array_filter( $rows ) ) >= 2 ? array(
			'fetched' => $fetched,
			'pop'     => $pop,
			'rows'    => $rows,
			'totals'  => $totals,
		) : null;
	}

	/**
	 * Read a single matrix and the existing all-rank volume slice. The catalogue supplies
	 * translated names, class and real detail URLs. No provider request on a page view.
	 *
	 * @param string               $format Format.
	 * @param array<string,string> $args   Validated selection.
	 * @return array<string,mixed>
	 */
	public static function view( string $format, array $args ): array {
		$data  = get_option( 'hs_matchups_' . $format . '_' . $args['rank'], array() );
		$items = array();
		$rows  = array();
		if ( is_array( $data['rows'] ?? null ) && ! HS_Archetypes_Page::disabled() ) {
			foreach ( HS_Archetypes_Data::rows( $format, 'all', $args['period'] ) as $item ) {
				$slug = $item['slug'];
				if ( isset( $data['rows'][ $slug ] ) && $item['games'] >= (int) $args['min_games'] && ! str_starts_with( $slug, 'other-' ) ) {
					$items[ $slug ] = $item;
				}
			}
			foreach ( $items as $slug => $item ) {
				$rows[ $slug ] = array_intersect_key( $data['rows'][ $slug ], $items );
			}
		}
		if ( ! array_filter( $rows ) ) {
			return array();
		}
		$pop = array_intersect_key( $data['pop'], $items );
		arsort( $pop, SORT_NUMERIC );
		$items    = array_replace( $pop, $items );
		$selected = isset( $items[ $args['deck'] ] ) ? $args['deck'] : array_key_first( $items );
		return compact( 'items', 'rows', 'pop', 'selected' ) + array(
			'fetched' => $data['fetched'],
			'totals'  => $data['totals'],
		);
	}
}
