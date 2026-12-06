<?php
/**
 * Plugin Name: HS Editor Activity
 * Description: Точный учёт активного времени работы в wp-admin, колонки в «Пользователи» и отчёт «Пользователи → Статистика» с опубликованными статьями.
 * Version: 1.0.0
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Never load tracker or reporting code on public frontend requests.
if ( ! is_admin() ) {
	return;
}

require_once __DIR__ . '/hs-editor-activity/class-hs-editor-activity-store.php';
require_once __DIR__ . '/hs-editor-activity/class-hs-editor-activity-tracker.php';
require_once __DIR__ . '/hs-editor-activity/class-hs-editor-activity-columns.php';
require_once __DIR__ . '/hs-editor-activity/class-hs-editor-activity-stats-view.php';
require_once __DIR__ . '/hs-editor-activity/class-hs-editor-activity-stats-admin.php';

HS_Editor_Activity_Tracker::register();
HS_Editor_Activity_Columns::register();
HS_Editor_Activity_Stats_Admin::register();
