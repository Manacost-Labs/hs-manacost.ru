<?php
/*
Plugin Name: Koloda VIP Locker
Description: Шорткод [vip_locker] для VIP-статей, перенесённых с kolodahearthstone.com: код доступа, одноразовые ссылки бота, статистика разблокировок. Перенесён из KolodaHearthstone Locker без модулей главной страницы Koloda; SEO-вывод отдан IndexPilot.
Version: 4.1.0
Author: Manacost Labs
*/

if (!defined('ABSPATH')) {
    exit;
}

// ==========================================
// КОНСТАНТЫ
// ==========================================

define('SVL_VERSION', '4.1.0');
// The lock's stylesheet; a new name per redesign, because the EU proxy caches assets by path for a day.
define('SVL_LOCK_CSS', 'assets/css/vip-lock.css');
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
 * The lock's stylesheet (assets/css/vip-lock.css): every rule of the reader-facing lock lives there.
 */
function svl_enqueue_front_styles() {
    wp_enqueue_style('svl-locker', plugin_dir_url(__FILE__) . SVL_LOCK_CSS, array(), SVL_VERSION);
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
    if (has_shortcode($content, 'vip_locker') || has_shortcode($content, 'panelVIP')) {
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

/**
 * «человек» / «человека» for a count of readers.
 */
function svl_people_word($n) {
    $n10 = $n % 10;
    $n100 = $n % 100;
    return ($n10 >= 2 && $n10 <= 4 && ($n100 < 12 || $n100 > 14)) ? 'человека' : 'человек';
}

/**
 * Inline icons of the lock, sized by their attributes so they never grow with the column.
 * lock and check: Material Icons (Apache License 2.0); telegram: Simple Icons (CC0).
 */
function svl_lock_icon($name, $size) {
    $paths = array(
        'lock'     => 'M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z',
        'check'    => 'M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15l-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z',
        'telegram' => 'M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0a12 12 0 0 0-.056 0zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z',
    );
    if (!isset($paths[$name])) {
        return '';
    }
    return sprintf(
        '<svg class="svl-icon svl-icon-%1$s" width="%2$d" height="%2$d" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="%3$s"/></svg>',
        esc_attr($name),
        (int) $size,
        esc_attr($paths[$name])
    );
}

add_shortcode('vip_locker', 'svl_render_locker');
add_shortcode('panelVIP', 'svl_render_locker');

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
        // Accepted for old articles; the 4.1 lock draws no garland.
        'garland'   => '1',
        'garland_url' => '',
    ), $atts);
    // Only a known theme reaches the class name; retired themes map onto the current ones.
    $theme = svl_pro_theme_key($atts['theme']);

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

    // Social proof: unlocks of this code, shown from five readers on.
    $stats_arr  = get_option('svl_locker_stats', array());
    $unlock_cnt = isset($stats_arr[$correct_code]) ? (int) $stats_arr[$correct_code] : 0;
    $boosty_url = svl_opt('svl_boosty_url') ?: SVL_BOOSTY_URL;
    $title_id   = $locker_id . '-title';
    $code_id    = $locker_id . '-code';
    $new_tab    = '<span class="svl-sr"> (откроется в новой вкладке)</span>';

    // The class names the footer script and svl-magic.php look for stay: svl-form-container, svl-body,
    // svl-input(-wrap), svl-btn-submit, svl-btn-label/-loader, svl-error, svl-success, svl-content-protector.
    ob_start();
    ?>
    <div class="svl-wrapper svl-theme-<?php echo esc_attr($theme); ?>" id="<?php echo esc_attr($locker_id); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-post-id="<?php echo esc_attr($locker_post); ?>" data-index="<?php echo esc_attr($locker_index); ?>">
        <input type="text" name="vip_check" tabindex="-1" autocomplete="off" style="position:absolute; left:-9999px; opacity:0; pointer-events:none;" aria-hidden="true">

        <?php echo $teaser_html; ?>

        <section class="svl-form-container svl-card" aria-labelledby="<?php echo esc_attr($title_id); ?>">
            <div class="svl-paywall-head">
                <p class="svl-paywall-kicker"><?php echo svl_lock_icon('lock', 14); ?>VIP-раздел</p>
                <p class="svl-message" id="<?php echo esc_attr($title_id); ?>">Дальше — материал для подписчиков</p>
                <p class="svl-paywall-note">Статья открыта подписчикам Boosty и Tribute. Ваша поддержка помогает выпускать новые гайды и мета-отчёты.</p>
                <div class="svl-paywall-cta">
                    <a class="svl-subscribe-cta svl-btn" href="<?php echo esc_url($boosty_url); ?>" target="_blank" rel="noopener noreferrer">Оформить подписку<?php echo $new_tab; ?></a>
                    <span class="svl-paywall-cta-note">на Boosty</span>
                </div>
            </div>

            <div class="svl-body">
                <div class="svl-access">
                    <div class="svl-access-item">
                        <p class="svl-access-label">Уже подписаны?</p>
                        <a class="svl-bot-login" href="<?php echo esc_url(SVL_AUTH_BOT_URL); ?>" target="_blank" rel="noopener noreferrer"><?php echo svl_lock_icon('telegram', 20); ?><span>Войти через Telegram</span><?php echo $new_tab; ?></a>
                        <p class="svl-access-hint">Бот автоматически откроет доступ к статье.</p>
                    </div>
                    <div class="svl-access-item svl-code-panel">
                        <label class="svl-access-label" for="<?php echo esc_attr($code_id); ?>">Есть код доступа?</label>
                        <div class="svl-code-row">
                            <div class="svl-input-wrap">
                                <input type="text" class="svl-input" id="<?php echo esc_attr($code_id); ?>" placeholder="Введите код" autocomplete="off" autocapitalize="off" spellcheck="false">
                            </div>
                            <button type="button" class="svl-btn svl-btn-primary svl-btn-submit">
                                <span class="svl-btn-label">Открыть</span>
                                <span class="svl-btn-loader" aria-hidden="true"></span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="svl-error" role="alert">Неверный код. Проверьте правильность ввода.</div>
                <div class="svl-success" role="status"><?php echo svl_lock_icon('check', 22); ?><span>Доступ открыт</span></div>

                <div class="svl-paywall-foot">
                    <details class="svl-why">
                        <summary>Почему нужна платная подписка?</summary>
                        <div class="svl-why-body">
                            <p>Подписка помогает команде выпускать <strong>гайды, мета-отчёты и новости</strong>, искать сильные колоды и поддерживать русскоязычное сообщество Hearthstone.</p>
                            <p>Спасибо, что помогаете проекту развиваться.</p>
                        </div>
                    </details>
                    <?php if ($unlock_cnt >= 5): ?>
                        <p class="svl-social-proof">Уже разблокировали <strong><?php echo esc_html(number_format_i18n($unlock_cnt)); ?></strong> <?php echo esc_html(svl_people_word($unlock_cnt)); ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </section>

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
                            ? 'Слишком много попыток. Попробуйте через 15 минут.'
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
                // Анимация тряски input (не для тех, кто просил меньше движения)
                var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                if (!calm && input.animate) input.animate([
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
