<?php
/**
 * Plugin Name: HS Manacost Category Archive
 * Description: Страницы рубрик и тегов и страницы-разделы на их основе (VIP, Вольный, Топ колоды): шапка с артом Hearthstone, вкладки и фильтры, список статей с датами и просмотрами, «Показать ещё»; поисковые заголовки и описания тегов для IndexPilot.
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
require_once __DIR__ . '/hs-manacost-category-archive/seo.php';

HS_Category_Archive::register();
// The tools draw their heads from heads/ too. Right after WP Rocket adds its remembered pictures (17).
add_filter( 'rocket_buffer', array( 'HS_Section_Masthead', 'drop_stale_hints' ), 18 );
add_filter( 'rocket_performance_hints_buffer', array( 'HS_Section_Masthead', 'drop_stale_hints' ), 18 );
HS_Category_Archive_Seo::register();
