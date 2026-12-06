<?php
/**
 * Plugin Name: HS Expansions
 * Description: Страница /expansions/ — все дополнения и приключения Hearthstone по годам: сплэш-арт, русский логотип, тип набора и дата выхода; карточка ведёт на метку набора на сайте.
 * Version: 1.0.0
 * Text Domain: hs-expansions
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-expansions/data.php';
require_once __DIR__ . '/hs-expansions/render.php';
require_once __DIR__ . '/hs-expansions/page.php';
require_once __DIR__ . '/hs-expansions/seo.php';

HS_Expansions_Page::register();
