<?php
/**
 * Plugin Name: HS Authors
 * Description: Страница «Авторы Манакоста» (/avtory/): приглашённые авторы из меток с карточкой «Это автор» и редакция.
 * Version: 1.0.0
 * Text Domain: hs-authors
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// A release copies this file a few seconds before the folder: until all of it is there, the page simply does not exist.
foreach ( array( 'admin', 'data', 'page', 'profile', 'render', 'seo', 'template' ) as $hs_authors_file ) {
	if ( ! is_readable( __DIR__ . '/hs-authors/' . $hs_authors_file . '.php' ) ) {
		return;
	}
}
unset( $hs_authors_file );

require_once __DIR__ . '/hs-authors/profile.php';
require_once __DIR__ . '/hs-authors/data.php';
require_once __DIR__ . '/hs-authors/render.php';
require_once __DIR__ . '/hs-authors/seo.php';
require_once __DIR__ . '/hs-authors/page.php';

HS_Authors_Page::register();
HS_Authors_Data::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-authors/admin.php';
	HS_Authors_Admin::register();
}
