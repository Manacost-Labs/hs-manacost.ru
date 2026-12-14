<?php
/**
 * Plugin Name: HS Matchups
 * Description: Матчапы архетипов Стандарта и Вольного формата.
 * Version: 1.0.0
 * Text Domain: hs-matchups
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-matchups/data.php';
require_once __DIR__ . '/hs-matchups/sync.php';
require_once __DIR__ . '/hs-matchups/render.php';
require_once __DIR__ . '/hs-matchups/seo.php';
require_once __DIR__ . '/hs-matchups/page.php';

HS_Matchups_Page::register();
HS_Matchups_Sync::register();
