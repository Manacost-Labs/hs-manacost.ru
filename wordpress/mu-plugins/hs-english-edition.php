<?php
/**
 * Plugin Name: HS English Edition
 * Description: Связывает статьи с их английскими переводами на manacost.net: hreflang для поисковиков и ссылка «Read in English» в конце статьи. Список переводов обновляется сам каждые 15 минут.
 * Version: 1.0.0
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-english-edition/map.php';
require_once __DIR__ . '/hs-english-edition/sync.php';
require_once __DIR__ . '/hs-english-edition/links.php';

HS_English_Edition_Sync::register();
HS_English_Edition_Links::register();
