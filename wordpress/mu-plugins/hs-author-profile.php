<?php
/**
 * Plugin Name: HS Author Profile
 * Description: «Пользователи → Публичный профиль»: редактор публичной карточки автора и её отображение под статьями и через шорткод [hs_author_card].
 * Version: 1.0.0
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/hs-author-profile/class-hs-author-profile-url.php';
require_once __DIR__ . '/hs-author-profile/class-hs-author-profile-store.php';
require_once __DIR__ . '/hs-author-profile/class-hs-author-profile-render.php';

HS_Author_Profile_Render::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-author-profile/class-hs-author-profile-view.php';
	require_once __DIR__ . '/hs-author-profile/class-hs-author-profile-admin.php';
	HS_Author_Profile_Admin::register();
}
