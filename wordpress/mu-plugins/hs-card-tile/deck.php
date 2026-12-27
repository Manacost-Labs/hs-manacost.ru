<?php
/**
 * Deck controls and main-deck tiles shared by the feed and imported builds.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deckview is selected until each page restores its own saved choice.
 *
 * @param bool $embedded Let the host page handle the buttons instead of the feed.
 * @param bool $brief    The page prints short cards and opens with them.
 */
function hs_deck_view_switch( bool $embedded = false, bool $brief = false ): string {
	$first = $brief ? 'brief' : 'deckview';
	$views = array(
		'brief'    => array( 'Кратко', '<path d="M2 2h12v5H2zM2 10h12M2 14h8"/>' ),
		'deckview' => array( 'Deckview', '<path d="M2 2h12v12H2zM2 11l4-4 3 3 2-2 3 3"/>' ),
		'cards'    => array(
			'Картинки',
			'<rect x="2" y="2" width="5" height="5" rx="1"/><rect x="9" y="2" width="5" height="5" rx="1"/>'
			. '<rect x="2" y="9" width="5" height="5" rx="1"/><rect x="9" y="9" width="5" height="5" rx="1"/>',
		),
		'list'     => array( 'Список', '<path d="M2 4h12M2 8h12M2 12h12"/>' ),
	);
	if ( ! $brief ) {
		unset( $views['brief'] );
	}
	$html = '<div class="' . ( $embedded ? 'hs-arch-view-toggle' : 'hs-view-toggle' ) . ' hs-decks-view-switch" role="group" aria-label="'
		. ( $embedded ? 'Вид колод' : 'Вид ленты' ) . '">';
	foreach ( $views as $view => list( $label, $icon ) ) {
		$html .= '<button type="button" class="hs-view-btn" data-view="' . esc_attr( $view ) . '"'
			. ( $embedded ? ' data-hs-arch-view="' . esc_attr( $view ) . '"' : '' )
			. ' aria-pressed="' . ( $first === $view ? 'true' : 'false' ) . '">'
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
