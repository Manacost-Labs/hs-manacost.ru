<?php
/**
 * Plugin Name: HS Manacost Category Archive
 * Description: Страницы рубрик и тегов и страницы-разделы на их основе (VIP, Вольный, Топ колоды): шапка с артом Hearthstone, вкладки и фильтры, список статей с датами и просмотрами, «Показать ещё».
 * Version: 1.0.0
 * Text Domain: hs-manacost-category-archive
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-category-archive/data.php';
require_once __DIR__ . '/hs-manacost-category-archive/view.php';
require_once __DIR__ . '/hs-manacost-category-archive/hub-decks.php';
require_once __DIR__ . '/hs-manacost-category-archive/hubs.php';
require_once __DIR__ . '/hs-manacost-category-archive/top-decks.php';
require_once __DIR__ . '/hs-manacost-category-archive/archive.php';

HS_Category_Archive::register();
