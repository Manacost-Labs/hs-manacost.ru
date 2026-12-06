<?php
/**
 * Plugin Name: HS Page Promos
 * Description: Рекламные блоки разделов сайта для статей: баннер и плашка ленты колод, Полей сражений, VIP и других страниц.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: hs-page-promos
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-page-promos/pages.php';
require_once __DIR__ . '/hs-page-promos/render.php';

add_action( 'wp_enqueue_scripts', array( 'HS_Page_Promos_Render', 'enqueue' ) );
add_filter( 'mce_css', array( 'HS_Page_Promos_Render', 'editor_css' ) );
add_filter( 'rocket_rucss_external_exclusions', array( 'HS_Page_Promos_Render', 'exclude_style' ) );
add_filter( 'perfmatters_rucss_excluded_stylesheets', array( 'HS_Page_Promos_Render', 'exclude_style' ) );

if ( is_admin() ) {
	require_once __DIR__ . '/hs-page-promos/admin.php';
	HS_Page_Promos_Admin::register();
}
