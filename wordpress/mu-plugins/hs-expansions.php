<?php
/**
 * Plugin Name: HS Expansions
 * Description: Страницы /expansions/ (все дополнения, приключения и мини-наборы Hearthstone по годам) и /battleground/seasons/ (сезоны Полей сражений): арт, логотип, дата, ссылка на метку. Также даёт меткам этих наборов и сезонов свой арт в шапке.
 * Version: 1.0.0
 * Text Domain: hs-expansions
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-expansions/data.php';
require_once __DIR__ . '/hs-expansions/seasons.php';
require_once __DIR__ . '/hs-expansions/band.php';
require_once __DIR__ . '/hs-expansions/render.php';
require_once __DIR__ . '/hs-expansions/page.php';
require_once __DIR__ . '/hs-expansions/seo.php';

HS_Expansions_Page::register();
HS_Expansions_Band::register();
