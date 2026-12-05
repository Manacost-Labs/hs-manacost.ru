<?php
/**
 * Battlegrounds games: Russian card names and base stats from the Koloda libraries.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Small local dictionary card id => [name, base attack, base health].
 *
 * It is refreshed a few pages per background run and never on page render.
 * Entries are only added or replaced, so a partial refresh keeps older names.
 */
final class HS_BG_Games_Catalog {

	public const OPTION = 'hs_bg_games_catalog';

	/**
	 * Library paths in refresh order with their page size. Hero rows are heavy
	 * (about 10 KB each), so they come in smaller pages under the client body limit.
	 */
	private const SOURCES = array(
		'/api/v1/cards'            => 100,
		'/api/v1/timewarped-cards' => 100,
		'/api/v1/heroes'           => 25,
	);

	private const MAX_PAGES = 40;
	private const MISS_TTL  = 7 * DAY_IN_SECONDS;
	private const MAX_MISS  = 500;
	private const REFRESH   = DAY_IN_SECONDS;

	/**
	 * Dictionary and cursor read once per request.
	 *
	 * @var array{cards: array<mixed>, source: int, page: int, complete_at: int, misses: array<mixed>}|null
	 */
	private static $state = null;

	/**
	 * Fetch up to $pages library pages; returns how many were stored.
	 *
	 * @param int $pages Page budget of this run.
	 */
	public static function refresh( int $pages ): int {
		$state = self::state();
		if ( $state['complete_at'] > time() - self::REFRESH && 0 === $state['source'] && 1 === $state['page'] ) {
			return 0;
		}
		$stored  = 0;
		$sources = array_keys( self::SOURCES );
		while ( $stored < $pages ) {
			$path   = $sources[ $state['source'] ] ?? '';
			$result = '' === $path ? null : Manacost_Koloda_API::get(
				$path,
				array(
					'per_page' => self::SOURCES[ $path ],
					'page'     => $state['page'],
				)
			);
			if ( null === $result || is_wp_error( $result ) || ! is_array( $result['data']['data'] ?? null ) ) {
				break;
			}
			foreach ( $result['data']['data'] as $row ) {
				self::merge( $state['cards'], $row );
			}
			++$stored;
			$more = ! empty( $result['data']['pagination']['has_next'] ) || ! empty( $result['data']['meta']['has_next'] );
			if ( $more && $state['page'] < self::MAX_PAGES && array() !== $result['data']['data'] ) {
				++$state['page'];
				continue;
			}
			$state['page'] = 1;
			++$state['source'];
			if ( $state['source'] >= count( self::SOURCES ) ) {
				$state['source']      = 0;
				$state['complete_at'] = time();
				break;
			}
		}
		if ( $stored > 0 ) {
			self::$state = $state;
			update_option( self::OPTION, $state, false );
		}
		return $stored;
	}

	/**
	 * Look up cards the library pages do not list (often the newest ones), one request each.
	 *
	 * Unknown ids are remembered for a week, so a card no library has is not asked for every run.
	 *
	 * @param array<int, string> $cards Card ids seen in stored games.
	 * @param int                $limit Lookups of this run.
	 */
	public static function resolve( array $cards, int $limit ): int {
		$state  = self::state();
		$misses = $state['misses'];
		$asked  = 0;
		$found  = 0;
		foreach ( array_unique( $cards ) as $card ) {
			if ( $asked >= $limit ) {
				break;
			}
			if ( ! HS_BG_Games_Replay::valid_id( $card ) || null !== self::entry( $card ) || (int) ( $misses[ $card ] ?? 0 ) > time() - self::MISS_TTL ) {
				continue;
			}
			++$asked;
			$row = self::lookup( $card );
			if ( null === $row ) {
				$misses[ $card ] = time();
				continue;
			}
			self::merge( $state['cards'], $row );
			unset( $misses[ $card ] );
			++$found;
		}
		if ( $asked > 0 ) {
			$state['misses'] = array_slice( $misses, -self::MAX_MISS, null, true );
			self::$state     = $state;
			update_option( self::OPTION, $state, false );
		}
		return $found;
	}

	/**
	 * One card from the card or timewarped-card library.
	 *
	 * @param string $card Card id.
	 * @return array<mixed>|null
	 */
	private static function lookup( string $card ): ?array {
		foreach ( array( '/api/v1/cards/', '/api/v1/timewarped-cards/' ) as $path ) {
			$result = Manacost_Koloda_API::get( $path . $card, array(), 300 );
			if ( ! is_wp_error( $result ) && is_array( $result['data']['data'] ?? null ) ) {
				return $result['data']['data'];
			}
		}
		return null;
	}

	/**
	 * Display name or an empty string when the card is unknown.
	 *
	 * @param string $card Card id.
	 */
	public static function name( string $card ): string {
		$entry = self::entry( $card );
		return null === $entry ? '' : $entry[0];
	}

	/**
	 * Base attack and health, or null when unknown.
	 *
	 * @param string $card Card id.
	 * @return array{0: int, 1: int}|null
	 */
	public static function stats( string $card ): ?array {
		$entry = self::entry( $card );
		return null === $entry || null === $entry[1] || null === $entry[2] ? null : array( $entry[1], $entry[2] );
	}

	/**
	 * Card whose rendered image represents this card: the normal card of a golden one.
	 *
	 * @param string $card Card id.
	 */
	public static function preview_id( string $card ): string {
		$cards = self::state()['cards'];
		$entry = $cards[ $card ] ?? null;
		if ( is_array( $entry ) && is_string( $entry[3] ?? null ) && HS_BG_Games_Replay::valid_id( $entry[3] ) ) {
			return $entry[3];
		}
		return str_ends_with( $card, '_G' ) ? substr( $card, 0, -2 ) : $card;
	}

	/**
	 * Exact entry, then the base hero of a skin.
	 *
	 * @param string $card Card id.
	 * @return array{0: string, 1: int|null, 2: int|null}|null
	 */
	private static function entry( string $card ): ?array {
		$cards = self::state()['cards'];
		$entry = $cards[ $card ] ?? $cards[ (string) preg_replace( '/_SKIN_[A-Za-z0-9]+$/D', '', $card ) ] ?? null;
		if ( ! is_array( $entry ) || ! is_string( $entry[0] ?? null ) ) {
			return null;
		}
		$stat = static fn( $value ): ?int => is_int( $value ) ? $value : null;
		return array( $entry[0], $stat( $entry[1] ?? null ), $stat( $entry[2] ?? null ) );
	}

	/**
	 * Add one library row and its golden variant (golden minions are not listed separately).
	 *
	 * @param array<string, mixed> $cards Dictionary being built.
	 * @param mixed                $row   Provider row.
	 */
	private static function merge( array &$cards, $row ): void {
		if ( ! is_array( $row ) ) {
			return;
		}
		$base = is_string( $row['card_id'] ?? null ) ? $row['card_id'] : '';
		foreach ( array( $row, $row['golden_variant'] ?? null ) as $variant ) {
			$entry = self::entry_of( $variant );
			if ( null === $entry ) {
				continue;
			}
			list( $card, $values ) = $entry;
			// A golden variant remembers its normal card: only normal cards have a rendered image.
			if ( $card !== $base && HS_BG_Games_Replay::valid_id( $base ) ) {
				$values[] = $base;
			}
			$cards[ $card ] = $values;
		}
		self::merge_power( $cards, $row['hero_power']['card'] ?? null );
	}

	/**
	 * Hero power named in a hero record; its card id is the file name of its rendered image.
	 *
	 * @param array<string, mixed> $cards Dictionary being built.
	 * @param mixed                $power hero_power.card of a hero record.
	 */
	private static function merge_power( array &$cards, $power ): void {
		$name  = is_array( $power ) && is_string( $power['name'] ?? null ) ? trim( wp_strip_all_tags( $power['name'] ) ) : '';
		$image = is_array( $power ) && is_string( $power['image'] ?? null ) ? $power['image'] : '';
		// A name the card libraries already gave is kept, so the two sources never flip it back and forth.
		if ( '' !== $name && 1 === preg_match( '#/([A-Za-z0-9_]{1,64})\.png$#D', $image, $match ) && ! isset( $cards[ $match[1] ] ) ) {
			$cards[ $match[1] ] = array( mb_substr( $name, 0, 80 ), null, null );
		}
	}

	/**
	 * Card id and [name, base attack, base health] of one library card, or null.
	 *
	 * @param mixed $variant Provider card or golden variant.
	 * @return array{0: string, 1: list<string|int|null>}|null
	 */
	private static function entry_of( $variant ): ?array {
		$card = is_array( $variant ) && is_string( $variant['card_id'] ?? null ) ? $variant['card_id'] : '';
		$name = is_array( $variant ) && is_array( $variant['name'] ?? null ) && is_string( $variant['name']['ru'] ?? null ) ? trim( wp_strip_all_tags( $variant['name']['ru'] ) ) : '';
		if ( ! HS_BG_Games_Replay::valid_id( $card ) || '' === $name ) {
			return null;
		}
		$stat = static fn( $value ): ?int => is_int( $value ) && $value >= 0 && $value < 100000 ? $value : null;
		return array( $card, array( mb_substr( $name, 0, 80 ), $stat( $variant['attack'] ?? null ), $stat( $variant['health'] ?? null ) ) );
	}

	/**
	 * Stored dictionary and refresh cursor.
	 *
	 * Card entries are validated when they are read (see entry()).
	 *
	 * @return array{cards: array<mixed>, source: int, page: int, complete_at: int, misses: array<mixed>}
	 */
	private static function state(): array {
		if ( null === self::$state ) {
			$stored      = get_option( self::OPTION, array() );
			$stored      = is_array( $stored ) ? $stored : array();
			self::$state = array(
				'cards'       => is_array( $stored['cards'] ?? null ) ? $stored['cards'] : array(),
				'source'      => max( 0, min( count( self::SOURCES ) - 1, (int) ( $stored['source'] ?? 0 ) ) ),
				'page'        => max( 1, min( self::MAX_PAGES, (int) ( $stored['page'] ?? 1 ) ) ),
				'complete_at' => (int) ( $stored['complete_at'] ?? 0 ),
				'misses'      => is_array( $stored['misses'] ?? null ) ? $stored['misses'] : array(),
			);
		}
		return self::$state;
	}

	/** Drop the request cache (tests and long CLI runs). */
	public static function reset(): void {
		self::$state = null;
	}
}
