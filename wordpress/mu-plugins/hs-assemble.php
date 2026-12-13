<?php
/**
 * Plugin Name: HS Assemble
 * Description: Подбор сборки для механики «Собирает» в Стандарте и Вольном формате.
 * Version: 1.0.0
 * Text Domain: hs-assemble
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-assemble/data.php';
require_once __DIR__ . '/hs-assemble/sync.php';
require_once __DIR__ . '/hs-assemble/page.php';
require_once __DIR__ . '/hs-assemble/seo.php';
require_once __DIR__ . '/hs-assemble/rest.php';
require_once __DIR__ . '/hs-assemble/render.php';

add_action( 'rest_api_init', array( HS_Assemble_Rest::class, 'register' ) );

add_action( 'init', array( HS_Assemble_Sync::class, 'schedule' ) );
add_action(
	HS_Assemble_Sync::HOOK,
	static function (): void {
		HS_Assemble_Sync::run();
	}
);
HS_Assemble_Page::register();
