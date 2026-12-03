<?php
/**
 * Plugin Name: HS Manacost Ad Slots
 * Description: Реклама → «Рекламные места»: картинка и ссылка для каждого места на сайте (и для Playerok, Sirus и фона), показы и клики, витрина и пробная страница для рекламодателей.
 * Version: 1.3.1
 * Text Domain: hs-manacost-ad-slots
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-ad-slots/catalog.php';
require_once __DIR__ . '/hs-manacost-ad-slots/model.php';
require_once __DIR__ . '/hs-manacost-ad-slots/stats.php';
require_once __DIR__ . '/hs-manacost-ad-slots/render.php';
require_once __DIR__ . '/hs-manacost-ad-slots/places.php';
require_once __DIR__ . '/hs-manacost-ad-slots/partners.php';
require_once __DIR__ . '/hs-manacost-ad-slots/preview.php';
require_once __DIR__ . '/hs-manacost-ad-slots/route.php';
require_once __DIR__ . '/hs-manacost-ad-slots/showcase.php';
require_once __DIR__ . '/hs-manacost-ad-slots/report.php';
require_once __DIR__ . '/hs-manacost-ad-slots/cache.php';

HS_Ad_Slots_Stats::register();
HS_Ad_Slots_Render::register();
HS_Ad_Slots_Places::register();
HS_Ad_Slots_Partners::register();
HS_Ad_Slots_Route::register();
HS_Ad_Slots_Cache::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-manacost-ad-slots/admin-view.php';
	require_once __DIR__ . '/hs-manacost-ad-slots/admin-board.php';
	require_once __DIR__ . '/hs-manacost-ad-slots/admin-chart.php';
	require_once __DIR__ . '/hs-manacost-ad-slots/admin-cabinet.php';
	require_once __DIR__ . '/hs-manacost-ad-slots/admin-showcase.php';
	require_once __DIR__ . '/hs-manacost-ad-slots/admin.php';
	require_once __DIR__ . '/hs-manacost-ad-slots/editor.php';
	HS_Ad_Slots_Admin::register();
	HS_Ad_Slots_Editor::register();
}
