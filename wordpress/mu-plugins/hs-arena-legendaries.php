<?php
/**
 * Plugin Name: HS Arena Legendary Groups
 * Description: Страница /arena/legendary-groups/ — легендарные группы Арены: карты в группе, процент побед и частота выбора, фильтр по классу и поиск. Сайт сверяется с Data API каждый час.
 * Version: 1.0.0
 * Text Domain: hs-arena-legendaries
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// The shared card tile is a hard dependency, loaded first (hs-card-tile.php registers its style).
require_once __DIR__ . '/hs-card-tile/tile.php';
require_once __DIR__ . '/hs-arena-legendaries/data.php';
require_once __DIR__ . '/hs-arena-legendaries/sync.php';
require_once __DIR__ . '/hs-arena-legendaries/render.php';
require_once __DIR__ . '/hs-arena-legendaries/page.php';
require_once __DIR__ . '/hs-arena-legendaries/seo.php';

HS_Arena_Legendaries_Page::register();
HS_Arena_Legendaries_Sync::register();
