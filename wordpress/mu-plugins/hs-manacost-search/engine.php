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
	private const VERSION        = '3';
	private const MAX_TOKENS     = 6;
	private const CANDIDATES     = 800;
	private const KEEP           = 300;
	private const CACHE_GROUP    = 'hs_search';
	private const CACHE_TTL      = 600;
	public const REFRESH_VOCAB   = 'hs_search_refresh_vocabulary';
	private const VOCAB_KEY      = 'vocab' . self::VERSION;
	private const VOCAB_TTL      = HOUR_IN_SECONDS;
	private const RECENCY_POINTS = 70.0;

	/**
	 * Typo corrections already computed in this request.
	 *
	 * @var array<string, string>
	 */
	private static array $typo_memo = array();

	/**
	 * Vocabulary loaded in this request.
	 *
	 * @var array<string, int>|null
	 */
	private static ?array $vocab = null;

	/**
	 * Ranked results of one kind: rows for the requested slice only.
	 *
	 * @param string $query       Raw query.
	 * @param string $kind        post|deck|term.
	 * @param int    $limit       Page size.
	 * @param int    $offset      Offset.
	 * @param bool   $corrections Try layout swap, typo fixes and any-word fallback when few rows match.
	 * @return array<string, mixed>
	 * @phpstan-return Result
	 */
	public static function search( string $query, string $kind, int $limit, int $offset = 0, bool $corrections = true ): array {
		$ranked = self::ranked( $query, $kind, $corrections );
		$slice  = array_slice( $ranked['ids'], max( 0, $offset ), max( 1, $limit ) );
		return array(
			'query' => $ranked['query'],
			'used'  => $ranked['used'],
			'items' => self::rows( $kind, $slice ),
			'total' => count( $ranked['ids'] ),
		);
	}

	/**
	 * Ranked IDs only (results page).
	 *
	 * @param string $query Raw query.
	 * @param string $kind  Kind.
	 * @param int    $limit Maximum.
	 * @return list<int>
	 */
	public static function ids( string $query, string $kind, int $limit ): array {
		return array_slice( self::ranked( $query, $kind, true )['ids'], 0, max( 1, $limit ) );
	}

	/**
	 * Cached ranking: only IDs are kept, so a cache entry stays a few kilobytes.
	 *
	 * @param string $query       Raw query.
	 * @param string $kind        Kind.
	 * @param bool   $corrections Corrections allowed.
	 * @return array{query:string, used:string, ids:list<int>}
	 */
	private static function ranked( string $query, string $kind, bool $corrections ): array {
		$raw        = trim( mb_strtolower( mb_substr( $query, 0, self::MAX_QUERY ), 'UTF-8' ) );
		$normalized = HS_Search_Text::normalize( $raw );
		if ( mb_strlen( $normalized ) < 2 ) {
			return array(
				'query' => $normalized,
				'used'  => '',
				'ids'   => array(),
			);
		}
		$key    = 'q' . self::VERSION . ':' . HS_Search_Index::generation() . ':' . md5( $kind . '|' . ( $corrections ? 1 : 0 ) . '|' . $raw );
		$cached = wp_cache_get( $key, self::CACHE_GROUP );
		if ( is_array( $cached ) && isset( $cached['used'], $cached['ids'] ) ) {
			/**
			 * Cached ranking.
			 *
			 * @var array{used:string, ids:list<int>} $cached
			 */
			return array( 'query' => $normalized ) + $cached;
		}
		$best = self::rank_with_corrections( $raw, $normalized, $kind, $corrections );
		$slim = array(
			'used' => $best['used'],
			'ids'  => array_slice( array_map( static fn( array $hit ): int => $hit['object_id'], $best['items'] ), 0, self::KEEP ),
		);
		// A cold cache temporarily skips typo correction. Let the next request use the warmed vocabulary.
		if ( array() !== self::$vocab ) {
			wp_cache_set( $key, $slim, self::CACHE_GROUP, self::CACHE_TTL );
		}
		return array( 'query' => $normalized ) + $slim;
	}

	/**
	 * Index rows for IDs, in the given order.
	 *
	 * @param string          $kind Kind.
	 * @param array<int, int> $ids  Object IDs.
	 * @phpstan-param list<int> $ids
	 * @return list<Hit>
	 */
	private static function rows( string $kind, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$table = HS_Search_Index::table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above; at most one page of rows from the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE kind = %s AND object_id IN ({$in})", array_merge( array( $kind ), $ids ) ), ARRAY_A );
		$by   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['object_id']        = (int) $row['object_id'];
			$row['views']            = (int) $row['views'];
			$by[ $row['object_id'] ] = $row;
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $by[ $id ] ) ) {
				/**
				 * Typed index row.
				 *
				 * @var Hit $hit
				 */
				$hit   = $by[ $id ];
				$out[] = $hit;
			}
		}
		return $out;
	}

	/**
	 * Tries the query as typed, then in the other keyboard layout, then with typo fixes; keeps the best.
	 *
	 * @param string $raw         Lowercased query with punctuation (needed for the layout swap: ,.;'[] are letters there).
	 * @param string $normalized  Normalised query.
	 * @param string $kind        Kind.
	 * @param bool   $corrections Corrections allowed.
	 * @return array{used:string, items:list<Hit>}
	 */
	private static function rank_with_corrections( string $raw, string $normalized, string $kind, bool $corrections ): array {
		$best = array(
			'used'  => '',
			'items' => self::rank( $normalized, $kind ),
		);
		if ( ! $corrections || count( $best['items'] ) >= 3 ) {
			return $best;
		}
		foreach ( array( HS_Search_Text::normalize( HS_Search_Text::swap_layout( $raw ) ), self::fix_typos( $normalized ) ) as $variant ) {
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
		// Without a persistent object cache the vocabulary scan would run on every keystroke: no typo fixes then.
		if ( ! wp_using_ext_object_cache() ) {
			return '';
		}
		if ( isset( self::$typo_memo[ $normalized ] ) ) {
			return self::$typo_memo[ $normalized ];
		}
		self::$typo_memo[ $normalized ] = self::compute_typos( $normalized );
		return self::$typo_memo[ $normalized ];
	}

	/**
	 * Typo fix without memoization.
	 *
	 * @param string $normalized Normalised query.
	 */
	private static function compute_typos( string $normalized ): string {
		$vocab = self::vocabulary();
		if ( array() === $vocab ) {
			return '';
		}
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
	 * Use the last good dictionary while cron refreshes it. Never scan titles on a public request.
	 *
	 * @return array<string, int>
	 */
	public static function vocabulary(): array {
		if ( null === self::$vocab ) {
			$words       = wp_cache_get( self::VOCAB_KEY, self::CACHE_GROUP );
			self::$vocab = is_array( $words ) ? $words : array();
			if ( ( ! self::$vocab || ! wp_cache_get( self::VOCAB_KEY . ':fresh', self::CACHE_GROUP ) )
				&& wp_cache_add( self::VOCAB_KEY . ':queued', 1, self::CACHE_GROUP, MINUTE_IN_SECONDS )
				&& false === wp_next_scheduled( self::REFRESH_VOCAB ) ) {
				wp_schedule_single_event( time(), self::REFRESH_VOCAB );
			}
		}
		return self::$vocab;
	}

	/** One builder per refresh, with a bounded lease even if the worker crashes. */
	public static function refresh_vocabulary(): void {
		if ( ! wp_using_ext_object_cache() || ! HS_Search_Index::ready()
			|| ! wp_cache_add( self::VOCAB_KEY . ':building', 1, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		global $wpdb;
		$table = HS_Search_Index::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- cached right below; plugin-owned table.
		$fields = $wpdb->get_col( "SELECT CONCAT(title_stems, extra_stems) FROM {$table}" );
		if ( '' !== $wpdb->last_error || ! is_array( $fields ) ) {
			return;
		}
		$vocab = array();
		foreach ( $fields as $field ) {
			foreach ( array_unique( explode( ' ', trim( (string) $field ) ) ) as $stem ) {
				if ( mb_strlen( $stem ) >= 3 ) {
					$vocab[ $stem ] = ( $vocab[ $stem ] ?? 0 ) + 1;
				}
			}
		}
		if ( $vocab && wp_cache_set( self::VOCAB_KEY, $vocab, self::CACHE_GROUP, DAY_IN_SECONDS ) ) {
			wp_cache_set( self::VOCAB_KEY . ':fresh', 1, self::CACHE_GROUP, self::VOCAB_TTL );
			self::$vocab     = $vocab;
			self::$typo_memo = array();
		}
	}
}
