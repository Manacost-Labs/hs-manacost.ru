<?php
/**
 * Plugin Name: HS Manacost Site Feed
 * Description: Страница «Лента сайта»: последние статьи крупно, лента по дням с фильтрами, гербами классов и подгрузкой, VIP-блок в сайдбаре.
 * Version: 1.0.0
 * Text Domain: hs-manacost-site-feed
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-site-feed/model.php';
require_once __DIR__ . '/hs-manacost-site-feed/query.php';
require_once __DIR__ . '/hs-manacost-site-feed/render.php';
require_once __DIR__ . '/hs-manacost-site-feed/feed.php';

HS_Site_Feed::register();
