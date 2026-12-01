<?php
/**
 * Plugin Name: HS Manacost Search
 * Description: Ranked site search with its own index: typo and keyboard-layout correction, grouped live suggestions, faster /?s= results.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-search/text.php';
require_once __DIR__ . '/hs-manacost-search/index.php';
require_once __DIR__ . '/hs-manacost-search/engine.php';
require_once __DIR__ . '/hs-manacost-search/api.php';

// Suggestions are answered here, before regular plugins and the theme load; the request ends if it matches.
HS_Search_Api::maybe_serve_early();

require_once __DIR__ . '/hs-manacost-search/results.php';
require_once __DIR__ . '/hs-manacost-search/sync.php';
HS_Search_Index::register();
HS_Search_Sync::register();
HS_Search_Api::register();
HS_Search_Results::register();

if ( ! is_admin() ) {
	require_once __DIR__ . '/hs-manacost-search/ui.php';
	HS_Search_Ui::register();
}
