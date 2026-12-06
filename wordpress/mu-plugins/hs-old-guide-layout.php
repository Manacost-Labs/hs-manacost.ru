<?php
/**
 * Plugin Name: HS Old Guide Layout & Deck Copy
 * Description: Оформление перенесённых архивных гайдов (.hsog) и кнопка копирования кода колоды [hs_deck_copy].
 * Version: 1.0.0
 * Text Domain: hs-old-guide-layout
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-old-guide-layout/render.php';

HS_Old_Guide_Layout::register();
