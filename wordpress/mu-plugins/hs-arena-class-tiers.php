<?php
/**
 * Plugin Name: HS Arena Class Tier List
 * Description: Страница /arena/class-tier-list/ — тир-лист классов Арены: процент побед, доля забегов на 7+ побед, частота выбора и их динамика по дням патча. Сайт сверяется с Data API каждый час и хранит одну точку в день.
 * Version: 1.0.0
 * Text Domain: hs-arena-class-tiers
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-arena-class-tiers/data.php';
require_once __DIR__ . '/hs-arena-class-tiers/format.php';
require_once __DIR__ . '/hs-arena-class-tiers/sync.php';
require_once __DIR__ . '/hs-arena-class-tiers/charts.php';
require_once __DIR__ . '/hs-arena-class-tiers/sections.php';
require_once __DIR__ . '/hs-arena-class-tiers/render.php';
require_once __DIR__ . '/hs-arena-class-tiers/page.php';
require_once __DIR__ . '/hs-arena-class-tiers/seo.php';

HS_Arena_Class_Tiers_Page::register();
HS_Arena_Class_Tiers_Sync::register();
