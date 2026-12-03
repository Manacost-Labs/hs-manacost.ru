<?php
/*
Plugin Name: Koloda Content Shortcodes
Description: Шорткоды [table] и [khs_poll] для статей, перенесённых с kolodahearthstone.com. Модули взяты без изменений из KolodaHearthstone: Shortcodes; баннеры и спойлеры на hs-manacost.ru уже дают wp-kolodahearthstone-banner и wp-kolodahearthstone-spoilers.
Version: 1.0.0
Author: Manacost Labs
*/

if (!defined('ABSPATH')) exit;

if (!defined('KHSH_PLUGIN_DIR')) {
    define('KHSH_PLUGIN_DIR', plugin_dir_path(__FILE__));
    define('KHSH_PLUGIN_URL', plugins_url('', __FILE__));
}

require_once __DIR__ . '/modules/tables/tables.php';
require_once __DIR__ . '/modules/polls/polls.php';
