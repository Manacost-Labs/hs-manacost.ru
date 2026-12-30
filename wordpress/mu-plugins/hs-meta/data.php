<?php
/**
 * One sample of the meta: the archetype snapshot or the slice of the selected filters.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public filter values and the snapshot shared by the table and SEO.
 *
 * @phpstan-import-type Slice from HS_Meta_Source
 * @phpstan-type View array{format:string, filters:array<string,string>, fetched:int, rows:list<array<string,mixed>>, options:array<string,array<string,bool>>, failed:bool}
 */
final class HS_Meta_Data {

	public const DEFAULTS = array(
		'view'   => 'tiers',
		'rank'   => 'diamond',
		'period' => 'patch',
		'coin'   => '',
		'vs'     => '',
		'region' => '',
		'data'   => '',
		'class'  => '',
		'min'    => 'auto',
		'sort'   => 'winrate',
		'order'  => 'desc',
	);

	public const MIN_SHARE = 0.5;
	public const MINIMUMS  = array( 10, 20, 50, 100, 250, 500, 1000, 2500, 5000, 7500, 10000, 25000, 50000, 100000 );

	/** Another sample than the clean page of the format shows. */
	public const EXTRAS = array( 'vs', 'coin', 'region', 'data' );

	/** Two looks of the same rows. */
	public const VIEWS = array(
		'tiers' => 'Тир-лист',
		'table' => 'Таблица',
	);

	/** Tier => lowest winrate and its caption. */
	public const TIERS = array(
		'S' => array( 57, 'от 57%' ),
		'A' => array( 55, '55–57%' ),
		'B' => array( 52, '52–55%' ),
		'C' => array( 50, '50–52%' ),
		'D' => array( 0, 'ниже 50%' ),
	);

	/** Public sort key => snapshot field and column label. */
	public const COLUMNS = array(
		'name'       => array( 'name', 'Архетип' ),
		'winrate'    => array( 'wr', 'Винрейт' ),
		'popularity' => array( 'pop', 'Популярность' ),
		'games'      => array( 'games', 'Игры' ),
		'turns'      => array( 'turns', 'Ходы' ),
		'duration'   => array( 'mins', 'Минуты' ),
		'climb'      => array( 'climb', 'Звёзд/ч' ),
	);

	/**
	 * Filters of a clean address. The Brawl changes every week and is hardly played above Diamond.
	 *
	 * @param string $format Format from the route.
	 * @return array<string,string>
	 */
	public static function defaults( string $format ): array {
		return 'brawl' === $format ? array(
			'rank'   => 'all',
			'period' => 'week',
		) + self::DEFAULTS : self::DEFAULTS;
	}

	/**
	 * Accept only scalar values available in the UI.
	 *
	 * @param array<mixed> $query  Request arguments.
	 * @param string       $format Format from the route.
	 * @return array<string,string>
	 */
	public static function selection( array $query, string $format = 'standard' ): array {
		$allowed = array(
			'view'   => self::VIEWS,
			'rank'   => HS_Meta_Source::RANKS,
			'period' => HS_Meta_Source::labels( 'period' ),
			'coin'   => HS_Meta_Source::COINS,
			'vs'     => HS_Meta_Source::OPPONENTS,
			'region' => HS_Meta_Source::REGIONS,
			'data'   => HS_Meta_Source::MODES,
			'class'  => HS_Archetypes_Data::CLASSES,
			'min'    => array_flip( self::MINIMUMS ),
			'sort'   => self::COLUMNS,
			'order'  => array(
				'asc'  => true,
				'desc' => true,
			),
		);
		$filters = self::defaults( $format );
		// The sorting list sends the direction with its column («games-asc»), so another column starts with its own.
		if ( is_string( $query['sort'] ?? null ) && preg_match( '/^(.+)-(asc|desc)$/D', $query['sort'], $sort ) ) {
			list( , $query['sort'], $query['order'] ) = $sort;
		}
		if ( 'name' === ( $query['sort'] ?? '' ) ) {
			$filters['order'] = 'asc';
		}
		foreach ( $allowed as $key => $choices ) {
			$value = $query[ $key ] ?? null;
			if ( is_string( $value ) && isset( $choices[ $value ] ) ) {
				$filters[ $key ] = $value;
			}
		}
		// The order belongs to the table: addresses that sort without naming a view are older than the tier list.
		$sorted = self::DEFAULTS['sort'] !== $filters['sort'] || self::DEFAULTS['order'] !== $filters['order'];
		if ( $sorted && ! is_string( $query['view'] ?? null ) ) {
			$filters['view'] = 'table';
		}
		return 'tiers' === $filters['view'] ? array_intersect_key( self::DEFAULTS, array_flip( array( 'sort', 'order' ) ) ) + $filters : $filters;
	}

	/**
	 * Rows by tier in the order given; tiers without rows and rows without a winrate are left out.
	 *
	 * @param list<array<string,mixed>> $rows Rows sorted by winrate.
	 * @return array<string,list<array<string,mixed>>>
	 */
	public static function tiers( array $rows ): array {
		$tiers = array();
		foreach ( $rows as $row ) {
			foreach ( self::TIERS as $tier => list( $from ) ) {
				if ( null !== $row['wr'] && $row['wr'] >= $from ) {
					$tiers[ $tier ][] = $row;
					break;
				}
			}
		}
		return $tiers;
	}

	/**
	 * Rows of the selection from the newer of the two sources. Never substitute another slice for a missing one.
	 *
	 * @param string               $format  Format from the route.
	 * @param array<string,string> $filters Validated filters.
	 * @return View
	 */
	public static function view( string $format, array $filters ): array {
		$slice   = HS_Meta_Source::slice( $format, $filters );
		$options = $slice['options'] ?? array();
		$fetched = 0;
		$rows    = array();
		if ( isset( HS_Archetypes_Data::FORMATS[ $format ] ) ) {
			$options = self::imported_options( $format, $filters, $options );
			$fetched = self::imported( $format, $filters );
		}
		if ( null !== $slice && 'ok' === $slice['state'] && $slice['fetched'] > $fetched ) {
			$fetched = $slice['fetched'];
			foreach ( $slice['rows'] as $row ) {
				if ( self::enough( $row, $filters['min'] ) ) {
					$row = HS_Meta_Archetypes::find( $format, (string) $row['en'] ) + $row;
					if ( '' === $filters['class'] || $row['class'] === $filters['class'] ) {
						$rows[] = $row;
					}
				}
			}
		} elseif ( $fetched > 0 ) {
			foreach ( HS_Archetypes_Data::rows( $format, $filters['rank'], $filters['period'], $filters['class'] ) as $row ) {
				if ( self::enough( $row, $filters['min'] ) ) {
					$rows[] = array(
						'art'  => $format,
						'path' => HS_Archetypes_Page::detail_path( $format, (string) $row['slug'] ),
					) + $row;
				}
			}
		}
		self::sort( $rows, self::COLUMNS[ $filters['sort'] ][0], 'asc' === $filters['order'] );
		return array(
			'format'  => $format,
			'filters' => $filters,
			'fetched' => $fetched,
			'rows'    => $rows,
			'options' => $options,
			'failed'  => 0 === $fetched && 'error' === ( $slice['state'] ?? 'error' ), // No source has answered yet.
		);
	}

	/**
	 * The threshold of the list. Popularity is the share of the entire slice, before class filtering.
	 *
	 * @param array<string,mixed> $row     Numbers of an archetype.
	 * @param string              $minimum «auto» or a number of games.
	 */
	private static function enough( array $row, string $minimum ): bool {
		return 'auto' === $minimum ? ( $row['pop'] ?? 0 ) >= self::MIN_SHARE : $row['games'] >= (int) $minimum;
	}

	/**
	 * Time of the archetype snapshot that can answer the selection, or 0. It has four ranks and periods, no other
	 * filters, and starts from a hundred games.
	 *
	 * @param string               $format  Catalogue format.
	 * @param array<string,string> $filters Validated filters.
	 */
	private static function imported( string $format, array $filters ): int {
		$rank   = $filters['rank'];
		$period = $filters['period'];
		$small  = 'auto' !== $filters['min'] && (int) $filters['min'] < HS_Archetypes_Data::MIN_GAMES;
		if ( $small || self::extras( $filters ) || ! isset( HS_Archetypes_Data::RANKS[ $rank ], HS_Archetypes_Data::PERIODS[ $period ] ) ) {
			return 0;
		}
		$slice = HS_Archetypes_Data::slice( $format, $rank, $period );
		if ( null === $slice || ( 'patch' === $period && HS_Archetypes_Data::format_meta( $format )['patch'] !== $slice['period'] ) ) {
			return 0;
		}
		return (int) ( $slice['fetched'] ?? 0 );
	}

	/**
	 * A rank or period of the archetype snapshot stays available when the other source has not reached it yet.
	 *
	 * @param string                           $format  Catalogue format.
	 * @param array<string,string>             $filters Validated filters.
	 * @param array<string,array<string,bool>> $options Known values by filter.
	 * @return array<string,array<string,bool>>
	 */
	private static function imported_options( string $format, array $filters, array $options ): array {
		if ( ! $options || self::extras( $filters ) ) {
			return $options;
		}
		foreach ( isset( HS_Archetypes_Data::PERIODS[ $filters['period'] ] ) ? array_keys( HS_Archetypes_Data::RANKS ) : array() as $rank ) {
			$options['rank'][ $rank ] = ! empty( $options['rank'][ $rank ] ) || HS_Archetypes_Data::has_rows( $format, $rank, $filters['period'] );
		}
		foreach ( isset( HS_Archetypes_Data::RANKS[ $filters['rank'] ] ) ? array_keys( HS_Archetypes_Data::PERIODS ) : array() as $period ) {
			$options['period'][ $period ] = ! empty( $options['period'][ $period ] ) || HS_Archetypes_Data::has_rows( $format, $filters['rank'], $period );
		}
		return $options;
	}

	/**
	 * Active filters that change the sample besides the rank and the period.
	 *
	 * @param array<string,string> $filters Validated filters.
	 * @return array<string,string>
	 */
	public static function extras( array $filters ): array {
		return array_filter( array_intersect_key( $filters, array_flip( self::EXTRAS ) ), static fn( string $value ): bool => '' !== $value );
	}

	/**
	 * Keep missing metrics last in both directions. Larger samples break ties.
	 *
	 * @param list<array<string,mixed>> $rows Rows to sort.
	 * @param string                    $field Snapshot field.
	 * @param bool                      $ascending Ascending order.
	 */
	private static function sort( array &$rows, string $field, bool $ascending ): void {
		usort(
			$rows,
			static function ( array $left, array $right ) use ( $field, $ascending ): int {
				$a = $left[ $field ];
				$b = $right[ $field ];
				if ( null === $a || null === $b ) {
					return ( null === $a ) <=> ( null === $b );
				}
				$cmp = 'name' === $field ? strcmp( mb_strtolower( $a ), mb_strtolower( $b ) ) : $a <=> $b;
				return 0 === $cmp ? $right['games'] <=> $left['games'] : ( $ascending ? $cmp : -$cmp );
			}
		);
	}
}
