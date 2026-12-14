<?php
/**
 * Plugin Name: HS Arena Card Tier List
 * Description: Страницы /arena/card-tier-list/ и /arena/card-tier-list/<класс>/ — тир-лист карт Арены: тир, винрейт колоды, частота выбора и предложения, фильтры по мане, редкости и типу, поиск и сортировка. Сайт сверяется с Data API каждый час.
 * Version: 1.0.0
 * Text Domain: hs-arena-card-tiers
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-arena-card-tiers/data.php';
require_once __DIR__ . '/hs-arena-card-tiers/sync.php';
require_once __DIR__ . '/hs-arena-card-tiers/render.php';
require_once __DIR__ . '/hs-arena-card-tiers/blocks.php';
require_once __DIR__ . '/hs-arena-card-tiers/page.php';
require_once __DIR__ . '/hs-arena-card-tiers/seo.php';
require_once __DIR__ . '/hs-arena-card-tiers/sitemap.php';

HS_Arena_Card_Tiers_Page::register();
HS_Arena_Card_Tiers_Sync::register();
