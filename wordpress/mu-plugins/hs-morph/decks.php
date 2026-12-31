<?php
/**
 * Morph: archetype of feed decks (hs_deck).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Stores what Morph said about a deck and offers its term to the detector of the decks plugin. */
final class HS_Morph_Decks {

	public const ARCHETYPE  = '_hs_morph_archetype';
	public const FORMAT     = '_hs_morph_format';
	public const CONFIDENCE = '_hs_morph_confidence';

	/** Format and spelling-independent key: the feed decks of an archetype are found by it. */
	public const KEY = '_hs_morph_key';

	/** Hash of the code the answer belongs to. */
	public const CODE = '_hs_morph_code';

	public const RECHECK       = 'hs_morph_recheck';
	private const MAX_ATTEMPTS = 3;
	private const MAX_CARDS    = 10;

	/**
	 * Attempt number while a postponed deck is asked again.
	 *
	 * @var int
	 */
	private static int $attempt = 0;

	/** Hook registration. */
	public static function register(): void {
		// Terms are read once per request; a term added or removed meanwhile makes that list stale.
		add_action( 'created_' . HS_Morph_Terms::TAXONOMY, array( HS_Morph_Terms::class, 'forget' ), 10, 0 );
		add_action( 'delete_' . HS_Morph_Terms::TAXONOMY, array( HS_Morph_Terms::class, 'forget' ), 10, 0 );
		add_filter( 'unified_hs_archetype_by_code', array( self::class, 'by_code' ), 10, 3 );
		add_filter( 'hs_morph_deck_identity', array( self::class, 'identity' ), 10, 3 );
		add_filter( 'hs_morph_archetype_cards', array( self::class, 'cards' ), 10, 3 );
		add_filter( 'hs_decks_search_ids', array( self::class, 'search' ), 10, 2 );
		add_action( 'updated_post_meta', array( self::class, 'code_changed' ), 10, 3 );
		add_action( 'rest_after_insert_hs_deck', array( self::class, 'rest_saved' ), 20 );
		add_action( self::RECHECK, array( self::class, 'recheck' ), 10, 2 );
	}

	/**
	 * Archetype of a deck being saved, asked before the title is looked at.
	 *
	 * @param mixed $archetype_match Answer of an earlier filter.
	 * @param mixed $post_id         Deck.
	 * @param mixed $replaceable     Whether the present term may be replaced (none, junk or an automatic one).
	 * @return mixed {term_id, score, matched} or the earlier answer.
	 */
	public static function by_code( $archetype_match, $post_id = 0, $replaceable = false ) {
		$post_id = (int) $post_id;
		$code    = HS_Morph_Client::code( get_post_meta( $post_id, '_deck_code', true ) );
		$status  = (string) get_post_status( $post_id );
		if ( '' === $code || in_array( $status, array( '', 'auto-draft', 'trash' ), true ) || ! HS_Morph_Client::allowed() ) {
			return $archetype_match;
		}
		if ( ! $replaceable && self::hash( $code ) === get_post_meta( $post_id, self::CODE, true ) ) {
			return $archetype_match;
		}
		$result = HS_Morph_Client::detect( array( $code ) );
		$answer = $result['answers'][ $code ] ?? null;
		// An answer for a code the deck no longer has says nothing about the deck.
		if ( null === $answer || HS_Morph_Store::code( $post_id ) !== $code ) {
			self::postpone( $post_id );
			return $archetype_match;
		}
		if ( ! HS_Morph_Client::usable( $answer ) ) {
			self::clear( $post_id );
			return $archetype_match;
		}
		self::save( $post_id, $code, $answer );
		if ( ! $replaceable ) {
			return $archetype_match;
		}
		$term = HS_Morph_Terms::resolve( $answer, true );
		return $term['term_id'] > 0 ? array(
			'term_id' => $term['term_id'],
			'score'   => 'high' === $answer['confidence'] ? 1 : 0.8,
			'matched' => 'code',
		) : $archetype_match;
	}

	/**
	 * A deck created through the core REST route gets its code after save_post.
	 *
	 * @param mixed $post Deck.
	 */
	public static function rest_saved( $post ): void {
		$assign = array( 'Unified_HS_Archetype_Detector', 'assign_deck' );
		// The archetype an editor removed here a moment ago does not come back with the same save.
		if ( $post instanceof WP_Post && is_callable( $assign ) && ! self::removed( $post->ID ) ) {
			call_user_func( $assign, $post->ID );
		}
	}

	/**
	 * Ask again about a deck saved while the service was down.
	 *
	 * @param mixed $post_id Deck.
	 * @param mixed $attempt Attempt.
	 */
	public static function recheck( $post_id, $attempt = 1 ): void {
		$assign = array( 'Unified_HS_Archetype_Detector', 'assign_deck' );
		if ( ! is_callable( $assign ) || self::removed( (int) $post_id ) ) {
			return;
		}
		self::$attempt = (int) $attempt;
		try {
			call_user_func( $assign, (int) $post_id );
		} finally {
			self::$attempt = 0;
		}
	}

	/**
	 * Whether a deck had an automatic archetype and has none now.
	 *
	 * @param int $post_id Deck.
	 */
	private static function removed( int $post_id ): bool {
		return empty( get_the_terms( $post_id, HS_Morph_Terms::TAXONOMY ) ) && HS_Morph_Terms::chosen( $post_id );
	}

	/**
	 * Try again later, a few times at most.
	 *
	 * @param int $post_id Deck.
	 */
	private static function postpone( int $post_id ): void {
		if ( self::$attempt < self::MAX_ATTEMPTS ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::RECHECK, array( $post_id, self::$attempt + 1 ) );
		}
	}

	/**
	 * Store a usable answer.
	 *
	 * @param int                   $post_id Deck.
	 * @param string                $code    Clean code.
	 * @param array<string, string> $answer  Usable answer.
	 * @return bool Whether anything was written.
	 */
	public static function save( int $post_id, string $code, array $answer ): bool {
		$changed = false;
		foreach ( self::fields( $code, $answer ) as $key => $value ) {
			if ( get_post_meta( $post_id, $key, true ) !== $value ) {
				update_post_meta( $post_id, $key, wp_slash( $value ) );
				$changed = true;
			}
		}
		return $changed;
	}

	/**
	 * Whether an answer is not stored yet.
	 *
	 * @param int                   $post_id Deck.
	 * @param string                $code    Clean code.
	 * @param array<string, string> $answer  Usable answer.
	 */
	public static function differs( int $post_id, string $code, array $answer ): bool {
		foreach ( self::fields( $code, $answer ) as $key => $value ) {
			if ( get_post_meta( $post_id, $key, true ) !== $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forget what was said about a deck.
	 *
	 * @param int $post_id Deck.
	 * @return bool Whether there was anything.
	 */
	public static function clear( int $post_id ): bool {
		$changed = false;
		foreach ( array( self::ARCHETYPE, self::FORMAT, self::CONFIDENCE, self::KEY, self::CODE ) as $key ) {
			$changed = delete_post_meta( $post_id, $key ) || $changed;
		}
		return $changed;
	}

	/**
	 * An answer belongs to the code it was given for.
	 *
	 * @param mixed $meta_id  Unused.
	 * @param mixed $post_id  Post.
	 * @param mixed $meta_key Meta key.
	 */
	public static function code_changed( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id );
		if ( '_deck_code' !== $meta_key || 'hs_deck' !== get_post_type( (int) $post_id ) ) {
			return;
		}
		$stored = (string) get_post_meta( (int) $post_id, self::CODE, true );
		$code   = HS_Morph_Client::code( get_post_meta( (int) $post_id, '_deck_code', true ) );
		if ( '' !== $stored && self::hash( $code ) !== $stored ) {
			self::clear( (int) $post_id );
		}
	}

	/**
	 * English archetype stored for a deck of the given format, unless an editor decided otherwise. Reads only what
	 * is stored with the deck.
	 *
	 * @param mixed $identity Answer of an earlier filter.
	 * @param mixed $post_id  Deck.
	 * @param mixed $format   Format of the deck on the site.
	 * @return mixed
	 */
	public static function identity( $identity, $post_id = 0, $format = '' ) {
		$post_id = (int) $post_id;
		if ( $post_id < 1 || HS_Morph_Client::disabled() || get_post_meta( $post_id, self::FORMAT, true ) !== $format
			|| HS_Morph_Terms::chosen( $post_id ) ) {
			return $identity;
		}
		$stored = (string) get_post_meta( $post_id, self::ARCHETYPE, true );
		if ( self::hash( HS_Morph_Client::code( get_post_meta( $post_id, '_deck_code', true ) ) ) !== get_post_meta( $post_id, self::CODE, true ) ) {
			return $identity;
		}
		return '' !== $stored ? $stored : $identity;
	}

	/**
	 * Decks whose archetype has the searched text in its Russian name. Reads only the database.
	 *
	 * @param mixed $ids    Decks of an earlier filter.
	 * @param mixed $search Searched text.
	 * @return mixed List of deck ids.
	 */
	public static function search( $ids, $search = '' ) {
		global $wpdb;
		$text = is_string( $search ) ? self::searchable( $search ) : '';
		if ( ! is_array( $ids ) || '' === $text || HS_Morph_Client::disabled() || ! class_exists( 'HS_Archetypes_Labels' ) ) {
			return $ids;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A few hundred names behind the meta_key index, next to the two searches the feed already makes.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::ARCHETYPE ) );
		$names = array_values( array_filter( $names, static fn( string $name ): bool => str_contains( self::searchable( HS_Archetypes_Labels::public_heading( $name ) ), $text ) ) );
		if ( ! $names ) {
			return $ids;
		}
		$marks = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per name, newest first within the budget of the other searches.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN ({$marks}) ORDER BY post_id DESC LIMIT 500", array_merge( array( self::ARCHETYPE ), $names ) ) );
		return array_merge( $ids, array_map( 'intval', $found ) );
	}

	/**
	 * Text for comparison: readers type a plain apostrophe and «е» for «ё».
	 *
	 * @param string $text Name or searched text.
	 */
	private static function searchable( string $text ): string {
		return trim( str_replace( array( '’', '‘', 'ʼ', '`', 'ё' ), array( "'", "'", "'", "'", 'е' ), mb_strtolower( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
	}

	/**
	 * Card lists of public feed decks of an archetype, newest first. Reads only the database.
	 *
	 * @param mixed $decks   Answer of an earlier filter.
	 * @param mixed $format  Format: standard or wild.
	 * @param mixed $english English name of the archetype.
	 * @return mixed List of up to ten decks, each a list of {dbf, count}.
	 */
	public static function cards( $decks, $format = '', $english = '' ) {
		if ( ! empty( $decks ) || ! is_string( $english ) || '' === $english || ! in_array( $format, array( 'standard', 'wild' ), true )
			|| HS_Morph_Client::disabled() || ! class_exists( 'HS_Archetypes_Values' ) ) {
			return $decks;
		}
		$shown = static fn( string $flag ): array => array(
			'relation' => 'OR',
			array(
				'key'     => $flag,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => $flag,
				'value'   => '1',
				'compare' => '!=',
			),
		);
		$ids   = get_posts(
			array(
				'post_type'      => 'hs_deck',
				'post_status'    => 'publish',
				'has_password'   => false,
				'fields'         => 'ids',
				'posts_per_page' => 4 * self::MAX_CARDS,
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one short indexed key narrows it to a few decks, the list is bounded.
					array(
						'key'   => self::KEY,
						'value' => $format . ':' . HS_Morph_Names::key( $english ),
					),
					$shown( '_hide_from_feed' ),
					$shown( '_hs_deck_archived' ),
				),
			)
		);
		$seen  = array();
		$out   = array();
		update_meta_cache( 'post', $ids );
		foreach ( $ids as $id ) {
			$code = HS_Morph_Client::code( get_post_meta( $id, '_deck_code', true ) );
			if ( isset( $seen[ $code ] ) ) {
				continue;
			}
			$seen[ $code ] = true;
			$deck          = HS_Archetypes_Values::decode( $code );
			if ( null !== $deck ) {
				$out[] = $deck['cards'];
			}
			if ( count( $out ) >= self::MAX_CARDS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Meta of an answer.
	 *
	 * @param string                $code   Clean code.
	 * @param array<string, string> $answer Usable answer.
	 * @return array<string, string>
	 */
	private static function fields( string $code, array $answer ): array {
		return array(
			self::ARCHETYPE  => $answer['archetype'],
			self::FORMAT     => $answer['format'],
			self::CONFIDENCE => $answer['confidence'],
			self::KEY        => $answer['format'] . ':' . HS_Morph_Names::key( $answer['archetype'] ),
			self::CODE       => self::hash( $code ),
		);
	}

	/**
	 * Short hash of a code.
	 *
	 * @param string $code Clean code.
	 */
	private static function hash( string $code ): string {
		return substr( hash( 'sha256', $code ), 0, 16 );
	}
}
