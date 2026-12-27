<?php
/**
 * Deck controls and main-deck tiles shared by the feed and imported builds.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The same three views on every page with decks. Pictures come first until the reader chooses another one;
 * hs-decks-front.js handles the buttons and remembers one choice for the whole site.
 */
function hs_deck_view_switch(): string {
	$views = array(
		'deckview' => array( 'Картинки', '<path d="M2 2h12v12H2zM2 11l4-4 3 3 2-2 3 3"/>' ),
		'cards'    => array( 'Плитки', '<path d="M2 2h12v3H2zM2 6.5h12v3H2zM2 11h12v3H2z"/>' ),
		'list'     => array( 'Список', '<path d="M2 4h.01M5 4h9M2 8h.01M5 8h9M2 12h.01M5 12h9"/>' ),
	);
	$html  = '<div class="hs-view-toggle hs-decks-view-switch" role="group" aria-label="Вид колод">';
	foreach ( $views as $view => list( $label, $icon ) ) {
		$html .= '<button type="button" class="hs-view-btn" data-view="' . esc_attr( $view ) . '" aria-pressed="' . ( 'deckview' === $view ? 'true' : 'false' ) . '">'
			. '<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round">'
			. $icon . '</svg><span>' . esc_html( $label ) . '</span></button>';
	}
	return $html . '</div>';
}

/**
 * Preserve the caller's card order and use the library link when available.
 *
 * @param array<int, array<string, mixed>> $cards Feed (asset_id, dbf_id, count, raw_image) or imported (id, dbf, n) cards.
 * @param string                           $title Deck name.
 */
function hs_deck_tiles( array $cards, string $title ): string {
	if ( ! $cards ) {
		return '';
	}
	$html = '<ul class="hs-alg-tiles hs-arch-tiles" aria-label="' . esc_attr( 'Карты колоды ' . $title ) . '">';
	foreach ( $cards as $card ) {
		$id    = (string) ( $card['asset_id'] ?? $card['id'] );
		$dbf   = (int) ( $card['dbf_id'] ?? $card['dbf'] );
		$count = (int) ( $card['count'] ?? $card['n'] );
		$raw   = $card['raw_image'] ?? 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/' . rawurlencode( $id ) . '.png';
		$image = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id ) : '';
		$path  = (string) apply_filters( 'hs_deck_card_path', '', $dbf );
		$args  = array();
		if ( '' !== $path ) {
			$args['href']     = $path;
			$args['lightbox'] = false;
		}
		$html .= '<li class="hs-card-tooltip" data-image="' . esc_url( '' !== $image ? $image : $raw ) . '" data-image-raw="' . esc_url( $raw ) . '">'
			. hs_card_tile( $id, (string) $card['name'], null === $card['cost'] ? null : (int) $card['cost'], (string) $card['rarity'], $count, $args )
			. '</li>';
	}
	return $html . '</ul>';
}
