<?php
/**
 * SVL Pro — расширенные фичи: DB-таблицы, темы, honeypot, sitemap, кнопки редактора, Gutenberg preview.
 */
if (!defined('ABSPATH')) exit;

define('SVL_DB_VERSION', '1');
define('SVL_TABLE_LOG', 'svl_unlocks');

// =====================================================
// 1. DB MIGRATION — таблица для лога разблокировок/попыток
// =====================================================

function svl_pro_install_tables() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    $tbl     = $wpdb->prefix . SVL_TABLE_LOG;

    $sql = "CREATE TABLE $tbl (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        code VARCHAR(64) NOT NULL DEFAULT '',
        post_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
        referer VARCHAR(255) NOT NULL DEFAULT '',
        ref_host VARCHAR(120) NOT NULL DEFAULT '',
        is_fail TINYINT(1) NOT NULL DEFAULT 0,
        attempted VARCHAR(64) NOT NULL DEFAULT '',
        created_at INT(10) UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY idx_code (code),
        KEY idx_created (created_at),
        KEY idx_fail_created (is_fail, created_at)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    update_option('svl_db_version', SVL_DB_VERSION);
}

add_action('plugins_loaded', 'svl_pro_maybe_migrate', 1);
function svl_pro_maybe_migrate() {
    if (get_option('svl_db_version') !== SVL_DB_VERSION) {
        svl_pro_install_tables();
    }
}

/**
 * Вставка строки в лог.
 */
function svl_pro_log($args) {
    global $wpdb;
    $a = array_merge(array(
        'code' => '', 'post_id' => 0, 'referer' => '',
        'is_fail' => 0, 'attempted' => '', 'country' => '',
    ), $args);
    // Расширяемость: хук позволяет подмешивать country и др. поля
    $a = apply_filters('svl_pro_log_args', $a);

    $referer = mb_substr((string) $a['referer'], 0, 255);
    $host = '';
    if ($referer) {
        $h = wp_parse_url($referer, PHP_URL_HOST);
        if ($h) $host = mb_strtolower(mb_substr($h, 0, 120));
    }
    $country = preg_match('/^[A-Z]{2}$/', (string) $a['country']) ? $a['country'] : '';

    $tbl = $wpdb->prefix . SVL_TABLE_LOG;
    $insert = array(
        'code'       => mb_substr((string) $a['code'], 0, 64),
        'post_id'    => (int) $a['post_id'],
        'referer'    => $referer,
        'ref_host'   => $host,
        'is_fail'    => $a['is_fail'] ? 1 : 0,
        'attempted'  => mb_substr((string) $a['attempted'], 0, 64),
        'created_at' => time(),
    );
    $formats = array('%s','%d','%s','%s','%d','%s','%d');
    // Добавляем country если столбец существует
    if ($wpdb->get_var("SHOW COLUMNS FROM $tbl LIKE 'country'")) {
        $insert['country'] = $country;
        $formats[] = '%s';
    }
    $wpdb->insert($tbl, $insert, $formats);

    // Защита от роста: каждые 1000 вставок — обрезаем старые > 90 дней
    if (function_exists('mt_rand') && mt_rand(1, 100) === 1) {
        $cutoff = time() - 90 * DAY_IN_SECONDS;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}" . SVL_TABLE_LOG . " WHERE created_at < %d", $cutoff));
    }
}

// =====================================================
// 2. HONEYPOT — проверка скрытого поля
// =====================================================

function svl_pro_honeypot_tripped() {
    return !empty($_POST['vip_check']);
}

// =====================================================
// 3. КЛАССИФИКАТОР REFERER
// =====================================================

function svl_pro_classify_referer($host) {
    if (!$host) return array('label' => 'Прямые заходы', 'color' => '#9ca3af');
    $h = mb_strtolower($host);

    $rules = array(
        'google.'    => array('Google',     '#4285f4'),
        'yandex.'    => array('Яндекс',     '#fc3f1d'),
        'bing.'      => array('Bing',       '#008373'),
        'duckduckgo' => array('DuckDuckGo', '#de5833'),
        'mail.ru'    => array('Mail.ru',    '#0078d3'),
        't.me'       => array('Telegram',   '#0088cc'),
        'telegram'   => array('Telegram',   '#0088cc'),
        'vk.com'     => array('VK',         '#0077ff'),
        'vk.ru'      => array('VK',         '#0077ff'),
        'facebook'   => array('Facebook',   '#1877f2'),
        'fb.com'     => array('Facebook',   '#1877f2'),
        'twitter.'   => array('Twitter',    '#1da1f2'),
        'x.com'      => array('X (Twitter)','#000000'),
        'youtube.'   => array('YouTube',    '#ff0000'),
        'youtu.be'   => array('YouTube',    '#ff0000'),
        'reddit.'    => array('Reddit',     '#ff4500'),
        'discord.'   => array('Discord',    '#5865f2'),
        'boosty.'    => array('Boosty',     '#f15f2c'),
        'patreon.'   => array('Patreon',    '#ff424d'),
        'instagram.' => array('Instagram',  '#e4405f'),
        'pikabu.'    => array('Pikabu',     '#00a850'),
        'dzen.'      => array('Дзен',       '#000000'),
        'zen.yandex' => array('Дзен',       '#000000'),
    );
    foreach ($rules as $needle => $info) {
        if (strpos($h, $needle) !== false) return array('label' => $info[0], 'color' => $info[1]);
    }
    $self = wp_parse_url(home_url(), PHP_URL_HOST);
    if ($self && $h === mb_strtolower($self)) return array('label' => 'Свой сайт', 'color' => '#10b981');
    return array('label' => $h, 'color' => '#6b7280');
}

/**
 * Получить распределение источников для конкретного кода (или общее).
 */
function svl_pro_referer_breakdown($code = '', $is_fail = null) {
    global $wpdb;
    $tbl = $wpdb->prefix . SVL_TABLE_LOG;
    $where = array('1=1');
    $args  = array();
    if ($code !== '') {
        $where[] = 'code = %s';
        $args[]  = $code;
    }
    if ($is_fail !== null) {
        $where[] = 'is_fail = %d';
        $args[]  = $is_fail ? 1 : 0;
    }
    $sql = "SELECT ref_host, COUNT(*) AS n FROM $tbl WHERE " . implode(' AND ', $where) . " GROUP BY ref_host ORDER BY n DESC LIMIT 20";
    $rows = $args ? $wpdb->get_results($wpdb->prepare($sql, $args)) : $wpdb->get_results($sql);

    $out = array();
    foreach ($rows as $r) {
        $info = svl_pro_classify_referer($r->ref_host);
        $key = $info['label'];
        if (!isset($out[$key])) $out[$key] = array('label' => $key, 'color' => $info['color'], 'n' => 0);
        $out[$key]['n'] += (int) $r->n;
    }
    uasort($out, function ($a, $b) { return $b['n'] - $a['n']; });
    return array_values($out);
}

/**
 * Временной ряд за N дней: [date_str => array('s'=>, 'f'=>)]
 */
function svl_pro_timeseries($days = 30) {
    global $wpdb;
    $tbl = $wpdb->prefix . SVL_TABLE_LOG;
    $since = time() - $days * DAY_IN_SECONDS;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT DATE(FROM_UNIXTIME(created_at)) AS d, is_fail, COUNT(*) AS n
         FROM $tbl WHERE created_at >= %d
         GROUP BY d, is_fail ORDER BY d ASC", $since
    ));
    $series = array();
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = date('Y-m-d', time() - $i * DAY_IN_SECONDS);
        $series[$d] = array('s' => 0, 'f' => 0);
    }
    foreach ($rows as $r) {
        if (!isset($series[$r->d])) continue;
        if ($r->is_fail) $series[$r->d]['f'] = (int) $r->n;
        else             $series[$r->d]['s'] = (int) $r->n;
    }
    return $series;
}

// =====================================================
// 4. ТЕМЫ ОФОРМЛЕНИЯ ЗАМКА
// =====================================================

/**
 * Looks of the lock offered to authors (assets/css/vip-lock.css draws them). `preview` is the swatch
 * colour of the settings screen.
 */
function svl_pro_themes() {
    return array(
        'cream'   => array('name' => 'Синяя шапка (стандарт)', 'preview' => '#072035'),
        'dark'    => array('name' => 'Тёмная',                 'preview' => '#0b3a52'),
        'minimal' => array('name' => 'Светлая карточка',       'preview' => '#ffffff'),
    );
}

/**
 * The theme a lock is drawn with: a known theme, a retired one mapped onto its nearest current look
 * (old articles keep their attribute), or the standard one.
 */
function svl_pro_theme_key($theme) {
    $theme   = (string) $theme;
    $retired = array('gaming' => 'dark', 'sunset' => 'cream');
    if (array_key_exists($theme, svl_pro_themes())) {
        return $theme;
    }
    return isset($retired[$theme]) ? $retired[$theme] : 'cream';
}

// =====================================================
// 5. SITEMAP /sitemap-vip.xml
// =====================================================

if (svl_seo_output_enabled()) add_action('init', 'svl_pro_register_sitemap_rewrite');
function svl_pro_register_sitemap_rewrite() {
    add_rewrite_rule('^sitemap-vip\.xml$', 'index.php?svl_sitemap=1', 'top');
}

add_filter('query_vars', function ($vars) { $vars[] = 'svl_sitemap'; return $vars; });

if (svl_seo_output_enabled()) add_action('template_redirect', 'svl_pro_serve_sitemap');
function svl_pro_serve_sitemap() {
    if (!get_query_var('svl_sitemap')) return;

    global $wpdb;
    $rows = $wpdb->get_results("
        SELECT ID, post_modified_gmt, post_title FROM {$wpdb->posts}
        WHERE post_status = 'publish'
          AND post_type IN ('post','page')
          AND post_content LIKE '%[vip_locker%'
        ORDER BY post_modified_gmt DESC
        LIMIT 5000
    ");

    if (function_exists('nocache_headers')) nocache_headers();
    header('Content-Type: application/xml; charset=utf-8');
    header('X-Robots-Tag: noindex, follow');

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<?xml-stylesheet type="text/xsl" href="' . esc_url(home_url('/wp-includes/css/sitemap.xsl')) . '"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

    // Главная (с ссылками на VIP-разделы)
    echo "<url>\n";
    echo '  <loc>' . esc_url(home_url('/')) . '</loc>' . "\n";
    echo '  <changefreq>daily</changefreq>' . "\n";
    echo '  <priority>1.0</priority>' . "\n";
    echo "</url>\n";

    foreach ($rows as $r) {
        $url = get_permalink($r->ID);
        if (!$url) continue;
        echo "<url>\n";
        echo '  <loc>' . esc_url($url) . '</loc>' . "\n";
        echo '  <lastmod>' . esc_html(mysql2date('c', $r->post_modified_gmt, false)) . '</lastmod>' . "\n";
        echo '  <changefreq>weekly</changefreq>' . "\n";
        echo '  <priority>0.8</priority>' . "\n";

        $thumb_id = get_post_thumbnail_id($r->ID);
        if ($thumb_id) {
            $img = wp_get_attachment_image_src($thumb_id, 'svl_seo_og');
            if (!$img) $img = wp_get_attachment_image_src($thumb_id, 'full');
            if ($img && !empty($img[0])) {
                echo '  <image:image>' . "\n";
                echo '    <image:loc>' . esc_url($img[0]) . '</image:loc>' . "\n";
                echo '    <image:title>' . esc_html(html_entity_decode($r->post_title, ENT_QUOTES, 'UTF-8')) . '</image:title>' . "\n";
                echo '  </image:image>' . "\n";
            }
        }
        echo "</url>\n";
    }
    echo '</urlset>';
    exit;
}

// Сбрасываем правила перезаписи при первой активации
add_action('admin_init', 'svl_pro_maybe_flush_rewrite');
function svl_pro_maybe_flush_rewrite() {
    if (get_option('svl_pro_rewrite_flushed') !== '1') {
        flush_rewrite_rules(false);
        update_option('svl_pro_rewrite_flushed', '1');
    }
}

// =====================================================
// 6. TINYMCE PLUGIN + QUICKTAGS BUTTON
// =====================================================

add_filter('mce_external_plugins', 'svl_pro_register_mce_plugin');
function svl_pro_register_mce_plugin($plugins) {
    if (!current_user_can('edit_posts')) return $plugins;
    $plugins['svl_vip'] = plugins_url('svl-tinymce.js', __FILE__) . '?v=' . SVL_VERSION;
    return $plugins;
}

add_filter('mce_buttons', 'svl_pro_register_mce_button');
function svl_pro_register_mce_button($buttons) {
    if (!current_user_can('edit_posts')) return $buttons;
    array_push($buttons, 'svl_vip_btn');
    return $buttons;
}

// Quicktags-кнопка для HTML-режима Classic Editor
add_action('admin_print_footer_scripts', 'svl_pro_quicktags_button', 100);
function svl_pro_quicktags_button() {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || !in_array($screen->base, array('post'), true)) return;
    if (!current_user_can('edit_posts')) return;
    ?>
    <script>
    (function(){
        if (typeof QTags === 'undefined') return;
        function rnd(n){ var s='', c='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'; for (var i=0;i<n;i++) s+=c[Math.floor(Math.random()*c.length)]; return s; }
        QTags.addButton('svl_vip_qt', '🔒 VIP', function(){
            var code = prompt('Код доступа (Enter — сгенерировать случайный):', '');
            if (code === null) return;
            code = (code || '').trim();
            if (!code) code = rnd(8);
            var teaser = prompt('Публичный тизер для SEO (можно пропустить):', '');
            var attrs = 'code="' + code.replace(/"/g, '') + '"';
            if (teaser && teaser.trim()) attrs += ' teaser="' + teaser.replace(/"/g, '&quot;') + '"';
            QTags.insertContent('[vip_locker ' + attrs + ']\nЗакрытый контент здесь\n[/vip_locker]');
        });
    })();
    </script>
    <?php
}

// =====================================================
// 7. GUTENBERG PREVIEW кнопка в SEO-метабоксе
// =====================================================

add_action('wp_ajax_svl_preview_locker', 'svl_pro_preview_handler');
/**
 * A static page with one lock as readers see it, for the editor's preview frames: the lock's own
 * stylesheet inlined, no scripts and nothing loaded from elsewhere. The VIP dialog (svl-tinymce.js)
 * measures and scales it to fit its pane.
 */
function svl_pro_preview_handler() {
    check_ajax_referer('svl_preview', 'nonce');
    if (!current_user_can('edit_posts')) wp_die('-1');
    $code   = isset($_POST['code'])   ? sanitize_text_field(wp_unslash($_POST['code']))   : 'PREVIEW';
    $teaser = isset($_POST['teaser']) ? sanitize_textarea_field(wp_unslash($_POST['teaser'])) : '';
    $theme  = isset($_POST['theme'])  ? sanitize_text_field(wp_unslash($_POST['theme']))  : '';

    $atts = array('code' => $code);
    if ($teaser) $atts['teaser'] = $teaser;
    if ($theme)  $atts['theme'] = $theme;
    // The placeholder text is rendered and discarded like real locked text: the lock never prints it.
    $rendered = svl_render_locker($atts, '<p>Здесь будет закрытый текст.</p>');

    $css = (string) file_get_contents(__DIR__ . '/' . SVL_LOCK_CSS);

    nocache_headers();
    header('Content-Type: text/html; charset=utf-8');
    ?><!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Предпросмотр VIP-замка</title>
    <style><?php echo str_replace('</', '<\/', $css); ?></style>
    <style>html, body { margin: 0; overflow: hidden; background: #fff; } body { padding: 12px; } .svl-wrapper { margin: 0; }</style>
</head>
<body>
<?php echo $rendered; ?>
</body>
</html>
<?php
    wp_die();
}

add_action('admin_footer-post.php', 'svl_pro_preview_button_js');
add_action('admin_footer-post-new.php', 'svl_pro_preview_button_js');
function svl_pro_preview_button_js() {
    if (!current_user_can('edit_posts')) return;
    $nonce = wp_create_nonce('svl_preview');
    $ajax  = admin_url('admin-ajax.php');
    ?>
    <style>
    #svl-preview-modal { position: fixed; inset: 0; z-index: 100001; display: none; align-items: center; justify-content: center; }
    #svl-preview-modal.open { display: flex; }
    #svl-preview-modal .bd { position: absolute; inset: 0; background: rgba(15,23,42,.6); backdrop-filter: blur(4px); }
    #svl-preview-modal .dlg { position: relative; background:#fff; border-radius:14px; width: min(900px, 94vw); height: 80vh; display:flex; flex-direction:column; box-shadow:0 25px 50px rgba(0,0,0,.35); }
    #svl-preview-modal .hd { display:flex; justify-content:space-between; align-items:center; padding:14px 18px; border-bottom:1px solid #e4e7ec; }
    #svl-preview-modal .hd h3 { margin:0; font-size:16px; }
    #svl-preview-modal iframe { flex:1; border:0; border-radius: 0 0 14px 14px; background:#f6f7fb; }
    #svl-preview-modal .x { background:#f6f7fb; border:0; width:32px; height:32px; border-radius:50%; cursor:pointer; font-size:16px; }
    #svl-preview-modal .x:hover { background:#fef2f2; color:#d63638; }
    .svl-preview-trigger {
        margin-top: 12px; padding: 10px 16px;
        background: linear-gradient(135deg, #6366f1, #8b5cf6);
        color: #fff; border: 0; border-radius: 8px; cursor: pointer;
        font-weight: 500; font-size: 13px;
        box-shadow: 0 2px 8px rgba(99,102,241,.3);
    }
    .svl-preview-trigger:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(99,102,241,.4); }
    </style>

    <div id="svl-preview-modal" aria-hidden="true">
        <div class="bd"></div>
        <div class="dlg" role="dialog" aria-modal="true">
            <div class="hd">
                <h3>👁 Предпросмотр VIP-замка</h3>
                <button type="button" class="x" aria-label="Закрыть">✕</button>
            </div>
            <iframe id="svl-preview-iframe" sandbox="" title="Предпросмотр VIP-замка"></iframe>
        </div>
    </div>

    <script>
    (function(){
        var ajax  = <?php echo wp_json_encode($ajax); ?>;
        var nonce = <?php echo wp_json_encode($nonce); ?>;
        // The TinyMCE «VIP» dialog (svl-tinymce.js) previews the lock with the same endpoint and themes.
        window.svlEditorPreview = { ajax: ajax, nonce: nonce, themes: <?php echo wp_json_encode(array_map(static function ($theme) { return $theme['name']; }, svl_pro_themes()), JSON_UNESCAPED_UNICODE); ?> };
        var modal = document.getElementById('svl-preview-modal');
        var iframe = document.getElementById('svl-preview-iframe');
        if (!modal) return;

        function close(){ modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); document.body.style.overflow=''; iframe.srcdoc = ''; }
        modal.querySelector('.bd').addEventListener('click', close);
        modal.querySelector('.x').addEventListener('click', close);
        document.addEventListener('keydown', function(e){ if (e.key==='Escape' && modal.classList.contains('open')) close(); });

        function findShortcodes() {
            var content = '';
            try { if (window.wp && wp.data && wp.data.select('core/editor')) content = wp.data.select('core/editor').getEditedPostContent() || ''; } catch(e){}
            if (!content) {
                try { if (window.tinymce && tinymce.activeEditor && !tinymce.activeEditor.isHidden()) content = tinymce.activeEditor.getContent() || ''; } catch(e){}
            }
            if (!content) { var ta = document.getElementById('content'); content = ta ? ta.value : ''; }
            var found = [];
            var re = /\[vip_locker\b[^\]]*\]/gi;
            var m;
            while ((m = re.exec(content)) !== null) {
                var atts = {};
                var attrRe = /(\w+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s\]]+))/g;
                var ma;
                while ((ma = attrRe.exec(m[0])) !== null) {
                    atts[ma[1]] = ma[2] !== undefined ? ma[2] : (ma[3] !== undefined ? ma[3] : ma[4]);
                }
                found.push(atts);
            }
            return found;
        }

        function openPreview() {
            var shortcodes = findShortcodes();
            var atts;
            if (!shortcodes.length) {
                atts = { code: prompt('Код для тестового превью:', 'TESTCODE') || 'TEST', teaser: '' };
            } else if (shortcodes.length === 1) {
                atts = shortcodes[0];
            } else {
                var idx = prompt('Найдено ' + shortcodes.length + ' замков. Какой показать? (1-' + shortcodes.length + ')', '1');
                if (idx === null) return;
                atts = shortcodes[Math.max(0, Math.min(shortcodes.length - 1, parseInt(idx, 10) - 1))];
            }
            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            iframe.srcdoc = '<p style="padding:30px; font-family:sans-serif; color:#6b7280;">Загрузка превью...</p>';

            var fd = new FormData();
            fd.append('action', 'svl_preview_locker');
            fd.append('nonce', nonce);
            fd.append('code', atts.code || 'PREVIEW');
            fd.append('teaser', atts.teaser || '');
            fd.append('theme', atts.theme || '');

            fetch(ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function(r){ return r.text(); })
                .then(function(html){ iframe.srcdoc = html; })
                .catch(function(){ iframe.srcdoc = '<p style="padding:30px; color:red;">Ошибка загрузки</p>'; });
        }

        // Добавляем кнопку в SEO-метабокс
        function injectButton() {
            var mb = document.getElementById('svl_seo_metabox');
            if (!mb || mb.querySelector('.svl-preview-trigger')) return;
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'svl-preview-trigger';
            btn.textContent = '👁 Предпросмотр VIP-замка';
            btn.addEventListener('click', openPreview);
            var inside = mb.querySelector('.inside') || mb;
            inside.appendChild(btn);
        }
        document.addEventListener('DOMContentLoaded', injectButton);
        // Для Gutenberg который рендерит метабоксы динамически
        setTimeout(injectButton, 1000);
        setTimeout(injectButton, 3000);
    })();
    </script>
    <?php
}
