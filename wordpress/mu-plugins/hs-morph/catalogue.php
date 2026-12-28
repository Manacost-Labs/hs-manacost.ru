<?php
/**
 * Morph: answers for the statistics catalogue, unusual decks and streamers' decks.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Filters used by background imports, and the page of a known archetype. */
final class HS_Morph_Catalogue {

	/** Codes asked for one import; the rest keep the provider's name. */
	private const MAX_CODES = 5000;

	/** Seconds for one request and for one import. */
	private const TIMEOUT = 5;
	private const BUDGET  = 8;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'hs_archetypes_rejected_builds', array( self::class, 'rejected_builds' ), 10, 3 );
		add_filter( 'hs_morph_catalogue_slug', array( self::class, 'slug' ), 10, 4 );
		add_filter( 'hs_morph_deck_names', array( self::class, 'deck_names' ), 10, 2 );
	}

	/**
	 * Builds the provider filed under an archetype although their cards are another one for certain.
	 *
	 * @param mixed $rejected Codes by slug from an earlier filter.
	 * @param mixed $items    Catalogue entries with the English name, class and builds.
	 * @param mixed $format   Format.
	 * @return mixed Slug => code => true. An archetype whose every build disagrees keeps them all.
	 */
	public static function rejected_builds( $rejected, $items = array(), $format = '' ) {
		if ( ! is_array( $rejected ) || ! is_array( $items ) || array() === $items || ! HS_Morph_Client::allowed() ) {
			return $rejected;
		}
		// An archetype of every class (Whizbang) says nothing about the cards.
		$items = array_filter( $items, static fn( array $item ): bool => '' !== HS_Archetypes_Values::class_of( (string) $item['en'] ) );
		$codes = array();
		foreach ( $items as $item ) {
			$codes = array_merge( $codes, array_column( $item['decks'] ?? array(), 'code' ) );
		}
		$answers = self::answers( $codes );
		foreach ( $items as $slug => $item ) {
			$wrong = array();
			$total = count( $item['decks'] ?? array() );
			foreach ( $item['decks'] ?? array() as $deck ) {
				$answer = $answers[ $deck['code'] ] ?? null;
				if ( null !== $answer && HS_Morph_Client::usable( $answer ) && 'high' === $answer['confidence']
					&& $format === $answer['format'] && ! HS_Morph_Names::same( (string) $item['en'], $answer['archetype'] ) ) {
					$wrong[ $deck['code'] ] = true;
				}
			}
			if ( $wrong && count( $wrong ) < $total ) {
				$rejected[ $slug ] = ( $rejected[ $slug ] ?? array() ) + $wrong;
			}
		}
		return $rejected;
	}

	/**
	 * Catalogue page of an English archetype name.
	 *
	 * @param mixed $slug   Answer of an earlier filter.
	 * @param mixed $name   English name stored for a deck.
	 * @param mixed $format Format.
	 * @param mixed $slugs  Slugs of the format.
	 * @return mixed
	 */
	public static function slug( $slug, $name = '', $format = '', $slugs = array() ) {
		if ( ! is_string( $name ) || '' === $name || ! is_array( $slugs ) || HS_Morph_Client::disabled() ) {
			return $slug;
		}
		$found = HS_Morph_Names::slug( (string) $format, $name, array_map( 'strval', $slugs ), true );
		return '' !== $found ? $found : $slug;
	}

	/**
	 * Archetype names of decks by their codes, for a background import.
	 *
	 * @param mixed $names Names from an earlier filter.
	 * @param mixed $codes Deck codes.
	 * @return mixed Code => {name: English name as the catalogue spells it, label: Russian name, class}, or null
	 *               for a code the service answered without a name. A code nobody answered is absent.
	 */
	public static function deck_names( $names, $codes = array() ) {
		if ( ! is_array( $names ) || ! is_array( $codes ) ) {
			return $names;
		}
		$codes = array_filter( $codes, 'is_string' );
		foreach ( self::answers( $codes ) as $code => $answer ) {
			$names[ $code ] = ! HS_Morph_Client::usable( $answer ) ? null : array(
				'name'  => HS_Morph_Names::english( $answer['format'], $answer['archetype'] ),
				'label' => HS_Morph_Names::label( $answer['format'], $answer['archetype'], $answer['label'] ),
				'class' => $answer['class'],
			);
		}
		return $names;
	}

	/**
	 * Bounded request for an import.
	 *
	 * @param string[] $codes Deck codes.
	 * @return array<string, array<string, string>>
	 */
	private static function answers( array $codes ): array {
		return HS_Morph_Client::detect( array_slice( array_values( array_unique( $codes ) ), 0, self::MAX_CODES ), self::TIMEOUT, self::BUDGET )['answers'];
	}
}
