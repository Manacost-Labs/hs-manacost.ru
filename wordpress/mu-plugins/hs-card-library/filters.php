<?php
/**
 * Card library: list filters, sorting and pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions over the stored rows. Every filter is a plain query argument checked against a
 * dictionary, so a filtered list is an ordinary link that works without the script.
 */
final class HS_Card_Library_Filters {

	/** HSReplay time ranges for constructed lists. */
	public const PERIODS = array(
		'patch' => 'Текущий патч',
		'1'     => 'Последний день',
		'3'     => '3 дня',
		'7'     => '7 дней',
	);

	/** Sort orders of constructed lists: key => [label, needs statistics]. */
	public const SORTS = array(
		'popular' => array( 'Популярность', true ),
		'winrate' => array( 'Винрейт колод', true ),
		'played'  => array( 'Сыграно раз', true ),
		'copies'  => array( 'Копий в колоде', true ),
		'play'    => array( 'Винрейт розыгрыша', true ),
		'cost'    => array( 'Стоимость', false ),
		'name'    => array( 'Название', false ),
	);

	/** Sort orders of Battlegrounds lists: key => [label, kinds where it applies]. */
	public const BG_SORTS = array(
		'tier'   => array( 'Уровень', array( 'minion', 'timewarped', 'spell', 'darkmoon_prize' ) ),
		'place'  => array( 'Среднее место', array( 'minion', 'timewarped' ) ),
		'impact' => array( 'Влияние на место', array( 'minion' ) ),
		'pop'    => array( 'Популярность', array( 'minion' ) ),
		'pick'   => array( 'Частота выбора', array( 'timewarped' ) ),
		'name'   => array( 'Название', array( 'minion', 'timewarped', 'spell', 'trinket', 'anomaly', 'quest', 'reward', 'darkmoon_prize' ) ),
	);

	/** Mana filter values; 7 means seven and more. */
	public const COSTS = array( '0', '1', '2', '3', '4', '5', '6', '7' );

	/**
	 * Validated filters of a route; unknown values fall back to the defaults.
	 *
	 * @param array<string, mixed> $route Route.
	 * @param array<string, mixed> $query Query arguments.
	 * @return array<string, mixed>
	 */
	public static function selection( array $route, array $query ): array {
		$get  = static fn( string $key ): string => is_string( $query[ $key ] ?? null ) ? trim( $query[ $key ] ) : '';
		$view = $route['view'] ?? '';
		if ( 'card' === $view ) {
			return array( 'rank' => self::pick( $get( 'rank' ), array_keys( HS_Card_Library_Data::RANKS ), HS_Card_Library_Data::DEFAULT_RANK ) );
		}
		if ( 'list' !== $view && 'kind' !== $view ) {
			return array();
		}
		$page = $get( 'page' );
		$out  = array(
			'q'    => self::search( $get( 'q' ) ),
			'page' => 1 === preg_match( '/^[1-9][0-9]{0,3}$/D', $page ) ? (int) $page : 1,
		);
		return 'list' === $view ? $out + self::list_selection( $get, (string) ( $route['format'] ?? 'standard' ) ) : $out + self::kind_selection( HS_Card_Library_Data::BG_KINDS[ $route['kind'] ][0], $get );
	}

	/**
	 * The value when it is allowed, otherwise the fallback.
	 *
	 * @param string   $value    Value.
	 * @param string[] $allowed  Allowed values.
	 * @param string   $fallback Fallback.
	 */
	private static function pick( string $value, array $allowed, string $fallback = '' ): string {
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * Filters of a constructed list.
	 *
	 * @param callable(string): string $get    Query reader.
	 * @param string                   $format Standard or Wild.
	 * @return array<string, mixed>
	 */
	private static function list_selection( callable $get, string $format ): array {
		$rank     = self::pick( $get( 'rank' ), array_keys( HS_Card_Library_Data::RANKS ), HS_Card_Library_Data::DEFAULT_RANK );
		$explicit = self::pick( $get( 'period' ), array( 'patch', '1', '3', '7' ) );
		$window   = '' === $explicit ? HS_Card_Library_Snapshot::default_period( $format, $rank ) : '';
		return array(
			'class'        => self::pick( $get( 'class' ), array_keys( HS_Card_Library_Data::CLASSES ) ),
			'cost'         => self::pick( $get( 'cost' ), self::COSTS ),
			'rarity'       => self::pick( $get( 'rarity' ), array_keys( HS_Card_Library_Data::RARITIES ) ),
			'type'         => self::pick( $get( 'type' ), array_keys( HS_Card_Library_Data::TYPES ) ),
			'set'          => strtolower( self::pick( strtoupper( $get( 'set' ) ), array_keys( HS_Card_Library_Data::SETS ) ) ),
			'period'       => '' === $explicit ? $window : $explicit,
			'window'       => $window,
			'rank'         => $rank,
			'sort'         => self::pick( $get( 'sort' ), array_keys( self::SORTS ), 'popular' ),
			'reverse'      => self::pick( $get( 'reverse' ), array( '1' ) ),
			'view'         => self::pick( $get( 'view' ), array( 'table' ), 'grid' ),
			'default_sort' => 'popular',
		);
	}

	/**
	 * Filters of a Battlegrounds kind; each applies only to the kinds that have it.
	 *
	 * @param string                   $kind Kind key.
	 * @param callable(string): string $get  Query reader.
	 * @return array<string, mixed>
	 */
	private static function kind_selection( string $kind, callable $get ): array {
		$sorts = array_keys( array_filter( self::BG_SORTS, static fn( array $info ): bool => in_array( $kind, $info[1], true ) ) );
		$tiers = in_array( $kind, array( 'minion', 'timewarped', 'spell', 'darkmoon_prize' ), true ) ? array( '1', '2', '3', '4', '5', '6', '7' ) : array();
		return array(
			'chronum'      => 'timewarped' === $kind ? self::pick( $get( 'chronum' ), array_map( 'strval', range( 0, 99 ) ) ) : '',
			'tier'         => self::pick( $get( 'tier' ), $tiers ),
			'tribe'        => in_array( $kind, array( 'minion', 'timewarped' ), true ) ? self::pick( $get( 'tribe' ), array_map( 'strval', array_keys( HS_Card_Library_Data::TRIBES ) ) ) : '',
			'group'        => 'trinket' === $kind ? self::pick( $get( 'group' ), array( 'lesser', 'greater' ) ) : '',
			'pool'         => self::pick( $get( 'pool' ), array( 'archive' ) ),
			'sort'         => self::pick( $get( 'sort' ), $sorts, self::default_bg_sort( $kind ) ),
			'default_sort' => self::default_bg_sort( $kind ),
		);
	}

	/**
	 * Default sort of a Battlegrounds kind.
	 *
	 * @param string $kind Kind key.
	 */
	public static function default_bg_sort( string $kind ): string {
		if ( 'timewarped' === $kind ) {
			return 'pick';
		}
		return in_array( $kind, array( 'minion', 'spell', 'darkmoon_prize' ), true ) ? 'tier' : 'name';
	}

	/**
	 * Search text: letters, digits, spaces and a few signs, at most 60 characters.
	 *
	 * @param string $value Raw value.
	 */
	public static function search( string $value ): string {
		$value = trim( (string) preg_replace( '/[^\p{L}\p{N}\s\'’:,.!-]+/u', ' ', $value ) );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return mb_substr( $value, 0, 60 );
	}

	/**
	 * Filters that differ from the clean state of a page.
	 *
	 * @param array<string, mixed> $selection Selection.
	 * @return array<string, mixed>
	 */
	public static function active( array $selection ): array {
		$defaults = array(
			'q'       => '',
			'page'    => 1,
			'class'   => '',
			'cost'    => '',
			'rarity'  => '',
			'type'    => '',
			'set'     => '',
			'tier'    => '',
			'tribe'   => '',
			'group'   => '',
			'pool'    => '',
			'period'  => $selection['window'] ?? 'patch',
			'rank'    => HS_Card_Library_Data::DEFAULT_RANK,
			'sort'    => $selection['default_sort'] ?? 'popular',
			'view'    => 'grid',
			'chronum' => '',
			'reverse' => '',
		);
		$active   = array();
		foreach ( $defaults as $key => $default ) {
			if ( array_key_exists( $key, $selection ) && $default !== $selection[ $key ] ) {
				$active[ $key ] = $selection[ $key ];
			}
		}
		return $active;
	}

	/**
	 * Link to a list with some filters changed; the page number resets unless given.
	 *
	 * @param string               $path      Clean path of the list.
	 * @param array<string, mixed> $selection Current selection.
	 * @param array<string, mixed> $changes   Changed values ('' removes a filter).
	 */
	public static function url( string $path, array $selection, array $changes = array() ): string {
		if ( ! array_key_exists( 'page', $changes ) ) {
			$changes['page'] = 1;
		}
		if ( isset( $changes['sort'] ) && ! isset( $changes['reverse'] ) ) {
			$changes['reverse'] = '';
		}
		$next  = array_merge( $selection, $changes );
		$query = self::query_string( $next );
		return home_url( $path ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Normalize only unambiguous public filters. PHP may collapse repeated keys or rewrite names.
	 *
	 * @param array<string, mixed> $selection Validated list selection.
	 * @param string               $raw       Original query string.
	 */
	public static function normalize_query( array $selection, string $raw ): string {
		if ( strlen( $raw ) > 2048 || preg_match( '/%(?![0-9a-f]{2})|[;#]/i', $raw ) ) {
			return $raw;
		}
		$filters = array_diff_key( $selection, array_flip( array( 'window', 'default_sort' ) ) );
		$pairs   = explode( '&', $raw );
		if ( count( $pairs ) > count( $filters ) ) {
			return $raw;
		}
		foreach ( $pairs as $pair ) {
			$parts = explode( '=', $pair, 2 );
			$key   = $parts[0];
			if ( ! isset( $filters[ $key ], $parts[1] ) || ( 'q' === $key && urldecode( $parts[1] ) !== $filters[ $key ] ) ) {
				return $raw;
			}
			unset( $filters[ $key ] );
		}
		return self::query_string( $selection );
	}

	/**
	 * Use the same filter order for incoming requests and generated links.
	 *
	 * @param array<string, mixed> $selection Validated list selection.
	 */
	private static function query_string( array $selection ): string {
		$args  = self::active( $selection );
		$order = array( 'q', 'class', 'cost', 'rarity', 'type', 'set', 'tier', 'tribe', 'group', 'chronum', 'pool', 'rank', 'period', 'sort', 'reverse', 'view', 'page' );
		$query = array();
		foreach ( $order as $key ) {
			if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
				$query[ $key ] = (string) $args[ $key ];
			}
		}
		return http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Case-insensitive search in Russian and English names, then in the card text.
	 *
	 * @param array<string, mixed> $card  Row.
	 * @param string               $query Search text.
	 */
	private static function found( array $card, string $query ): bool {
		if ( '' === $query ) {
			return true;
		}
		$needle = HS_Card_Library_Data::fold( $query );
		if ( str_contains( HS_Card_Library_Data::fold( $card['name'] . ' ' . ( $card['en'] ?? '' ) . ' ' . ( $card['text'] ?? '' ) ), $needle ) ) {
			return true;
		}
		// Constructed rows keep no text; their texts sit in a separate option read only for searches.
		return ! empty( $card['txt'] ) && str_contains( HS_Card_Library_Snapshot::search_text( (int) $card['dbf'] ), $needle );
	}

	/**
	 * Constructed cards of a format with filters applied and sorted.
	 *
	 * @param array<int, array<string, mixed>>      $cards     Every card.
	 * @param string                                $format    Public format.
	 * @param array<string, mixed>                  $selection Selection.
	 * @param array<int, array<string, mixed>>|null $stats     Statistics rows keyed by dbf.
	 * @return list<array<string, mixed>>
	 */
	public static function constructed( array $cards, string $format, array $selection, ?array $stats ): array {
		$want = array(
			'class'  => '' === $selection['class'] ? '' : HS_Card_Library_Data::CLASSES[ $selection['class'] ][0],
			'rarity' => '' === $selection['rarity'] ? '' : HS_Card_Library_Data::RARITIES[ $selection['rarity'] ][0],
			'type'   => '' === $selection['type'] ? '' : HS_Card_Library_Data::TYPES[ $selection['type'] ][0],
			'set'    => strtoupper( $selection['set'] ),
		);
		$list = array();
		foreach ( $cards as $card ) {
			if ( ( 'standard' === $format && ! $card['std'] ) || ! self::constructed_match( $card, $want, $selection['cost'] ) || ! self::found( $card, $selection['q'] ) ) {
				continue;
			}
			$card['stats'] = $stats[ $card['dbf'] ] ?? null;
			$list[]        = $card;
		}
		return self::ordered( $list, $selection );
	}

	/**
	 * Order the full result set before pagination.
	 *
	 * @param list<array<string, mixed>> $rows      Matching cards.
	 * @param array<string, string>      $selection Selected filters.
	 * @return list<array<string, mixed>>
	 */
	private static function ordered( array $rows, array $selection ): array {
		$flip = '1' === ( $selection['reverse'] ?? '' );
		$sort = $selection['sort'];
		$keys = array(
			'popular' => 'pop',
			'winrate' => 'deck',
			'played'  => 'played',
			'play'    => 'play',
			'copies'  => 'copies',
		);
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $sort, $keys, $flip ): int {
				$by_stat = isset( $keys[ $sort ] ) ? self::compare_stat( $a['stats'][ $keys[ $sort ] ] ?? null, $b['stats'][ $keys[ $sort ] ] ?? null, $flip ) : 0;
				if ( 0 !== $by_stat ) {
					return $by_stat;
				}
				if ( 'name' === $sort ) {
					return $flip ? self::compare_name( $b, $a ) : self::compare_name( $a, $b );
				}
				if ( 'cost' === $sort && $flip ) {
					$by_cost = self::compare_stat( $a['cost'], $b['cost'], false );
					return 0 !== $by_cost ? $by_cost : self::compare_name( $a, $b );
				}
				return array( $a['cost'] ?? 99, mb_strtolower( $a['name'] ), $a['dbf'] ) <=> array( $b['cost'] ?? 99, mb_strtolower( $b['name'] ), $b['dbf'] );
			}
		);
		return $rows;
	}

	/**
	 * Whether a constructed card passes the class, rarity, type, set and mana filters.
	 *
	 * @param array<string, mixed>  $card Card row.
	 * @param array<string, string> $want Provider values to match; '' matches anything.
	 * @param string                $cost Mana filter; '7' means seven and more.
	 */
	private static function constructed_match( array $card, array $want, string $cost ): bool {
		if ( '' !== $want['class'] && $card['class'] !== $want['class'] && ! in_array( $want['class'], $card['classes'], true ) ) {
			return false;
		}
		foreach ( array( 'rarity', 'type', 'set' ) as $key ) {
			if ( '' !== $want[ $key ] && $card[ $key ] !== $want[ $key ] ) {
				return false;
			}
		}
		if ( '' === $cost ) {
			return true;
		}
		return null !== $card['cost'] && ( '7' === $cost ? $card['cost'] >= 7 : (string) $card['cost'] === $cost );
	}

	/**
	 * Order of two statistics; missing values go last, 0 when equal.
	 *
	 * @param mixed $left      Value of the first card.
	 * @param mixed $right     Value of the second card.
	 * @param bool  $ascending Smaller first.
	 */
	private static function compare_stat( $left, $right, bool $ascending ): int {
		if ( $left === $right ) {
			return 0;
		}
		if ( null === $left || null === $right ) {
			return null === $left ? 1 : -1;
		}
		return $ascending ? $left <=> $right : $right <=> $left;
	}

	/**
	 * Order by name, then dbf.
	 *
	 * @param array<string, mixed> $a First card.
	 * @param array<string, mixed> $b Second card.
	 */
	private static function compare_name( array $a, array $b ): int {
		return array( mb_strtolower( $a['name'] ), $a['dbf'] ) <=> array( mb_strtolower( $b['name'] ), $b['dbf'] );
	}

	/**
	 * Battlegrounds cards of a kind with filters applied and sorted.
	 *
	 * @param array<int, array<string, mixed>>      $cards     Cards of the kind.
	 * @param array<string, mixed>                  $selection Selection.
	 * @param array<int, array<string, mixed>>|null $stats     Statistics rows keyed by dbf.
	 * @return list<array<string, mixed>>
	 */
	public static function battlegrounds( array $cards, array $selection, ?array $stats ): array {
		$archive = 'archive' === $selection['pool'];
		$list    = array();
		foreach ( $cards as $card ) {
			if ( $archive === $card['pool'] || ! self::bg_match( $card, $selection ) || ! self::found( $card, $selection['q'] ) ) {
				continue;
			}
			$card['stats'] = $archive ? null : ( $stats[ $card['dbf'] ] ?? null );
			$list[]        = $card;
		}
		$sort = $selection['sort'];
		// A smaller average place is better; impact is the places gained with the minion, so more is better.
		$ascending = array(
			'place'  => true,
			'impact' => false,
			'pop'    => false,
			'pick'   => false,
		);
		usort(
			$list,
			static function ( array $a, array $b ) use ( $sort, $ascending ): int {
				$by_stat = isset( $ascending[ $sort ] ) ? self::compare_stat( $a['stats'][ $sort ] ?? null, $b['stats'][ $sort ] ?? null, $ascending[ $sort ] ) : 0;
				if ( 0 !== $by_stat ) {
					return $by_stat;
				}
				if ( 'tier' === $sort && $a['tier'] !== $b['tier'] ) {
					return ( $a['tier'] ?? 9 ) <=> ( $b['tier'] ?? 9 );
				}
				return self::compare_name( $a, $b );
			}
		);
		return $list;
	}

	/**
	 * Whether a Battlegrounds card passes the tier, tribe and group filters.
	 *
	 * @param array<string, mixed> $card      Card row.
	 * @param array<string, mixed> $selection Selection.
	 */
	private static function bg_match( array $card, array $selection ): bool {
		if ( '' !== ( $selection['chronum'] ?? '' ) && (string) ( $card['chronum_cost'] ?? $card['cost'] ?? '' ) !== $selection['chronum'] ) {
			return false;
		}
		foreach ( array( 'tier', 'tribe', 'group' ) as $key ) {
			if ( '' !== $selection[ $key ] && (string) $card[ $key ] !== $selection[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One page of a list.
	 *
	 * @param list<array<string, mixed>> $cards Cards.
	 * @param int                        $page  Page number.
	 * @return array{items: list<array<string, mixed>>, page: int, pages: int}
	 */
	public static function paginate( array $cards, int $page ): array {
		$pages = max( 1, (int) ceil( count( $cards ) / HS_Card_Library_Page::PER_PAGE ) );
		$page  = min( max( 1, $page ), $pages );
		return array(
			'items' => array_slice( $cards, ( $page - 1 ) * HS_Card_Library_Page::PER_PAGE, HS_Card_Library_Page::PER_PAGE ),
			'page'  => $page,
			'pages' => $pages,
		);
	}
}
