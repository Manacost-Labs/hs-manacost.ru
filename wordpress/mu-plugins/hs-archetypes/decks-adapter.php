<?php
/**
 * Adapter to the decks plugin: the site's Russian archetype names and its term key. The section itself only
 * applies the two filters, so it does not depend on the plugin and works, in English, without it.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'hs_archetypes_russian_name',
	/**
	 * Russian name from the site dictionary, or the name given.
	 *
	 * @param mixed  $name    Current name.
	 * @param string $english English archetype name.
	 * @return mixed
	 */
	static function ( $name, $english = '' ) {
		$lookup = array( 'Unified_HS_Archetype_Translations', 'lookup' );
		if ( ! is_callable( $lookup ) ) {
			return $name;
		}
		$russian = trim( (string) call_user_func( $lookup, (string) $english ) );
		return '' !== $russian ? $russian : $name;
	},
	10,
	2
);

add_filter(
	'hs_archetypes_term_key',
	/**
	 * Key the decks plugin stores on deck_archetype terms (`_hs_archetype_key`).
	 *
	 * @param mixed  $key   Current key.
	 * @param string $title Archetype name.
	 * @return mixed
	 */
	static function ( $key, $title = '' ) {
		$normalize = array( 'Unified_HS_Archetype_Detector', 'normalize_title' );
		if ( ! is_callable( $normalize ) ) {
			return $key;
		}
		return trim( (string) call_user_func( $normalize, (string) $title ) );
	},
	10,
	2
);
