<?php
/**
 * Plugin Name: HS Battlegrounds Games
 * Description: Страница /battleground/games/ — лента партий на Полях сражений: герой, хрономальные карты, итоговый стол и путь к нему по уровням таверны.
 * Version: 1.0.0
 * Text Domain: hs-bg-games
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-bg-games/replay.php';
require_once __DIR__ . '/hs-bg-games/summary.php';
require_once __DIR__ . '/hs-bg-games/catalog.php';
require_once __DIR__ . '/hs-bg-games/sync.php';
require_once __DIR__ . '/hs-bg-games/token.php';
require_once __DIR__ . '/hs-bg-games/charts.php';
require_once __DIR__ . '/hs-bg-games/figures.php';
require_once __DIR__ . '/hs-bg-games/meta.php';
require_once __DIR__ . '/hs-bg-games/filters.php';
require_once __DIR__ . '/hs-bg-games/render.php';
require_once __DIR__ . '/hs-bg-games/path.php';
require_once __DIR__ . '/hs-bg-games/page.php';
require_once __DIR__ . '/hs-bg-games/seo.php';
require_once __DIR__ . '/hs-bg-games/sitemap.php';
require_once __DIR__ . '/hs-bg-games/share.php';
require_once __DIR__ . '/hs-bg-games/share-image.php';
require_once __DIR__ . '/hs-bg-games/embed.php';

HS_BG_Games_Page::register();
HS_BG_Games_Sitemap::register();
HS_BG_Games_Sync::register();
HS_BG_Games_Embed::register();
