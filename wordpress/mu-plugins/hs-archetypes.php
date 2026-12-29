<?php
/**
 * Plugin Name: HS Archetypes
 * Description: Раздел /archetypes/ — архетипы Стандарта и Вольного формата: винрейт, популярность и игры по рангам и периодам, страницы архетипов с лучшими колодами, муллиганом, матчапами и динамикой.
 * Version: 1.0.0
 * Text Domain: hs-archetypes
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// The shared card tile is a hard dependency, loaded first (hs-card-tile.php registers its style).
require_once __DIR__ . '/hs-card-tile/tile.php';
require_once __DIR__ . '/hs-archetypes/values.php';
require_once __DIR__ . '/hs-archetypes/parse.php';
require_once __DIR__ . '/hs-archetypes/data.php';
require_once __DIR__ . '/hs-archetypes/names.php';
require_once __DIR__ . '/hs-archetypes/matchups.php';
require_once __DIR__ . '/hs-archetypes/assets.php';
require_once __DIR__ . '/hs-archetypes/sync.php';
require_once __DIR__ . '/hs-archetypes/render-parts.php';
require_once __DIR__ . '/hs-archetypes/render-sections.php';
require_once __DIR__ . '/hs-archetypes/render-detail.php';
require_once __DIR__ . '/hs-archetypes/render.php';
require_once __DIR__ . '/hs-archetypes/page.php';
require_once __DIR__ . '/hs-archetypes/seo-sitemap.php';
require_once __DIR__ . '/hs-archetypes/seo.php';
require_once __DIR__ . '/hs-archetypes/links.php';
require_once __DIR__ . '/hs-archetypes/decks-adapter.php';

HS_Archetypes_Page::register();
HS_Archetypes_Sync::register();
HS_Archetypes_Links::register();
if ( class_exists( HS_Archetypes_Labels::class ) ) {
	HS_Archetypes_Labels::register();
}

// Regular plugins can opt into the shared section header once its renderer is available.
if ( defined( HS_Archetypes_Render_Parts::class . '::SECTION_HEAD_HOOK' ) ) {
	add_action( 'hs_enqueue_section_style', array( HS_Category_Archive::class, 'enqueue_style' ) );
	add_action( HS_Archetypes_Render_Parts::SECTION_HEAD_HOOK, array( HS_Archetypes_Render_Parts::class, 'print_section_head' ), 10, 5 );
}
