<?php
/**
 * Plugin Name: HS Text Pages
 * Description: Служебные и старые страницы сайта в общей шапке раздела: «Реклама», «Политика», «Вакансии», «Контакты» 2016 года и другие. Тексты в базе не меняются, у старых страниц чистится только показ.
 * Version: 1.0.0
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// A release may place the folder a few seconds after this file.
foreach ( array( 'clean', 'pages', 'page' ) as $hs_text_pages_part ) {
	if ( ! is_readable( __DIR__ . '/hs-text-pages/' . $hs_text_pages_part . '.php' ) ) {
		return;
	}
}
unset( $hs_text_pages_part );

require_once __DIR__ . '/hs-text-pages/clean.php';
require_once __DIR__ . '/hs-text-pages/pages.php';
require_once __DIR__ . '/hs-text-pages/page.php';

HS_Text_Pages::register();
