<?php
/**
 * Plugin Name: HS Site Trailer
 * Description: Ролик о новинках сайта: полоска под меню, мини-окно в углу и просмотр во весь экран. Сам исчезает после даты окончания.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// A release puts this file in place a few seconds before a new folder: until then the site works without the trailer.
if ( is_readable( __DIR__ . '/hs-site-trailer/trailer.php' ) ) {
	require_once __DIR__ . '/hs-site-trailer/trailer.php';
	HS_Site_Trailer::register();
}
