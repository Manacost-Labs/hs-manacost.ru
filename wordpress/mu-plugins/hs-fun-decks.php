<?php
/**
 * Plugin Name: HS Fun Decks
 * Description: Необычные колоды Стандарта и Вольного формата.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-fun-decks/data.php';
require_once __DIR__ . '/hs-fun-decks/render.php';
require_once __DIR__ . '/hs-fun-decks/page.php';
HS_Fun_Decks_Page::register();
