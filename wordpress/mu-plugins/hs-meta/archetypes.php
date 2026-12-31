<?php
/**
 * Names and pages of the archetypes in the meta slices.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Provider names behind the catalogue, the site dictionary and the class names. */
final class HS_Meta_Archetypes extends HS_Archetypes_Values {

	/**
	 * Archetype behind a provider name: its catalogue entry and page, or a readable name with a page of its own numbers.
	 *
	 * @param string $format  Public format value.
	 * @param string $english Provider name.
	 * @return array{slug: string, name: string, class: string, path: string}
	 */
	public static function find( string $format, string $english ): array {
		$slug = self::slug( $english );
		$item = HS_Archetypes_Data::item( $format, $slug );
		return null === $item ? array(
			'slug'  => $slug,
			'name'  => self::russian( $english ),
			'class' => self::class_of( $english ),
			'path'  => isset( HS_Meta_Source::rare( $format )['rows'][ $slug ] ) ? HS_Archetypes_Page::detail_path( $format, $slug ) : '',
		) : array(
			'slug'  => $slug,
			'name'  => (string) $item['name'],
			'class' => (string) $item['class'],
			'path'  => HS_Archetypes_Page::detail_path( $format, $slug ),
		);
	}

	/**
	 * Page outside the patch catalogue, with the widest sample and any matching monthly builds.
	 *
	 * @param mixed  $item   Archetype another section has found.
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 * @return mixed
	 */
	public static function page_item( $item, string $format, string $slug ) {
		if ( null !== $item || HS_Meta_Page::disabled() ) {
			return $item;
		}
		$rare = HS_Meta_Source::rare( $format );
		$row  = $rare['rows'][ $slug ] ?? null;
		if ( null === $row ) {
			return null;
		}
		$page  = self::find( $format, (string) $row['en'] );
		$decks = array();
		foreach ( (array) ( $row['builds'] ?? array() ) as $build ) {
			$deck = self::deck( $build, $format, $page['class'] );
			if ( null !== $deck ) {
				$decks[] = $deck;
			}
		}
		unset( $row['builds'] );
		return $page + $row + array(
			'decks'   => $decks,
			'sample'  => array( HS_Meta_Source::RANKS[ HS_Meta_Source::WIDEST['rank'] ][1], HS_Meta_Source::PERIODS[ HS_Meta_Source::WIDEST['period'] ][1] ),
			'fetched' => $rare['fetched'],
		);
	}

	/**
	 * Name from Morph, the site dictionary or the class.
	 *
	 * @param string $english Provider name.
	 */
	private static function russian( string $english ): string {
		$slug  = self::slug( $english );
		$entry = array(
			'en'   => $english,
			'name' => $english,
		);
		$name  = HS_Archetypes_Data::display_name( $slug, (string) HS_Archetypes_Links::translate( array( $slug => $entry ) )[ $slug ]['name'] );
		if ( $name === $english && preg_match( '/^(?:STD )?(XL )?(DH|DK|[A-Z][a-z]+(?: [A-Z][a-z]+)?)$/D', $english, $match ) ) {
			// Other decks of a class carry its name alone; XL decks have forty cards.
			$class = 2 === strlen( $match[2] ) ? self::class_of( $match[2] ) : self::normalize_class( $match[2] );
			$name  = '' === $class ? $english : ( '' === $match[1] ? '' : 'Ренатал ' ) . self::CLASSES[ $class ];
		}
		return $name;
	}
}
