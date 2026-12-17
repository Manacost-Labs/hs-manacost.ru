<?php
/**
 * Plugin Name: HS Card Library
 * Description: Библиотека карт /library/: карты Стандарта и Вольного формата со статистикой в колодах, библиотека Полей сражений (существа, заклинания, аксессуары, аномалии, задания, награды, призы Ярмарки) и страницы карт.
 * Version: 1.0.0
 * Text Domain: hs-card-library
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

// The shared card tile is a hard dependency, loaded first (hs-card-tile.php registers its style).
require_once __DIR__ . '/hs-card-tile/tile.php';
require_once __DIR__ . '/hs-card-library/data.php';
require_once __DIR__ . '/hs-card-library/store.php';
require_once __DIR__ . '/hs-card-library/snapshot.php';
require_once __DIR__ . '/hs-card-library/parse.php';
require_once __DIR__ . '/hs-card-library/parse-bg.php';
require_once __DIR__ . '/hs-card-library/filters.php';
require_once __DIR__ . '/hs-card-library/build.php';
require_once __DIR__ . '/hs-card-library/sync.php';
require_once __DIR__ . '/hs-card-library/art-files.php';
require_once __DIR__ . '/hs-card-library/renders.php';
require_once __DIR__ . '/hs-card-library/art.php';
require_once __DIR__ . '/hs-card-library/render.php';
require_once __DIR__ . '/hs-card-library/render-list.php';
require_once __DIR__ . '/hs-card-library/render-card.php';
require_once __DIR__ . '/hs-card-library/render-bg.php';
require_once __DIR__ . '/hs-card-library/page.php';
require_once __DIR__ . '/hs-card-library/seo-meta.php';
require_once __DIR__ . '/hs-card-library/seo.php';
require_once __DIR__ . '/hs-card-library/sitemap.php';

HS_Card_Library_Page::register();
HS_Card_Library_Sync::register();
HS_Card_Library_Art::register();

add_filter(
	'hs_tooltip_card_render',
	static function ( string $url, string $image ): string {
		return '' !== $url ? $url : HS_Card_Renders::from_image( $image );
	},
	10,
	2
);
