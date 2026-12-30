<?php
/**
 * Plugin Name: HS Meta
 * Description: Мета Стандарта, Вольного формата и Потасовки по рангам, периодам, регионам и противникам.
 * Version: 1.0.0
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// Both MU-plugins load before this file: archetypes own the importer and detail URLs, the card library the form fields.
if ( class_exists( 'HS_Archetypes_Render_Parts' ) && class_exists( 'HS_Card_Library_Render' ) ) {
	require_once __DIR__ . '/hs-meta/source.php';
	require_once __DIR__ . '/hs-meta/archetypes.php';
	require_once __DIR__ . '/hs-meta/data.php';
	require_once __DIR__ . '/hs-meta/page.php';
	require_once __DIR__ . '/hs-meta/render.php';
	require_once __DIR__ . '/hs-meta/seo.php';
	HS_Meta_Page::register();
}
