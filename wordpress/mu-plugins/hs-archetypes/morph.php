<?php
/**
 * Local projection of the two Morph dictionaries. No remote reads.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A slug also works for compact feed lookups which have no English field. */
final class HS_Archetypes_Morph {
	public const OPTION = 'hs_archetypes_morph_names';

	/**
	 * Labels keyed by slug for this request.
	 *
	 * @var array<string,string>|null
	 */
	private static $labels;

	/**
	 * Original keys for radar and exact deck titles.
	 *
	 * @var array<string,string>|null
	 */
	private static $names;

	/**
	 * Initial dictionaries from Manacost-Labs/Morph@f620c5559819f807610bd5e9fbdb43f66c64083b.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function bundled(): array {
		$sets = array();
		foreach ( array( 'standard', 'wild' ) as $format ) {
			$file = __DIR__ . '/morph-' . $format . '.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Packaged local JSON.
			$data            = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
			$sets[ $format ] = array();
			if ( is_array( $data ) ) {
				$sets[ $format ] = array_map( static fn( $row ) => $row['ru'], $data );
			}
		}
		return $sets;
	}

	/**
	 * Include English keys missing from the radar source.
	 *
	 * @return array<string,string>
	 */
	public static function names(): array {
		if ( null === self::$names ) {
			$sets        = get_option( self::OPTION, array() )['sets'] ?? self::bundled();
			self::$names = array_replace( $sets['standard'], $sets['wild'] );
		}
		return self::$names;
	}

	/** Invalidate a warm lookup when a new pair is published. */
	public static function forget(): void {
		self::$names  = null;
		self::$labels = null;
	}

	/**
	 * As in Morph, try the full name first, then its spellings and Wild prefixes.
	 *
	 * @param string $slug Provider slug.
	 */
	public static function label( string $slug ): string {
		if ( null === self::$labels ) {
			self::$labels = array();
			foreach ( self::names() as $english => $label ) {
				self::$labels[ HS_Archetypes_Values::slug( $english ) ] = $label;
			}
		}
		if ( isset( self::$labels[ $slug ] ) ) {
			return self::$labels[ $slug ];
		}
		$slug      = strtr(
			$slug,
			array(
				'bwomsamdi-dk' => 'bwonsamdi-dk',
				'death-knight' => 'dk',
				'demon-hunter' => 'dh',
				'shudderwock-' => 'shudder-',
				'rock-n-roll-' => 'n-roll-',
			)
		);
		$prefix    = '';
		$modifiers = array(
			'xl'  => 'Ренатал ',
			'std' => '',
			'hl'  => 'Рено ',
		);
		while ( ! isset( self::$labels[ $slug ] ) && str_contains( $slug, '-' ) ) {
			list( $mark, $rest ) = explode( '-', $slug, 2 );
			if ( ! isset( $modifiers[ $mark ] ) ) {
				break;
			}
			$prefix .= $modifiers[ $mark ];
			$slug    = $rest;
		}
		return isset( self::$labels[ $slug ] ) ? $prefix . self::$labels[ $slug ] : '';
	}

	/**
	 * Keep old names searchable and available to term assignment.
	 *
	 * @param array<string,array<string,mixed>> $items Local catalogue.
	 * @return array<string,array<string,mixed>>
	 */
	public static function catalogue( array $items ): array {
		foreach ( $items as $slug => $item ) {
			$label = self::label( $slug );
			if ( '' !== $label && $label !== $item['name'] ) {
				$items[ $slug ]['alias'] = $item['name'];
				$items[ $slug ]['name']  = $label;
			}
		}
		return $items;
	}
}
