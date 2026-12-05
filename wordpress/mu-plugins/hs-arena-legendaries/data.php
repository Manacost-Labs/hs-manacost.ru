<?php
/**
 * Arena legendary groups: reading the published dataset into a compact list.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions. The dataset is remote data: every field is checked, bounded and cast here,
 * so the stored list holds only card ids, names, numbers and known class keys.
 */
final class HS_Arena_Legendaries_Data {

	/** Data API path of the dataset. */
	public const PATH = '/datasets/hsreplay_arena_legendaries';

	/** Order of the class filter and Russian names; keys match the dataset's class buckets. */
	public const CLASSES = array(
		'death-knight' => 'Рыцарь смерти',
		'demon-hunter' => 'Охотник на демонов',
		'druid'        => 'Друид',
		'hunter'       => 'Охотник',
		'mage'         => 'Маг',
		'paladin'      => 'Паладин',
		'priest'       => 'Жрец',
		'rogue'        => 'Разбойник',
		'shaman'       => 'Шаман',
		'warlock'      => 'Чернокнижник',
		'warrior'      => 'Воин',
	);

	private const MAX_GROUPS = 400;
	private const MAX_CARDS  = 6;
	private const RARITIES   = array( 'FREE', 'COMMON', 'RARE', 'EPIC', 'LEGENDARY' );

	/**
	 * Groups of the dataset, or null when it is not the expected dataset.
	 *
	 * @param mixed $payload Decoded Data API response.
	 * @return array{groups: list<array<string, mixed>>, fetched_at: int}|null
	 */
	public static function normalize( $payload ): ?array {
		$data       = is_array( $payload ) && is_array( $payload['data'] ?? null ) ? $payload['data'] : array();
		$structured = is_array( $data['structured'] ?? null ) ? $data['structured'] : array();
		if ( 'arena_legendary_groups' !== ( $structured['type'] ?? null ) || ! is_array( $structured['groups'] ?? null ) ) {
			return null;
		}
		$groups = array();
		foreach ( $structured['groups'] as $row ) {
			$group = is_array( $row ) ? self::group( $row ) : null;
			if ( null !== $group && ! isset( $groups[ $group['id'] ] ) ) {
				$groups[ $group['id'] ] = $group;
			}
			if ( count( $groups ) >= self::MAX_GROUPS ) {
				break;
			}
		}
		$groups = array_values( $groups );
		self::sort( $groups );
		$fetched = is_string( $payload['fetched_at'] ?? null ) ? strtotime( $payload['fetched_at'] ) : false;
		return array(
			'groups'     => $groups,
			'fetched_at' => false === $fetched ? 0 : $fetched,
		);
	}

	/**
	 * A stored group, checked again before it is printed: options can be edited by hand.
	 *
	 * @param mixed $group Stored group.
	 * @return array<string, mixed>|null
	 */
	public static function stored( $group ): ?array {
		if ( ! is_array( $group ) || ! self::card_id( $group['id'] ?? null ) || ! is_array( $group['stats'] ?? null ) ) {
			return null;
		}
		$stats = array();
		foreach ( $group['stats'] as $key => $values ) {
			if ( ( 'all' === $key || isset( self::CLASSES[ $key ] ) ) && is_array( $values ) && 4 === count( $values ) ) {
				$values        = array_values( $values );
				$stats[ $key ] = array(
					self::number( $values[0], 0.0, 100.0 ),
					self::number( $values[1], 0.0, 100.0 ),
					self::number( $values[2], 0.0, 100.0 ),
					self::number( $values[3], 0.0, 1000.0 ),
				);
			}
		}
		if ( ! isset( $stats['all'] ) ) {
			return null;
		}
		$class = $group['class'] ?? '';
		return array(
			'id'    => (string) $group['id'],
			'name'  => self::text( $group['name'] ?? '' ),
			// An array or object here would make the isset() offset itself fatal.
			'class' => is_string( $class ) && isset( self::CLASSES[ $class ] ) ? $class : 'neutral',
			'cards' => self::cards( is_array( $group['cards'] ?? null ) ? $group['cards'] : array() ),
			'stats' => $stats,
		);
	}

	/**
	 * Most picked first, then by win rate and score; groups without a figure go last.
	 *
	 * @param list<array<string, mixed>> $groups Groups, sorted in place.
	 */
	public static function sort( array &$groups ): void {
		usort(
			$groups,
			static function ( array $a, array $b ): int {
				foreach ( array( 1, 0, 3 ) as $index ) {
					$left  = $a['stats']['all'][ $index ] ?? null;
					$right = $b['stats']['all'][ $index ] ?? null;
					if ( $left === $right ) {
						continue;
					}
					if ( null === $left || null === $right ) {
						return null === $left ? 1 : -1;
					}
					return $right <=> $left;
				}
				return strcmp( $a['id'], $b['id'] );
			}
		);
	}

	/**
	 * Card id as the art host names its files.
	 *
	 * @param mixed $id Value.
	 */
	public static function card_id( $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $id );
	}

	/**
	 * One group of the dataset.
	 *
	 * @param array<string, mixed> $row Dataset row.
	 * @return array<string, mixed>|null
	 */
	private static function group( array $row ): ?array {
		$card = self::legendary( $row );
		if ( null === $card ) {
			return null;
		}
		$stats = self::buckets( $row );
		if ( array( null, null, null, null ) === $stats['all'] ) {
			return null;
		}
		return array(
			'id'    => (string) $card['id'],
			'name'  => self::text( $card['name'] ?? '' ),
			'class' => self::class_key( $card['cardClass'] ?? '' ),
			'cards' => self::cards( is_array( $row['cards'] ?? null ) ? $row['cards'] : array() ),
			'stats' => $stats,
		);
	}

	/**
	 * The legendary of a row: legendary_card, else key_card, whichever first has a valid id.
	 *
	 * @param array<string, mixed> $row Dataset row.
	 * @return array<string, mixed>|null Card with its id under «id».
	 */
	private static function legendary( array $row ): ?array {
		foreach ( array( 'legendary_card', 'key_card' ) as $field ) {
			$card = is_array( $row[ $field ] ?? null ) ? $row[ $field ] : array();
			$id   = $card['id'] ?? ( $card['card_id'] ?? null );
			if ( self::card_id( $id ) ) {
				$card['id'] = $id;
				return $card;
			}
		}
		return null;
	}

	/**
	 * Figures of the whole Arena («all») and of each known class bucket the group has.
	 *
	 * @param array<string, mixed> $row Dataset row.
	 * @return array<string, array{0: float|null, 1: float|null, 2: float|null, 3: float|null}>
	 */
	private static function buckets( array $row ): array {
		$stats = array();
		foreach ( is_array( $row['by_class'] ?? null ) ? $row['by_class'] : array() as $key => $values ) {
			if ( ( 'all' === $key || isset( self::CLASSES[ $key ] ) ) && is_array( $values ) ) {
				$stats[ $key ] = self::stats( $values );
			}
		}
		// A row without an «all» bucket carries the whole-Arena figures on itself.
		return isset( $stats['all'] ) ? $stats : array( 'all' => self::stats( $row ) ) + $stats;
	}

	/**
	 * Included cards, cheapest first like a deck list.
	 *
	 * @param array<mixed> $rows Card rows.
	 * @return list<array{id: string, name: string, cost: int|null, rarity: string, count: int}>
	 */
	private static function cards( array $rows ): array {
		$cards = array();
		foreach ( $rows as $card ) {
			$id = is_array( $card ) ? ( $card['id'] ?? ( $card['card_id'] ?? null ) ) : null;
			if ( ! self::card_id( $id ) ) {
				continue;
			}
			$cost    = $card['cost'] ?? null;
			$cards[] = array(
				'id'     => (string) $id,
				'name'   => self::text( $card['name'] ?? '' ),
				'cost'   => is_int( $cost ) && $cost >= 0 && $cost <= 99 ? $cost : null,
				'rarity' => in_array( $card['rarity'] ?? '', self::RARITIES, true ) ? (string) $card['rarity'] : '',
				'count'  => max( 1, min( 9, (int) ( $card['count'] ?? 1 ) ) ),
			);
		}
		usort( $cards, static fn( array $a, array $b ): int => array( $a['cost'] ?? 99, $a['name'] ) <=> array( $b['cost'] ?? 99, $b['name'] ) );
		return array_slice( $cards, 0, self::MAX_CARDS );
	}

	/**
	 * DEATHKNIGHT → death-knight; neutral and unknown classes → neutral.
	 *
	 * @param mixed $value Card class from the dataset.
	 */
	private static function class_key( $value ): string {
		$name = strtolower( (string) preg_replace( '/[^A-Za-z]/', '', is_string( $value ) ? $value : '' ) );
		foreach ( array_keys( self::CLASSES ) as $key ) {
			if ( str_replace( '-', '', $key ) === $name ) {
				return $key;
			}
		}
		return 'neutral';
	}

	/**
	 * Win rate, pick rate, offer rate (percent) and score of one bucket.
	 *
	 * @param array<string, mixed> $values Bucket from the dataset.
	 * @return array{0: float|null, 1: float|null, 2: float|null, 3: float|null}
	 */
	private static function stats( array $values ): array {
		return array(
			self::percent( $values['winrate'] ?? null ),
			self::percent( $values['pick_rate'] ?? null ),
			self::percent( $values['offer_rate'] ?? null ),
			self::number( $values['score'] ?? null, 0.0, 1000.0 ),
		);
	}

	/**
	 * «60.75%», «60,75» or 60.75 → 60.75; anything else or out of range → null.
	 *
	 * @param mixed $value Dataset value.
	 */
	private static function percent( $value ): ?float {
		if ( is_string( $value ) ) {
			$value = trim( str_replace( array( ',', '%' ), array( '.', '' ), $value ) );
			if ( 1 !== preg_match( '/^\d{1,3}(?:\.\d{1,6})?$/D', $value ) ) {
				return null;
			}
			$value = (float) $value;
		}
		return self::number( $value, 0.0, 100.0 );
	}

	/**
	 * Finite number within bounds, rounded for storage.
	 *
	 * @param mixed $value Value.
	 * @param float $min   Lowest accepted.
	 * @param float $max   Highest accepted.
	 */
	private static function number( $value, float $min, float $max ): ?float {
		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$value = (float) $value;
		return is_finite( $value ) && $value >= $min && $value <= $max ? round( $value, 2 ) : null;
	}

	/**
	 * Plain one-line text of a bounded length.
	 *
	 * @param mixed $value Dataset value.
	 */
	private static function text( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
		return mb_substr( $text, 0, 120 );
	}
}
