<?php
/**
 * Plugin Name: HS Sidebar
 * Description: Правая колонка статей, рубрик и поиска: последние статьи, данные по режиму статьи и VIP-блок.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// A release puts this file in place a few seconds before the new folder and the new parts of the home page: until then
// the column keeps its old widgets.
if ( class_exists( 'HS_New_Home_Posts' ) && class_exists( 'HS_New_Home_Parts' )
	&& in_array( 'newest', get_class_methods( 'HS_New_Home_Posts' ), true ) && in_array( 'crest', get_class_methods( 'HS_New_Home_Parts' ), true )
	&& is_readable( __DIR__ . '/hs-sidebar/sidebar.php' ) && is_readable( __DIR__ . '/hs-sidebar/render.php' ) ) {
	require_once __DIR__ . '/hs-sidebar/render.php';
	require_once __DIR__ . '/hs-sidebar/sidebar.php';
	HS_Sidebar::register();
}
