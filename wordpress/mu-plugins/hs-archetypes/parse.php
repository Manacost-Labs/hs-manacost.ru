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
	 * Exclude rolling windows and unrelated events.
	 *
	 * @param string $period Provider key.
	 */
	private static function balance_period( string $period ): string {
		return 1 === preg_match( '/^(?:patch_[0-9][0-9.]{0,15}|[a-z][a-z0-9_]{0,46}_(?:nerf|buff|hotfix|balance))$/D', $period ) ? $period : '';
	}

	/**
	 * Validate one catalogue page: archetypes with their numbers and best decks.
	 *
	 * @param mixed  $payload Provider body.
	 * @param string $format  Requested public format.
	 * @return array{fetched: int, patch: string, total: int, items: array<string, array<string, mixed>>, rejected: array<string, array<string, true>>}|null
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
		$items    = array();
		$rejected = array();
		foreach ( $payload['data'] as $row ) {
			$invalid = array();
			$item    = is_array( $row ) ? self::catalog_item( $row, $format, $invalid ) : null;
			if ( null !== $item && ! isset( $items[ $item['slug'] ] ) ) {
				$source                    = self::text_at( $row, 'decks_period' );
				$item['decks_period']      = '' !== $source ? $source : $period;
				$items[ $item['slug'] ]    = $item;
				$rejected[ $item['slug'] ] = $invalid;
			}
		}
		if ( array() === $items && array() !== $payload['data'] ) {
			// Rows of another format or shape: not this catalogue.
			return null;
		}
		$total = self::count( $payload['meta']['count'] ?? null );
		return array(
			'fetched'  => $fetched,
			'patch'    => self::balance_period( $period ),
			'total'    => null === $total ? count( $payload['data'] ) : $total,
			'items'    => $items,
			'rejected' => array_filter( $rejected ),
		);
	}

	/**
	 * One validated archetype of the catalogue.
	 *
	 * @param array<string, mixed> $row    Provider row.
	 * @param string               $format Requested public format.
	 * @param array<string, true>  $invalid Codes rejected for this archetype on this import only.
	 * @return array<string, mixed>|null
	 */
	private static function catalog_item( array $row, string $format, array &$invalid ): ?array {
		$name  = self::name_at( $row, 'archetype' );
		$games = self::count_at( $row, 'games' );
		if ( '' === $name || null === $games || ( $row['format'] ?? $format ) !== self::FORMATS[ $format ][0] ) {
			return null;
		}
		$hero  = self::class_of( $name );
		$decks = self::catalog_decks( $row, $name, $format, $hero, $invalid );
		return array(
			'slug'  => self::slug( $name ),
			'en'    => $name,
			'name'  => $name,
			'class' => self::build_class( $hero, $decks ),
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
	 * For a neutral archetype such as Whizbang, only infer a hero if every build agrees.
	 *
	 * @param string       $hero Class derived from the English name, if unambiguous.
	 * @param array<mixed> $decks Validated builds retained for this archetype.
	 */
	public static function build_class( string $hero, array $decks ): string {
		if ( '' !== $hero ) {
			return $hero;
		}
		$classes = array_column( $decks, 'class' );
		return count( $decks ) === count( $classes ) && 1 === count( array_unique( $classes ) ) ? $classes[0] : '';
	}

	/**
	 * Bind catalogue builds to the requested format and exact identity. A rejected first row
	 * must not assign another class to the entire archetype.
	 *
	 * @param array<string, mixed> $row    Catalogue entry.
	 * @param string               $name   English name.
	 * @param string               $format Requested format.
	 * @param string               $hero   Class from the name, if unambiguous.
	 * @param array<string, true>  $invalid Rejected codes, excluding any accepted duplicate.
	 * @return list<array<string, mixed>>
	 */
	private static function catalog_decks( array $row, string $name, string $format, string $hero, array &$invalid ): array {
		$decks = array();
		foreach ( array_slice( is_array( $row['decks'] ?? null ) ? $row['decks'] : array(), 0, self::DECKS ) as $deck ) {
			if ( ! is_array( $deck ) ) {
				continue;
			}
			$matches = ( $deck['archetype'] ?? $name ) === $name && ( ! isset( $deck['format'] ) || strtolower( self::text_at( $deck, 'format' ) ) === $format );
			$valid   = $matches ? self::deck( $deck, $format, $hero ) : null;
			if ( null !== $valid ) {
				$decks[ $valid['code'] ] = $valid;
			} elseif ( is_string( $deck['deck_code'] ?? null ) && strlen( $deck['deck_code'] ) <= 400 ) {
				$invalid[ trim( $deck['deck_code'] ) ] = true;
			}
		}
		$invalid = array_diff_key( $invalid, $decks );
		$decks   = array_values( $decks );
		usort( $decks, static fn( array $a, array $b ): int => $b['games'] <=> $a['games'] );
		return $decks;
	}

	/**
	 * All validated builds in popularity order. Rendering is paginated.
	 *
	 * @param list<array<string, mixed>> $decks Valid decks, most played first.
	 * @return list<array<string, mixed>>
	 */
	public static function pick_decks( array $decks ): array {
		return array_slice( $decks, 0, self::DECKS );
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
		$current = self::balance_period( self::text_at( $meta, 'current_period' ) );
		return array(
			'fetched' => $fetched,
			'period'  => self::text_at( $data, 'period' ),
			'current' => '' !== $current ? $current : self::balance_period( self::text_at( $meta, 'current_patch_period' ) ),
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
	 * Only absolute provider timestamps with an explicit UTC offset and valid calendar date.
	 *
	 * @param mixed $stamp Raw timestamp.
	 */
	private static function absolute_time( $stamp ): int {
		if ( ! is_string( $stamp ) || strlen( $stamp ) > 32
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)$/D', $stamp ) ) {
			return 0;
		}
		$format = str_contains( $stamp, '.' ) ? 'Y-m-d\TH:i:s.uP' : DATE_ATOM;
		$date   = DateTimeImmutable::createFromFormat( $format, $stamp );
		return $date && ! DateTimeImmutable::getLastErrors() ? $date->getTimestamp() : 0;
	}

	/**
	 * Only exact, recent Standard builds from the general deck feed. A player's score is not
	 * an archetype sample. Keep the date and code and do not infer a win rate from it.
	 *
	 * @param array<string, mixed> $row  Feed result.
	 * @param array<string, mixed> $item Catalogue archetype.
	 * @return array<string, mixed>|null
	 */
	public static function example( array $row, array $item ): ?array {
		$added = self::absolute_time( $row['added_at'] ?? null );
		$code  = self::text_at( $row, 'deck_code' );
		if ( 'Standard' !== ( $row['format'] ?? '' ) || ( $row['archetype'] ?? '' ) !== $item['en']
			|| self::normalize_class( $row['class'] ?? null ) !== $item['class']
			|| $added > time() || $added < time() - self::EXAMPLE_TTL ) {
			return null;
		}
		$deck = self::decode( $code );
		if ( null === $deck || null === self::deck_class( $code, $item['class'], true ) ) {
			return null;
		}
		return array(
			'code'  => $code,
			'cards' => $deck['cards'],
			'added' => $added,
			'games' => 0,
			'wr'    => null,
		);
	}

	/**
	 * Limit clock skew both on import and when comparing a stored sample with a new one.
	 *
	 * @param mixed $time Unix timestamp.
	 */
	public static function valid_analysis_time( $time ): bool {
		return is_int( $time ) && $time >= 1262304000 && $time <= time() + 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * Either part of the analysis may supply its date. Never use an invalid date as a watermark.
	 *
	 * @param array<string, mixed> $data Analysis data.
	 */
	private static function analysis_time( array $data ): int {
		$latest = 0;
		foreach ( array( 'updated_at', 'card_stats_updated_at' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || '' === $data[ $key ] ) {
				continue;
			}
			$stamp = self::absolute_time( $data[ $key ] );
			if ( ! self::valid_analysis_time( $stamp ) ) {
				return 0;
			}
			$latest = max( $latest, $stamp );
		}
		return $latest;
	}

	/**
	 * Validate the mulligan statistics and class matchups of an archetype.
	 *
	 * @param mixed $payload Provider body.
	 * @return array{archetype: string, format: string, updated: int, rank: string, period: string, classes: list<array<string, mixed>>, cards: list<array<string, mixed>>}|null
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
		$updated = self::analysis_time( $data );
		if ( ! $updated || ( array() === $classes && array() === $cards ) ) {
			return null;
		}
		return array(
			'archetype' => self::name_at( $data, 'archetype' ),
			'format'    => self::text_at( $data, 'format' ),
			'updated'   => $updated,
			'rank'      => self::text_at( $data, 'rank' ),
			'period'    => self::text_at( $data, 'period' ),
			'classes'   => array_values( $classes ),
			'cards'     => array_values( $cards ),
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
	 * Only a dated, identified archetype sample can advance the refresh queue.
	 *
	 * @param mixed  $row Coverage or slice entry.
	 * @param string $key Timestamp field.
	 */
	public static function report_time( $row, string $key ): int {
		if ( ! is_array( $row ) || 'cards' !== ( $row['kind'] ?? '' ) || 'archetype' !== ( $row['subject_type'] ?? '' ) ) {
			return 0;
		}
		$stamp = self::absolute_time( $row[ $key ] ?? null );
		return self::valid_analysis_time( $stamp ) ? $stamp : 0;
	}

	/**
	 * Prefer cards in published builds over outliers from unrelated lists.
	 *
	 * @param array<mixed> $body API envelope.
	 * @param array<mixed> $slice Requested slice.
	 * @param array<mixed> $decks Published builds.
	 * @return array<mixed>|null
	 */
	public static function report( array $body, array $slice, array $decks ): ?array {
		$data = $body['data'] ?? null;
		$time = self::report_time( $data, 'changed_at' );
		if ( ! $time || ! is_array( $data ) || ( $data['snapshot_id'] ?? null ) !== $slice['latest_snapshot_id'] ) {
			return null;
		}
		foreach ( array( 'format', 'archetype', 'rank', 'period', 'coin', 'opponent_class' ) as $key ) {
			if ( ( $data[ $key ] ?? null ) !== $slice[ $key ] ) {
				return null;
			}
		}
		$rows = $data['rows'] ?? null;
		if ( ! is_array( $rows ) || count( $rows ) !== ( $body['meta']['count'] ?? count( $rows ) ) ) {
			return null;
		}
		$cards = self::report_cards( $rows, $decks );
		if ( ! $cards ) {
			return null;
		}
		return array(
			'id'        => $data['snapshot_id'],
			'updated'   => $time,
			'format'    => $data['format'],
			'archetype' => $data['archetype'],
			'rank'      => $data['rank'],
			'period'    => $data['period'],
			'coin'      => $data['coin'],
			'cards'     => $cards,
		);
	}

	/**
	 * Keep a bounded table per sample. Prefer cards seen in more of the builds.
	 *
	 * @param array<mixed> $rows Provider rows.
	 * @param array<mixed> $decks Published builds.
	 * @return array<mixed>
	 */
	private static function report_cards( array $rows, array $decks ): array {
		$frequency = array();
		foreach ( $decks as $deck ) {
			foreach ( $deck['cards'] ?? array() as list( $dbf ) ) {
				$frequency[ $dbf ] = ( $frequency[ $dbf ] ?? 0 ) + 1;
			}
		}
		$cards = array();
		foreach ( $rows as $row ) {
			$card = is_array( $row ) ? self::card_stat( $row, true ) : null;
			if ( null !== $card && ( null !== $card['mi'] || null !== $card['ki'] || null !== $card['di'] ) ) {
				$cards[ $card['dbf'] ] = $card;
			}
		}
		usort( $cards, static fn( array $a, array $b ): int => array( $frequency[ $b['dbf'] ] ?? 0, $b['mn'] ?? 0 ) <=> array( $frequency[ $a['dbf'] ] ?? 0, $a['mn'] ?? 0 ) );
		return array_slice( $cards, 0, 40 );
	}

	/**
	 * One card row of the mulligan statistics. The provider's English label carries the cost: «# ↑x (2) Spider Rider».
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @param bool                 $report Dedicated reports can omit sample sizes.
	 * @return array<string, mixed>|null
	 */
	private static function card_stat( array $row, bool $report = false ): ?array {
		$dbf = self::count_at( $row, 'dbf_id' );
		$id  = is_string( $row['card_id'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $row['card_id'] ) ? $row['card_id'] : '';
		$mul = self::count_at( $row, 'mulligan_count' );
		if ( null === $dbf || $dbf < 1 || '' === $id || ( null === $mul && ( ! $report || isset( $row['mulligan_count'] ) ) ) ) {
			return null;
		}
		$label = is_string( $row['card_name'] ?? null ) ? $row['card_name'] : '';
		$cost  = null;
		$name  = $report ? self::name( $label ) : '';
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
