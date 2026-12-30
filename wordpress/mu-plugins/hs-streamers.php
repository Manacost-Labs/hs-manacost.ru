<?php
/**
 * Plugin Name: HS Streamers
 * Description: Стримеры Hearthstone, трансляции и колоды.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-streamers/data.php';
require_once __DIR__ . '/hs-streamers/fresh.php';
require_once __DIR__ . '/hs-streamers/sync.php';
require_once __DIR__ . '/hs-streamers/charts.php';
require_once __DIR__ . '/hs-streamers/render.php';
require_once __DIR__ . '/hs-streamers/page.php';
require_once __DIR__ . '/hs-streamers/seo.php';

HS_Streamers_Page::register();
HS_Streamers_Sync::register();
