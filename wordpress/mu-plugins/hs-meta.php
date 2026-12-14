<?php
/**
 * Plugin Name: HS Meta
 * Description: Мета Стандарта и Вольного формата по рангам и периодам на снимке архетипов.
 * Version: 1.0.0
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// The archetypes MU-plugin (loaded alphabetically before this file) owns the importer and detail URLs.
if ( class_exists( 'HS_Archetypes_Render_Parts' ) ) {
	require_once __DIR__ . '/hs-meta/data.php';
	require_once __DIR__ . '/hs-meta/page.php';
	require_once __DIR__ . '/hs-meta/render.php';
	require_once __DIR__ . '/hs-meta/seo.php';
	HS_Meta_Page::register();
}
