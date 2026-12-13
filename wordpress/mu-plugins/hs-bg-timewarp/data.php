<?php
/**
 * Battlegrounds timewarp: statistic slices, validation of the provider payload and the stored snapshot.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One stored snapshot holds a shared card dictionary and the statistics of every slice
 * (MMR group × period). Page views only read it; HS_BG_Timewarp_Sync writes it.
 */
final class HS_BG_Timewarp_Data {

	public const OPTION = 'hs_bg_timewarp_snapshot';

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

	/** Timewarp kind by the tavern tier on which it is offered. */
	public const WARPS = array(
		3 => 'minor',
		5 => 'major',
	);

	/** Minion types known to the page; anything else is dropped from the stored card. */
	public const TRIBES = array( 'BEAST', 'DEMON', 'DRAGON', 'ELEMENTAL', 'MECHANICAL', 'MURLOC', 'NAGA', 'PIRATE', 'QUILBOAR', 'UNDEAD', 'ABERRATION', 'ALL' );

	/** A slice with fewer valid cards or without both timewarps is rejected as partial. */
	public const MIN_CARDS = 60;

	private const SNAPSHOT_VERSION = 1;
	private const CARD_ID          = '/^[A-Za-z0-9_]{1,64}$/D';

	/**
	 * Request-local cache of the validated snapshot, cleared on save() and forget().
	 *
	 * @var array{version: int, updated: int, cards: array<int, array<string, mixed>>, slices: array<string, array<string, mixed>>}|null
	 */
	private static $cache = null;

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
	 * @return array{version: int, updated: int, cards: array<int, array<string, mixed>>, slices: array<string, array<string, mixed>>}
	 */
	public static function snapshot(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$stored = get_option( self::OPTION );
		$empty  = array(
			'version' => self::SNAPSHOT_VERSION,
			'updated' => 0,
			'cards'   => array(),
			'slices'  => array(),
		);
		if ( ! is_array( $stored ) || self::SNAPSHOT_VERSION !== ( $stored['version'] ?? null ) || ! is_array( $stored['cards'] ?? null ) || ! is_array( $stored['slices'] ?? null ) ) {
			self::$cache = $empty;
			return $empty;
		}
		// Older imports could save a future timestamp and block every subsequent price update.
		foreach ( $stored['slices'] as $key => $slice ) {
			if ( is_array( $slice ) ) {
				$stored['slices'][ $key ]['fetched'] = self::sample_time( (int) ( $slice['fetched'] ?? 0 ) );
			}
		}
		self::$cache = array(
			'version' => self::SNAPSHOT_VERSION,
			'updated' => (int) ( $stored['updated'] ?? 0 ),
			'cards'   => $stored['cards'],
			'slices'  => $stored['slices'],
		);
		return self::$cache;
	}

	/** Drop the request-local snapshot cache (tests and long CLI runs). */
	public static function forget(): void {
		self::$cache = null;
	}

	/**
	 * Write the snapshot; it is read only by the page, so it is not autoloaded.
	 *
	 * @param array<string, mixed> $snapshot Snapshot in the shape of snapshot().
	 */
	public static function save( array $snapshot ): void {
		self::$cache = null;
		update_option( self::OPTION, $snapshot, false );
		HS_BG_Timewarp_Tooltip::store( $snapshot );
	}

	/**
	 * Cards of one slice with their identity, or null when the slice was never imported.
	 *
	 * @param string $mmr    Public MMR value.
	 * @param string $period Public period value.
	 * @return array{fetched: int, level: string, stale: bool, cards: list<array<string, mixed>>}|null
	 */
	public static function slice( string $mmr, string $period ): ?array {
		$snapshot = self::snapshot();
		$slice    = $snapshot['slices'][ self::key( $mmr, $period ) ] ?? null;
		if ( ! is_array( $slice ) || ! is_array( $slice['rows'] ?? null ) ) {
			return null;
		}
		$cards = array();
		foreach ( $slice['rows'] as $row ) {
			$card = is_array( $row ) ? ( $snapshot['cards'][ (int) ( $row['dbf'] ?? 0 ) ] ?? null ) : null;
			if ( is_array( $card ) ) {
				$cards[] = $card + $row;
			}
		}
		return array(
			'fetched' => (int) ( $slice['fetched'] ?? 0 ),
			'level'   => 'premium' === ( $slice['level'] ?? '' ) ? 'premium' : 'free',
			'stale'   => (bool) ( $slice['stale'] ?? false ),
			'cards'   => $cards,
		);
	}

	/**
	 * Validate one provider response: card identity and statistics of every usable row.
	 *
	 * Returns null for a partial, cut or malformed slice, or one that answers another request,
	 * so the previous one keeps serving.
	 *
	 * @param mixed                 $payload Decoded JSON envelope {data: rows, meta: {...}}.
	 * @param array<string, string> $request Provider arguments the meta must echo (mmr, period).
	 * @return array{cards: array<int, array<string, mixed>>, rows: list<array<string, mixed>>, fetched: int, level: string, stale: bool}|null
	 */
	public static function parse( $payload, array $request = array() ): ?array {
		if ( ! is_array( $payload ) || ! is_array( $payload['data'] ?? null ) ) {
			return null;
		}
		$meta = is_array( $payload['meta'] ?? null ) ? $payload['meta'] : array();
		if ( ! self::answers( $meta, $request, count( $payload['data'] ) ) ) {
			return null;
		}
		$cards = array();
		$rows  = array();
		$warps = array();
		foreach ( $payload['data'] as $item ) {
			$card = is_array( $item ) ? self::card( $item ) : null;
			$row  = null === $card ? null : self::row( $item );
			if ( null === $card || null === $row || isset( $cards[ $row['dbf'] ] ) ) {
				continue;
			}
			$cards[ $row['dbf'] ]   = $card;
			$rows[]                 = $row;
			$warps[ $card['warp'] ] = true;
		}
		$info = self::meta( $meta );
		// Without an upstream time a slice could never be told apart from an older copy.
		if ( count( $rows ) < self::MIN_CARDS || count( $warps ) < count( self::WARPS ) || 0 === $info['fetched'] ) {
			return null;
		}
		return array(
			'cards' => $cards,
			'rows'  => $rows,
		) + $info;
	}

	/**
	 * Whether a response is the whole requested slice: a provider that ignored an argument would
	 * label another slice, and a list cut by the page limit would drop cards.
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
	 * Allow the same clock skew as the heroes import.
	 *
	 * @param int $timestamp Provider time in seconds.
	 */
	private static function sample_time( int $timestamp ): int {
		return $timestamp > 0 && $timestamp <= time() + HOUR_IN_SECONDS ? $timestamp : 0;
	}

	/**
	 * Upstream time, statistics level and staleness of a response.
	 *
	 * @param array<string, mixed> $meta Response meta.
	 * @return array{fetched: int, level: string, stale: bool}
	 */
	private static function meta( array $meta ): array {
		$fetched = is_string( $meta['fetched_at'] ?? null ) ? strtotime( $meta['fetched_at'] ) : false;
		return array(
			'fetched' => self::sample_time( (int) $fetched ),
			'level'   => 'premium' === ( $meta['stats_level'] ?? '' ) ? 'premium' : 'free',
			'stale'   => true === ( $meta['stale'] ?? false ),
		);
	}

	/**
	 * Card identity of a row: id, Russian name, kind of timewarp, type, cost and minion types.
	 *
	 * @param array<string, mixed> $item Provider row.
	 * @return array<string, mixed>|null
	 */
	private static function card( array $item ): ?array {
		$id   = $item['card_id'] ?? null;
		$warp = self::WARPS[ (int) ( $item['tavern_tier'] ?? 0 ) ] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::CARD_ID, $id ) || null === $warp ) {
			return null;
		}
		$name = self::text( $item['name_ru'] ?? null );
		$en   = self::text( $item['name'] ?? null );
		if ( '' === $name && '' === $en ) {
			return null;
		}
		return array(
			'id'     => $id,
			'name'   => '' === $name ? $en : $name,
			'en'     => $en,
			'type'   => 'spell' === ( $item['card_type'] ?? '' ) ? 'spell' : 'minion',
			'warp'   => $warp,
			'cost'   => self::cost( $item['chronum_cost'] ?? null ),
			'tribes' => self::tribes( $item['minion_types'] ?? null ),
			'mech'   => HS_BG_Timewarp_Card::mechanics( $item['mechanics'] ?? null ),
			'text'   => HS_BG_Timewarp_Card::text( $item['text_ru'] ?? null ),
		);
	}

	/**
	 * Chronum price between 0 and 20, or null.
	 *
	 * @param mixed $cost Provider value.
	 */
	private static function cost( $cost ): ?int {
		return is_int( $cost ) && $cost >= 0 && $cost <= 20 ? $cost : null;
	}

	/**
	 * Known minion types of a card.
	 *
	 * @param mixed $types Provider list.
	 * @return list<string>
	 */
	private static function tribes( $types ): array {
		if ( ! is_array( $types ) ) {
			return array();
		}
		$tribes = array_map( 'strval', array_filter( $types, 'is_scalar' ) );
		// HearthstoneJSON says MECHANICAL, replays say MECH.
		$tribes = array_map( static fn( string $tribe ): string => 'MECH' === $tribe ? 'MECHANICAL' : $tribe, $tribes );
		return array_values( array_unique( array_intersect( $tribes, self::TRIBES ) ) );
	}

	/**
	 * Statistics of a row; percentages stay in 0–100 and the average place in 1–8.
	 *
	 * @param array<string, mixed> $item Provider row.
	 * @return array<string, mixed>|null
	 */
	private static function row( array $item ): ?array {
		$dbf   = $item['dbf_id'] ?? null;
		$games = $item['games'] ?? null;
		$pick  = self::number( $item['pick_rate'] ?? null, 0.0, 100.0 );
		if ( ! is_int( $dbf ) || $dbf < 1 || ! is_int( $games ) || $games < 0 || null === $pick ) {
			return null;
		}
		$tier = is_string( $item['tier'] ?? null ) ? strtoupper( $item['tier'] ) : '';
		$dist = null;
		if ( is_array( $item['placement_distribution'] ?? null ) && 8 === count( $item['placement_distribution'] ) ) {
			$dist = array_map( static fn( $share ): ?float => self::number( $share, 0.0, 100.0 ), array_values( $item['placement_distribution'] ) );
			$dist = in_array( null, $dist, true ) ? null : $dist;
		}
		return array(
			'dbf'   => $dbf,
			'tier'  => in_array( $tier, self::TIERS, true ) ? $tier : '',
			'avg'   => self::number( $item['avg_placement'] ?? null, 1.0, 8.0 ),
			'top1'  => self::number( $item['top1_rate'] ?? null, 0.0, 100.0 ),
			'pick'  => $pick,
			'pop'   => self::number( $item['popularity'] ?? null, 0.0, 100.0 ),
			'games' => $games,
			'dist'  => $dist,
		);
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
	 * Cards grouped by tier: HSReplay's tier when present, otherwise by rank of the
	 * average place (or of the pick rate on free data) in six equal steps.
	 *
	 * @param list<array<string, mixed>> $cards Cards of one timewarp.
	 * @return array<string, list<array<string, mixed>>>
	 */
	public static function by_tier( array $cards ): array {
		$sorted = self::sort( $cards );
		$tiers  = array_fill_keys( self::TIERS, array() );
		$count  = count( $sorted );
		foreach ( $sorted as $index => $card ) {
			$tier = (string) ( $card['tier'] ?? '' );
			if ( ! isset( $tiers[ $tier ] ) ) {
				$tier = self::TIERS[ min( 5, intdiv( $index * 6, max( 1, $count ) ) ) ];
			}
			$tiers[ $tier ][] = $card;
		}
		return array_filter( $tiers );
	}

	/**
	 * Best cards first: lower average place, then higher pick rate.
	 *
	 * @param list<array<string, mixed>> $cards Cards.
	 * @return list<array<string, mixed>>
	 */
	public static function sort( array $cards ): array {
		usort(
			$cards,
			static function ( array $a, array $b ): int {
				$avg = ( $a['avg'] ?? 9.0 ) <=> ( $b['avg'] ?? 9.0 );
				return 0 !== $avg ? $avg : ( $b['pick'] ?? 0.0 ) <=> ( $a['pick'] ?? 0.0 );
			}
		);
		return $cards;
	}
}
