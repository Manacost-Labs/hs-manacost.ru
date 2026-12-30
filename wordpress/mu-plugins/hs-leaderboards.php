<?php
/**
 * Plugin Name: HS Leaderboards
 * Description: Таблицы лидеров Hearthstone.
 * Version: 1.1.0
 * Text Domain: hs-leaderboards
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-leaderboards/data.php';
require_once __DIR__ . '/hs-leaderboards/sync.php';
require_once __DIR__ . '/hs-leaderboards/render.php';
require_once __DIR__ . '/hs-leaderboards/seo.php';
require_once __DIR__ . '/hs-leaderboards/page.php';

HS_Leaderboards_Page::register();
HS_Leaderboards_Places::register();
HS_Leaderboards_Sync::register();
