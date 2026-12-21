<?php
/**
 * Card tile: template functions for other modules.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// During the staged rollout, this loader may arrive before deck.php.
if ( is_file( __DIR__ . '/deck.php' ) ) {
	require_once __DIR__ . '/deck.php';
}

/**
 * One card tile (see HS_Card_Tile::html()).
 *
 * @param string               $id     Card id.
 * @param string               $name   Card name.
 * @param int|null             $cost   Mana cost.
 * @param string               $rarity Rarity.
 * @param int                  $count  Copies.
 * @param array<string, mixed> $args   Options.
 */
function hs_card_tile( string $id, string $name, ?int $cost, string $rarity, int $count = 1, array $args = array() ): string {
	return HS_Card_Tile::html( $id, $name, $cost, $rarity, $count, $args );
}

/** Enqueue the tile style. */
function hs_card_tile_enqueue(): void {
	HS_Card_Tile::enqueue();
}
