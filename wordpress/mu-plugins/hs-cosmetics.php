<?php
/**
 * Plugin Name: HS Cosmetics
 * Description: Облики героев, монеты и питомцы Hearthstone.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-cosmetics/data.php';
require_once __DIR__ . '/hs-cosmetics/sync.php';
require_once __DIR__ . '/hs-cosmetics/page.php';
require_once __DIR__ . '/hs-cosmetics/seo.php';

HS_Cosmetics::register();
HS_Cosmetics_Seo::register();
