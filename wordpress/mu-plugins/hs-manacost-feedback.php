<?php
/**
 * Plugin Name: HS Manacost Feedback
 * Description: Страница «Обратная связь»: сообщения об ошибках и идеи с Telegram и вложениями (картинки перекодируются, файлы хранятся вне сайта), раздел «Обратная связь» в админке.
 * Version: 1.0.0
 * Text Domain: hs-manacost-feedback
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-feedback/reject.php';
require_once __DIR__ . '/hs-manacost-feedback/files.php';
require_once __DIR__ . '/hs-manacost-feedback/records.php';
require_once __DIR__ . '/hs-manacost-feedback/rate.php';
require_once __DIR__ . '/hs-manacost-feedback/store.php';
require_once __DIR__ . '/hs-manacost-feedback/render.php';

HS_Feedback::register();
HS_Feedback_Render::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-manacost-feedback/delivery.php';
	require_once __DIR__ . '/hs-manacost-feedback/admin.php';
	HS_Feedback_Admin::register();
}
