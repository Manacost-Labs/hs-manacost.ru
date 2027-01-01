<?php
/**
 * Toolbar and result line of /fun-decks/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** Visible parts of the catalogue around the shared deck feed. */
final class HS_Fun_Decks_Parts extends HS_Archetypes_Render_Parts {

	/**
	 * Format, search, order, classes and the view switch in one toolbar.
	 *
	 * @param string             $mode   Active format.
	 * @param string             $hero   Active class key or ''.
	 * @param string             $sort   Active sort key.
	 * @param array<string, int> $counts Deck counts by class in the active format.
	 * @param bool               $filled The selection has decks.
	 */
	public static function controls( string $mode, string $hero, string $sort, array $counts, bool $filled ): string {
		$modes  = array(
			'standard' => HS_Fun_Decks_Page::url( 'standard', $hero, $sort ),
			'wild'     => HS_Fun_Decks_Page::url( 'wild', $hero, $sort ),
		);
		$heroes = array( '' => array( 'Все', HS_Fun_Decks_Page::url( $mode, '', $sort ), '' ) );
		foreach ( HS_Archetypes_Values::CLASSES as $key => $name ) {
			$count          = (int) ( $counts[ $key ] ?? 0 );
			$note           = 0 === $count ? 'нет колод' : $count . ' ' . self::plural( $count, 'колода', 'колоды', 'колод' );
			$heroes[ $key ] = array( $name, HS_Fun_Decks_Page::url( $mode, $key, $sort ), self::crest_url( $key ), $name . ' — ' . $note, 0 === $count );
		}
		$fields = '';
		if ( $filled && class_exists( 'HS_Card_Library_Render' ) ) {
			// The search works on the printed decks: without scripts page.css hides it, and it never reaches the address.
			$fields = str_replace(
				array( '<label ', ' name="q"' ),
				array( '<label data-hs-fun-search="' . esc_attr( $mode . '-' . $hero ) . '" ', '' ),
				HS_Card_Library_Render::search_field( '', 'Колода или карта' )
			)
				. HS_Card_Library_Render::select( 'sort', 'Сортировка', HS_Fun_Decks_Page::SORTS, $sort, 'score' )
				. HS_Card_Library_Render::hidden(
					array(
						'format' => 'standard' === $mode ? '' : $mode,
						'hero'   => $hero,
					)
				);
		}
		return HS_Tool_Controls::bar(
			HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $modes, $mode ) ),
			HS_Fun_Decks_Page::PATH,
			$fields,
			HS_Tool_Controls::crests( $heroes, $hero, 'page' ) . ( $filled ? hs_deck_view_switch() : '' )
		);
	}

	/**
	 * What the filters or the search left on the page. Hidden while everything is shown.
	 *
	 * @param string $hero  Active class key or ''.
	 * @param string $sort  Active sort key.
	 * @param int    $count Number of decks shown.
	 */
	public static function summary( string $hero, string $sort, int $count ): string {
		$text     = ( '' !== $hero ? HS_Archetypes_Values::CLASSES[ $hero ] . ' · ' : '' ) . $count . ' ' . self::plural( $count, 'колода', 'колоды', 'колод' );
		$filtered = '' !== $hero || 'score' !== $sort;
		return '<p class="hs-fun-summary"' . ( $filtered ? '' : ' hidden' ) . '><span>' . esc_html( $text ) . '</span><span role="status" hidden></span>'
			. ( $filtered ? ' <a data-hs-soft href="' . esc_url( HS_Fun_Decks_Page::PATH ) . '">Сбросить</a>' : '' ) . '</p>';
	}
}
