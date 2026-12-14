<?php
/**
 * Plugin Name: HS HearthPulse Users
 * Description: «Пользователи → HearthPulse»: просмотр аккаунтов hearthpulse.net из их базы, только чтение и только на основном сайте.
 * Version: 1.0.0
 * Text Domain: hs-hearthpulse-users
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

if ( is_admin() ) {
	require_once __DIR__ . '/hs-hearthpulse-users/store.php';
	require_once __DIR__ . '/hs-hearthpulse-users/admin.php';
	HS_HearthPulse_Users_Admin::register();
}
