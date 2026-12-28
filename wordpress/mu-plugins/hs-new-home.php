<?php
/**
 * Plugin Name: HS New Home
 * Description: Новая главная страница рядом с прежней и переключатель между ними в меню.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// A release puts this file in place a few seconds before a new folder: until then the site works without the page.
if ( is_readable( __DIR__ . '/hs-new-home/page.php' ) && is_readable( __DIR__ . '/hs-new-home/switch.php' ) ) {
	require_once __DIR__ . '/hs-new-home/page.php';
	require_once __DIR__ . '/hs-new-home/switch.php';
	HS_New_Home_Page::register();
	HS_New_Home_Switch::register();
}
