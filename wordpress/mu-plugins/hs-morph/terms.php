<?php
/**
 * Morph: the deck_archetype term of an answer.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds the existing term before creating one. Never merges, renames or deletes terms, and never adds a second
 * term with the Russian name of an existing one.
 */
final class HS_Morph_Terms {

	public const TAXONOMY = 'deck_archetype';

	/** Title of an unsaved post. Decks opened in wp-admin got a term with this name. */
	public const DRAFT = 'черновик';

	/** Post meta of the decks plugin: the term the automation gave a deck. Another present term was picked by an editor. */
	public const AUTO = '_hs_archetype_auto';

	private const KEY_META  = '_hs_archetype_key';
	private const NAME_META = '_hs_archetype_name_en';

	/**
	 * Terms read once per request: name, decks, whether Russian, and keys of its English names.
	 *
	 * @var array<int, array{name: string, count: int, russian: bool, keys: array<string, true>}>|null
	 */
	private static ?array $terms = null;

	/** Drop the list read earlier. */
	public static function forget(): void {
		self::$terms = null;
	}

	/**
	 * Term of an answer.
	 *
	 * @param array<string, string> $answer Usable answer of Morph.
	 * @param bool                  $create Create the term when the site has none.
	 * @return array{term_id: int, state: string, label: string} State: matched, created, missing (would be created),
	 *                                      taken (the Russian name belongs to another archetype) or unnamed.
	 */
	public static function resolve( array $answer, bool $create = false ): array {
		$english = HS_Morph_Names::base( $answer['archetype'] );
		$format  = $answer['format'];
		$label   = HS_Morph_Names::label( $format, $english, $answer['label'] );
		$key     = HS_Morph_Names::key( $english );
		$found   = self::by_key( $key );
		$state   = 'matched';
		if ( 0 === $found || ! self::terms()[ $found ]['russian'] ) {
			list( $named, $taken ) = self::by_label( $label, $key );
			if ( $named > 0 ) {
				$found = $named;
			} elseif ( 0 === $found ) {
				$state = $taken ? 'taken' : ( '' === $label ? 'unnamed' : 'missing' );
			}
		}
		if ( 'missing' === $state && $create ) {
			$found = self::create( $label, $english, $key );
			$state = $found > 0 ? 'created' : 'taken';
		}
		return array(
			'term_id' => $found,
			'state'   => $state,
			'label'   => $found > 0 ? self::terms()[ $found ]['name'] : $label,
		);
	}

	/**
	 * Whether an editor picked the archetype of a deck, or removed the one the automation gave it. Decks saved
	 * before the mark existed have none and say nothing. Reads caches only, so a page may ask.
	 *
	 * @param int $post_id Deck.
	 */
	public static function chosen( int $post_id ): bool {
		if ( ! metadata_exists( 'post', $post_id, self::AUTO ) ) {
			return false;
		}
		$terms = get_the_terms( $post_id, self::TAXONOMY );
		$terms = is_array( $terms ) ? array_values( $terms ) : array();
		if ( 1 !== count( $terms ) ) {
			return true;
		}
		return (int) get_post_meta( $post_id, self::AUTO, true ) !== $terms[0]->term_id && ! self::draft( $terms[0]->name );
	}

	/**
	 * What the archetype of a deck is worth: the choice of an editor and an unmarked Russian name stay, the rest
	 * may be replaced.
	 *
	 * @param int   $post_id Deck.
	 * @param int[] $ids     Its term ids.
	 * @return string none, draft, latin, automatic, chosen or other.
	 */
	public static function standing( int $post_id, array $ids ): string {
		if ( self::chosen( $post_id ) ) {
			return 'chosen';
		}
		$kind = self::kind( $ids );
		return 'other' === $kind && metadata_exists( 'post', $post_id, self::AUTO ) ? 'automatic' : $kind;
	}

	/**
	 * What kind of archetype term a deck has now.
	 *
	 * @param int[] $ids Term ids of the deck.
	 * @return string none, draft, latin or other.
	 */
	private static function kind( array $ids ): string {
		if ( array() === $ids ) {
			return 'none';
		}
		if ( count( $ids ) > 1 ) {
			return 'other';
		}
		$term = self::terms()[ (int) reset( $ids ) ] ?? null;
		if ( null === $term ) {
			return 'other';
		}
		if ( self::draft( $term['name'] ) ) {
			return 'draft';
		}
		return ! $term['russian'] && 1 === preg_match( '/[A-Za-z]/', $term['name'] ) ? 'latin' : 'other';
	}

	/**
	 * Name of a term.
	 *
	 * @param int $id Term id.
	 */
	public static function name( int $id ): string {
		return self::terms()[ $id ]['name'] ?? '';
	}

	/**
	 * Whether a term is the junk one of unsaved posts.
	 *
	 * @param string $name Term name.
	 */
	private static function draft( string $name ): bool {
		return self::DRAFT === mb_strtolower( trim( $name ) );
	}

	/**
	 * Term one of whose English names is the archetype: a Russian one first, then the one with more decks.
	 *
	 * @param string $key Archetype key.
	 */
	private static function by_key( string $key ): int {
		$best = 0;
		foreach ( self::terms() as $id => $term ) {
			if ( ! isset( $term['keys'][ $key ] ) || self::draft( $term['name'] ) ) {
				continue;
			}
			if ( 0 === $best || array( $term['russian'], $term['count'] ) > array( self::terms()[ $best ]['russian'], self::terms()[ $best ]['count'] ) ) {
				$best = $id;
			}
		}
		return $best;
	}

	/**
	 * Term with the same Russian name. One that stands for other English archetypes only is not a match.
	 *
	 * @param string $label Russian name.
	 * @param string $key   Archetype key.
	 * @return array{0: int, 1: bool} Term id, and whether the name is taken by another archetype.
	 */
	private static function by_label( string $label, string $key ): array {
		$wanted = self::label_key( $label );
		$taken  = false;
		foreach ( '' !== $wanted ? self::terms() : array() as $id => $term ) {
			if ( self::label_key( $term['name'] ) !== $wanted ) {
				continue;
			}
			if ( array() === $term['keys'] || isset( $term['keys'][ $key ] ) ) {
				return array( $id, false );
			}
			$taken = true;
		}
		return array( 0, $taken );
	}

	/**
	 * Create a term with its English name, as the dictionary of the decks plugin expects it.
	 *
	 * @param string $label   Russian name.
	 * @param string $english English name.
	 * @param string $key     Archetype key.
	 * @return int Term id or 0.
	 */
	private static function create( string $label, string $english, string $key ): int {
		$result = wp_insert_term( $label, self::TAXONOMY, array( 'slug' => sanitize_title( $english ) ) );
		if ( is_wp_error( $result ) ) {
			// Another request can have created the same term a moment ago: read the terms again.
			self::forget();
			return self::by_key( $key );
		}
		$id = (int) $result['term_id'];
		add_term_meta( $id, self::NAME_META, $english );
		$own = trim( (string) apply_filters( 'hs_archetypes_term_key', '', $english ) );
		if ( '' !== $own ) {
			add_term_meta( $id, self::KEY_META, $own );
		}
		$terms        = self::terms();
		$terms[ $id ] = array(
			'name'    => $label,
			'count'   => 0,
			'russian' => true,
			'keys'    => array( $key => true ),
		);
		self::$terms  = $terms;
		return $id;
	}

	/**
	 * Archetype terms with the keys of their English names.
	 *
	 * @return array<int, array{name: string, count: int, russian: bool, keys: array<string, true>}>
	 */
	private static function terms(): array {
		if ( null !== self::$terms ) {
			return self::$terms;
		}
		$terms = array();
		$found = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $found ) ? $found : array() as $term ) {
			$name  = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
			$names = array_merge(
				array( $name ),
				(array) get_term_meta( $term->term_id, self::NAME_META, false ),
				(array) get_term_meta( $term->term_id, self::KEY_META, false )
			);
			$keys  = array();
			foreach ( $names as $english ) {
				$english = (string) $english;
				if ( 1 === preg_match( '/[A-Za-z]/', $english ) && ! HS_Morph_Names::russian( $english ) ) {
					$keys[ HS_Morph_Names::key( $english ) ] = true;
				}
			}
			$terms[ $term->term_id ] = array(
				'name'    => $name,
				'count'   => $term->count,
				'russian' => HS_Morph_Names::russian( $name ),
				'keys'    => $keys,
			);
		}
		self::$terms = $terms;
		return $terms;
	}

	/**
	 * Russian name for comparison: case, ё and spaces ignored.
	 *
	 * @param string $name Name.
	 */
	private static function label_key( string $name ): string {
		return str_replace( 'ё', 'е', trim( (string) preg_replace( '/\s+/u', ' ', mb_strtolower( $name ) ) ) );
	}
}
