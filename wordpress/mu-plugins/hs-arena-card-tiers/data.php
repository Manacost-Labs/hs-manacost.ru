<?php
/**
 * Arena card tier list: reading the published card statistics into a compact list.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions. The view is remote data: every field is checked, bounded and cast here, so the
 * stored list holds only card ids, names, known keys and numbers.
 */
final class HS_Arena_Card_Tiers_Data {

	/** Data API path of the compact view of the Arena card statistics. */
	public const PATH = '/demo/view/hsreplay_arena_cards_advanced';

	/** Class pages in the order of the switcher: URL slug => Russian name. */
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
		'neutral'      => 'Нейтральные карты',
	);

	/** Genitive forms for titles: «Тир-лист карт Мага». */
	public const GENITIVE = array(
		'death-knight' => 'Рыцаря смерти',
		'demon-hunter' => 'Охотника на демонов',
		'druid'        => 'Друида',
		'hunter'       => 'Охотника',
		'mage'         => 'Мага',
		'paladin'      => 'Паладина',
		'priest'       => 'Жреца',
		'rogue'        => 'Разбойника',
		'shaman'       => 'Шамана',
		'warlock'      => 'Чернокнижника',
		'warrior'      => 'Воина',
	);

	/** Tiers, best first. */
	public const TIERS = array( 'S', 'A', 'B', 'C', 'D', 'E', 'F' );

	/** Card types and their Russian names (plural, for the filter). */
	public const TYPES = array(
		'minion'   => 'Существа',
		'spell'    => 'Заклинания',
		'weapon'   => 'Оружие',
		'location' => 'Локации',
		'hero'     => 'Герои',
	);

	/** Rarities and their Russian names. */
	public const RARITIES = array(
		'common'    => 'Обычные',
		'rare'      => 'Редкие',
		'epic'      => 'Эпические',
		'legendary' => 'Легендарные',
		'free'      => 'Базовые',
	);

	/** Fewer plays than this and the figures of a card are marked as uncertain. */
	public const FEW_GAMES = 100;

	/** A reading with fewer cards is a provider glitch, not the Arena card pool. */
	public const MIN_CARDS = 200;

	private const MAX_CARDS = 3000;

	/**
	 * Cards of the view, or null when it is not the expected view.
	 *
	 * @param mixed $payload Decoded Data API response.
	 * @return array{cards: list<array<string, mixed>>, fetched_at: int, days: int, unknown: int}|null
	 */
	public static function normalize( $payload ): ?array {
		$view = is_array( $payload ) && is_array( $payload['view'] ?? null ) ? $payload['view'] : array();
		if ( 'arena_card_tiers' !== ( $view['type'] ?? null ) || ! is_array( $view['cards'] ?? null ) ) {
			return null;
		}
		$cards = array();
		foreach ( $view['cards'] as $row ) {
			$card = is_array( $row ) ? self::card( $row ) : null;
			if ( null !== $card && ! isset( $cards[ $card['id'] ] ) ) {
				$cards[ $card['id'] ] = $card;
			}
			if ( count( $cards ) >= self::MAX_CARDS ) {
				break;
			}
		}
		$cards = array_values( $cards );
		self::sort( $cards );
		$unknown = count( array_filter( $cards, static fn( array $card ): bool => '' === $card['class'] ) );
		$fetched = is_string( $payload['fetched_at'] ?? null ) ? strtotime( $payload['fetched_at'] ) : false;
		return array(
			'cards'      => $cards,
			'fetched_at' => false === $fetched ? 0 : $fetched,
			'days'       => self::days( $view ),
			'unknown'    => $unknown,
		);
	}

	/**
	 * A stored card, checked again before it is printed: options can be edited by hand.
	 *
	 * @param mixed $card Stored card.
	 * @return array<string, mixed>|null
	 */
	public static function stored( $card ): ?array {
		if ( ! is_array( $card ) || ! self::card_id( $card['id'] ?? null ) || ! in_array( $card['tier'] ?? null, self::TIERS, true ) ) {
			return null;
		}
		return array(
			'id'      => (string) $card['id'],
			'name'    => self::text( $card['name'] ?? '' ),
			'cost'    => self::whole( $card['cost'] ?? null, 99 ),
			'type'    => self::known( $card['type'] ?? '', self::TYPES ) ?? '',
			'rarity'  => self::known( $card['rarity'] ?? '', self::RARITIES ) ?? '',
			'class'   => self::known( $card['class'] ?? '', self::CLASSES ) ?? '',
			'classes' => self::class_list( $card['classes'] ?? array( $card['class'] ?? '' ) ),
			'tier'    => (string) $card['tier'],
		) + self::figures( $card );
	}

	/**
	 * Best tier first, then by deck win rate and plays; cards without a figure go last.
	 *
	 * @param list<array<string, mixed>> $cards Cards, sorted in place.
	 */
	public static function sort( array &$cards ): void {
		usort(
			$cards,
			static function ( array $a, array $b ): int {
				$tier = array_search( $a['tier'], self::TIERS, true ) <=> array_search( $b['tier'], self::TIERS, true );
				if ( 0 !== $tier ) {
					return $tier;
				}
				foreach ( array( 'wr', 'games' ) as $key ) {
					if ( $a[ $key ] === $b[ $key ] ) {
						continue;
					}
					if ( null === $a[ $key ] || null === $b[ $key ] ) {
						return null === $a[ $key ] ? 1 : -1;
					}
					return $b[ $key ] <=> $a[ $key ];
				}
				return strcmp( $a['id'], $b['id'] );
			}
		);
	}

	/**
	 * Cards of a page: the best tiers of every class on the overview, the class and the neutral
	 * cards on a class page, the neutral cards alone on the neutral page.
	 *
	 * @param list<array<string, mixed>> $cards Stored cards, best first.
	 * @param string                     $page  'all' or a key of CLASSES.
	 * @return list<array<string, mixed>>
	 */
	public static function for_page( array $cards, string $page ): array {
		if ( 'all' === $page ) {
			return array_values( array_filter( $cards, static fn( array $card ): bool => in_array( $card['tier'], array( 'S', 'A' ), true ) && ! self::few( $card ) ) );
		}
		if ( 'neutral' === $page ) {
			return array_values( array_filter( $cards, static fn( array $card ): bool => 'neutral' === $card['class'] ) );
		}
		return array_values( array_filter( $cards, static fn( array $card ): bool => 'neutral' === $card['class'] || in_array( $page, $card['classes'], true ) ) );
	}

	/**
	 * Number of cards in each tier, best first, only the tiers present.
	 *
	 * @param list<array<string, mixed>> $cards Cards.
	 * @return array<string, int>
	 */
	public static function tier_counts( array $cards ): array {
		$counts = array_fill_keys( self::TIERS, 0 );
		foreach ( $cards as $card ) {
			++$counts[ $card['tier'] ];
		}
		return array_filter( $counts );
	}

	/**
	 * Lowest deck win rate in each tier, best tier first: the bounds the tiers follow now.
	 *
	 * @param list<array<string, mixed>> $cards Cards.
	 * @return array<string, float>
	 */
	public static function tier_floors( array $cards ): array {
		$floors = array();
		foreach ( $cards as $card ) {
			if ( null !== $card['wr'] && ( ! isset( $floors[ $card['tier'] ] ) || $card['wr'] < $floors[ $card['tier'] ] ) ) {
				$floors[ $card['tier'] ] = (float) $card['wr'];
			}
		}
		$ordered = array();
		foreach ( self::TIERS as $tier ) {
			if ( isset( $floors[ $tier ] ) ) {
				$ordered[ $tier ] = $floors[ $tier ];
			}
		}
		return $ordered;
	}

	/**
	 * Whether a card has too few plays for its figures to be reliable.
	 *
	 * @param array<string, mixed> $card Card.
	 */
	public static function few( array $card ): bool {
		return null === $card['games'] || $card['games'] < self::FEW_GAMES;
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
	 * One card of the view.
	 *
	 * @param array<string, mixed> $row View row.
	 * @return array<string, mixed>|null
	 */
	private static function card( array $row ): ?array {
		$id   = $row['id'] ?? ( $row['card_id'] ?? null );
		$tier = is_string( $row['tier'] ?? null ) ? strtoupper( $row['tier'] ) : '';
		if ( ! self::card_id( $id ) || ! in_array( $tier, self::TIERS, true ) ) {
			return null;
		}
		$wr = self::percent( $row['win_rate'] ?? ( $row['deck_winrate'] ?? null ) );
		if ( null === $wr ) {
			return null;
		}
		return array( 'id' => (string) $id ) + self::row_card( $row ) + self::classes_of( (string) $id, $row['cardClass'] ?? null ) + array( 'tier' => $tier )
			+ self::figures( array( 'wr' => $wr ) + self::row_figures( $row ) );
	}

	/**
	 * Name, class, cost, type and rarity of a view row.
	 *
	 * @param array<string, mixed> $row View row.
	 * @return array{name: string, cost: int|null, type: string, rarity: string}
	 */
	private static function row_card( array $row ): array {
		return array(
			'name'   => self::text( $row['name'] ?? '' ),
			'cost'   => self::whole( $row['cost'] ?? null, 99 ),
			'type'   => self::known( self::lower( $row['type'] ?? null ), self::TYPES ) ?? '',
			'rarity' => self::known( self::lower( $row['rarity'] ?? null ), self::RARITIES ) ?? '',
		);
	}

	/**
	 * Figures of a view row under the stored keys, not yet bounded.
	 *
	 * @param array<string, mixed> $row View row.
	 * @return array<string, mixed>
	 */
	private static function row_figures( array $row ): array {
		return array(
			'played' => self::percent( $row['winrate_when_played'] ?? null ),
			'drawn'  => self::percent( $row['winrate_when_drawn'] ?? null ),
			'pick'   => self::percent( $row['pick_rate'] ?? null ),
			'offer'  => self::percent( $row['offer_rate'] ?? null ),
			'decks'  => self::percent( $row['popularity'] ?? ( $row['in_runs'] ?? null ) ),
			'copies' => $row['avg_copies'] ?? null,
			'games'  => $row['times_played'] ?? null,
		);
	}

	/**
	 * Lower-case string, or '' for anything else.
	 *
	 * @param mixed $value Value.
	 */
	private static function lower( $value ): string {
		return is_string( $value ) ? strtolower( $value ) : '';
	}

	/**
	 * The figures of a card, bounded: percentages, copies and plays.
	 *
	 * @param array<string, mixed> $values Figures by key (more keys are ignored).
	 * @return array{wr: float|null, played: float|null, drawn: float|null, pick: float|null, offer: float|null, decks: float|null, copies: float|null, games: int|null}
	 */
	private static function figures( array $values ): array {
		$figures = array();
		foreach ( array( 'wr', 'played', 'drawn', 'pick', 'offer', 'decks' ) as $key ) {
			$figures[ $key ] = self::number( $values[ $key ] ?? null, 0.0, 100.0 );
		}
		$figures['copies'] = self::number( $values['copies'] ?? null, 0.0, 30.0 );
		$figures['games']  = self::whole( $values['games'] ?? null, 100000000 );
		return $figures;
	}

	/**
	 * Whole number from 0 up to a bound, or null.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Highest accepted.
	 */
	private static function whole( $value, int $max ): ?int {
		return is_int( $value ) && $value >= 0 && $value <= $max ? $value : null;
	}

	/**
	 * A key of a list, or null when the value is not one.
	 *
	 * @param mixed                 $value Value.
	 * @param array<string, string> $keys  Known keys.
	 */
	private static function known( $value, array $keys ): ?string {
		return is_string( $value ) && isset( $keys[ $value ] ) ? $value : null;
	}

	/**
	 * Days the statistics cover («LAST_4_DAYS» in the selected filters), or 0 when unknown.
	 *
	 * @param array<string, mixed> $view View.
	 */
	private static function days( array $view ): int {
		$freshness = is_array( $view['upstream_freshness'] ?? null ) ? $view['upstream_freshness'] : array();
		$params    = is_array( $freshness['selected_params'] ?? null ) ? $freshness['selected_params'] : array();
		foreach ( $params as $param ) {
			if ( is_string( $param ) && 1 === preg_match( '/TimestampRangeFilter\.LAST_(\d{1,2})_DAYS$/D', $param, $match ) ) {
				return (int) $match[1];
			}
		}
		return 0;
	}

	/**
	 * DEATHKNIGHT → death-knight, NEUTRAL → neutral; a missing or unknown class → ''.
	 *
	 * @param mixed $value Card class from the view.
	 */
	private static function class_key( $value ): string {
		$name = strtolower( (string) preg_replace( '/[^A-Za-z]/', '', is_string( $value ) ? $value : '' ) );
		foreach ( array_keys( self::GENITIVE ) as $key ) {
			if ( str_replace( '-', '', $key ) === $name ) {
				return $key;
			}
		}
		return 'neutral' === $name ? 'neutral' : '';
	}

	/**
	 * Class and class list of a card. A card of several classes (the view gives none for most of
	 * them) takes its classes from multi-class.json; only an explicit NEUTRAL is neutral; a card
	 * without a known class gets '' and no class list, so it stays off the class and neutral pages.
	 *
	 * @param string $id    Card id.
	 * @param mixed  $value Card class from the view.
	 * @return array{class: string, classes: list<string>}
	 */
	private static function classes_of( string $id, $value ): array {
		$classes = self::multi_class()[ $id ] ?? null;
		if ( null !== $classes ) {
			return array(
				'class'   => $classes[0],
				'classes' => $classes,
			);
		}
		$class = self::class_key( $value );
		return array(
			'class'   => $class,
			'classes' => '' === $class || 'neutral' === $class ? array() : array( $class ),
		);
	}

	/**
	 * Class slugs of a stored card, known ones only.
	 *
	 * @param mixed $value Stored list.
	 * @return list<string>
	 */
	private static function class_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( $value, static fn( $key ): bool => is_string( $key ) && isset( self::GENITIVE[ $key ] ) ) ) );
	}

	/**
	 * Multi-class cards: card id → class slugs (ops/arena-card-tiers/multi-class-map.py).
	 *
	 * @return array<string, list<string>>
	 */
	public static function multi_class(): array {
		static $map = null;
		if ( null === $map ) {
			$raw  = is_readable( __DIR__ . '/multi-class.json' ) ? file_get_contents( __DIR__ . '/multi-class.json' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
			$data = false === $raw ? null : json_decode( $raw, true );
			$map  = array();
			foreach ( is_array( $data ) ? $data : array() as $id => $classes ) {
				$list = self::class_list( $classes );
				if ( is_string( $id ) && count( $list ) > 1 ) {
					$map[ $id ] = $list;
				}
			}
		}
		return $map;
	}

	/**
	 * «60.75%», «60,75» or 60.75 → 60.75; anything else or out of range → null.
	 *
	 * @param mixed $value View value.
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
	 * @param mixed $value View value.
	 */
	private static function text( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
		return mb_substr( $text, 0, 120 );
	}
}
