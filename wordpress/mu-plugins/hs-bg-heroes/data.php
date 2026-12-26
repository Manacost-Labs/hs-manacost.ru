<?php
/**
 * Battlegrounds heroes: statistic slices, validation of the provider payload and the stored snapshot.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One stored snapshot holds shared dictionaries of heroes and key minions and the statistics of
 * every slice (MMR group × period). Page views only read it; HS_BG_Heroes_Sync writes it.
 */
final class HS_BG_Heroes_Data {

	public const OPTION = 'hs_bg_heroes_snapshot';

	/** MMR groups: public query value => [provider value, label]. */
	public const MMR = array(
		'all'   => array( 'ALL', 'Все игроки' ),
		'top50' => array( 'TOP_50_PERCENT', 'Топ-50%' ),
		'top20' => array( 'TOP_20_PERCENT', 'Топ-20%' ),
		'top5'  => array( 'TOP_5_PERCENT', 'Топ-5%' ),
	);

	/** Periods: public query value => [provider value, label]. */
	public const PERIODS = array(
		'week'  => array( 'LAST_7_DAYS', '7 дней' ),
		'patch' => array( 'CURRENT_BATTLEGROUNDS_PATCH', 'Текущий патч' ),
	);

	public const DEFAULT_MMR    = 'top50';
	public const DEFAULT_PERIOD = 'week';

	/** HSReplay tiers from strongest to weakest. */
	public const TIERS = array( 'S', 'A', 'B', 'C', 'D', 'F' );

	/** Minion types known to the page; anything else is dropped. */
	public const TRIBES = array( 'BEAST', 'DEMON', 'DRAGON', 'ELEMENTAL', 'MECHANICAL', 'MURLOC', 'NAGA', 'PIRATE', 'QUILBOAR', 'UNDEAD', 'ABERRATION' );

	/** A slice with fewer valid heroes is rejected as partial. */
	public const MIN_HEROES = 60;

	private const SNAPSHOT_VERSION = 1;
	private const CARD_ID          = '/^[A-Za-z0-9_]{1,64}$/D';

	/**
	 * Key of a slice in the snapshot, «top50:week».
	 *
	 * @param string $mmr    Public MMR value.
	 * @param string $period Public period value.
	 */
	public static function key( string $mmr, string $period ): string {
		return $mmr . ':' . $period;
	}

	/**
	 * Every slice the page offers.
	 *
	 * @return list<array{mmr: string, period: string}>
	 */
	public static function slices(): array {
		$slices = array();
		foreach ( array_keys( self::MMR ) as $mmr ) {
			foreach ( array_keys( self::PERIODS ) as $period ) {
				$slices[] = array(
					'mmr'    => $mmr,
					'period' => $period,
				);
			}
		}
		return $slices;
	}

	/**
	 * Stored snapshot, always in its full shape.
	 *
	 * @return array{version: int, updated: int, heroes: array<int, array<string, mixed>>, minions: array<int, array<string, mixed>>, slices: array<string, array<string, mixed>>}
	 */
	public static function snapshot(): array {
		$stored = get_option( self::OPTION );
		$empty  = array(
			'version' => self::SNAPSHOT_VERSION,
			'updated' => 0,
			'heroes'  => array(),
			'minions' => array(),
			'slices'  => array(),
		);
		if ( ! is_array( $stored ) || self::SNAPSHOT_VERSION !== ( $stored['version'] ?? null ) || ! is_array( $stored['heroes'] ?? null ) || ! is_array( $stored['minions'] ?? null ) || ! is_array( $stored['slices'] ?? null ) ) {
			return $empty;
		}
		return array(
			'version' => self::SNAPSHOT_VERSION,
			'updated' => (int) ( $stored['updated'] ?? 0 ),
			'heroes'  => $stored['heroes'],
			'minions' => $stored['minions'],
			'slices'  => $stored['slices'],
		);
	}

	/**
	 * Confirm that readers see the new, non-autoloaded snapshot before purging the page.
	 *
	 * @param array<string, mixed> $snapshot Snapshot in the shape of snapshot().
	 */
	public static function save( array $snapshot ): bool {
		return update_option( self::OPTION, $snapshot, false ) && self::snapshot() === $snapshot;
	}

	/**
	 * Heroes of one slice with their identity and key minions, or null when the slice was never imported.
	 *
	 * @param string $mmr    Public MMR value.
	 * @param string $period Public period value.
	 * @return array{fetched: int, level: string, stale: bool, heroes: list<array<string, mixed>>}|null
	 */
	public static function slice( string $mmr, string $period ): ?array {
		$snapshot = self::snapshot();
		$slice    = $snapshot['slices'][ self::key( $mmr, $period ) ] ?? null;
		if ( ! is_array( $slice ) || ! is_array( $slice['rows'] ?? null ) ) {
			return null;
		}
		$heroes = array();
		foreach ( $slice['rows'] as $row ) {
			$hero = is_array( $row ) ? ( $snapshot['heroes'][ (int) ( $row['dbf'] ?? 0 ) ] ?? null ) : null;
			if ( ! is_array( $hero ) ) {
				continue;
			}
			$heroes[] = array( 'keys' => self::resolve_keys( (array) ( $row['keys'] ?? array() ), $snapshot['minions'] ) ) + $hero + $row;
		}
		return array(
			'fetched' => (int) ( $slice['fetched'] ?? 0 ),
			'level'   => 'premium' === ( $slice['level'] ?? '' ) ? 'premium' : 'free',
			'stale'   => (bool) ( $slice['stale'] ?? false ),
			'heroes'  => $heroes,
		);
	}

	/**
	 * Stored key minions of a row, in order; unknown ids are skipped.
	 *
	 * @param array<int|string, mixed>         $keys    Minion dbf ids of the row.
	 * @param array<int, array<string, mixed>> $minions Minion dictionary.
	 * @return list<array<string, mixed>>
	 */
	private static function resolve_keys( array $keys, array $minions ): array {
		$found = array();
		foreach ( $keys as $minion ) {
			if ( is_array( $minions[ (int) $minion ] ?? null ) ) {
				$found[] = $minions[ (int) $minion ];
			}
		}
		return $found;
	}

	/**
	 * Validate one provider response: hero identity, key minions and statistics of every usable row.
	 *
	 * Returns null for a partial, cut or malformed slice, or one that answers another request,
	 * so the previous one keeps serving.
	 *
	 * @param mixed                 $payload Decoded JSON envelope {data: rows, meta: {...}}.
	 * @param array<string, string> $request Provider arguments the meta must echo (mmr, period).
	 * @return array{heroes: array<int, array<string, mixed>>, minions: array<int, array<string, mixed>>, rows: list<array<string, mixed>>, fetched: int, level: string, stale: bool}|null
	 */
	public static function parse( $payload, array $request = array() ): ?array {
		if ( ! is_array( $payload ) || ! is_array( $payload['data'] ?? null ) ) {
			return null;
		}
		$meta = is_array( $payload['meta'] ?? null ) ? $payload['meta'] : array();
		if ( ! self::answers( $meta, $request, count( $payload['data'] ) ) ) {
			return null;
		}
		$heroes  = array();
		$minions = array();
		$rows    = array();
		foreach ( $payload['data'] as $item ) {
			$hero = is_array( $item ) ? self::hero( $item ) : null;
			$row  = null === $hero ? null : self::row( $item );
			if ( null === $hero || null === $row || isset( $heroes[ $row['dbf'] ] ) ) {
				continue;
			}
			$found = HS_BG_Heroes_Hero::key_minions( $item['key_minions'] ?? null );
			foreach ( $found as $minion ) {
				$minions[ $minion['dbf'] ] = $minion;
			}
			$row['keys'] = array_column( $found, 'dbf' );
			// A build without known types takes the main type of the hero's key minions.
			if ( null === $row['build'] && array() !== $found ) {
				$row['build'] = HS_BG_Heroes_Hero::build_from_minions( $item['best_composition'] ?? null, $found );
			}
			$heroes[ $row['dbf'] ] = $hero;
			$rows[]                = $row;
		}
		$info = self::meta( $meta );
		// Without an upstream time a slice could never be told apart from an older copy.
		if ( count( $rows ) < self::MIN_HEROES || 0 === $info['fetched'] ) {
			return null;
		}
		return array(
			'heroes'  => $heroes,
			'minions' => $minions,
			'rows'    => $rows,
		) + $info;
	}

	/**
	 * Whether a response is the whole requested slice: a provider that ignored an argument would
	 * label another slice, and a list cut by the page limit would drop heroes.
	 *
	 * @param array<string, mixed>  $meta     Response meta.
	 * @param array<string, string> $request  Provider arguments.
	 * @param int                   $received Rows in the response.
	 */
	private static function answers( array $meta, array $request, int $received ): bool {
		foreach ( $request as $name => $value ) {
			if ( ( $meta[ $name ] ?? null ) !== $value ) {
				return false;
			}
		}
		return is_int( $meta['count'] ?? null ) && $meta['count'] <= $received;
	}

	/**
	 * Upstream time, statistics level and staleness of a response.
	 *
	 * @param array<string, mixed> $meta Response meta.
	 * @return array{fetched: int, level: string, stale: bool}
	 */
	private static function meta( array $meta ): array {
		$fetched = is_string( $meta['fetched_at'] ?? null ) ? strtotime( $meta['fetched_at'] ) : false;
		// A time from the future would make every later answer look older and freeze the slice.
		return array(
			'fetched' => false === $fetched || $fetched > time() + HOUR_IN_SECONDS ? 0 : $fetched,
			'level'   => 'premium' === ( $meta['stats_level'] ?? '' ) ? 'premium' : 'free',
			'stale'   => true === ( $meta['stale'] ?? false ),
		);
	}

	/**
	 * Hero identity: card id, Russian and English name, hero power.
	 *
	 * @param array<string, mixed> $item Provider row.
	 * @return array<string, mixed>|null
	 */
	private static function hero( array $item ): ?array {
		$id = $item['hero_id'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::CARD_ID, $id ) ) {
			return null;
		}
		$name = self::text( $item['name_ru'] ?? null );
		$en   = self::text( $item['name_en'] ?? null );
		if ( '' === $name && '' === $en ) {
			return null;
		}
		return array(
			'id'    => $id,
			'name'  => '' === $name ? $en : $name,
			'en'    => $en,
			'power' => HS_BG_Heroes_Hero::power( $item['hero_power'] ?? null ),
		);
	}

	/**
	 * Statistics of a row; percentages stay in 0–100 and the average place in 1–8.
	 *
	 * @param array<string, mixed> $item Provider row.
	 * @return array<string, mixed>|null
	 */
	private static function row( array $item ): ?array {
		$dbf  = $item['dbf_id'] ?? null;
		$avg  = self::number( $item['avg_placement'] ?? null, 1.0, 8.0 );
		$pick = self::number( $item['pick_rate'] ?? null, 0.0, 100.0 );
		if ( ! is_int( $dbf ) || $dbf < 1 || null === $avg || null === $pick ) {
			return null;
		}
		$tier = is_string( $item['tier'] ?? null ) ? strtoupper( $item['tier'] ) : '';
		return array(
			'dbf'   => $dbf,
			'tier'  => in_array( $tier, self::TIERS, true ) ? $tier : '',
			'avg'   => $avg,
			'top1'  => self::number( $item['top1_rate'] ?? null, 0.0, 100.0 ),
			'top4'  => self::number( $item['top4_rate'] ?? null, 0.0, 100.0 ),
			'pick'  => $pick,
			'armor' => self::armor( $item['armor'] ?? null ),
			'dist'  => self::distribution( $item['placement_distribution'] ?? null ),
			'build' => HS_BG_Heroes_Hero::build( $item['best_composition'] ?? null ),
		);
	}

	/**
	 * Armor between 0 and 60, or null.
	 *
	 * @param mixed $armor Provider value.
	 */
	private static function armor( $armor ): ?int {
		return is_int( $armor ) && $armor >= 0 && $armor <= 60 ? $armor : null;
	}

	/**
	 * Shares of the eight final places, or null unless all eight are valid percentages.
	 *
	 * @param mixed $shares Provider list.
	 * @return list<float>|null
	 */
	private static function distribution( $shares ): ?array {
		if ( ! is_array( $shares ) || 8 !== count( $shares ) ) {
			return null;
		}
		$dist = array_map( static fn( $share ): ?float => self::number( $share, 0.0, 100.0 ), array_values( $shares ) );
		return in_array( null, $dist, true ) ? null : $dist;
	}

	/**
	 * Finite number inside a range, or null.
	 *
	 * @param mixed $value Raw value.
	 * @param float $min   Lowest accepted value.
	 * @param float $max   Highest accepted value.
	 */
	private static function number( $value, float $min, float $max ): ?float {
		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$number = (float) $value;
		return is_finite( $number ) && $number >= $min && $number <= $max ? round( $number, 4 ) : null;
	}

	/**
	 * Plain single-line text of at most 120 characters.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function text( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
		return mb_substr( $text, 0, 120 );
	}

	/**
	 * Heroes grouped by tier: HSReplay's tier when present, otherwise by rank of the average
	 * place in six equal steps.
	 *
	 * @param list<array<string, mixed>> $heroes Heroes of one slice.
	 * @return array<string, list<array<string, mixed>>>
	 */
	public static function by_tier( array $heroes ): array {
		$sorted = self::sort( $heroes );
		$tiers  = array_fill_keys( self::TIERS, array() );
		$count  = count( $sorted );
		foreach ( $sorted as $index => $hero ) {
			$tier = (string) ( $hero['tier'] ?? '' );
			if ( ! isset( $tiers[ $tier ] ) ) {
				$tier = self::TIERS[ min( 5, intdiv( $index * 6, max( 1, $count ) ) ) ];
			}
			$tiers[ $tier ][] = $hero;
		}
		return array_filter( $tiers );
	}

	/**
	 * Best heroes first: lower average place, then higher pick rate.
	 *
	 * @param list<array<string, mixed>> $heroes Heroes.
	 * @return list<array<string, mixed>>
	 */
	public static function sort( array $heroes ): array {
		usort(
			$heroes,
			static function ( array $a, array $b ): int {
				$avg = ( $a['avg'] ?? 9.0 ) <=> ( $b['avg'] ?? 9.0 );
				return 0 !== $avg ? $avg : ( $b['pick'] ?? 0.0 ) <=> ( $a['pick'] ?? 0.0 );
			}
		);
		return $heroes;
	}
}
