<?php
/**
 * Archetypes: validation of whole provider payloads (catalogue, slices, history, analysis, cards).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parsers of the Data API answers. A payload that does not validate returns null and keeps the stored data.
 */
abstract class HS_Archetypes_Parse extends HS_Archetypes_Values {

	/**
	 * Validate one catalogue page: archetypes with their numbers and best decks.
	 *
	 * @param mixed  $payload Provider body.
	 * @param string $format  Requested public format.
	 * @return array{fetched: int, patch: string, total: int, items: array<string, array<string, mixed>>}|null
	 */
	public static function parse_catalog( $payload, string $format ): ?array {
		if ( ! is_array( $payload ) || ! is_array( $payload['data'] ?? null ) || ! is_array( $payload['meta'] ?? null ) ) {
			return null;
		}
		$fetched = self::time( $payload['meta']['fetched_at'] ?? null );
		$period  = is_string( $payload['criteria']['period'] ?? null ) ? $payload['criteria']['period'] : '';
		if ( 0 === $fetched || count( $payload['data'] ) > self::MAX_ITEMS ) {
			return null;
		}
		$items = array();
		foreach ( $payload['data'] as $row ) {
			$item = is_array( $row ) ? self::catalog_item( $row, $format ) : null;
			if ( null !== $item && ! isset( $items[ $item['slug'] ] ) ) {
				$items[ $item['slug'] ] = $item;
			}
		}
		if ( array() === $items && array() !== $payload['data'] ) {
			// Rows of another format or shape: not this catalogue.
			return null;
		}
		$total = self::count( $payload['meta']['count'] ?? null );
		return array(
			'fetched' => $fetched,
			'patch'   => 1 === preg_match( '/^patch_[0-9][0-9.]{0,15}$/D', $period ) ? $period : '',
			'total'   => null === $total ? count( $payload['data'] ) : $total,
			'items'   => $items,
		);
	}

	/**
	 * One validated archetype of the catalogue.
	 *
	 * @param array<string, mixed> $row    Provider row.
	 * @param string               $format Requested public format.
	 * @return array<string, mixed>|null
	 */
	private static function catalog_item( array $row, string $format ): ?array {
		$name  = self::name_at( $row, 'archetype' );
		$games = self::count_at( $row, 'games' );
		if ( '' === $name || null === $games || ( $row['format'] ?? $format ) !== self::FORMATS[ $format ][0] ) {
			return null;
		}
		$decks = array();
		foreach ( array_slice( is_array( $row['decks'] ?? null ) ? $row['decks'] : array(), 0, 40 ) as $deck ) {
			$valid = self::deck( $deck );
			if ( null !== $valid ) {
				$decks[ $valid['code'] ] = $valid;
			}
		}
		$decks = array_values( $decks );
		usort( $decks, static fn( array $a, array $b ): int => $b['games'] <=> $a['games'] );
		$first = is_array( $row['decks'][0] ?? null ) ? ( $row['decks'][0]['class'] ?? null ) : null;
		return array(
			'slug'  => self::slug( $name ),
			'en'    => $name,
			'name'  => $name,
			'class' => self::class_of( $name, $first ),
			'games' => $games,
			'wr'    => self::num_at( $row, 'winrate', 0, 100 ),
			'pop'   => self::num_at( $row, 'popularity_pct', 0, 100 ),
			'turns' => self::num_at( $row, 'avg_turns', 0, 60 ),
			'mins'  => self::num_at( $row, 'avg_duration_minutes', 0, 120 ),
			'climb' => self::num_at( $row, 'climbing_speed_stars_per_hour', -20, 20 ),
			'ndeck' => max( count( $decks ), (int) self::count_at( $row, 'deck_count' ) ),
			'decks' => self::pick_decks( $decks ),
		);
	}

	/**
	 * Decks shown on the archetype page: the most played ones, then the best winrate among decks with a
	 * fair sample, without repeats.
	 *
	 * @param list<array<string, mixed>> $decks Valid decks, most played first.
	 * @return list<array<string, mixed>>
	 */
	public static function pick_decks( array $decks ): array {
		$picked = array_slice( $decks, 0, 3 );
		$fair   = array_filter( $decks, static fn( array $deck ): bool => null !== $deck['wr'] && $deck['games'] >= max( 200, (int) ( ( $decks[0]['games'] ?? 0 ) / 20 ) ) );
		usort( $fair, static fn( array $a, array $b ): int => $b['wr'] <=> $a['wr'] );
		foreach ( $fair as $deck ) {
			if ( count( $picked ) >= self::DECKS ) {
				break;
			}
			if ( ! in_array( $deck['code'], array_column( $picked, 'code' ), true ) ) {
				$picked[] = $deck;
			}
		}
		return $picked;
	}

	/**
	 * Validate one rank and period slice of the meta table.
	 *
	 * @param mixed  $payload Provider body.
	 * @param string $format  Requested public format.
	 * @param string $rank    Requested API rank.
	 * @return array{fetched: int, period: string, current: string, rows: array<string, array<string, mixed>>}|null
	 */
	public static function parse_slice( $payload, string $format, string $rank ): ?array {
		$data = is_array( $payload ) ? ( $payload['data'] ?? null ) : null;
		$meta = is_array( $payload ) ? ( $payload['meta'] ?? null ) : null;
		if ( ! is_array( $data ) || ! is_array( $meta ) || ! is_array( $data['items'] ?? null ) ) {
			return null;
		}
		$fetched = self::time_at( $meta, 'fetched_at' );
		if ( 0 === $fetched || ( $data['format'] ?? '' ) !== self::FORMATS[ $format ][0] || ( $data['rank'] ?? '' ) !== $rank || count( $data['items'] ) > self::MAX_ITEMS ) {
			return null;
		}
		$rows = array();
		foreach ( $data['items'] as $row ) {
			$parsed = is_array( $row ) ? self::slice_row( $row ) : null;
			if ( null !== $parsed ) {
				$rows[ self::slug( $parsed['en'] ) ] = $parsed;
			}
		}
		$current = self::text_at( $meta, 'current_patch_period' );
		return array(
			'fetched' => $fetched,
			'period'  => self::text_at( $data, 'period' ),
			'current' => '' !== $current ? $current : self::text_at( $meta, 'current_period' ),
			'rows'    => $rows,
		);
	}

	/**
	 * One archetype of a rank slice, or null below the sample floor.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>|null
	 */
	private static function slice_row( array $row ): ?array {
		$name  = self::name_at( $row, 'archetype' );
		$games = self::count_at( $row, 'games' );
		$wr    = self::num_at( $row, 'winrate', 0, 100 );
		if ( '' === $name || null === $games || null === $wr || $games < self::MIN_GAMES ) {
			return null;
		}
		return array(
			'en'    => $name,
			'games' => $games,
			'wr'    => $wr,
			'pop'   => self::num_at( $row, 'popularity', 0, 100 ),
			'turns' => self::num_at( $row, 'turns', 0, 60 ),
			'mins'  => self::num_at( $row, 'duration_minutes', 0, 120 ),
			'climb' => self::num_at( $row, 'climbing_speed', -20, 20 ),
		);
	}

	/**
	 * Validate the daily history of an archetype, oldest first, one point per day.
	 *
	 * @param mixed  $payload Provider body.
	 * @param string $format Requested format.
	 * @param string $name    Requested archetype.
	 * @return list<array{t: int, games: int, wr: float|null, pop: float|null}>|null
	 */
	public static function parse_history( $payload, string $format, string $name ): ?array {
		if ( ! is_array( $payload ) || ! is_array( $payload['data'] ?? null ) ) {
			return null;
		}
		$days = array();
		foreach ( array_slice( $payload['data'], 0, 400 ) as $row ) {
			if ( ! is_array( $row ) || 'all' !== ( $row['rank'] ?? 'all' ) ) {
				continue;
			}
			if ( ( $row['format'] ?? $format ) !== $format || ( $row['archetype'] ?? $name ) !== $name ) {
				continue;
			}
			$time  = self::time_at( $row, 'recorded_at' );
			$games = self::count_at( $row, 'games' );
			if ( 0 === $time || null === $games ) {
				continue;
			}
			$day = gmdate( 'Y-m-d', $time );
			if ( isset( $days[ $day ] ) && $days[ $day ]['t'] >= $time ) {
				continue;
			}
			$days[ $day ] = array(
				't'     => $time,
				'games' => $games,
				'wr'    => self::num_at( $row, 'winrate', 0, 100 ),
				'pop'   => self::num_at( $row, 'popularity_pct', 0, 100 ),
			);
		}
		ksort( $days );
		return array_slice( array_values( $days ), -self::MAX_HISTORY );
	}

	/**
	 * Validate the mulligan statistics and class matchups of an archetype.
	 *
	 * @param mixed $payload Provider body.
	 * @return array{updated: int, rank: string, period: string, classes: list<array<string, mixed>>, cards: list<array<string, mixed>>}|null
	 */
	public static function parse_analysis( $payload ): ?array {
		$data = is_array( $payload ) ? ( $payload['data'] ?? null ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$classes = array();
		foreach ( is_array( $data['class_matchups'] ?? null ) ? $data['class_matchups'] : array() as $row ) {
			$matchup = is_array( $row ) ? self::class_row( $row ) : null;
			if ( null !== $matchup ) {
				$classes[ $matchup['class'] ] = $matchup;
			}
		}
		$cards = array();
		foreach ( array_slice( is_array( $data['card_stats'] ?? null ) ? $data['card_stats'] : array(), 0, self::MAX_CARDS ) as $row ) {
			$card = is_array( $row ) ? self::card_stat( $row ) : null;
			if ( null !== $card ) {
				$cards[ $card['dbf'] ] = $card;
			}
		}
		if ( array() === $classes && array() === $cards ) {
			return null;
		}
		return array(
			'updated' => max( self::time_at( $data, 'updated_at' ), self::time_at( $data, 'card_stats_updated_at' ) ),
			'rank'    => self::text_at( $data, 'rank' ),
			'period'  => self::text_at( $data, 'period' ),
			'classes' => array_values( $classes ),
			'cards'   => array_values( $cards ),
		);
	}

	/**
	 * One class matchup, or null when it is not valid.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array{class: string, wr: float, games: int, share: float|null}|null
	 */
	private static function class_row( array $row ): ?array {
		$key   = self::normalize_class( $row['class_key'] ?? null );
		$wr    = self::num_at( $row, 'winrate', 0, 100 );
		$games = self::count_at( $row, 'games' );
		if ( '' === $key || null === $wr || null === $games || $games < 1 ) {
			return null;
		}
		return array(
			'class' => $key,
			'wr'    => $wr,
			'games' => $games,
			'share' => self::num_at( $row, 'share_pct', 0, 100 ),
		);
	}

	/**
	 * One card row of the mulligan statistics. The provider's English label carries the cost: «# ↑x (2) Spider Rider».
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @return array<string, mixed>|null
	 */
	private static function card_stat( array $row ): ?array {
		$dbf = self::count_at( $row, 'dbf_id' );
		$id  = is_string( $row['card_id'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $row['card_id'] ) ? $row['card_id'] : '';
		$mul = self::count_at( $row, 'mulligan_count' );
		if ( null === $dbf || $dbf < 1 || '' === $id || null === $mul ) {
			return null;
		}
		$label = is_string( $row['card_name'] ?? null ) ? $row['card_name'] : '';
		$cost  = null;
		$name  = '';
		if ( 1 === preg_match( '/\((\d{1,2})\)\s*(.+)$/u', $label, $found ) ) {
			$cost = (int) $found[1];
			$name = self::name( $found[2] );
		}
		return array(
			'dbf'  => $dbf,
			'id'   => $id,
			'en'   => $name,
			'cost' => $cost,
			'mi'   => self::num_at( $row, 'mulligan_impact', -100, 100 ),
			'mn'   => $mul,
			'di'   => self::num_at( $row, 'drawn_impact', -100, 100 ),
			'dn'   => self::count_at( $row, 'drawn_count' ),
			'ki'   => self::num_at( $row, 'kept_impact', -100, 100 ),
			'kn'   => self::count_at( $row, 'kept_count' ),
		);
	}

	/**
	 * Validate a card of the card library: id, Russian name, cost, rarity.
	 *
	 * @param mixed $payload Provider body.
	 * @param int   $dbf     Requested dbf id.
	 * @return array{0: string, 1: string, 2: int|null, 3: string}|null
	 */
	public static function parse_card( $payload, int $dbf ): ?array {
		$card = is_array( $payload ) ? ( $payload['data'] ?? null ) : null;
		if ( ! is_array( $card ) || self::count_at( $card, 'dbf' ) !== $dbf ) {
			return null;
		}
		$id   = is_string( $card['card_id'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $card['card_id'] ) ? $card['card_id'] : '';
		$name = is_array( $card['name'] ?? null ) ? self::name( $card['name']['ru'] ?? ( $card['name']['en'] ?? null ) ) : '';
		if ( '' === $id || '' === $name ) {
			return null;
		}
		$cost   = self::count_at( $card, 'mana_cost' );
		$rarity = is_string( $card['rarity'] ?? null ) ? strtolower( $card['rarity'] ) : '';
		return array( $id, $name, null !== $cost && $cost <= 30 ? $cost : null, in_array( $rarity, array( 'free', 'common', 'rare', 'epic', 'legendary' ), true ) ? $rarity : '' );
	}
}
