<?php
/**
 * Plugin Name: HS Card Tile
 * Description: Плитка карты как в списке колоды (стоимость в камне редкости, название, количество, арт справа) для всех разделов сайта: легендарные группы Арены, библиотека карт, архетипы.
 * Version: 1.0.0
 * Text Domain: hs-card-tile
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-card-library/renders.php';
require_once __DIR__ . '/hs-card-tile/tile.php';
require_once __DIR__ . '/hs-card-tile/functions.php';

HS_Card_Tile::register();
