<?php
/*
Plugin Name: Koloda VIP Locker
Description: Шорткод [vip_locker] для VIP-статей, перенесённых с kolodahearthstone.com: код доступа, одноразовые ссылки бота, статистика разблокировок. Перенесён из KolodaHearthstone Locker без модулей главной страницы Koloda; SEO-вывод отдан IndexPilot.
Version: 4.0.6
Author: Manacost Labs
*/

if (!defined('ABSPATH')) {
    exit;
}

// ==========================================
// КОНСТАНТЫ
// ==========================================

define('SVL_VERSION', '4.0.6');
define('SVL_TELEGRAM_URL', 'https://t.me/manacost_ru');
define('SVL_AUTH_BOT_URL', 'https://t.me/kolodahearthstoneauthbot');
define('SVL_BOOSTY_URL', 'https://boosty.to/kolodahearthstone');

// Подключаем SEO модуль и Pro-фичи
require_once __DIR__ . '/svl-seo.php';
require_once __DIR__ . '/svl-pro.php';
require_once __DIR__ . '/svl-geo.php';
require_once __DIR__ . '/svl-magic.php';
require_once __DIR__ . '/svl-block.php';
require_once __DIR__ . '/svl-bot.php';
require_once __DIR__ . '/svl-public-api.php';
require_once __DIR__ . '/svl-unlock.php';

register_activation_hook(__FILE__, 'svl_activate');
function svl_activate() {
    if (function_exists('svl_seo_activate')) svl_seo_activate();
    if (function_exists('svl_pro_install_tables')) svl_pro_install_tables();
    update_option('svl_pro_rewrite_flushed', '0');
    flush_rewrite_rules(false);
}

// ==========================================
// 0. HELPERS
// ==========================================

/**
 * Определяем URL баннера.
 * Приоритет: атрибут image → файл wallpaper.{jpg,jpeg,png,webp,gif} в папке плагина → ''.
 */
function svl_resolve_banner_url($explicit = '') {
    if (!empty($explicit)) {
        return esc_url_raw($explicit);
    }
    $dir = plugin_dir_path(__FILE__);
    $url = plugin_dir_url(__FILE__);
    foreach (array('jpg','jpeg','png','webp','gif') as $ext) {
        if (file_exists($dir . 'wallpaper.' . $ext)) {
            return $url . 'wallpaper.' . $ext;
        }
    }
    return '';
}

/**
 * Резолвим URL гирлянды.
 * Приоритет: атрибут shortcode → garland.png/jpg/webp в папке плагина → SVG-фолбэк.
 */
function svl_resolve_garland_url($explicit = '') {
    if (!empty($explicit)) return esc_url_raw($explicit);
    $dir = plugin_dir_path(__FILE__);
    $url = plugin_dir_url(__FILE__);
    foreach (array('png','webp','jpg','jpeg','gif') as $ext) {
        if (file_exists($dir . 'garland.' . $ext)) return $url . 'garland.' . $ext;
    }
    return ''; // SVG-фолбэк через CSS background-image (data:)
}

/**
 * Inline SVG-фолбэк гирлянды (data URI).
 */
function svl_garland_svg_fallback() {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 80" preserveAspectRatio="xMidYMin meet">'
        . '<defs><linearGradient id="s" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#fde047"/><stop offset=".5" stop-color="#fbbf24"/><stop offset="1" stop-color="#f59e0b"/></linearGradient></defs>'
        . '<path d="M 0 8 Q 80 18 160 8 T 320 8" stroke="#7c3aed" stroke-width="2" fill="none"/>';
    $stars = array(
        array(20, 32), array(50, 24), array(80, 38), array(110, 28),
        array(140, 36), array(170, 22), array(200, 34), array(230, 28),
        array(260, 38), array(290, 26),
    );
    foreach ($stars as $s) {
        $x = $s[0]; $top = $s[1];
        $svg .= '<line x1="' . $x . '" y1="10" x2="' . $x . '" y2="' . $top . '" stroke="#7c3aed" stroke-width="1"/>';
        $cx = $x; $cy = $top + 12;
        // 5-конечная звезда
        $points = array();
        for ($i = 0; $i < 10; $i++) {
            $r = ($i % 2) ? 5 : 11;
            $a = -M_PI / 2 + $i * M_PI / 5;
            $points[] = round($cx + $r * cos($a), 1) . ',' . round($cy + $r * sin($a), 1);
        }
        $svg .= '<polygon points="' . implode(' ', $points) . '" fill="url(#s)" stroke="#d97706" stroke-width=".5"/>';
    }
    $svg .= '</svg>';
    return 'data:image/svg+xml;utf8,' . rawurlencode($svg);
}

/**
 * Подключаем frontend-стили (inline, чтобы не плодить файлов).
 */
function svl_enqueue_front_styles() {
    static $done = false;
    if ($done) return;
    $done = true;

    // Card look of the Koloda article redesign (only .svl-* rules).
    wp_enqueue_style(
        'svl-locker',
        plugin_dir_url(__FILE__) . 'assets/css/locker.css',
        array(),
        SVL_VERSION
    );

    $css = '
    .svl-wrapper { position: relative; clear: both; margin: 24px 0; }
    .svl-card {
        position: relative;
        background:
            radial-gradient(ellipse at top, rgba(255,255,255,.5), transparent 70%),
            linear-gradient(135deg, #fdf4dd 0%, #f5e8c2 50%, #ead7a5 100%);
        border: 3px solid #8b6332;
        border-radius: 18px;
        padding: 22px 26px;
        box-shadow:
            inset 0 1px 0 rgba(255,255,255,.6),
            inset 0 -1px 0 rgba(139,99,50,.2),
            0 2px 0 #6b4a26,
            0 8px 24px rgba(75,46,16,.25);
        max-width: 100%;
        overflow: visible;
        transition: box-shadow .3s, transform .3s;
    }
    /* Двойная рамка — золотистая внутренняя обводка */
    .svl-card::before {
        content: ""; position: absolute; inset: 4px;
        border: 1px solid rgba(217,165,89,.5);
        border-radius: 13px;
        pointer-events: none;
    }
    /* Декоративные уголки — золотые ромбы */
    .svl-card::after {
        content: "";
        position: absolute;
        top: -4px; left: -4px; right: -4px; bottom: -4px;
        border-radius: 22px;
        background:
            radial-gradient(circle at 12px 12px, #d4a447 0 4px, transparent 4px),
            radial-gradient(circle at calc(100% - 12px) 12px, #d4a447 0 4px, transparent 4px),
            radial-gradient(circle at 12px calc(100% - 12px), #d4a447 0 4px, transparent 4px),
            radial-gradient(circle at calc(100% - 12px) calc(100% - 12px), #d4a447 0 4px, transparent 4px);
        pointer-events: none;
        z-index: 1;
    }
    .svl-card:hover {
        box-shadow:
            inset 0 1px 0 rgba(255,255,255,.6),
            inset 0 -1px 0 rgba(139,99,50,.2),
            0 2px 0 #6b4a26,
            0 12px 32px rgba(75,46,16,.3);
    }
    .svl-card > * { position: relative; z-index: 2; }

    /* === ГИРЛЯНДА === висит ПОД карточкой, не на кнопках === */
    .svl-garland {
        position: absolute;
        left: -2px; right: -2px; bottom: -78px;
        height: 78px;
        background-repeat: repeat-x;
        background-position: center top;
        background-size: auto 100%;
        pointer-events: none;
        opacity: .98;
        animation: svlSway 5s ease-in-out infinite alternate;
        transform-origin: top center;
        filter: drop-shadow(0 2px 4px rgba(0,0,0,.15));
        z-index: 1;
        transition: opacity .25s;
    }
    /* Когда выпадающий список «Подписка» открыт — приглушаем гирлянду */
    .svl-wrapper.svl-dropdown-open .svl-garland {
        opacity: .15;
        filter: blur(1px) drop-shadow(0 2px 4px rgba(0,0,0,.1));
    }
    /* Поднимаем интерактивные элементы над гирляндой */
    .svl-card .svl-body,
    .svl-row,
    .svl-subscribe { position: relative; }
    .svl-card .svl-body { z-index: 10; }
    .svl-subscribe { z-index: 50; }
    @keyframes svlSway {
        0%   { transform: rotate(-0.5deg); }
        100% { transform: rotate(0.5deg); }
    }
    .svl-wrapper { padding-bottom: 80px; }
    .svl-wrapper.svl-is-unlocked .svl-garland { display: none; }

    /* === ЛОК-ИКОНКА И INPUT === */
    .svl-input-wrap {
        position: relative;
        margin-bottom: 12px;
    }
    .svl-lock-icon {
        position: absolute !important;
        left: 16px !important; top: 50% !important;
        transform: translateY(-50%) !important;
        width: 20px !important; height: 20px !important;
        color: #8b6332;
        opacity: .5;
        transition: opacity .2s, color .2s;
        pointer-events: none;
        z-index: 2;
    }
    .svl-input-wrap:focus-within .svl-lock-icon { opacity: 1; color: #c2570b; }
    /* Тряска замка при ошибке */
    .svl-input-wrap.svl-shake .svl-lock-icon {
        color: #d63638 !important;
        opacity: 1 !important;
        animation: svlLockShake .6s cubic-bezier(.36,.07,.19,.97);
    }
    @keyframes svlLockShake {
        0%, 100% { transform: translateY(-50%) rotate(0deg) scale(1); }
        15% { transform: translateY(-50%) rotate(-18deg) scale(1.15); }
        30% { transform: translateY(-50%) rotate(15deg) scale(1.1); }
        45% { transform: translateY(-50%) rotate(-12deg) scale(1.12); }
        60% { transform: translateY(-50%) rotate(8deg) scale(1.08); }
        75% { transform: translateY(-50%) rotate(-4deg) scale(1.05); }
        90% { transform: translateY(-55%) rotate(2deg) scale(1.02); }
    }

    /* === КНОПКА «Почему платный сайт?» === */
    .svl-why {
        margin: 0 0 16px;
        background: rgba(255,251,235,.6);
        border: 1px solid rgba(217,119,6,.25);
        border-radius: 10px;
        overflow: hidden;
        transition: border-color .2s, background .2s;
    }
    .svl-why[open] { background: rgba(255,251,235,.9); border-color: rgba(217,119,6,.5); }
    .svl-why summary {
        padding: 10px 16px;
        font-size: 13px;
        font-weight: 600;
        color: #92400e;
        cursor: pointer;
        list-style: none;
        user-select: none;
        transition: color .15s;
        display: flex;
        align-items: center;
        gap: 6px;
    }
    .svl-why summary::-webkit-details-marker { display: none; }
    .svl-why summary::after {
        content: "▼";
        margin-left: auto;
        font-size: 10px;
        opacity: .5;
        transition: transform .25s;
    }
    .svl-why[open] summary::after { transform: rotate(180deg); }
    .svl-why summary:hover { color: #c2410c; }
    .svl-why-body {
        padding: 4px 18px 16px;
        font-size: 14px;
        line-height: 1.65;
        color: #5c4023;
        animation: svlSlideDown .3s ease-out;
    }
    .svl-why-body p { margin: 0 0 10px; }
    .svl-why-body p:last-child { margin: 0; }
    .svl-why-body strong { color: #92400e; }
    .svl-why-thanks {
        margin-top: 12px !important;
        padding-top: 12px;
        border-top: 1px dashed rgba(217,119,6,.3);
        text-align: center;
        font-size: 14px;
        color: #92400e !important;
    }

    /* === СЧЁТЧИК "уже разблокировали" === */
    .svl-social-proof {
        margin-top: 10px;
        padding: 8px 14px;
        background: linear-gradient(135deg, #fef3c7, #fde68a);
        border-radius: 99px;
        font-size: 13px;
        color: #78350f;
        text-align: center;
        animation: svlPulseSoft 2.5s ease-in-out infinite;
    }
    .svl-social-proof strong { color: #92400e; font-weight: 700; }
    @keyframes svlPulseSoft {
        0%, 100% { box-shadow: 0 0 0 0 rgba(217,119,6,.15); }
        50%      { box-shadow: 0 0 0 6px rgba(217,119,6,0); }
    }

    /* === Бейдж magic-link === */
    .svl-magic-badge {
        display: inline-flex; align-items: center; gap: 6px;
        margin: 0 0 12px;
        padding: 8px 14px;
        background: linear-gradient(135deg, #ddd6fe, #c4b5fd);
        color: #5b21b6;
        border-radius: 99px;
        font-size: 13px;
        font-weight: 600;
        animation: svlSlideDown .4s ease-out;
    }
    .svl-input-len {
        position: absolute;
        right: 14px; top: 50%; transform: translateY(-50%);
        font-size: 11px;
        color: #9ca3af;
        font-family: ui-monospace, SFMono-Regular, monospace;
        opacity: 0;
        transition: opacity .2s;
    }
    .svl-input-wrap.has-value .svl-input-len { opacity: 1; }
    .svl-banner {
        width: 100%;
        border-radius: 12px;
        overflow: hidden;
        margin-bottom: 18px;
        line-height: 0;
        border: 2px solid #8b6332;
        box-shadow:
            inset 0 0 0 1px rgba(217,165,89,.5),
            0 4px 12px rgba(75,46,16,.2);
        position: relative;
    }
    .svl-banner img {
        width: 100%;
        height: auto;
        display: block;
        object-fit: cover;
    }
    .svl-body { padding: 4px 2px 8px; }
    .svl-message {
        margin: 0 0 18px;
        font-weight: 600;
        font-size: 16px;
        line-height: 1.55;
        color: #3d2817;
        text-shadow: 0 1px 0 rgba(255,255,255,.4);
    }
    .svl-row {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        align-items: stretch;
    }
    .svl-wrapper .svl-input {
        width: 100%;
        box-sizing: border-box;
        padding: 16px 56px 16px 50px !important;
        border: 2px solid #c8b58a;
        border-radius: 10px;
        background: linear-gradient(180deg, #fffaf0 0%, #fdf4dd 100%);
        font-size: 18px;
        font-weight: 500;
        font-family: ui-monospace, SFMono-Regular, "Cascadia Code", Consolas, monospace;
        color: #3d2817;
        outline: none;
        letter-spacing: .5px;
        transition: border-color .2s, box-shadow .2s, transform .15s;
        box-shadow: inset 0 1px 3px rgba(139,99,50,.15);
    }
    .svl-input::placeholder { font-family: -apple-system, system-ui, sans-serif; font-weight: 400; color: #b8a47a; letter-spacing: 0; }
    .svl-input:hover { border-color: #a08552; }
    .svl-input:focus {
        border-color: #d97706;
        box-shadow: 0 0 0 4px rgba(217,119,6,.2), inset 0 1px 3px rgba(139,99,50,.1);
        transform: translateY(-1px);
        background: #fffdf7;
    }
    .svl-input.svl-error-state { border-color: #d63638; box-shadow: 0 0 0 4px rgba(214,54,56,.18), inset 0 1px 3px rgba(214,54,56,.1); }
    .svl-btn {
        position: relative;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 13px 24px;
        font-size: 15px;
        font-weight: 600;
        line-height: 1;
        border: 0;
        border-radius: 10px;
        cursor: pointer;
        transition: background-color .2s, transform .15s, box-shadow .2s;
        text-decoration: none;
        white-space: nowrap;
        gap: 6px;
    }
    .svl-btn-primary {
        background: linear-gradient(180deg, #e89742 0%, #d97706 50%, #b45309 100%);
        color: #fff;
        text-shadow: 0 1px 1px rgba(75,46,16,.4);
        border: 1px solid #8b4d10;
        box-shadow:
            inset 0 1px 0 rgba(255,255,255,.3),
            inset 0 -1px 0 rgba(75,46,16,.3),
            0 2px 0 #6b3a08,
            0 4px 12px rgba(180,83,9,.4);
    }
    .svl-btn-primary:hover {
        background: linear-gradient(180deg, #f5a649 0%, #e07a1f 50%, #c2570b 100%);
        color: #fff;
        transform: translateY(-1px);
        box-shadow:
            inset 0 1px 0 rgba(255,255,255,.3),
            inset 0 -1px 0 rgba(75,46,16,.3),
            0 3px 0 #6b3a08,
            0 6px 18px rgba(180,83,9,.5);
    }
    .svl-btn-primary:active { transform: translateY(1px); box-shadow: inset 0 1px 0 rgba(255,255,255,.3), 0 1px 0 #6b3a08, 0 2px 6px rgba(180,83,9,.4); }
    .svl-btn-submit { flex: 1 1 auto; min-width: 180px; }
    .svl-btn.is-loading .svl-btn-label { opacity: .4; }
    .svl-btn-loader {
        position: absolute;
        width: 18px; height: 18px;
        border: 2px solid rgba(255,255,255,.3);
        border-top-color: #fff;
        border-radius: 50%;
        opacity: 0;
        animation: svlSpin .7s linear infinite;
    }
    .svl-btn.is-loading .svl-btn-loader { opacity: 1; }
    @keyframes svlSpin { to { transform: rotate(360deg); } }
    .svl-subscribe { position: relative; display: inline-block; }
    .svl-caret { margin-left: 6px; font-size: 12px; }
    .svl-sub-menu {
        display: none;
        position: absolute;
        top: calc(100% + 8px);
        left: 0;
        min-width: 220px;
        background: linear-gradient(180deg, #fffaf0 0%, #f5e8c2 100%);
        border: 2px solid #8b6332;
        border-radius: 10px;
        box-shadow:
            inset 0 1px 0 rgba(255,255,255,.6),
            0 8px 24px rgba(75,46,16,.3);
        z-index: 100000;
        overflow: hidden;
        isolation: isolate;
    }
    .svl-sub-item {
        display: block;
        padding: 13px 18px;
        text-decoration: none;
        color: #3d2817;
        font-weight: 600;
        border-bottom: 1px solid rgba(139,99,50,.25);
        transition: background-color .15s, padding-left .15s;
    }
    .svl-sub-item:last-child { border-bottom: 0; }
    .svl-sub-item:hover { background: rgba(217,119,6,.12); padding-left: 22px; }
    .svl-sub-tg { color: #0088cc; }
    .svl-sub-boosty { color: #f15f2c; }
    .svl-error {
        display: none;
        margin-top: 14px;
        padding: 10px 14px;
        background: #fef2f2;
        color: #b91c1c;
        border-radius: 8px;
        border-left: 3px solid #d63638;
        font-weight: 500;
        font-size: 14px;
        animation: svlSlideDown .25s ease-out;
    }
    @keyframes svlSlideDown { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: translateY(0); } }

    /* === SUCCESS-АНИМАЦИЯ === */
    .svl-success {
        display: none;
        margin-top: 14px;
        padding: 12px 16px;
        background: linear-gradient(135deg, #ecfdf5, #d1fae5);
        color: #065f46;
        border-radius: 10px;
        align-items: center;
        gap: 12px;
        font-weight: 600;
        font-size: 15px;
        animation: svlSlideDown .3s ease-out;
    }
    .svl-success.show { display: flex; }
    .svl-success svg circle { stroke-dasharray: 151; stroke-dashoffset: 151; animation: svlDraw .5s .1s forwards ease-out; }
    .svl-success svg path { stroke-dasharray: 60; stroke-dashoffset: 60; animation: svlDraw .4s .5s forwards ease-out; }
    @keyframes svlDraw { to { stroke-dashoffset: 0; } }

    /* === SPARKLES === */
    .svl-sparkles { position: absolute; pointer-events: none; inset: 0; overflow: visible; }
    .svl-sparkle {
        position: absolute;
        font-size: 20px;
        opacity: 0;
        animation: svlSparkle 1.2s ease-out forwards;
    }
    @keyframes svlSparkle {
        0%   { opacity: 0; transform: translate(0,0) scale(.3) rotate(0deg); }
        20%  { opacity: 1; }
        100% { opacity: 0; transform: translate(var(--svl-tx, 60px), var(--svl-ty, -80px)) scale(1.2) rotate(180deg); }
    }
    .svl-content-protector { transition: opacity .5s; }
    .svl-public-teaser {
        margin: 0 auto 16px;
        padding: 14px 18px;
        background: linear-gradient(135deg, #fffaf0, #fdf4dd);
        border-left: 4px solid #d97706;
        border-radius: 0 8px 8px 0;
        font-size: 15px;
        line-height: 1.6;
        color: #3d2817;
        box-shadow: 0 2px 6px rgba(75,46,16,.08);
    }
    .svl-public-teaser p { margin: 0 0 10px; }
    .svl-public-teaser p:last-child { margin: 0; }
    .svl-wrapper.svl-is-unlocked .svl-public-teaser { display: none; }
    @media (max-width: 520px) {
        .svl-row { flex-direction: column; }
        .svl-subscribe, .svl-subscribe .svl-sub-toggle { width: 100%; }
        .svl-sub-menu { left: 0; right: 0; }
    }
    ';
    wp_register_style('svl-front', false, array(), SVL_VERSION);
    wp_enqueue_style('svl-front');
    wp_add_inline_style('svl-front', $css);
    if (function_exists('svl_pro_theme_css')) {
        wp_add_inline_style('svl-front', svl_pro_theme_css());
    }
}

// ==========================================
// 1. АДМИНКА: меню, тема, страницы, виджет
// ==========================================

// --- Опции плагина (URL подписок, дефолтный код/сообщение/баннер) ---

function svl_default_options() {
    return array(
        'svl_telegram_url'    => SVL_TELEGRAM_URL,
        'svl_boosty_url'      => SVL_BOOSTY_URL,
        'svl_default_code'    => '12345',
        'svl_default_message' => 'Этот материал доступен нашим платным подписчикам на Tribute и Boosty. Ваша поддержка помогает сайту развиваться и создавать для вас еще больше качественного контента. Спасибо!',
        'svl_default_banner'  => '',
        'svl_cookie_days'     => 7,
        'svl_theme'           => 'cream',
        'svl_garland_enabled' => 1,
        'svl_geo_external'    => 0,
    );
}
function svl_opt($k) {
    $defs = svl_default_options();
    return get_option($k, isset($defs[$k]) ? $defs[$k] : '');
}

// Активация: дефолты для опций самого замка (SEO-опции инициализирует свой модуль)
add_action('admin_init', 'svl_seed_options');
function svl_seed_options() {
    foreach (svl_default_options() as $k => $v) add_option($k, $v);
}

// --- Экраны wp-admin: меню «VIP», статистика, ссылки доступа, Telegram-бот, настройки ---

if (is_admin()) {
    require_once __DIR__ . '/admin/admin.php';
}

// ==========================================
// 2. ПРИВЯЗКИ КОДОВ К СТАТЬЯМ (для экрана «Статистика»)
// ==========================================

function svl_scan_shortcode_mappings() {
    global $wpdb;

    $statuses = array('publish','draft','private','future','pending');
    $types_excluded = array('revision','attachment','nav_menu_item');

    // 1) Все посты, упоминающие [vip_locker (включая wp_block — reusable blocks)
    $rows = $wpdb->get_results("
        SELECT ID, post_content, post_type FROM {$wpdb->posts}
        WHERE post_status IN ('publish','draft','private','future','pending','inherit')
          AND post_type NOT IN ('revision','attachment','nav_menu_item')
          AND post_content LIKE '%[vip_locker%'
    ");

    $map = array();
    $reusable_codes = array(); // ref_block_id => array(codes)

    // Используем официальный WP shortcode parser — он надёжнее regex
    $pattern = get_shortcode_regex(array('vip_locker'));

    $extract_codes = function ($content) use ($pattern) {
        $codes = array();
        // Декодируем HTML-сущности (на случай если редактор сохранил &quot; вместо ")
        $variants = array($content, html_entity_decode($content, ENT_QUOTES | ENT_HTML5));
        foreach ($variants as $variant) {
            if (preg_match_all('/' . $pattern . '/', $variant, $matches)) {
                if (!empty($matches[3])) {
                    foreach ($matches[3] as $attr_str) {
                        $atts = shortcode_parse_atts($attr_str);
                        if (!empty($atts['code'])) {
                            $code = trim($atts['code']);
                            if ($code !== '') $codes[$code] = true;
                        }
                    }
                }
            }
        }
        // Fallback regex — если стандартный парсер не сработал
        if (empty($codes)) {
            foreach ($variants as $variant) {
                if (preg_match_all('/\[vip_locker\b[^\]]*?\bcode\s*=\s*(?:(["\'])(.*?)\1|([^\s\]\'"]+))/iu', $variant, $m)) {
                    $list = array();
                    foreach ($m[2] as $i => $v) {
                        $list[] = $v !== '' ? $v : ($m[3][$i] ?? '');
                    }
                    foreach ($list as $code) {
                        $code = trim($code);
                        if ($code !== '') $codes[$code] = true;
                    }
                }
            }
        }
        return array_keys($codes);
    };

    foreach ($rows as $r) {
        $codes = $extract_codes($r->post_content);
        if (empty($codes)) continue;

        if ($r->post_type === 'wp_block') {
            // Reusable block — запоминаем коды, привяжем к статьям-референтам ниже
            $reusable_codes[(int) $r->ID] = $codes;
        } else {
            foreach ($codes as $code) {
                if (!isset($map[$code])) $map[$code] = array();
                if (!in_array($r->ID, $map[$code], true)) $map[$code][] = $r->ID;
            }
        }
    }

    // 2) Reusable blocks: ищем все посты, использующие эти блоки через "ref":N
    if (!empty($reusable_codes)) {
        foreach ($reusable_codes as $block_id => $codes) {
            $like1 = '%"ref":' . intval($block_id) . '%';
            $like2 = '%"ref":' . intval($block_id) . ',%';
            $referrers = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_status IN ('publish','draft','private','future','pending')
                   AND post_type NOT IN ('revision','attachment','nav_menu_item','wp_block')
                   AND (post_content LIKE %s OR post_content LIKE %s)",
                $like1, $like2
            ));
            foreach ($referrers as $rid) {
                $rid = (int) $rid;
                foreach ($codes as $code) {
                    if (!isset($map[$code])) $map[$code] = array();
                    if (!in_array($rid, $map[$code], true)) $map[$code][] = $rid;
                }
            }
        }
    }

    // 3) Применяем кап на 50 статей на код
    foreach ($map as $code => $arr) {
        if (count($arr) > 50) $map[$code] = array_slice($arr, -50);
    }

    update_option('svl_code_posts', $map, false);
    update_option('svl_code_posts_scanned_at', time(), false);
    return $map;
}

// ==========================================
// 2. ШОРТКОД (С БУФЕРИЗАЦИЕЙ)
// ==========================================

/**
 * Print the locker styles in <head> on articles that contain a locker, so the
 * card does not flash unstyled before the footer styles arrive.
 */
add_action('wp_enqueue_scripts', 'svl_enqueue_styles_for_locked_post');
function svl_enqueue_styles_for_locked_post() {
    if (!is_singular()) return;
    $content = (string) get_post_field('post_content', get_queried_object_id());
    if (has_shortcode($content, 'vip_locker')) {
        svl_enqueue_front_styles();
    }
}

/**
 * Lockers are numbered per render of a post's content, so a second render in
 * the same request (theme modules, article versions) does not shift the
 * numbers the unlock endpoint relies on.
 */
add_filter('the_content', 'svl_reset_locker_counter', 0);
function svl_reset_locker_counter($content) {
    unset($GLOBALS['svl_locker_counter'][(int) get_the_ID()]);
    return $content;
}

add_shortcode('vip_locker', 'svl_render_locker');

function svl_render_locker($atts, $content = null) {
    $atts = shortcode_atts(array(
        'code'      => svl_opt('svl_default_code')    ?: '12345',
        'image'     => svl_opt('svl_default_banner')  ?: '',
        'message'   => svl_opt('svl_default_message') ?: 'Этот материал доступен подписчикам.',
        'teaser'    => '', // Публичный тизер (виден краулерам и пользователям)
        'seo_title' => '', // Override SEO title
        'seo_desc'  => '', // Override meta description
        'keywords'  => '', // Keywords
        'theme'     => svl_opt('svl_theme') ?: 'cream',
        'garland'   => svl_opt('svl_garland_enabled') ? '1' : '1', // 1 — показывать, 0 — нет
        'garland_url' => '', // переопределение URL гирлянды
    ), $atts);
    // Безопасность темы: только из белого списка
    $valid_themes = array_keys(svl_pro_themes());
    $theme = in_array($atts['theme'], $valid_themes, true) ? $atts['theme'] : 'cream';
    $show_garland = (string) $atts['garland'] !== '0' && (string) $atts['garland'] !== 'false';
    $garland_url = $show_garland ? svl_resolve_garland_url($atts['garland_url']) : '';
    if ($show_garland && !$garland_url) $garland_url = svl_garland_svg_fallback();

    // Регистрируем данные панели в SEO-модуле (для контекста и paywall разметки)
    if (function_exists('svl_seo_register_panel')) {
        svl_seo_register_panel(array(
            'teaser'    => $atts['teaser'],
            'seo_title' => $atts['seo_title'],
            'seo_desc'  => $atts['seo_desc'],
            'keywords'  => $atts['keywords'],
        ));
    }

    $correct_code = trim($atts['code']);
    $locker_id    = uniqid('vip_');
    $GLOBALS['svl_locker_rendered'] = true;
    // Position of this locker in its post; the unlock endpoint finds it by it.
    $locker_post  = (int) get_the_ID();
    $locker_index = isset($GLOBALS['svl_locker_counter'][$locker_post]) ? $GLOBALS['svl_locker_counter'][$locker_post] + 1 : 0;
    $GLOBALS['svl_locker_counter'][$locker_post] = $locker_index;

    // Регистрируем связь "код → ID статьи" для статистики
    $current_post_id = 0;
    if (is_singular()) {
        $current_post_id = (int) get_the_ID();
        if ($current_post_id && $correct_code) {
            $map = get_option('svl_code_posts', array());
            $key = $correct_code;
            if (!isset($map[$key]) || !is_array($map[$key])) $map[$key] = array();
            if (!in_array($current_post_id, $map[$key], true)) {
                $map[$key][] = $current_post_id;
                if (count($map[$key]) > 50) $map[$key] = array_slice($map[$key], -50);
                update_option('svl_code_posts', $map, false);
            }
        }
    }

    // Подключаем JS/CSS
    wp_enqueue_script('jquery');
    svl_enqueue_front_styles();

    $ui_asset_url = plugin_dir_url(__FILE__) . 'assets/img/';

    // --- НАЧАЛО БУФЕРИЗАЦИИ ---
    // Это решает проблему "выпадающих" шорткодов, которые делают echo.
    // Также прогоняем контент через фильтры the_content (без wpautop/shortcode-unautop повторно),
    // чтобы плагины вроде Simple Lightbox успели добавить свои классы/атрибуты к ссылкам и картинкам.
    // hs-manacost.ru: the locked part is rendered here only so that shortcodes
    // inside it (decks, tabs, tooltips) enqueue their CSS/JS on this page. The
    // output is discarded: the text is served by POST /wp-json/svl/v1/unlock
    // after the server checks the code or the signed access grant.
    $svl_ob_level = ob_get_level();
    ob_start();
    echo do_shortcode($content);
    while (ob_get_level() > $svl_ob_level) {
        ob_end_clean(); // also drops buffers a nested shortcode left open
    }
    // --- КОНЕЦ БУФЕРИЗАЦИИ ---

    $nonce = wp_create_nonce('svl_track_stat');


    // Публичный тизер для индексации
    $teaser_html = '';
    if (!empty($atts['teaser'])) {
        $teaser_html = '<div class="svl-public-teaser" itemprop="description">' . wp_kses_post(wpautop($atts['teaser'])) . '</div>';
    }

    ob_start();
    ?>
    <div class="svl-wrapper svl-theme-<?php echo esc_attr($theme); ?>" id="<?php echo esc_attr($locker_id); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-post-id="<?php echo esc_attr($locker_post); ?>" data-index="<?php echo esc_attr($locker_index); ?>">
        <input type="text" name="vip_check" tabindex="-1" autocomplete="off" style="position:absolute; left:-9999px; opacity:0; pointer-events:none;" aria-hidden="true">

        <?php echo $teaser_html; ?>

        <div class="svl-form-container svl-card">
            <div class="svl-body">
                <div class="svl-paywall-heading">
                    <span class="svl-paywall-heading-icon" aria-hidden="true">
                        <img src="<?php echo esc_url($ui_asset_url . 'subscription-shield.svg'); ?>" alt="">
                    </span>
                    <div>
                        <p class="svl-paywall-kicker">Доступ по подписке</p>
                        <p class="svl-message">Статья доступна на Boosty и Tribute</p>
                        <p class="svl-paywall-note">Ваша поддержка помогает выпускать новые гайды и мета-отчёты.</p>
                    </div>
                </div>

                <a
                    class="svl-bot-login"
                    href="<?php echo esc_url(SVL_AUTH_BOT_URL); ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <span class="svl-brand-icon svl-brand-icon-telegram" aria-hidden="true">
                        <img src="<?php echo esc_url($ui_asset_url . 'telegram.svg'); ?>" alt="">
                    </span>
                    <span class="svl-bot-login-copy">
                        <strong>Войти через Telegram</strong>
                        <small>Бот автоматически откроет доступ к статье</small>
                    </span>
                    <span class="svl-bot-login-arrow" aria-hidden="true">→</span>
                </a>

                <?php $bo = svl_opt('svl_boosty_url') ?: SVL_BOOSTY_URL; ?>
                <a
                    href="<?php echo esc_url($bo); ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="svl-subscribe-cta"
                >
                    <img
                        src="<?php echo esc_url($ui_asset_url . 'subscribe-cta.png'); ?>"
                        alt="Оформить подписку"
                        width="365"
                        height="71"
                    >
                </a>

                <div class="svl-code-panel">
                    <div class="svl-code-panel-heading">
                        <span class="svl-code-panel-icon" aria-hidden="true">
                            <img src="<?php echo esc_url($ui_asset_url . 'key-round.svg'); ?>" alt="">
                        </span>
                        <span>Есть код доступа?</span>
                    </div>

                    <div class="svl-code-panel-body">
                        <div class="svl-input-wrap">
                            <svg class="svl-lock-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">
                            <path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm0 2a3 3 0 0 1 3 3v3H9V7a3 3 0 0 1 3-3zm0 9a2 2 0 0 1 1 3.732V18a1 1 0 1 1-2 0v-1.268A2 2 0 0 1 12 13z"/>
                            </svg>
                            <input type="text" class="svl-input" placeholder="Введите код доступа" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="Код доступа">
                            <span class="svl-input-len" aria-hidden="true"></span>
                        </div>

                        <div class="svl-row">
                            <button type="button" class="svl-btn svl-btn-primary svl-btn-submit">
                                <span class="svl-btn-label">Разблокировать статью</span>
                                <span class="svl-btn-loader" aria-hidden="true"></span>
                            </button>
                        </div>
                    </div>
                </div>

                <details class="svl-why">
                    <summary>
                        <span class="svl-why-icon" aria-hidden="true">
                            <img src="<?php echo esc_url($ui_asset_url . 'info.svg'); ?>" alt="">
                        </span>
                        <span>Почему нужна платная подписка?</span>
                    </summary>
                    <div class="svl-why-body">
                        <p>Подписка помогает команде выпускать <strong>гайды, мета-отчёты и новости</strong>, искать сильные колоды и поддерживать русскоязычное сообщество Hearthstone.</p>
                        <p class="svl-why-thanks">Спасибо, что помогаете проекту развиваться.</p>
                    </div>
                </details>

                <?php
                // Социальное доказательство — счётчик разблокировок (показываем только если ≥ 5)
                $stats_arr = get_option('svl_locker_stats', array());
                $unlock_cnt = isset($stats_arr[$correct_code]) ? intval($stats_arr[$correct_code]) : 0;
                if ($unlock_cnt >= 5): ?>
                    <div class="svl-social-proof">
                        <span class="svl-social-proof-icon" aria-hidden="true">
                            <img src="<?php echo esc_url($ui_asset_url . 'users-round.svg'); ?>" alt="">
                        </span>
                        <span>Уже разблокировали <strong><?php echo number_format_i18n($unlock_cnt); ?></strong> <?php
                            $n10 = $unlock_cnt % 10; $n100 = $unlock_cnt % 100;
                            if ($n10 === 1 && $n100 !== 11) echo 'человек';
                            elseif ($n10 >= 2 && $n10 <= 4 && ($n100 < 12 || $n100 > 14)) echo 'человека';
                            else echo 'человек';
                        ?></span>
                    </div>
                <?php endif; ?>

                <div class="svl-error" role="alert">⚠️ Неверный код. Проверьте правильность ввода.</div>
                <div class="svl-success" role="status" aria-hidden="true">
                    <svg viewBox="0 0 52 52" width="40" height="40"><circle cx="26" cy="26" r="24" fill="none" stroke="#10b981" stroke-width="3"/><path d="M14 27l8 8 16-18" fill="none" stroke="#10b981" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    <span>Доступ открыт!</span>
                </div>
                <div class="svl-sparkles" aria-hidden="true"></div>
            </div>

            <?php if ($show_garland && $garland_url): ?>
                <div class="svl-garland" role="presentation" style="background-image: url('<?php echo esc_url($garland_url); ?>');"></div>
            <?php endif; ?>
        </div>

        <div class="svl-content-protector" style="display: none !important;">
            <div class="svl-inner-content"></div>
        </div>

    </div>
    <?php
    return ob_get_clean();
}

// ==========================================
// 3. JAVASCRIPT & AJAX
// ==========================================

add_action('wp_footer', 'svl_footer_scripts');

function svl_footer_scripts() {
    // hs-manacost.ru: ~17 KB of inline script is needed only where a locker was rendered.
    if (empty($GLOBALS['svl_locker_rendered'])) {
        return;
    }
    ?>
    <script type="text/javascript">
    document.addEventListener("DOMContentLoaded", function() {
        var ajaxUrl = "<?php echo esc_url_raw(admin_url('admin-ajax.php')); ?>";
        var unlockUrl = "<?php echo esc_url_raw(rest_url('svl/v1/unlock')); ?>";

        // Находим все локеры
        var lockers = document.querySelectorAll('.svl-wrapper');

        lockers.forEach(function(locker) {
            var nonce       = locker.getAttribute('data-nonce') || '';
            var postId      = locker.getAttribute('data-post-id') || '0';
            var lockerIndex = locker.getAttribute('data-index') || '0';

            var input            = locker.querySelector('.svl-input');
            var inputWrap        = locker.querySelector('.svl-input-wrap');
            var lenIndicator     = locker.querySelector('.svl-input-len');
            var btn              = locker.querySelector('.svl-btn-submit') || locker.querySelector('.svl-btn');
            var errorMsg         = locker.querySelector('.svl-error');
            var successMsg      = locker.querySelector('.svl-success');
            var sparkleEl       = locker.querySelector('.svl-sparkles');
            var formContainer    = locker.querySelector('.svl-form-container');
            var contentContainer = locker.querySelector('.svl-content-protector');

            // Авто-чистка при paste и при вводе
            input.addEventListener('paste', function(){
                setTimeout(function(){ input.value = input.value.trim(); updateLen(); }, 0);
            });
            function updateLen(){
                var v = input.value;
                if (lenIndicator) lenIndicator.textContent = v.length ? v.length : '';
                if (inputWrap) inputWrap.classList.toggle('has-value', v.length > 0);
                input.classList.remove('svl-error-state');
                if (errorMsg) errorMsg.style.display = 'none';
            }
            input.addEventListener('input', updateLen);
            updateLen();

            // --- Подписка: выпадающий список ---
            var subToggle = locker.querySelector('.svl-sub-toggle');
            var subMenu   = locker.querySelector('.svl-sub-menu');
            if (subToggle && subMenu) {
                subToggle.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var isOpen = subMenu.style.display === 'block';
                    // Закрываем все открытые меню и снимаем класс с wrapper'ов
                    document.querySelectorAll('.svl-sub-menu').forEach(function(m){ m.style.display = 'none'; });
                    document.querySelectorAll('.svl-sub-toggle').forEach(function(t){ t.setAttribute('aria-expanded','false'); });
                    document.querySelectorAll('.svl-wrapper.svl-dropdown-open').forEach(function(w){ w.classList.remove('svl-dropdown-open'); });
                    if (!isOpen) {
                        subMenu.style.display = 'block';
                        subToggle.setAttribute('aria-expanded', 'true');
                        locker.classList.add('svl-dropdown-open');
                    }
                });
            }

            // 1. A visitor with a signed access grant gets the text from the server.
            //    The readable hint cookie only saves a request for everyone else.
            if (getCookie('svl_has_access')) {
                requestUnlock('', function(res) {
                    if (res && res.ok) { unlockContent(res.html); }
                });
            }

            // 2. Обработчики событий
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                checkCode();
            });

            input.addEventListener("keypress", function(event) {
                if (event.key === "Enter") {
                    event.preventDefault();
                    checkCode();
                }
            });

            function spawnSparkles() {
                if (!sparkleEl) return;
                var icons = ['✨', '⭐', '🌟', '💫', '✨'];
                for (var i = 0; i < 12; i++) {
                    var s = document.createElement('span');
                    s.className = 'svl-sparkle';
                    s.textContent = icons[Math.floor(Math.random() * icons.length)];
                    var angle = (Math.PI * 2) * (i / 12) + Math.random() * 0.4;
                    var dist = 80 + Math.random() * 60;
                    s.style.left = (50 + Math.random() * 10 - 5) + '%';
                    s.style.top = (40 + Math.random() * 20) + '%';
                    s.style.setProperty('--svl-tx', Math.cos(angle) * dist + 'px');
                    s.style.setProperty('--svl-ty', Math.sin(angle) * dist + 'px');
                    s.style.animationDelay = (Math.random() * 0.2) + 's';
                    sparkleEl.appendChild(s);
                    setTimeout((function(el){ return function(){ if (el.parentNode) el.parentNode.removeChild(el); }; })(s), 1500);
                }
            }

            function setLoading(state) {
                if (!btn) return;
                btn.classList.toggle('is-loading', !!state);
                btn.disabled = !!state;
                input.disabled = !!state;
            }

            // The server checks the code and returns the locked text; the page
            // itself never contains the code or the text.
            function requestUnlock(code, done) {
                var hp = locker.querySelector('input[name="vip_check"]');
                if (hp && hp.value) { done({ ok: false, reason: 'wrong_code' }); return; }
                var xhr = new XMLHttpRequest();
                xhr.open('POST', unlockUrl, true);
                xhr.setRequestHeader('Content-Type', 'application/json');
                xhr.withCredentials = true;
                xhr.onload = function() {
                    var res = null;
                    try { res = JSON.parse(xhr.responseText); } catch (e) {}
                    if (!res) res = { ok: false, reason: 'error' };
                    if (xhr.status === 429) res.reason = 'rate';
                    done(res);
                };
                xhr.onerror = function() { done({ ok: false, reason: 'error' }); };
                xhr.send(JSON.stringify({
                    vip_check: hp ? hp.value : '',
                    post_id: parseInt(postId, 10) || 0,
                    index: parseInt(lockerIndex, 10) || 0,
                    code: code,
                    referer: (document.referrer || '').slice(0, 255)
                }));
            }

            function checkCode() {
                var userVal = input.value.trim();
                if (!userVal) { showError(); return; }
                setLoading(true);
                requestUnlock(userVal, function(res) {
                    if (res.ok) {
                        setCookie('kh_review_access_source', 'code', <?php echo intval(svl_opt('svl_cookie_days') ?: 7); ?>);
                        // Показываем success + sparkles, потом раскрываем
                        if (successMsg) successMsg.classList.add('show');
                        spawnSparkles();
                        setTimeout(function(){ unlockContent(res.html); }, 700);
                    } else {
                        setLoading(false);
                        showError(res.reason === 'rate'
                            ? '⚠️ Слишком много попыток. Попробуйте через 15 минут.'
                            : '');
                    }
                });
            }

            function setUnlockedHtml(html) {
                var inner = locker.querySelector('.svl-inner-content');
                if (!inner || inner.getAttribute('data-decoded') === '1') return;
                inner.innerHTML = html || '';
                inner.setAttribute('data-decoded', '1');
            }

            function unlockContent(html) {
                setUnlockedHtml(html);
                locker.classList.add('svl-is-unlocked');
                // Скрываем форму
                formContainer.style.display = 'none';

                // Показываем контент (удаляем !important через свойство стиля)
                contentContainer.style.display = 'block';
                contentContainer.style.setProperty('display', 'block', 'important');

                // Эффект появления
                contentContainer.style.opacity = 0;
                contentContainer.style.transition = 'opacity 0.5s';
                setTimeout(function() { contentContainer.style.opacity = 1; }, 50);

                // --- Интеграция со сторонними плагинами ---
                // После раскрытия даём шанс плагинам (Simple Lightbox, спойлеры, галереи, табы и т.д.)
                // переинициализироваться на только что показанных элементах.
                setTimeout(function() {
                    notifyThirdPartyPlugins(contentContainer);
                }, 100);

            }

            function showError(message) {
                if (!errorMsg.getAttribute('data-default')) errorMsg.setAttribute('data-default', errorMsg.textContent);
                errorMsg.textContent = message || errorMsg.getAttribute('data-default');
                errorMsg.style.display = 'block';
                input.classList.add('svl-error-state');
                if (inputWrap) {
                    inputWrap.classList.add('svl-shake');
                    setTimeout(function(){ inputWrap.classList.remove('svl-shake'); }, 700);
                }
                // Анимация тряски input
                input.animate([
                    { transform: 'translateX(0)' },
                    { transform: 'translateX(-8px)' },
                    { transform: 'translateX(8px)' },
                    { transform: 'translateX(-6px)' },
                    { transform: 'translateX(6px)' },
                    { transform: 'translateX(-2px)' },
                    { transform: 'translateX(0)' }
                ], { duration: 500, easing: 'cubic-bezier(.36,.07,.19,.97)' });
                // Возврат фокуса для удобного перенабора
                setTimeout(function(){ input.focus(); input.select(); }, 50);
            }
        });

        // Закрытие меню подписки по клику вне
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.svl-subscribe')) {
                document.querySelectorAll('.svl-sub-menu').forEach(function(m){ m.style.display = 'none'; });
                document.querySelectorAll('.svl-sub-toggle').forEach(function(t){ t.setAttribute('aria-expanded','false'); });
                document.querySelectorAll('.svl-wrapper.svl-dropdown-open').forEach(function(w){ w.classList.remove('svl-dropdown-open'); });
            }
        });

        // ==============================================================
        // Переинициализация сторонних плагинов после раскрытия контента.
        // Поддерживаются: Simple Lightbox (SLB), FooBox, FooGallery, Lightbox-плагины,
        // спойлеры (WP-Shortcodes, Shortcodes Ultimate), разные тулкиты.
        // ==============================================================
        function notifyThirdPartyPlugins(container) {
            if (!container) return;

            // 1. Нативное событие — можно слушать в кастомных скриптах темы
            try {
                var evt = new CustomEvent('svl:unlocked', { bubbles: true, detail: { container: container } });
                container.dispatchEvent(evt);
                document.dispatchEvent(new CustomEvent('svl:unlocked', { bubbles: true, detail: { container: container } }));
            } catch (e) {}

            // 2. jQuery-события — многие WP-плагины слушают 'post-load' / 'ready' / 'updated_wc_div'
            if (window.jQuery) {
                var $ = window.jQuery;
                try {
                    // Simple Lightbox и ряд других плагинов слушают 'post-load'
                    $(document).trigger('post-load');
                    $(container).trigger('post-load');
                    // Распространённые события для lazy-load / masonry / галерей
                    $(window).trigger('resize');
                    $(window).trigger('scroll');
                    // WooCommerce-подобные (на всякий случай)
                    $(document.body).trigger('wc_fragments_refreshed');
                } catch (e) {}

                // 3. Simple Lightbox прямая активация, если плагин экспортирует API
                try {
                    if (typeof window.SLB !== 'undefined') {
                        // SLB.Viewer или SLB.activate — в разных версиях по-разному
                        if (window.SLB.Viewer && typeof window.SLB.Viewer.init === 'function') {
                            window.SLB.Viewer.init();
                        }
                        if (typeof window.SLB.activate === 'function') {
                            window.SLB.activate($(container).find('a'));
                        }
                    }
                } catch (e) {}

                // 4. Общая активация кликабельных картинок внутри контейнера:
                //    если у ссылки href ведёт на картинку, но нет lightbox-класса,
                //    триггерим click-событие lightbox-плагинов после обновления DOM.
                try {
                    $(container).find('a').each(function() {
                        var href = (this.getAttribute('href') || '').toLowerCase();
                        if (/\.(jpe?g|png|gif|webp|bmp|svg)(\?|#|$)/.test(href)) {
                            // Пометим для SLB, если не помечено
                            if (!$(this).hasClass('slb-active') && !$(this).attr('data-slb-active')) {
                                $(this).addClass('slb-active');
                            }
                        }
                    });
                    // Повторный trigger после разметки
                    $(document).trigger('post-load');
                } catch (e) {}
            }

            // 5. Shortcodes Ultimate opens the active tab only on page load; tabs
            //    revealed later stay collapsed until one is opened here.
            try {
                var tabSets = container.querySelectorAll('.su-tabs');
                Array.prototype.forEach.call(tabSets, function (tabs) {
                    if (tabs.querySelector('.su-tabs-pane-open')) return;
                    var spans = tabs.querySelectorAll('.su-tabs-nav span');
                    var panes = tabs.querySelectorAll('.su-tabs-pane');
                    var active = Math.max(0, (parseInt(tabs.getAttribute('data-active'), 10) || 1) - 1);
                    if (!panes[active]) active = 0;
                    if (panes[active]) panes[active].classList.add('su-tabs-pane-open');
                    if (spans[active]) spans[active].classList.add('su-tabs-current');
                });
            } catch (e) {}

            // 6. Нативный ресайз — триггерит ре-лэйаут многих JS-плагинов
            try {
                window.dispatchEvent(new Event('resize'));
            } catch (e) {}
        }

        // --- Cookie Helpers ---
        function setCookie(name, value, days) {
            var expires = "";
            if (days) {
                var date = new Date();
                date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
                expires = "; expires=" + date.toUTCString();
            }
            document.cookie = name + "=" + (value || "") + expires + "; path=/";
        }

        function getCookie(name) {
            var nameEQ = name + "=";
            var ca = document.cookie.split(';');
            for (var i = 0; i < ca.length; i++) {
                var c = ca[i];
                while (c.charAt(0) == ' ') c = c.substring(1, c.length);
                if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length, c.length);
            }
            return null;
        }
    });
    </script>
    <?php
}

// ==========================================
// 4. AJAX ОБРАБОТЧИК
// ==========================================

// hs-manacost.ru: unhooked; the unlock endpoint records statistics. A public
// handler let anyone raise the counter of any guessed code and read the result.
// add_action('wp_ajax_svl_track_stat', 'svl_track_stat_handler');
// hs-manacost.ru: unhooked; the unlock endpoint records statistics. A public
// handler let anyone raise the counter of any guessed code and read the result.
// add_action('wp_ajax_nopriv_svl_track_stat', 'svl_track_stat_handler');

function svl_track_stat_handler() {
    if (!empty($_POST['nonce'])) {
        check_ajax_referer('svl_track_stat', 'nonce', false);
    }
    // Honeypot
    if (function_exists('svl_pro_honeypot_tripped') && svl_pro_honeypot_tripped()) wp_die();

    $code = isset($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '';
    if ($code !== '') {
        $stats = get_option('svl_locker_stats', array());
        $stats[$code] = isset($stats[$code]) ? $stats[$code] + 1 : 1;
        update_option('svl_locker_stats', $stats);

        if (function_exists('svl_pro_log')) {
            svl_pro_log(array(
                'code'    => $code,
                'post_id' => isset($_POST['post_id']) ? intval($_POST['post_id']) : 0,
                'referer' => isset($_POST['referer']) ? esc_url_raw(wp_unslash($_POST['referer'])) : '',
                'is_fail' => 0,
            ));
        }
    }
    wp_die();
}

// Логирование неудачных попыток
// hs-manacost.ru: unhooked; the unlock endpoint records statistics. A public
// handler let anyone raise the counter of any guessed code and read the result.
// add_action('wp_ajax_svl_track_fail', 'svl_track_fail_handler');
// hs-manacost.ru: unhooked; the unlock endpoint records statistics. A public
// handler let anyone raise the counter of any guessed code and read the result.
// add_action('wp_ajax_nopriv_svl_track_fail', 'svl_track_fail_handler');

function svl_track_fail_handler() {
    // Honeypot — тихо игнорируем (бот не должен знать что сработал)
    if (function_exists('svl_pro_honeypot_tripped') && svl_pro_honeypot_tripped()) wp_die();

    // Throttle: не более 30 неудачных попыток с одного IP в минуту
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    if ($ip) {
        $tk = 'svl_fail_thr_' . md5($ip);
        $cnt = (int) get_transient($tk);
        if ($cnt >= 30) wp_die();
        set_transient($tk, $cnt + 1, MINUTE_IN_SECONDS);
    }

    $attempted = isset($_POST['attempted']) ? sanitize_text_field(wp_unslash($_POST['attempted'])) : '';
    $code      = isset($_POST['code'])      ? sanitize_text_field(wp_unslash($_POST['code']))      : '';
    $pid       = isset($_POST['post_id'])   ? intval($_POST['post_id'])                            : 0;
    $referer   = isset($_POST['referer'])   ? esc_url_raw(wp_unslash($_POST['referer']))           : '';
    if ($attempted === '' || $code === '') wp_die();

    // Защита от dos: ограничение длины
    $attempted = mb_substr($attempted, 0, 64);
    $code      = mb_substr($code, 0, 64);

    $fails = get_option('svl_failed_attempts', array());
    $fails[] = array(
        't' => time(),
        'a' => $attempted,
        'c' => $code,
        'p' => $pid,
    );
    if (count($fails) > 1000) $fails = array_slice($fails, -1000);
    update_option('svl_failed_attempts', $fails, false);

    if (function_exists('svl_pro_log')) {
        svl_pro_log(array(
            'code'      => $code,
            'post_id'   => $pid,
            'referer'   => $referer,
            'is_fail'   => 1,
            'attempted' => $attempted,
        ));
    }
    wp_die();
}
