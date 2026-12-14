<?php
/**
 * Archetypes: the stored snapshot and pure projections for the pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Everything the pages read comes from two non-autoloaded options written by the hourly import:
 * the snapshot (archetypes of both formats, rank and period slices) and one detail option per archetype
 * (history, mulligan statistics and class matchups). A card dictionary option holds the Russian names and
 * mana costs of the cards of the shown decks. No function here makes a network request.
 */
final class HS_Archetypes_Data extends HS_Archetypes_Parse {

	/**
	 * Request-level copy of the snapshot.
	 *
	 * @var array{version: int, updated: int, formats: array<mixed>, slices: array<mixed>, details: array<mixed>}|null
	 */
	private static $snapshot = null;

	/**
	 * Request-level copy of the card dictionary.
	 *
	 * @var array<int, array<int, mixed>>|null
	 */
	private static $cards = null;

	// --- Snapshot ---------------------------------------------------------------

	/**
	 * Stored snapshot with every key present.
	 *
	 * @return array{version: int, updated: int, formats: array<mixed>, slices: array<mixed>, details: array<mixed>}
	 */
	public static function snapshot(): array {
		if ( null === self::$snapshot ) {
			$stored         = get_option( self::OPTION, array() );
			$stored         = is_array( $stored ) ? $stored : array();
			self::$snapshot = array(
				'version' => 1,
				'updated' => (int) ( $stored['updated'] ?? 0 ),
				'formats' => is_array( $stored['formats'] ?? null ) ? $stored['formats'] : array(),
				'slices'  => is_array( $stored['slices'] ?? null ) ? $stored['slices'] : array(),
				'details' => is_array( $stored['details'] ?? null ) ? $stored['details'] : array(),
			);
		}
		return self::$snapshot;
	}

	/**
	 * Store the snapshot without autoloading it.
	 *
	 * @param array<string, mixed> $snapshot Snapshot.
	 */
	public static function save( array $snapshot ): void {
		self::$snapshot = null;
		update_option( self::OPTION, $snapshot, false );
	}

	/** Forget request-level copies (tests and long CLI runs). */
	public static function forget(): void {
		self::$snapshot = null;
		self::$cards    = null;
	}

	/**
	 * Archetypes of a format keyed by slug, or an empty list before the first import.
	 *
	 * @param string $format Public format value.
	 * @return array<string, array<string, mixed>>
	 */
	public static function items( string $format ): array {
		$items = self::snapshot()['formats'][ $format ]['items'] ?? array();
		return is_array( $items ) ? $items : array();
	}

	/**
	 * One archetype of a format.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @return array<string, mixed>|null
	 */
	public static function item( string $format, string $slug ): ?array {
		$item = self::items( $format )[ $slug ] ?? null;
		return is_array( $item ) ? $item : null;
	}

	/**
	 * Format metadata: fetched time and patch.
	 *
	 * @param string $format Public format value.
	 * @return array{fetched: int, patch: string}
	 */
	public static function format_meta( string $format ): array {
		$meta = self::snapshot()['formats'][ $format ] ?? array();
		return array(
			'fetched' => (int) ( $meta['fetched'] ?? 0 ),
			'patch'   => (string) ( $meta['patch'] ?? '' ),
		);
	}

	/**
	 * Slice key.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 */
	public static function key( string $format, string $rank, string $period ): string {
		return $format . ':' . $rank . ':' . $period;
	}

	/**
	 * Every slice the import requests.
	 *
	 * @return list<array{format: string, rank: string, period: string}>
	 */
	public static function slices(): array {
		$out = array();
		foreach ( array_keys( self::FORMATS ) as $format ) {
			foreach ( array_keys( self::PERIODS ) as $period ) {
				foreach ( array_keys( self::RANKS ) as $rank ) {
					$out[] = array(
						'format' => $format,
						'rank'   => $rank,
						'period' => $period,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * One stored slice.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 * @return array<mixed>|null
	 */
	public static function slice( string $format, string $rank, string $period ): ?array {
		$slice = self::snapshot()['slices'][ self::key( $format, $rank, $period ) ] ?? null;
		return is_array( $slice ) && is_array( $slice['rows'] ?? null ) && array() !== $slice['rows'] ? $slice : null;
	}

	/**
	 * Detail option name of an archetype.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	public static function detail_option( string $format, string $slug ): string {
		return self::DETAIL_PREFIX . ( 'wild' === $format ? 'w_' : 's_' ) . $slug;
	}

	/**
	 * Stored detail of an archetype: history and analysis.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @return array{fetched: int, history: list<mixed>, analysis: array<mixed>|null}
	 */
	public static function detail( string $format, string $slug ): array {
		$stored = get_option( self::detail_option( $format, $slug ), array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'fetched'  => (int) ( $stored['fetched'] ?? 0 ),
			'history'  => is_array( $stored['history'] ?? null ) ? array_values( $stored['history'] ) : array(),
			'analysis' => is_array( $stored['analysis'] ?? null ) ? $stored['analysis'] : null,
		);
	}

	/**
	 * Card dictionary: dbf id => array( card id, Russian name, mana cost, rarity ).
	 *
	 * @return array<int, array<int, mixed>>
	 */
	public static function cards(): array {
		if ( null === self::$cards ) {
			$stored      = get_option( self::CARDS_OPTION, array() );
			self::$cards = is_array( $stored ) ? $stored : array();
		}
		return self::$cards;
	}

	/**
	 * Store the card dictionary without autoloading it.
	 *
	 * @param array<int, array<int, mixed>> $cards Dictionary.
	 */
	public static function save_cards( array $cards ): void {
		self::$cards = null;
		update_option( self::CARDS_OPTION, $cards, false );
	}

	// --- Projections ------------------------------------------------------------------

	/**
	 * Rows of a list view: archetypes of the slice that have a page, with the slice's numbers.
	 *
	 * @param string $format Public format value.
	 * @param string $rank   Public rank value.
	 * @param string $period Public period value.
	 * @return list<array<string, mixed>>
	 */
	public static function rows( string $format, string $rank, string $period ): array {
		$items = self::items( $format );
		$slice = self::slice( $format, $rank, $period );
		$rows  = array();
		if ( null === $slice ) {
			if ( self::DEFAULT_RANK !== $rank || self::DEFAULT_PERIOD !== $period ) {
				return array();
			}
			// The catalogue holds the default numbers: the list never waits for the meta table.
			foreach ( $items as $item ) {
				$rows[] = $item;
			}
			return $rows;
		}
		foreach ( $slice['rows'] as $slug => $numbers ) {
			$item = $items[ $slug ] ?? null;
			if ( null === $item ) {
				continue;
			}
			$rows[] = array_merge( $item, $numbers, array( 'en' => $item['en'] ) );
		}
		return $rows;
	}

	/**
	 * Sort list rows.
	 *
	 * @param list<array<string, mixed>> $rows Rows.
	 * @param string                     $sort winrate, popularity, games or name.
	 * @return list<array<string, mixed>>
	 */
	public static function sort( array $rows, string $sort ): array {
		$field = array(
			'winrate'    => 'wr',
			'popularity' => 'pop',
			'games'      => 'games',
		)[ $sort ] ?? 'pop';
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $sort, $field ): int {
				if ( 'name' === $sort ) {
					return strcmp( mb_strtolower( (string) $a['name'] ), mb_strtolower( (string) $b['name'] ) );
				}
				$order = ( $b[ $field ] ?? -1 ) <=> ( $a[ $field ] ?? -1 );
				return 0 !== $order ? $order : $b['games'] <=> $a['games'];
			}
		);
		return $rows;
	}

	/**
	 * Share of games and weighted winrate of every class in a set of rows.
	 *
	 * @param list<array<string, mixed>> $rows Rows of one slice.
	 * @return array<string, array{share: float, wr: float|null, games: int}>
	 */
	public static function class_totals( array $rows ): array {
		$all    = array_sum( array_map( static fn( array $row ): int => (int) $row['games'], $rows ) );
		$totals = array();
		foreach ( $rows as $row ) {
			$class = (string) $row['class'];
			if ( '' === $class ) {
				continue;
			}
			$totals[ $class ]         ??= array(
				'games' => 0,
				'wins'  => 0.0,
				'wrn'   => 0,
			);
			$totals[ $class ]['games'] += (int) $row['games'];
			if ( null !== $row['wr'] ) {
				$totals[ $class ]['wins'] += $row['wr'] * $row['games'];
				$totals[ $class ]['wrn']  += (int) $row['games'];
			}
		}
		$out = array();
		foreach ( self::CLASSES as $class => $label ) {
			if ( ! isset( $totals[ $class ] ) ) {
				continue;
			}
			$out[ $class ] = array(
				'share' => $all > 0 ? round( 100 * $totals[ $class ]['games'] / $all, 1 ) : 0.0,
				'wr'    => $totals[ $class ]['wrn'] > 0 ? round( $totals[ $class ]['wins'] / $totals[ $class ]['wrn'], 1 ) : null,
				'games' => $totals[ $class ]['games'],
			);
		}
		return $out;
	}

	/**
	 * Numbers of one archetype in every rank bracket of a period.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @param string $period Public period value.
	 * @return array<string, array<string, mixed>>
	 */
	public static function by_rank( string $format, string $slug, string $period ): array {
		$out = array();
		foreach ( array_keys( self::RANKS ) as $rank ) {
			$row = self::slice( $format, $rank, $period )['rows'][ $slug ] ?? null;
			if ( is_array( $row ) ) {
				$out[ $rank ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Whether the archetype page has enough data to be indexed.
	 *
	 * @param array<string, mixed> $item Archetype.
	 */
	public static function indexable( array $item ): bool {
		return (int) $item['games'] >= self::INDEX_GAMES;
	}

	/**
	 * Cards of a deck in display order (cost, then name), with names from the card dictionary;
	 * null while any card is still unknown.
	 *
	 * @param array<string, mixed>             $deck  Deck.
	 * @param array<int, array<string, mixed>> $stats Mulligan rows of the archetype keyed by dbf, as a fallback.
	 * @return list<array{dbf: int, id: string, name: string, cost: int|null, rarity: string, n: int}>|null
	 */
	public static function deck_cards( array $deck, array $stats = array() ): ?array {
		$dictionary = self::cards();
		$cards      = array();
		foreach ( $deck['cards'] as list( $dbf, $copies ) ) {
			$known = $dictionary[ $dbf ] ?? null;
			if ( ! is_array( $known ) ) {
				return null;
			}
			$cards[] = array(
				'dbf'    => (int) $dbf,
				'id'     => (string) $known[0],
				'name'   => (string) $known[1],
				'cost'   => is_int( $known[2] ) ? $known[2] : ( $stats[ $dbf ]['cost'] ?? null ),
				'rarity' => (string) $known[3],
				'n'      => (int) $copies,
			);
		}
		usort(
			$cards,
			static function ( array $a, array $b ): int {
				$order = ( $a['cost'] ?? 99 ) <=> ( $b['cost'] ?? 99 );
				return 0 !== $order ? $order : strcmp( $a['name'], $b['name'] );
			}
		);
		return $cards;
	}

	/**
	 * Russian card name from the dictionary, else the provider's English name.
	 *
	 * @param array<string, mixed> $stat Mulligan row.
	 */
	public static function card_name( array $stat ): string {
		$known = self::cards()[ $stat['dbf'] ] ?? null;
		return is_array( $known ) ? (string) $known[1] : (string) $stat['en'];
	}
}
