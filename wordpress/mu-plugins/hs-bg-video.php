<?php
/**
 * Plugin Name: HS Battlegrounds Videos
 * Description: Страница /battleground/video/ — ролики по Полям сражений с YouTube-канала Манакоста: плеер, плейлист и таймкоды. Новые ролики подтягиваются сами каждые полчаса.
 * Version: 1.0.0
 * Text Domain: hs-bg-video
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-bg-video/feed.php';
require_once __DIR__ . '/hs-bg-video/thumbs.php';
require_once __DIR__ . '/hs-bg-video/sync.php';
require_once __DIR__ . '/hs-bg-video/render.php';
require_once __DIR__ . '/hs-bg-video/page.php';
require_once __DIR__ . '/hs-bg-video/seo.php';

HS_BG_Video_Page::register();
HS_BG_Video_Sync::register();
