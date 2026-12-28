<?php
/**
 * Read one validated rank slice from the hourly hs_archetypes_sync import.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public filter values and the snapshot shared by the table and SEO.
 *
 * @phpstan-type View array{format:string, filters:array<string,string>, fetched:int, rows:list<array<string,mixed>>}
 */
final class HS_Meta_Data {

	public const DEFAULTS = array(
		'view'   => 'tiers',
		'rank'   => 'diamond',
		'period' => 'patch',
		'class'  => '',
		'min'    => 'auto',
		'sort'   => 'winrate',
		'order'  => 'desc',
	);

	public const MIN_SHARE = 0.5;
	public const MINIMUMS  = array( 100, 250, 500, 1000, 2500, 5000 );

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
	 * Accept only scalar values available in the UI.
	 *
	 * @param array<mixed> $query Request arguments.
	 * @return array<string,string>
	 */
	public static function selection( array $query ): array {
		$allowed = array(
			'view'   => self::VIEWS,
			'rank'   => HS_Archetypes_Data::RANKS,
			'period' => HS_Archetypes_Data::PERIODS,
			'class'  => HS_Archetypes_Data::CLASSES,
			'min'    => array_flip( self::MINIMUMS ),
			'sort'   => self::COLUMNS,
			'order'  => array(
				'asc'  => true,
				'desc' => true,
			),
		);
		$filters = self::DEFAULTS;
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
	 * Only show archetypes with a local detail page. Never substitute catalogue totals for a missing slice.
	 *
	 * @param string               $format  Format from the route.
	 * @param array<string,string> $filters Validated filters.
	 * @return View
	 */
	public static function view( string $format, array $filters ): array {
		$rank   = $filters['rank'];
		$period = $filters['period'];
		$slice  = HS_Archetypes_Data::slice( $format, $rank, $period );
		$rows   = array();
		if ( null !== $slice && ( 'patch' !== $period || HS_Archetypes_Data::format_meta( $format )['patch'] === $slice['period'] ) ) {
			foreach ( HS_Archetypes_Data::rows( $format, $rank, $period, $filters['class'] ) as $row ) {
				// Popularity is the percentage of the entire rank/period slice, before class filtering.
				$enough = 'auto' === $filters['min'] ? ( $row['pop'] ?? 0 ) >= self::MIN_SHARE : $row['games'] >= (int) $filters['min'];
				if ( $enough ) {
					$rows[] = $row;
				}
			}
		}
		self::sort( $rows, self::COLUMNS[ $filters['sort'] ][0], 'asc' === $filters['order'] );
		return array(
			'format'  => $format,
			'filters' => $filters,
			'fetched' => (int) ( $slice['fetched'] ?? 0 ),
			'rows'    => $rows,
		);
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
