<?php
/**
 * Search snippets for deck archives.
 *
 * @package Unified_HS_Plugins
 */

defined( 'ABSPATH' ) || exit;

/** Describe the builds that can actually be opened in an archive. */
final class Unified_HS_Archetype_Meta {

	/**
	 * Use the same selection as the feed, including the archive-wide date.
	 *
	 * @param WP_Term $term   The archive being shown.
	 * @param string  $mode   Localized game mode.
	 * @param int     $page   Page in the chosen format.
	 * @param string  $count  Localized number of builds.
	 * @param string  $latest Date of the latest visible build.
	 */
	public function __construct(
		private WP_Term $term,
		private string $mode,
		private int $page,
		private string $count,
		private string $latest
	) {}

	/**
	 * Distinguish equally named archives by their contents and retain the page
	 * number when a shorter title is needed.
	 *
	 * @param string $alias Optional public English name.
	 */
	public function title( string $alias ): string {
		$name   = $this->term->name . ( '' !== $this->mode ? ' — ' . $this->mode : '' );
		$number = $this->page > 1 ? ' · стр. ' . $this->page : '';
		$label  = '' !== $alias ? ' (' . $alias . ')' : '';
		$brand  = ' | Манакост';
		$long   = ': топ колоды Hearthstone';
		if ( self::has_namesake( $this->term ) ) {
			$detail     = '' !== $this->latest ? $this->count . ' на ' . $this->latest : $this->count;
			$candidates = array( $name . ', ' . $detail . $brand, $name . ', ' . $detail, $name . ', ' . $this->count );
		} else {
			$candidates = array( $name . $label . $long . $brand, $name . $long . $brand, $name . ' | Hearthstone', $name );
		}
		foreach ( $candidates as $candidate ) {
			if ( mb_strlen( $candidate . $number ) <= 70 ) {
				return $candidate . $number;
			}
		}
		return ( $this->page > 1 ? 'Страница ' . $this->page . ' · ' : '' ) . end( $candidates );
	}

	/**
	 * Terms with a shared URL are handled by the archive lookup. Here only
	 * different URLs with the same translated name need distinguishing.
	 *
	 * @param WP_Term $term Active archive.
	 */
	private static function has_namesake( WP_Term $term ): bool {
		$slugs = get_terms(
			array(
				'taxonomy'               => 'deck_archetype',
				'name'                   => $term->name,
				'hide_empty'             => true,
				'fields'                 => 'slugs',
				'number'                 => 2,
				'update_term_meta_cache' => false,
			)
		);
		return is_array( $slugs ) && count( array_unique( $slugs ) ) > 1;
	}

	/**
	 * Prefer editorial copy and avoid describing older builds as current.
	 *
	 * @param bool     $has_builds Whether this page has publicly visible builds.
	 * @param string   $hero       Localized hero class.
	 * @param string[] $cards      Visible preview card names.
	 */
	public function description( bool $has_builds, string $hero, array $cards ): string {
		$parts = array();
		if ( $this->page > 1 ) {
			$parts[] = 'Страница ' . $this->page . '.';
		}
		if ( ! $has_builds ) {
			return $this->term->name . ( $this->mode ? ' — ' . $this->mode : '' ) . '. В этой подборке пока нет доступных колод.';
		}
		if ( '' !== $this->term->description ) {
			$parts[] = wp_strip_all_tags( $this->term->description );
		} else {
			$parts[] = $this->term->name . ' — ' . $this->count . ' Hearthstone'
				. ( $hero ? ' для класса ' . $hero : '' )
				. ( $this->mode ? ' в режиме ' . $this->mode : '' ) . '.';
			if ( '' !== $this->latest ) {
				$parts[] = 'Последняя сборка — ' . $this->latest . '.';
			}
		}
		if ( $cards ) {
			$parts[] = 'Ключевые карты: ' . implode( ', ', array_slice( $cards, 0, 3 ) ) . '.';
		}
		return implode( ' ', $parts );
	}
}
