<?php
/**
 * Plugin Name: HS Manacost About
 * Description: Страница «О нас»: шорткод [hs_about] с живыми цифрами сайта, разделами, авторами, соцсетями и контактами.
 * Version: 1.0.0
 * Text Domain: hs-manacost-about
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-about/stats.php';
require_once __DIR__ . '/hs-manacost-about/render.php';

HS_About_Stats::register();
HS_About_Render::register();
