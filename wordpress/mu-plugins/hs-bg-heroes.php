<?php
/**
 * Plugin Name: HS Battlegrounds Heroes
 * Description: Страница /battleground/heroes/ — тир-лист героев Полей сражений по статистике HSReplay из API Колоды: среднее место, топ-1, топ-4, частота выбора, сила героя и лучшие сборки.
 * Version: 1.0.0
 * Text Domain: hs-bg-heroes
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-card-library/renders.php';
require_once __DIR__ . '/hs-bg-heroes/data.php';
require_once __DIR__ . '/hs-bg-heroes/hero.php';
require_once __DIR__ . '/hs-bg-heroes/sync.php';
require_once __DIR__ . '/hs-bg-heroes/render.php';
require_once __DIR__ . '/hs-bg-heroes/tools.php';
require_once __DIR__ . '/hs-bg-heroes/page.php';
require_once __DIR__ . '/hs-bg-heroes/seo.php';

HS_BG_Heroes_Page::register();
HS_BG_Heroes_Sync::register();
