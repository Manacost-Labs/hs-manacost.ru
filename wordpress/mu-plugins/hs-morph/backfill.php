<?php
/**
 * Morph: one pass over the published decks, and its undo.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores Morph's answer for every published deck and corrects the term only of decks without one, with the junk
 * term of unsaved posts, with a Latin name, or with a term the automation gave. The choice of an editor stays.
 * Posts, revisions and dates are not touched.
 *
 * @phpstan-type Counts array<string, int>
 */
final class HS_Morph_Backfill {

	public const HOOK  = 'hs_morph_backfill';
	public const STATE = 'hs_morph_backfill_state';

	/** Set by a stop or an undo: no pass goes on, in cron or in an open console, until it is started again. */
	public const STOPPED = 'hs_morph_backfill_stopped';

	/** Term ids a deck had before the pass, the mark of the automation it had ('' for none), and the term the pass gave it. */
	public const PREVIOUS      = '_hs_morph_previous_terms';
	public const PREVIOUS_AUTO = '_hs_morph_previous_auto';
	public const ASSIGNED      = '_hs_morph_assigned_term';

	private const BATCH = 100;

	/** Hook registration. */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'tick' ) );
		add_action( 'unified_hs_archetype_assigned', array( self::class, 'reassigned' ), 10, 2 );
	}

	/**
	 * A saved deck got another automatic archetype: the correction of the pass is history. Kept, it would take
	 * the same archetype picked later by an editor for its own.
	 *
	 * @param mixed $post_id Deck.
	 * @param mixed $term_id Its new term.
	 */
	public static function reassigned( $post_id, $term_id = 0 ): void {
		$post_id = (int) $post_id;
		if ( metadata_exists( 'post', $post_id, self::ASSIGNED ) && (int) get_post_meta( $post_id, self::ASSIGNED, true ) !== (int) $term_id ) {
			self::forget( $post_id );
		}
	}

	/**
	 * Drop what is kept for the undo of one deck.
	 *
	 * @param int $id Deck.
	 */
	private static function forget( int $id ): void {
		foreach ( array( self::PREVIOUS, self::PREVIOUS_AUTO, self::ASSIGNED ) as $key ) {
			delete_post_meta( $id, $key );
		}
	}

	/**
	 * Progress of the pass.
	 *
	 * @return array{cursor: int, done: int, counts: Counts}
	 */
	public static function state(): array {
		$state = HS_Morph_Store::option( self::STATE );
		return array(
			'cursor' => (int) ( $state['cursor'] ?? 0 ),
			'done'   => (int) ( $state['done'] ?? 0 ),
			'counts' => is_array( $state['counts'] ?? null ) ? array_map( 'intval', $state['counts'] ) : array(),
		);
	}

	/**
	 * Allow a pass to go on from its place.
	 *
	 * @param bool $restart Go over all decks again.
	 */
	public static function allow( bool $restart = false ): void {
		if ( $restart ) {
			delete_option( self::STATE );
		}
		delete_option( self::STOPPED );
	}

	/**
	 * Begin or continue the background pass.
	 *
	 * @param bool $restart Go over all decks again.
	 */
	public static function start( bool $restart = false ): void {
		self::allow( $restart );
		if ( 0 === self::state()['done'] && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/** Stop the pass after its present batch, wherever it runs; the next start continues from the same deck. */
	public static function stop(): void {
		update_option( self::STOPPED, time(), false );
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** One batch by cron. The next one is planned first, so a crash does not end the pass. */
	public static function tick(): void {
		if ( self::state()['done'] > 0 || HS_Morph_Store::option( self::STOPPED ) || HS_Morph_Client::disabled() ) {
			return;
		}
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		if ( in_array( self::step( self::BATCH ), array( 'done', 'stopped' ), true ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Process the next batch and save the progress.
	 *
	 * @param int $size Decks in the batch.
	 * @return string "more", "done", "stopped" after a stop or an undo, or "wait" when the service did not answer
	 *                or another pass is running; nothing is skipped then.
	 */
	public static function step( int $size ): string {
		if ( ! HS_Morph_Store::lock( 0 ) ) {
			return 'wait';
		}
		try {
			if ( HS_Morph_Store::option( self::STOPPED ) ) {
				return 'stopped';
			}
			$state  = self::state();
			$ids    = HS_Morph_Store::decks_after( $state['cursor'], $size );
			$result = self::batch( $ids );
			if ( null === $result ) {
				return 'wait';
			}
			$state['counts'] = self::add( $state['counts'], $result['counts'] );
			$state['cursor'] = array() === $ids ? $state['cursor'] : (int) end( $ids );
			$state['done']   = count( $ids ) < $size ? time() : 0;
			update_option( self::STATE, $state, false );
			if ( 0 === $state['done'] ) {
				return 'more';
			}
			HS_Morph_Store::recount();
			return 'done';
		} finally {
			HS_Morph_Store::unlock();
		}
	}

	/**
	 * What the pass would do, without a single write.
	 *
	 * @param int $limit Decks to look at; 0 for all.
	 * @return array{complete: bool, counts: Counts, corrections: Counts, new_terms: Counts, differ: Counts}
	 */
	public static function preview( int $limit = 0 ): array {
		$out    = array(
			'complete'    => true,
			'counts'      => array(),
			'corrections' => array(),
			'new_terms'   => array(),
			'differ'      => array(),
		);
		$cursor = 0;
		$seen   = 0;
		do {
			$size   = $limit > 0 ? min( self::BATCH, $limit - $seen ) : self::BATCH;
			$ids    = $size > 0 ? HS_Morph_Store::decks_after( $cursor, $size ) : array();
			$result = self::batch( $ids, true );
			if ( null === $result ) {
				$out['complete'] = false;
				break;
			}
			foreach ( array( 'counts', 'corrections', 'new_terms', 'differ' ) as $part ) {
				$out[ $part ] = self::add( $out[ $part ], $result[ $part ] );
			}
			$found  = count( $ids );
			$seen  += $found;
			$cursor = $found > 0 ? (int) end( $ids ) : $cursor;
		} while ( $size > 0 && $found === $size );
		return $out;
	}

	/**
	 * Give decks back the terms they had before the pass, and end the pass. A deck whose term was changed since
	 * is left alone, and so is one whose earlier term was deleted or merged into another meanwhile.
	 *
	 * @param bool $dry_run Only count.
	 * @param int  $wait    Seconds to wait for a batch that is running now.
	 * @return array{restored: int, changed_since: int, previous_gone: int}|null Null when that batch did not end.
	 */
	public static function undo( bool $dry_run = false, int $wait = 60 ): ?array {
		if ( $dry_run ) {
			return self::restore_all( true );
		}
		// First the stop, then the lock: a pass that waits for its next batch finds the stop.
		self::stop();
		if ( ! HS_Morph_Store::lock( $wait ) ) {
			return null;
		}
		try {
			$counts = self::restore_all( false );
			// The next pass has every deck before it again.
			delete_option( self::STATE );
			HS_Morph_Store::recount();
			return $counts;
		} finally {
			HS_Morph_Store::unlock();
		}
	}

	/**
	 * Go over the decks the pass corrected.
	 *
	 * @param bool $dry_run Only count.
	 * @return array{restored: int, changed_since: int, previous_gone: int}
	 */
	private static function restore_all( bool $dry_run ): array {
		$counts = array(
			'restored'      => 0,
			'changed_since' => 0,
			'previous_gone' => 0,
		);
		$cursor = 0;
		do {
			$ids = HS_Morph_Store::decks_after( $cursor, self::BATCH, self::PREVIOUS );
			update_meta_cache( 'post', $ids );
			update_object_term_cache( $ids, 'hs_deck' );
			$work = static function () use ( $ids, $dry_run, &$counts ): bool {
				$changed = false;
				foreach ( $ids as $id ) {
					$outcome = self::restore( $id, $dry_run );
					++$counts[ $outcome ];
					$changed = $changed || ( 'restored' === $outcome && ! $dry_run );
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
	 * @param bool $dry_run Only answer what would happen.
	 * @return string restored, changed_since or previous_gone.
	 * @phpstan-return 'restored'|'changed_since'|'previous_gone'
	 */
	private static function restore( int $id, bool $dry_run ): string {
		$previous = array_map( 'intval', (array) get_post_meta( $id, self::PREVIOUS, true ) );
		$outcome  = 'restored';
		if ( HS_Morph_Store::terms( $id ) !== array( (int) get_post_meta( $id, self::ASSIGNED, true ) ) ) {
			$outcome = 'changed_since';
		} elseif ( array_filter( $previous, static fn( int $term ): bool => null === term_exists( $term, HS_Morph_Terms::TAXONOMY ) ) ) {
			$outcome = 'previous_gone';
		}
		if ( $dry_run ) {
			return $outcome;
		}
		if ( 'restored' === $outcome ) {
			if ( is_wp_error( wp_set_object_terms( $id, $previous, HS_Morph_Terms::TAXONOMY ) ) ) {
				return 'changed_since';
			}
			$mark = (string) get_post_meta( $id, self::PREVIOUS_AUTO, true );
			if ( '' === $mark ) {
				delete_post_meta( $id, HS_Morph_Terms::AUTO );
			} else {
				update_post_meta( $id, HS_Morph_Terms::AUTO, $mark );
			}
		}
		self::forget( $id );
		return $outcome;
	}

	/**
	 * Process decks.
	 *
	 * @param int[] $ids     Decks.
	 * @param bool  $dry_run Only count.
	 * @return array{counts: Counts, corrections: Counts, new_terms: Counts, differ: Counts}|null Null when the service did not answer.
	 */
	private static function batch( array $ids, bool $dry_run = false ): ?array {
		// A console pass lives for minutes; archetypes can be added or renamed by others meanwhile.
		HS_Morph_Terms::forget();
		update_meta_cache( 'post', $ids );
		$codes = array();
		foreach ( $ids as $id ) {
			$codes[ $id ] = HS_Morph_Client::code( get_post_meta( $id, '_deck_code', true ) );
		}
		$result = HS_Morph_Client::detect( $codes, 5, 60 );
		if ( ! $result['complete'] ) {
			return null;
		}
		update_object_term_cache( $ids, 'hs_deck' );
		$out  = array(
			'counts'      => array( 'decks' => count( $ids ) ),
			'corrections' => array(),
			'new_terms'   => array(),
			'differ'      => array(),
		);
		$work = static function () use ( $ids, $codes, $result, $dry_run, &$out ): bool {
			$changed = false;
			foreach ( $ids as $id ) {
				$answer = $result['answers'][ $codes[ $id ] ] ?? null;
				if ( ! $dry_run && HS_Morph_Store::code( $id ) !== $codes[ $id ] ) {
					// Saving the new code asks about it; the answer for the old one is of no use.
					wp_cache_delete( $id, 'post_meta' );
					$out['counts'] = self::add( $out['counts'], array( 'skipped' => 1 ) );
					continue;
				}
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
	 * @phpstan-param array{counts: Counts, corrections: Counts, new_terms: Counts, differ: Counts} $out
	 * @return bool Whether the deck changed.
	 */
	private static function deck( int $id, string $code, array $answer, bool $dry_run, array &$out ): bool {
		$changed  = $dry_run ? HS_Morph_Decks::differs( $id, $code, $answer ) : HS_Morph_Decks::save( $id, $code, $answer );
		$present  = self::term_ids( $id );
		$standing = HS_Morph_Terms::standing( $id, $present );
		$stays    = in_array( $standing, array( 'chosen', 'other' ), true );
		$term     = HS_Morph_Terms::resolve( $answer, ! $dry_run && ! $stays );
		$pair     = self::names( $present ) . ' → ' . $term['label'];
		$counts   = array(
			'identified'        => 1,
			'meta_written'      => $changed ? 1 : 0,
			'term_' . $standing => 1,
		);
		if ( array( $term['term_id'] ) === $present ) {
			$counts['agree'] = 1;
			$changed         = ( ! $dry_run && self::mark( $id, $term['term_id'] ) ) || $changed;
		} elseif ( $stays ) {
			$counts['differ'] = 1;
			$out['differ']    = self::add( $out['differ'], array( $pair => 1 ) );
		} elseif ( 0 === $term['term_id'] && 'missing' !== $term['state'] ) {
			$counts['unresolved'] = 1;
		} elseif ( ! $dry_run && ! self::assign( $id, $present, $term['term_id'] ) ) {
			$counts['skipped'] = 1;
		} else {
			$counts['corrected'] = 1;
			$out['corrections']  = self::add( $out['corrections'], array( $pair => 1 ) );
			if ( in_array( $term['state'], array( 'missing', 'created' ), true ) ) {
				$out['new_terms'] = self::add( $out['new_terms'], array( $term['label'] => 1 ) );
			}
			$changed = true;
		}
		$out['counts'] = self::add( $out['counts'], $counts );
		return $changed;
	}

	/**
	 * Give a deck its term, remembering what it had before the first correction.
	 *
	 * @param int   $id      Deck.
	 * @param int[] $present Term ids the decision was made for.
	 * @param int   $term    New term id.
	 * @return bool False when the deck got another term while the service was answering, or the write failed.
	 */
	private static function assign( int $id, array $present, int $term ): bool {
		if ( HS_Morph_Store::terms( $id ) !== $present ) {
			clean_object_term_cache( $id, 'hs_deck' );
			return false;
		}
		if ( ! metadata_exists( 'post', $id, self::PREVIOUS ) ) {
			update_post_meta( $id, self::PREVIOUS, $present );
			update_post_meta( $id, self::PREVIOUS_AUTO, (string) get_post_meta( $id, HS_Morph_Terms::AUTO, true ) );
		}
		update_post_meta( $id, self::ASSIGNED, (string) $term );
		if ( is_wp_error( wp_set_object_terms( $id, array( $term ), HS_Morph_Terms::TAXONOMY ) ) ) {
			return false;
		}
		// Last: with the mark written first, a pass killed here would leave a deck that looks chosen by an editor.
		self::mark( $id, $term );
		return true;
	}

	/**
	 * Mark the term the pass gave a deck as an automatic one. Also finishes the work of a killed pass.
	 *
	 * @param int $id   Deck.
	 * @param int $term Its present term.
	 * @return bool Whether the mark was written.
	 */
	private static function mark( int $id, int $term ): bool {
		if ( get_post_meta( $id, self::ASSIGNED, true ) !== (string) $term || (string) get_post_meta( $id, HS_Morph_Terms::AUTO, true ) === (string) $term ) {
			return false;
		}
		update_post_meta( $id, HS_Morph_Terms::AUTO, (string) $term );
		return true;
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
	 * Archetype term ids of a deck, as cached for the batch.
	 *
	 * @param int $id Deck.
	 * @return int[]
	 */
	private static function term_ids( int $id ): array {
		$terms = get_the_terms( $id, HS_Morph_Terms::TAXONOMY );
		$ids   = is_array( $terms ) ? array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) : array();
		sort( $ids );
		return $ids;
	}

	/**
	 * Names of the present terms for a report.
	 *
	 * @param int[] $ids Term ids.
	 */
	private static function names( array $ids ): string {
		return $ids ? implode( ', ', array_map( array( HS_Morph_Terms::class, 'name' ), $ids ) ) : 'без архетипа';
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
