<?php
/**
 * Names and pages of the archetypes in the meta slices.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Provider names behind the catalogue, the site dictionary and the class names. */
final class HS_Meta_Archetypes extends HS_Archetypes_Values {

	/** Tells a Standard deck from its Wild namesake, as in the archetype labels. */
	private const STANDARD_MARK = ' из Стандарта';

	/**
	 * Archetype behind a provider name: its catalogue entry and page, or a readable name without a link.
	 *
	 * The Brawl has no catalogue. Its decks have Wild pages, and decks legal in Standard («STD …») can have theirs there.
	 *
	 * @param string $format  Public format value.
	 * @param string $english Provider name.
	 * @return array{slug: string, name: string, class: string, art: string, path: string}
	 */
	public static function find( string $format, string $english ): array {
		$brawl = 'brawl' === $format;
		$home  = $brawl ? 'wild' : $format;
		$short = str_starts_with( $english, 'STD ' ) ? substr( $english, 4 ) : '';
		$found = self::listed( $home, $english );
		if ( null === $found && $brawl ) {
			$found = self::listed( 'standard', '' !== $short ? $short : $english );
			if ( null !== $found && '' !== $short ) {
				$found['name'] .= self::STANDARD_MARK;
			}
		}
		return $found ?? array(
			'slug'  => self::slug( $english ),
			'name'  => self::russian( $english, '' !== $short ),
			'class' => self::class_of( $english ),
			'art'   => $home,
			'path'  => '',
		);
	}

	/**
	 * An archetype with a page.
	 *
	 * @param string $format  Catalogue format.
	 * @param string $english Provider name.
	 * @return array{slug: string, name: string, class: string, art: string, path: string}|null
	 */
	private static function listed( string $format, string $english ): ?array {
		$slug = self::slug( $english );
		$item = HS_Archetypes_Data::item( $format, $slug );
		return null === $item ? null : array(
			'slug'  => $slug,
			'name'  => (string) $item['name'],
			'class' => (string) $item['class'],
			'art'   => $format,
			'path'  => HS_Archetypes_Page::detail_path( $format, $slug ),
		);
	}

	/**
	 * Name from the site dictionary, from Morph, which drops the Standard mark, or from the class.
	 *
	 * @param string $english  Provider name.
	 * @param bool   $standard Marked as a Standard deck.
	 */
	private static function russian( string $english, bool $standard ): string {
		$slug  = self::slug( $english );
		$entry = array(
			'en'   => $english,
			'name' => $english,
		);
		$name  = HS_Archetypes_Data::display_name( $slug, (string) HS_Archetypes_Links::translate( array( $slug => $entry ) )[ $slug ]['name'] );
		if ( $name !== $english ) {
			return $name;
		}
		$name = HS_Archetypes_Data::morph_label( $english );
		if ( '' === $name && preg_match( '/^(?:STD )?(XL )?(DH|DK|[A-Z][a-z]+(?: [A-Z][a-z]+)?)$/D', $english, $match ) ) {
			// Other decks of a class carry its name alone; XL decks have forty cards.
			$class = 2 === strlen( $match[2] ) ? self::class_of( $match[2] ) : self::normalize_class( $match[2] );
			$name  = '' === $class ? '' : ( '' === $match[1] ? '' : 'Ренатал ' ) . self::CLASSES[ $class ];
		}
		return '' === $name ? $english : $name . ( $standard ? self::STANDARD_MARK : '' );
	}
}
