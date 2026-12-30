<?php
/**
 * Morph: spellings of an English archetype name and its Russian label on this site.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Morph says WHICH archetype a deck is; what it is called in Russian is decided by the site. */
final class HS_Morph_Names {

	/** Spellings of the same thing in Morph, the statistics catalogue and the site dictionary. */
	private const PHRASES = array(
		'demon hunter' => 'dh',
		'death knight' => 'dk',
		'hand buff'    => 'handbuff',
		'rock n roll'  => 'n roll',
	);

	private const WORDS = array(
		'demonhunter' => 'dh',
		'deathknight' => 'dk',
		'shudderwock' => 'shudder',
		'renathal'    => 'xl',
		'reno'        => 'hl',
		'highlander'  => 'hl',
		'harold'      => 'herald',
		'bwomsamdi'   => 'bwonsamdi',
	);

	/** Former names of the same plan (Morph keeps the same list in data/renames.json). */
	private const RENAMED = array(
		'shredslock'           => 'zoolock',
		'egg paladin'          => 'infinity paladin',
		'ysera rogue'          => 'mill rogue',
		'ammunae druid'        => 'deathrattle druid',
		'ammunae n zoth druid' => 'deathrattle druid',
	);

	private const CLASSES = array( 'dk', 'dh', 'druid', 'hunter', 'mage', 'paladin', 'priest', 'rogue', 'shaman', 'warlock', 'warrior' );

	/**
	 * Slugs of the catalogue by name key, per format.
	 *
	 * @var array<string, array{0: int, 1: array<string, string>}>
	 */
	private static array $slugs = array();

	/**
	 * Name split into the marks before it (all-Standard deck, 40 cards, singleton) and the plan itself.
	 * Rune letters of death knights say nothing about the plan and are dropped.
	 *
	 * @param string $name English name or a slug with spaces.
	 * @return array{marks: list<string>, plan: list<string>}
	 */
	private static function parts( string $name ): array {
		$name  = html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
		$text  = trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', strtolower( $name ) ) );
		$words = array_map( static fn( string $word ): string => self::WORDS[ $word ] ?? $word, explode( ' ', strtr( $text, self::PHRASES ) ) );
		$marks = array();
		$runes = '';
		$count = count( $words );
		while ( $count > 1 ) {
			if ( in_array( $words[0], array( 'std', 'xl', 'hl' ), true ) ) {
				$marks[] = $words[0];
			} elseif ( 'dk' === $words[ $count - 1 ] && 1 === preg_match( '/^[bfu]{1,3}$/D', $words[0] ) ) {
				$runes = $words[0];
			} else {
				break;
			}
			array_shift( $words );
			--$count;
		}
		// "BB Harold DK" is the former name of "Harold Blood DK".
		if ( array( 'herald', 'dk' ) === $words && 1 === preg_match( '/^b{2,3}$/D', $runes ) ) {
			$words = array( 'herald', 'blood', 'dk' );
		}
		return array(
			'marks' => array_values( array_unique( $marks ) ),
			'plan'  => $words,
		);
	}

	/**
	 * Key under which all spellings of one archetype meet. The order of words does not matter.
	 *
	 * @param string $name English name.
	 */
	public static function key( string $name ): string {
		$parts = self::parts( $name );
		sort( $parts['marks'] );
		sort( $parts['plan'] );
		return trim( implode( ' ', $parts['marks'] ) . ' ' . implode( ' ', $parts['plan'] ) );
	}

	/**
	 * Whether two names can mean one deck: the same plan, or a name that only says the class.
	 *
	 * @param string $one   English name.
	 * @param string $other English name.
	 */
	public static function same( string $one, string $other ): bool {
		$plans = array();
		foreach ( array( $one, $other ) as $name ) {
			$plan = self::parts( $name )['plan'];
			if ( 1 === count( $plan ) && in_array( $plan[0], self::CLASSES, true ) ) {
				return true;
			}
			$plan = explode( ' ', self::RENAMED[ implode( ' ', $plan ) ] ?? implode( ' ', $plan ) );
			$raw  = implode( '', $plan );
			sort( $plan );
			$plans[] = array( $raw, implode( '', $plan ) );
		}
		return $plans[0][0] === $plans[1][0] || $plans[0][1] === $plans[1][1];
	}

	/**
	 * Name without the mark of an all-Standard deck played in Wild.
	 *
	 * @param string $name English name.
	 */
	public static function base( string $name ): string {
		return (string) preg_replace( '/^STD /', '', $name );
	}

	/**
	 * The ways the site dictionary and the term keys may spell a name.
	 *
	 * @param string $name English name.
	 * @return list<string>
	 */
	public static function spellings( string $name ): array {
		$names = array( $name );
		foreach ( array(
			array( '/\bDK$/', 'Death Knight' ),
			array( '/\bDH$/', 'Demon Hunter' ),
			array( "/(?<!Rock )'n' Roll /", "Rock 'n' Roll " ),
			array( '/\bShudder /', 'Shudderwock ' ),
			array( '/\bHarold /', 'Herald ' ),
		) as list( $pattern, $text ) ) {
			foreach ( $names as $known ) {
				$names[] = (string) preg_replace( $pattern, $text, $known );
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Slug of an archetype among the slugs of the statistics catalogue.
	 *
	 * @param string   $format Format.
	 * @param string   $name   English name.
	 * @param string[] $slugs  Slugs of the format.
	 * @param bool     $near   Also accept the page of the same plan without its marks.
	 */
	public static function slug( string $format, string $name, array $slugs, bool $near = false ): string {
		if ( ( self::$slugs[ $format ][0] ?? -1 ) !== count( $slugs ) ) {
			$map = array();
			foreach ( $slugs as $slug ) {
				$key = self::key( str_replace( '-', ' ', (string) $slug ) );
				// Of two spellings the shorter one has no rune letters.
				if ( ! isset( $map[ $key ] ) || strlen( (string) $slug ) < strlen( $map[ $key ] ) ) {
					$map[ $key ] = (string) $slug;
				}
			}
			self::$slugs[ $format ] = array( count( $slugs ), $map );
		}
		$map  = self::$slugs[ $format ][1];
		$slug = $map[ self::key( $name ) ] ?? $map[ self::key( self::base( $name ) ) ] ?? '';
		return '' === $slug && $near ? ( $map[ self::key( implode( ' ', self::parts( $name )['plan'] ) ) ] ?? '' ) : $slug;
	}

	/**
	 * English name as the statistics catalogue spells it, or the name given.
	 *
	 * @param string $format Format.
	 * @param string $name   English name.
	 */
	public static function english( string $format, string $name ): string {
		$item = self::item( $format, $name );
		return (string) ( $item['en'] ?? $name );
	}

	/**
	 * Russian label: the statistics catalogue, the corrected labels, the site dictionary, and only then Morph.
	 *
	 * @param string $format   Format.
	 * @param string $name     English name.
	 * @param string $fallback Russian name of Morph.
	 */
	public static function label( string $format, string $name, string $fallback = '' ): string {
		// Public Morph labels may be shared by unrelated terms. Preserve the catalogue identity.
		$item   = self::item( $format, $name );
		$labels = array( (string) ( $item['alias'] ?? $item['name'] ?? '' ) );
		$known  = class_exists( 'HS_Archetypes_Labels' ) ? HS_Archetypes_Labels::by_slug() : array();
		foreach ( self::spellings( $name ) as $english ) {
			$title    = $known ? ( $known[ HS_Archetypes_Values::slug( $english ) ] ?? '' ) : '';
			$labels[] = '' !== $title ? HS_Archetypes_Labels::heading( $title ) : '';
		}
		foreach ( self::spellings( $name ) as $english ) {
			$labels[] = (string) apply_filters( 'hs_archetypes_russian_name', '', $english );
		}
		$labels[] = $fallback;
		foreach ( $labels as $label ) {
			$label = trim( wp_strip_all_tags( $label ) );
			if ( self::russian( $label ) && mb_strlen( $label ) <= 80 ) {
				return $label;
			}
		}
		return '';
	}

	/**
	 * Whether a label has Russian letters.
	 *
	 * @param string $text Label.
	 */
	public static function russian( string $text ): bool {
		return 1 === preg_match( '/[А-Яа-яЁё]/u', $text );
	}

	/**
	 * Entry of the statistics catalogue.
	 *
	 * @param string $format Format.
	 * @param string $name   English name.
	 * @return array<string, mixed>
	 */
	private static function item( string $format, string $name ): array {
		if ( ! class_exists( 'HS_Archetypes_Data' ) || ! isset( HS_Archetypes_Data::FORMATS[ $format ] ) ) {
			return array();
		}
		$items = HS_Archetypes_Data::items( $format );
		$slug  = self::slug( $format, $name, array_map( 'strval', array_keys( $items ) ) );
		return '' !== $slug ? $items[ $slug ] : array();
	}
}
