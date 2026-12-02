<?php
/**
 * Plugin Name: HS Manacost Ad Slots
 * Description: Реклама → «Рекламные места»: картинка и ссылка для каждого места на сайте, показы и клики, витрина мест для рекламодателей.
 * Version: 1.0.0
 * Text Domain: hs-manacost-ad-slots
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-ad-slots/catalog.php';
require_once __DIR__ . '/hs-manacost-ad-slots/model.php';
require_once __DIR__ . '/hs-manacost-ad-slots/stats.php';
require_once __DIR__ . '/hs-manacost-ad-slots/render.php';
require_once __DIR__ . '/hs-manacost-ad-slots/route.php';
require_once __DIR__ . '/hs-manacost-ad-slots/showcase.php';
require_once __DIR__ . '/hs-manacost-ad-slots/cache.php';

HS_Ad_Slots_Stats::register();
HS_Ad_Slots_Render::register();
HS_Ad_Slots_Route::register();
HS_Ad_Slots_Cache::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-manacost-ad-slots/admin-view.php';
	require_once __DIR__ . '/hs-manacost-ad-slots/admin.php';
	HS_Ad_Slots_Admin::register();
}
