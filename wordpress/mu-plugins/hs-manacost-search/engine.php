<?php
/**
 * Query engine: candidates from the index, layout/typo correction, ranking, cached answers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ranks articles, decks and categories for a free-text query.
 *
 * @phpstan-type Hit array{object_id:int, kind:string, title:string, title_norm:string, title_stems:string, extra_stems:string, label:string, url:string, thumb:string, published:string, views:int, score?:float}
 * @phpstan-type Result array{query:string, used:string, items:list<Hit>, total:int}
 */
final class HS_Search_Engine {

	public const MAX_QUERY       = 80;
	private const VERSION        = '2';
	private const MAX_TOKENS     = 6;
	private const CANDIDATES     = 800;
	private const CACHE_GROUP    = 'hs_search';
	private const CACHE_TTL      = 600;
	private const VOCAB_TTL      = DAY_IN_SECONDS;
	private const RECENCY_POINTS = 70.0;

	/**
	 * Ranked results of one kind.
	 *
	 * @param string $query  Raw query.
	 * @param string $kind   post|deck|term.
	 * @param int    $limit  Page size.
	 * @param int    $offset Offset.
	 * @return array<string, mixed>
	 * @phpstan-return Result
	 */
	public static function search( string $query, string $kind, int $limit, int $offset = 0 ): array {
		$normalized = HS_Search_Text::normalize( mb_substr( $query, 0, self::MAX_QUERY ) );
		$empty      = array(
			'query' => $normalized,
			'used'  => '',
			'items' => array(),
			'total' => 0,
		);
		if ( mb_strlen( $normalized ) < 2 ) {
			return $empty;
		}
		$key    = 'q' . self::VERSION . ':' . HS_Search_Index::generation() . ':' . md5( $kind . '|' . $normalized );
		$ranked = wp_cache_get( $key, self::CACHE_GROUP );
		if ( ! is_array( $ranked ) ) {
			$ranked = self::rank_with_corrections( $normalized, $kind );
			wp_cache_set( $key, $ranked, self::CACHE_GROUP, self::CACHE_TTL );
		}
		/**
		 * Cached or fresh ranking.
		 *
		 * @var array{used:string, items:list<Hit>} $ranked
		 */
		return array(
			'query' => $normalized,
			'used'  => $ranked['used'],
			'items' => array_slice( $ranked['items'], max( 0, $offset ), max( 1, $limit ) ),
			'total' => count( $ranked['items'] ),
		);
	}

	/**
	 * Tries the query as typed, then in the other keyboard layout, then with typo fixes; keeps the best.
	 *
	 * @param string $normalized Normalised query.
	 * @param string $kind       Kind.
	 * @return array{used:string, items:list<Hit>}
	 */
	private static function rank_with_corrections( string $normalized, string $kind ): array {
		$items = self::rank( $normalized, $kind );
		if ( count( $items ) >= 3 ) {
			return array(
				'used'  => '',
				'items' => $items,
			);
		}
		$best = array(
			'used'  => '',
			'items' => $items,
		);
		foreach ( array( HS_Search_Text::swap_layout( $normalized ), self::fix_typos( $normalized ) ) as $variant ) {
			if ( '' === $variant || $variant === $normalized ) {
				continue;
			}
			$found = self::rank( $variant, $kind );
			if ( count( $found ) > count( $best['items'] ) ) {
				$best = array(
					'used'  => $variant,
					'items' => $found,
				);
			}
		}
		if ( count( $best['items'] ) < 3 && count( HS_Search_Text::stems( $normalized ) ) > 1 ) {
			// Several words with no row containing all of them: rows with any of them, best overlap first.
			$any = self::rank( $normalized, $kind, false );
			if ( count( $any ) > count( $best['items'] ) ) {
				$best = array(
					'used'  => '',
					'items' => $any,
				);
			}
		}
		return $best;
	}

	/**
	 * Ranked hits for one query variant.
	 *
	 * @param string $normalized Normalised query.
	 * @param string $kind       Kind.
	 * @param bool   $all        Every word must match (else any word).
	 * @return list<Hit>
	 */
	private static function rank( string $normalized, string $kind, bool $all = true ): array {
		$stems = array_slice( HS_Search_Text::stems( $normalized ), 0, self::MAX_TOKENS );
		if ( array() === $stems ) {
			return array();
		}
		$hits = self::candidates( $stems, $kind, $all );
		$now  = time();
		foreach ( $hits as $i => $hit ) {
			$hits[ $i ]['score'] = self::score( $hit, $stems, $normalized, $now );
		}
		usort(
			$hits,
			static function ( array $a, array $b ): int {
				return $b['score'] <=> $a['score'];
			}
		);
		return $hits;
	}

	/**
	 * Rows where every (or any) stem starts a word of the title or of the extra field.
	 *
	 * @param array<int, string> $stems Query stems.
	 * @phpstan-param list<string> $stems
	 * @param string             $kind  Kind.
	 * @param bool               $all   AND (true) or OR (false) across stems.
	 * @return list<Hit>
	 */
	private static function candidates( array $stems, string $kind, bool $all ): array {
		global $wpdb;
		$words = array();
		foreach ( $stems as $stem ) {
			$like    = '% ' . $wpdb->esc_like( $stem ) . '%';
			$words[] = $wpdb->prepare( '(title_stems LIKE %s OR extra_stems LIKE %s)', $like, $like );
		}
		$where = $wpdb->prepare( 'kind = %s', $kind ) . ' AND (' . implode( $all ? ' AND ' : ' OR ', $words ) . ')';
		$table = HS_Search_Index::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- every condition above is prepared; answers are cached by the caller.
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE {$where} ORDER BY published DESC LIMIT " . self::CANDIDATES, ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['object_id'] = (int) $row['object_id'];
			$row['views']     = (int) $row['views'];
			/**
			 * Typed index row.
			 *
			 * @var Hit $row
			 */
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Relevance: title matches dominate, then freshness and popularity.
	 *
	 * @param array<string, mixed> $hit        Row.
	 * @phpstan-param Hit $hit
	 * @param array<int, string>   $stems      Query stems.
	 * @phpstan-param list<string> $stems
	 * @param string               $normalized Normalised query.
	 * @param int                  $now        Current timestamp.
	 */
	public static function score( array $hit, array $stems, string $normalized, int $now ): float {
		$score    = 0.0;
		$in_title = 0;
		foreach ( $stems as $stem ) {
			if ( false !== strpos( $hit['title_stems'], ' ' . $stem . ' ' ) ) {
				$score += 40;
				++$in_title;
			} elseif ( false !== strpos( $hit['title_stems'], ' ' . $stem ) ) {
				$score += 28;
				++$in_title;
			} else {
				$score += 10;
			}
		}
		if ( count( $stems ) === $in_title ) {
			$score += 35;
		}
		if ( false !== strpos( ' ' . $hit['title_norm'] . ' ', ' ' . $normalized ) ) {
			$score += 15;
		}
		if ( $hit['title_norm'] === $normalized ) {
			$score += 60;
		}
		$published = strtotime( $hit['published'] . ' UTC' );
		if ( false !== $published && $published > 86400 ) {
			$age_years = max( 0, $now - $published ) / YEAR_IN_SECONDS;
			$score    += self::RECENCY_POINTS * exp( -$age_years / 1.2 );
		}
		// Views add little: old articles had years to collect them.
		return $score + 3 * log10( 1 + max( 0, $hit['views'] ) );
	}

	/**
	 * Replaces words the index has never seen by the closest known stem (edit distance 1–2).
	 *
	 * @param string $normalized Normalised query.
	 */
	private static function fix_typos( string $normalized ): string {
		$vocab   = self::vocabulary();
		$changed = false;
		$words   = HS_Search_Text::words( $normalized );
		foreach ( $words as $i => $word ) {
			$stem = HS_Search_Text::stem( $word );
			if ( mb_strlen( $stem ) < 4 || self::known_prefix( $stem, $vocab ) ) {
				continue;
			}
			$fix = self::closest( $stem, $vocab );
			if ( '' !== $fix ) {
				$words[ $i ] = $fix;
				$changed     = true;
			}
		}
		return $changed ? implode( ' ', $words ) : '';
	}

	/**
	 * Whether any vocabulary stem starts with $stem.
	 *
	 * @param string             $stem  Stem.
	 * @param array<string, int> $vocab Stem => document count.
	 */
	private static function known_prefix( string $stem, array $vocab ): bool {
		if ( isset( $vocab[ $stem ] ) ) {
			return true;
		}
		foreach ( $vocab as $known => $count ) {
			if ( str_starts_with( (string) $known, $stem ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Most frequent vocabulary stem with the same first letter within edit distance 1 (short words) or 2.
	 *
	 * @param string             $stem  Unknown stem.
	 * @param array<string, int> $vocab Stem => document count.
	 */
	private static function closest( string $stem, array $vocab ): string {
		$length = mb_strlen( $stem );
		$limit  = $length <= 5 ? 1 : 2;
		$best   = '';
		$rank   = array( PHP_INT_MAX, 0 );
		$first  = mb_substr( $stem, 0, 1 );
		foreach ( $vocab as $known => $count ) {
			$known = (string) $known;
			// Typos rarely hit the first letter; checking only those keeps this loop to a few hundred words.
			if ( abs( mb_strlen( $known ) - $length ) > $limit || ! str_starts_with( $known, $first ) ) {
				continue;
			}
			$distance = self::distance( $stem, $known );
			if ( $distance <= $limit && ( $distance < $rank[0] || ( $distance === $rank[0] && $count > $rank[1] ) ) ) {
				$best = $known;
				$rank = array( $distance, $count );
			}
		}
		return $best;
	}

	/**
	 * Levenshtein distance on characters (levenshtein() itself counts bytes).
	 *
	 * @param string $a First.
	 * @param string $b Second.
	 */
	private static function distance( string $a, string $b ): int {
		$map = array();
		$enc = static function ( string $text ) use ( &$map ): string {
			$out   = '';
			$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
			foreach ( is_array( $chars ) ? $chars : array() as $char ) {
				if ( ! isset( $map[ $char ] ) ) {
					$map[ $char ] = chr( 33 + count( $map ) % 90 );
				}
				$out .= $map[ $char ];
			}
			return $out;
		};
		return levenshtein( $enc( $a ), $enc( $b ) );
	}

	/**
	 * Stem => document count over titles and labels, cached per index generation.
	 *
	 * @return array<string, int>
	 */
	public static function vocabulary(): array {
		$key   = 'vocab:' . HS_Search_Index::generation();
		$vocab = wp_cache_get( $key, self::CACHE_GROUP );
		if ( is_array( $vocab ) ) {
			return $vocab;
		}
		global $wpdb;
		$table = HS_Search_Index::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- cached right below; plugin-owned table.
		$fields = $wpdb->get_col( "SELECT CONCAT(title_stems, extra_stems) FROM {$table}" );
		$vocab  = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			foreach ( array_unique( explode( ' ', trim( (string) $field ) ) ) as $stem ) {
				if ( mb_strlen( $stem ) >= 3 ) {
					$vocab[ $stem ] = ( $vocab[ $stem ] ?? 0 ) + 1;
				}
			}
		}
		wp_cache_set( $key, $vocab, self::CACHE_GROUP, self::VOCAB_TTL );
		return $vocab;
	}
}
