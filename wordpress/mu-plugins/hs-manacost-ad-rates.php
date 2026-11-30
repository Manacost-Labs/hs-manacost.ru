<?php
/**
 * Plugin Name: HS Manacost Ad Rates
 * Description: Реклама: форматы и цены для страницы «Реклама на сайте», которые владелец меняет в меню «Реклама».
 * Version: 1.0.0
 * Text Domain: hs-manacost-ad-rates
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-ad-rates/model.php';
require_once __DIR__ . '/hs-manacost-ad-rates/render.php';
require_once __DIR__ . '/hs-manacost-ad-rates/cache.php';

HS_Ad_Rates_Render::register();
HS_Ad_Rates_Cache::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-manacost-ad-rates/admin-fields.php';
	require_once __DIR__ . '/hs-manacost-ad-rates/admin.php';
	HS_Ad_Rates_Admin::register();
}
