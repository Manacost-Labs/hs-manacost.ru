<?php
/**
 * Plugin Name: HS Admin Settings Hub
 * Description: «Настройки → Сервисы сайта»: страницы настроек плагинов собраны на одной странице карточками с пояснениями, а меню «Настройки» оставляет только разделы WordPress. Адреса страниц плагинов не меняются.
 * Version: 1.0.0
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( is_admin() ) {
	require_once __DIR__ . '/hs-admin-settings-hub/class-hs-admin-settings-hub-catalog.php';
	require_once __DIR__ . '/hs-admin-settings-hub/class-hs-admin-settings-hub.php';
	HS_Admin_Settings_Hub::register();
}
