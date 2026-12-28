<?php
/**
 * Morph: one pass over the published decks, and its undo.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores Morph's answer for every published deck and corrects the term only of decks without one, with the junk
 * term of unsaved posts, or with a Latin name. Posts, revisions and dates are not touched.
 *
 * @phpstan-type Counts array<string, int>
 */
final class HS_Morph_Backfill {

	public const HOOK  = 'hs_morph_backfill';
	public const STATE = 'hs_morph_backfill_state';

	/** Term ids a deck had before the pass, and the term the pass gave it. */
	public const PREVIOUS = '_hs_morph_previous_terms';
	public const ASSIGNED = '_hs_morph_assigned_term';

	private const LOCK  = 'hs_morph_backfill_lock';
	private const BATCH = 100;

	/** Hook registration. */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'tick' ) );
	}

	/**
	 * Progress of the pass.
	 *
	 * @return array{cursor: int, done: int, counts: Counts}
	 */
	public static function state(): array {
		$state = get_option( self::STATE );
		return array(
			'cursor' => (int) ( $state['cursor'] ?? 0 ),
			'done'   => (int) ( $state['done'] ?? 0 ),
			'counts' => is_array( $state['counts'] ?? null ) ? array_map( 'intval', $state['counts'] ) : array(),
		);
	}

	/**
	 * Begin or continue the background pass.
	 *
	 * @param bool $restart Go over all decks again.
	 */
	public static function start( bool $restart = false ): void {
		if ( $restart ) {
			delete_option( self::STATE );
		}
		if ( 0 === self::state()['done'] && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/** Stop the background pass; the next start continues from the same deck. */
	public static function stop(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** One batch by cron. The next one is planned first, so a crash does not end the pass. */
	public static function tick(): void {
		if ( self::state()['done'] > 0 || HS_Morph_Client::disabled() ) {
			return;
		}
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		if ( 'done' === self::step( self::BATCH ) ) {
			self::stop();
		}
	}

	/**
	 * Process the next batch and save the progress.
	 *
	 * @param int $size Decks in the batch.
	 * @return string "more", "done", or "wait" when the service did not answer or another pass is running;
	 *                nothing is skipped then.
	 */
	public static function step( int $size ): string {
		if ( false !== get_transient( self::LOCK ) ) {
			return 'wait';
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );
		try {
			$state  = self::state();
			$ids    = self::next( $state['cursor'], $size );
			$result = self::batch( $ids );
			if ( null === $result ) {
				return 'wait';
			}
			$state['counts'] = self::add( $state['counts'], $result['counts'] );
			$state['cursor'] = array() === $ids ? $state['cursor'] : (int) end( $ids );
			$state['done']   = count( $ids ) < $size ? time() : 0;
			update_option( self::STATE, $state, false );
			return $state['done'] > 0 ? 'done' : 'more';
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * What the pass would do, without a single write.
	 *
	 * @param int $limit Decks to look at; 0 for all.
	 * @return array{complete: bool, counts: Counts, new_terms: array<string, int>, differ: array<string, int>}
	 */
	public static function preview( int $limit = 0 ): array {
		$out    = array(
			'complete'  => true,
			'counts'    => array(),
			'new_terms' => array(),
			'differ'    => array(),
		);
		$cursor = 0;
		$seen   = 0;
		do {
			$size   = $limit > 0 ? min( self::BATCH, $limit - $seen ) : self::BATCH;
			$ids    = $size > 0 ? self::next( $cursor, $size ) : array();
			$result = self::batch( $ids, true );
			if ( null === $result ) {
				$out['complete'] = false;
				break;
			}
			foreach ( array( 'counts', 'new_terms', 'differ' ) as $part ) {
				$out[ $part ] = self::add( $out[ $part ], $result[ $part ] );
			}
			$found  = count( $ids );
			$seen  += $found;
			$cursor = $found > 0 ? (int) end( $ids ) : $cursor;
		} while ( $size > 0 && $found === $size );
		return $out;
	}

	/**
	 * Give decks back the terms they had before the pass. A deck whose term was changed since is left alone.
	 *
	 * @param bool $dry_run Only count.
	 * @return array{restored: int, changed_since: int}
	 */
	public static function undo( bool $dry_run = false ): array {
		$counts = array(
			'restored'      => 0,
			'changed_since' => 0,
		);
		$cursor = 0;
		do {
			$ids = self::next( $cursor, self::BATCH, self::PREVIOUS );
			update_meta_cache( 'post', $ids );
			update_object_term_cache( $ids, 'hs_deck' );
			$work = static function () use ( $ids, $dry_run, &$counts ): bool {
				$changed = false;
				foreach ( $ids as $id ) {
					$restored = self::restore( $id, $dry_run );
					++$counts[ $restored ? 'restored' : 'changed_since' ];
					$changed = $changed || ( $restored && ! $dry_run );
				}
				return $changed;
			};
			self::quietly( $work );
			$found  = count( $ids );
			$cursor = $found > 0 ? (int) end( $ids ) : $cursor;
		} while ( self::BATCH === $found );
		return $counts;
	}

	/**
	 * Restore one deck.
	 *
	 * @param int  $id      Deck.
	 * @param bool $dry_run Only answer whether it can be restored.
	 */
	private static function restore( int $id, bool $dry_run ): bool {
		$previous = array_map( 'intval', (array) get_post_meta( $id, self::PREVIOUS, true ) );
		$possible = self::term_ids( $id ) === array( (int) get_post_meta( $id, self::ASSIGNED, true ) );
		if ( $dry_run ) {
			return $possible;
		}
		if ( $possible ) {
			$previous = array_values( array_filter( $previous, static fn( int $term ): bool => null !== term_exists( $term, HS_Morph_Terms::TAXONOMY ) ) );
			if ( is_wp_error( wp_set_object_terms( $id, $previous, HS_Morph_Terms::TAXONOMY ) ) ) {
				return false;
			}
		}
		delete_post_meta( $id, self::PREVIOUS );
		delete_post_meta( $id, self::ASSIGNED );
		return $possible;
	}

	/**
	 * Process decks.
	 *
	 * @param int[] $ids     Decks.
	 * @param bool  $dry_run Only count.
	 * @return array{counts: Counts, new_terms: array<string, int>, differ: array<string, int>}|null Null when the service did not answer.
	 */
	private static function batch( array $ids, bool $dry_run = false ): ?array {
		update_meta_cache( 'post', $ids );
		update_object_term_cache( $ids, 'hs_deck' );
		$codes = array();
		foreach ( $ids as $id ) {
			$codes[ $id ] = HS_Morph_Client::code( get_post_meta( $id, '_deck_code', true ) );
		}
		$result = HS_Morph_Client::detect( $codes, 5, 60 );
		if ( ! $result['complete'] ) {
			return null;
		}
		$out  = array(
			'counts'    => array( 'decks' => count( $ids ) ),
			'new_terms' => array(),
			'differ'    => array(),
		);
		$work = static function () use ( $ids, $codes, $result, $dry_run, &$out ): bool {
			$changed = false;
			foreach ( $ids as $id ) {
				$answer = $result['answers'][ $codes[ $id ] ] ?? null;
				if ( null === $answer || ! HS_Morph_Client::usable( $answer ) ) {
					$reason        = null === $answer ? 'no_code' : ( in_array( $answer['source'], array( 'rule', 'similar' ), true ) ? 'low' : $answer['source'] );
					$out['counts'] = self::add( $out['counts'], array( $reason => 1 ) );
					$changed       = ( ! $dry_run && HS_Morph_Decks::clear( $id ) ) || $changed;
					continue;
				}
				$changed = self::deck( $id, $codes[ $id ], $answer, $dry_run, $out ) || $changed;
			}
			return $changed;
		};
		if ( $dry_run ) {
			$work();
		} else {
			self::quietly( $work );
		}
		return $out;
	}

	/**
	 * Store the answer for one deck and correct its term when that is allowed.
	 *
	 * @param int                   $id      Deck.
	 * @param string                $code    Clean code.
	 * @param array<string, string> $answer  Usable answer.
	 * @param bool                  $dry_run Only count.
	 * @param array<string, Counts> $out     Counters, updated in place.
	 * @phpstan-param array{counts: Counts, new_terms: array<string, int>, differ: array<string, int>} $out
	 * @return bool Whether the deck changed.
	 */
	private static function deck( int $id, string $code, array $answer, bool $dry_run, array &$out ): bool {
		$changed = $dry_run ? HS_Morph_Decks::differs( $id, $code, $answer ) : HS_Morph_Decks::save( $id, $code, $answer );
		$present = self::term_ids( $id );
		$kind    = HS_Morph_Terms::kind( $present );
		$term    = HS_Morph_Terms::resolve( $answer, ! $dry_run && 'other' !== $kind );
		$counts  = array(
			'identified'    => 1,
			'meta_written'  => $changed ? 1 : 0,
			'term_' . $kind => 1,
		);
		if ( array( $term['term_id'] ) === $present ) {
			$counts['agree'] = 1;
		} elseif ( 'other' === $kind ) {
			$counts['differ'] = 1;
			$names            = array_map( array( HS_Morph_Terms::class, 'name' ), $present );
			$out['differ']    = self::add( $out['differ'], array( implode( ', ', $names ) . ' → ' . $term['label'] => 1 ) );
		} elseif ( 0 === $term['term_id'] && 'missing' !== $term['state'] ) {
			$counts['unresolved'] = 1;
		} else {
			$counts['corrected'] = 1;
			if ( in_array( $term['state'], array( 'missing', 'created' ), true ) ) {
				$out['new_terms'] = self::add( $out['new_terms'], array( $term['label'] => 1 ) );
			}
			$changed = ( ! $dry_run && self::assign( $id, $present, $term['term_id'] ) ) || $changed;
		}
		$out['counts'] = self::add( $out['counts'], $counts );
		return $changed;
	}

	/**
	 * Give a deck its term, remembering the ones it had before the first correction.
	 *
	 * @param int   $id      Deck.
	 * @param int[] $present Present term ids.
	 * @param int   $term    New term id.
	 */
	private static function assign( int $id, array $present, int $term ): bool {
		if ( ! metadata_exists( 'post', $id, self::PREVIOUS ) ) {
			update_post_meta( $id, self::PREVIOUS, $present );
		}
		update_post_meta( $id, self::ASSIGNED, (string) $term );
		return ! is_wp_error( wp_set_object_terms( $id, array( $term ), HS_Morph_Terms::TAXONOMY ) );
	}

	/**
	 * Run a batch with one reset of the feed cache instead of one per deck, and count the terms once.
	 *
	 * @param callable(): bool $work Returns whether anything changed.
	 */
	private static function quietly( callable $work ): void {
		$manager = $GLOBALS['hs_decks_manager'] ?? null;
		$hooks   = array();
		foreach ( array(
			array( 'set_object_terms', 'bump_decks_cache_version_on_term_change', 6 ),
			array( 'added_post_meta', 'bump_decks_cache_version_on_meta_change', 4 ),
			array( 'updated_post_meta', 'bump_decks_cache_version_on_meta_change', 4 ),
			array( 'deleted_post_meta', 'bump_decks_cache_version_on_meta_change', 4 ),
		) as list( $hook, $method, $arguments ) ) {
			$callback = array( $manager, $method );
			if ( is_callable( $callback ) && 10 === has_action( $hook, $callback ) ) {
				remove_action( $hook, $callback, 10 );
				$hooks[] = array( $hook, $callback, $arguments );
			}
		}
		$changed = false;
		wp_defer_term_counting( true );
		try {
			$changed = $work();
		} finally {
			wp_defer_term_counting( false );
			foreach ( $hooks as list( $hook, $callback, $arguments ) ) {
				if ( is_callable( $callback ) ) {
					add_action( $hook, $callback, 10, $arguments );
				}
			}
		}
		$reset = array( $manager, 'bump_decks_cache_version' );
		if ( $changed && is_callable( $reset ) ) {
			call_user_func( $reset );
		}
	}

	/**
	 * Archetype term ids of a deck.
	 *
	 * @param int $id Deck.
	 * @return int[]
	 */
	private static function term_ids( int $id ): array {
		$terms = get_the_terms( $id, HS_Morph_Terms::TAXONOMY );
		return is_array( $terms ) ? array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) : array();
	}

	/**
	 * Published decks after an id.
	 *
	 * @param int    $cursor   Last processed deck.
	 * @param int    $size     Batch size.
	 * @param string $meta_key Only decks with this meta, in any status.
	 * @return list<int>
	 */
	private static function next( int $cursor, int $size, string $meta_key = '' ): array {
		global $wpdb;
		if ( '' !== $meta_key ) {
			$sql = $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d", $meta_key, $cursor, $size );
		} else {
			$sql = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'hs_deck' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", $cursor, $size );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- both queries are prepared above; WP_Query has no "after this id".
		return array_values( array_map( 'intval', $wpdb->get_col( $sql ) ) );
	}

	/**
	 * Sum counters.
	 *
	 * @param array<string, int> $counts Counters.
	 * @param array<string, int> $more   Counters to add.
	 * @return array<string, int>
	 */
	private static function add( array $counts, array $more ): array {
		foreach ( $more as $name => $count ) {
			$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + $count;
		}
		return $counts;
	}
}
