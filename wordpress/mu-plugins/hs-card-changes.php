<?php
/**
 * Plugin Name: HS Card Changes
 * Description: Hearthstone balance changes in articles: card before → arrow and change plates → card after, as shortcodes. The editor box is off (filter hs_card_changes_editor).
 * Version: 1.1.0
 * Text Domain: hs-card-changes
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-card-changes/pairs.php';
require_once __DIR__ . '/hs-card-changes/cache.php';
require_once __DIR__ . '/hs-card-changes/source.php';
require_once __DIR__ . '/hs-card-changes/render.php';
require_once __DIR__ . '/hs-card-changes/warm.php';

HS_Card_Changes_Render::register();
HS_Card_Changes_Source::register();
HS_Card_Changes_Warm::register();

/*
 * The editor side («Изменения карт» box, dialog, card search) is off: the owner removed it from the
 * article editor (2026-12-06) and no 2025–2026 article used it. Published shortcodes still render.
 * add_filter( 'hs_card_changes_editor', '__return_true' ) in a plugin brings it back.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		if ( is_admin() && apply_filters( 'hs_card_changes_editor', false ) ) {
			require_once __DIR__ . '/hs-card-changes/search.php';
			require_once __DIR__ . '/hs-card-changes/admin.php';
			HS_Card_Changes_Admin::register();
		}
	}
);
