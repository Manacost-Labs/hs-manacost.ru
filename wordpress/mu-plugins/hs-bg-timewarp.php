<?php
/**
 * Plugin Name: HS Battlegrounds Timewarp
 * Description: Страница /battleground/timewarp/ — тир-лист хрономальных карт Полей сражений по статистике HSReplay из API Колоды: среднее место, топ-1, частота выбора и фильтры.
 * Version: 1.1.0
 * Text Domain: hs-bg-timewarp
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-card-library/renders.php';
require_once __DIR__ . '/hs-bg-timewarp/data.php';
require_once __DIR__ . '/hs-bg-timewarp/card.php';
require_once __DIR__ . '/hs-bg-timewarp/sync.php';
require_once __DIR__ . '/hs-bg-timewarp/render.php';
require_once __DIR__ . '/hs-bg-timewarp/tools.php';
require_once __DIR__ . '/hs-bg-timewarp/page.php';
require_once __DIR__ . '/hs-bg-timewarp/seo.php';
require_once __DIR__ . '/hs-bg-timewarp/tooltip.php';

HS_BG_Timewarp_Page::register();
HS_BG_Timewarp_Sync::register();
HS_BG_Timewarp_Tooltip::register();
