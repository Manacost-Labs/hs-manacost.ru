<?php
/**
 * SVL Telegram Bot bridge.
 *
 * REST endpoints used by an external Telegram bot to issue short-lived,
 * one-time magic-link URLs for subscribers. Reuses the svl_magic_tokens
 * storage from svl-magic.php — the redeem flow already lives there.
 *
 *   GET  /wp-json/vip/v1/lockers   -> list articles with [vip_locker] / svl/locker blocks
 *   POST /wp-json/vip/v1/issue     -> { post_id, code, telegram_user_id, ttl? } -> { url, token, expires_at }
 *   GET  /wp-json/vip/v1/redeem    -> token redirect that sets the unlock cookie
 *
 * Admin page: VIP → Telegram-бот (admin/bot.php).
 */
if (!defined('ABSPATH')) exit;

if (!defined('SVL_BOT_OPT_SECRET'))   define('SVL_BOT_OPT_SECRET',   'svl_bot_secret');
if (!defined('SVL_BOT_OPT_TTL'))      define('SVL_BOT_OPT_TTL',      'svl_bot_token_ttl');   // seconds
if (!defined('SVL_BOT_DEFAULT_TTL'))  define('SVL_BOT_DEFAULT_TTL',  900);                   // 15 min

// =====================================================
// 1. SETTINGS — registered with the admin screen (admin/bot.php): the secret
//    is never printed and an empty submit keeps the stored value.
// =====================================================

// =====================================================
// 2. REST ROUTES
// =====================================================

add_action('rest_api_init', 'svl_bot_register_routes');
function svl_bot_register_routes() {
    register_rest_route('vip/v1', '/lockers', array(
        'methods'             => 'GET',
        'callback'            => 'svl_bot_rest_lockers',
        'permission_callback' => 'svl_bot_check_bearer',
    ));
    register_rest_route('vip/v1', '/issue', array(
        'methods'             => 'POST',
        'callback'            => 'svl_bot_rest_issue',
        'permission_callback' => 'svl_bot_check_bearer',
    ));
    register_rest_route('vip/v1', '/redeem', array(
        'methods'             => 'GET',
        'callback'            => 'svl_bot_rest_redeem',
        'permission_callback' => '__return_true',
    ));
    register_rest_route('vip/v1', '/redeem/(?P<kha>[A-Za-z0-9_-]+)/(?P<post_id>[0-9]+)', array(
        'methods'             => 'GET',
        'callback'            => 'svl_bot_rest_redeem',
        'permission_callback' => '__return_true',
    ));
}

function svl_bot_check_bearer($request) {
    $expected = trim((string) get_option(SVL_BOT_OPT_SECRET, ''));
    if ($expected === '') {
        return new WP_Error('svl_bot_no_secret', 'Bot secret is not configured', array('status' => 503));
    }
    $auth = $request->get_header('authorization');
    if (!$auth) $auth = $request->get_header('x_vip_bearer');
    if (!$auth) {
        return new WP_Error('svl_bot_auth', 'Missing Authorization header', array('status' => 401));
    }
    $given = (stripos($auth, 'Bearer ') === 0) ? trim(substr($auth, 7)) : trim($auth);
    if (!hash_equals($expected, $given)) {
        return new WP_Error('svl_bot_auth', 'Invalid bearer', array('status' => 401));
    }
    return true;
}

// =====================================================
// 3. /lockers — list of posts containing a VIP locker
// =====================================================

function svl_bot_rest_lockers($request) {
    return rest_ensure_response(svl_bot_collect_lockers());
}

// Only the primary host caches the rendered response. Both hosts can reuse post IDs.
if (!defined('SVL_BOT_LOCKERS_CACHE_KEY')) define('SVL_BOT_LOCKERS_CACHE_KEY', 'svl_bot_lockers_cache_v2');
const SVL_BOT_LOCKER_IDS = 'svl_bot_locker_ids_v1';
const SVL_BOT_LOCKER_GENERATION = 'svl_bot_locker_generation';

/** Pin both cache writes to the generation active before the query started. */
function svl_bot_locker_generation(): string {
    $generation = get_transient(SVL_BOT_LOCKER_GENERATION);
    if (!is_string($generation) || $generation === '') {
        $generation = wp_generate_uuid4();
        set_transient(SVL_BOT_LOCKER_GENERATION, $generation, 2 * DAY_IN_SECONDS);
    }
    return $generation;
}

function svl_bot_flush_lockers_cache($post_id = 0, $post = null) {
    if ($post_id) {
        $type = $post->post_type ?? get_post_type((int) $post_id);
        if ($type && !in_array($type, array('post', 'page'), true)) {
            return;
        }
    }
    $generation = get_transient(SVL_BOT_LOCKER_GENERATION);
    if (!is_string($generation) || $generation === '') {
        return;
    }
    if ($post_id) {
        $ids = get_transient(SVL_BOT_LOCKER_IDS . '_' . $generation);
        // A post can gain its first locker or lose its last one. Keep the ID list on unrelated saves.
        if (!is_array($ids) || !isset($post->post_content)
            || stripos($post->post_content, '[vip_locker') !== false
            || stripos($post->post_content, 'wp:svl/locker') !== false
            || in_array((int) $post_id, $ids, true)
        ) {
            delete_transient(SVL_BOT_LOCKER_GENERATION);
            delete_transient(SVL_BOT_LOCKER_IDS . '_' . $generation);
        }
    }
    delete_transient(SVL_BOT_LOCKERS_CACHE_KEY . '_' . $generation);
}
add_action('save_post', 'svl_bot_flush_lockers_cache', 20, 2);
add_action('deleted_post', 'svl_bot_flush_lockers_cache', 20, 2);
add_action('trashed_post', 'svl_bot_flush_lockers_cache', 20, 1);
add_action('untrashed_post', 'svl_bot_flush_lockers_cache', 20, 1);
add_action('add_option_svl_default_code', 'svl_bot_flush_lockers_cache', 20, 0);
add_action('update_option_svl_default_code', 'svl_bot_flush_lockers_cache', 20, 0);
add_action('delete_option_svl_default_code', 'svl_bot_flush_lockers_cache', 20, 0);

/** Only discover candidates on a cold index. Always recheck publication and read current content. */
function svl_bot_locker_posts(string $generation): ?array {
    global $wpdb;

    $ids = get_transient(SVL_BOT_LOCKER_IDS . '_' . $generation);
    if ($ids === array()) {
        return array();
    }

    $filter = '';
    if (is_array($ids) && count($ids) <= 500 && array_is_list($ids)
        && !array_filter($ids, static fn($id) => !is_int($id) || $id < 1)
    ) {
        $filter = $wpdb->prepare(
            'AND ID IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')',
            $ids
        );
    }

    $rows = $wpdb->get_results("
        SELECT ID, post_title, post_content, post_date, post_type
        FROM {$wpdb->posts}
        WHERE post_status = 'publish'
          AND post_type IN ('post','page')
          " . esc_sql($filter) . "
          AND (post_content LIKE '%[vip_locker%' OR post_content LIKE '%wp:svl/locker%')
        ORDER BY post_date DESC
        LIMIT 500
    ");
    if (!is_array($rows) || $wpdb->last_error !== '') {
        return null;
    }
    if ($filter === '') {
        set_transient(SVL_BOT_LOCKER_IDS . '_' . $generation, array_map('intval', array_column($rows, 'ID')), DAY_IN_SECONDS);
    }
    return $rows;
}

/** Keep mirror and alternate-host URLs out of the primary host's rendered response. */
function svl_bot_can_cache_locker_response(): bool {
    $canonical_host = (defined('MANACOST_PRIMARY_HOST') && is_string(MANACOST_PRIMARY_HOST) && MANACOST_PRIMARY_HOST !== '')
        ? strtolower(rtrim(MANACOST_PRIMARY_HOST, '.'))
        : strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
    $request_host   = '';
    if (defined('MANACOST_PUBLIC_HOST') && is_string(MANACOST_PUBLIC_HOST) && MANACOST_PUBLIC_HOST !== '') {
        $request_host = strtolower(rtrim(MANACOST_PUBLIC_HOST, '.'));
    } elseif (!empty($_SERVER['HTTP_HOST'])) {
        $raw_host     = strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])));
        $request_host = rtrim((string) preg_replace('/:\d+$/', '', $raw_host), '.');
    }
    $mirror_host = (defined('MANACOST_MIRROR_HOST') && is_string(MANACOST_MIRROR_HOST) && MANACOST_MIRROR_HOST !== '')
        ? strtolower(rtrim(MANACOST_MIRROR_HOST, '.'))
        : '';
    $is_mirror_host = ($mirror_host !== '' && ($request_host === $mirror_host || $request_host === 'www.' . $mirror_host));
    return !$is_mirror_host && ($request_host === '' || $canonical_host === '' || $request_host === $canonical_host);
}

/** Return a deduplicated list of lockers from shortcodes and Gutenberg blocks. */
function svl_bot_collect_lockers() {
    $use_cache = svl_bot_can_cache_locker_response();
    $generation = svl_bot_locker_generation();
    $default_code = function_exists('svl_opt') ? (string) svl_opt('svl_default_code') : '';
    if ($default_code === '') $default_code = '12345';

    $cache_key = SVL_BOT_LOCKERS_CACHE_KEY . '_' . $generation;
    if ($use_cache) {
        // An older render can finish after the option hook clears the response.
        // Match the exact code used to render it without putting that code in the transient name.
        $code_version = wp_hash('svl_bot_lockers|' . $default_code, 'auth', 'sha256');
        $cached = get_transient($cache_key);
        if (is_array($cached) && ($cached['code_version'] ?? null) === $code_version
            && is_array($cached['lockers'] ?? null)
        ) {
            return $cached['lockers'];
        }
    }

    $rows = svl_bot_locker_posts($generation);
    if ($rows === null) {
        return array();
    }

    $out = array();
    $seen = array();
    foreach ($rows as $r) {
        $codes = svl_bot_extract_codes($r->post_content, $default_code);
        if (empty($codes)) continue;

        $image = svl_bot_pick_image($r);
        $excerpt = svl_bot_make_excerpt($r);

        foreach ($codes as $code) {
            $key = $r->ID . '|' . $code;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = array(
                'post_id' => (int) $r->ID,
                'code'    => $code,
                'title'   => html_entity_decode(get_the_title($r->ID), ENT_QUOTES, 'UTF-8'),
                'url'     => get_permalink($r->ID),
                'image'   => $image,
                'excerpt' => $excerpt,
                'date'    => $r->post_date,
                'type'    => $r->post_type,
            );
        }
    }
    if ($use_cache) {
        set_transient($cache_key, array('code_version' => $code_version, 'lockers' => $out), 15 * MINUTE_IN_SECONDS);
    }
    return $out;
}

/**
 * Public image URL for the post. Cascade of fallbacks so every locker has
 * a cover, branded if the post itself has none.
 */
function svl_bot_pick_image($post) {
    // 1. Featured image (large)
    $url = get_the_post_thumbnail_url($post->ID, 'large');
    if ($url) return (string) $url;

    // 2. SEO modules' OG image (this plugin's own SEO module + AIOSEO + Yoast)
    foreach (array('_vip_seo_og_image', '_aioseo_og_image_custom_url', '_yoast_wpseo_opengraph-image') as $meta_key) {
        $val = get_post_meta($post->ID, $meta_key, true);
        if (!empty($val)) return (string) $val;
    }

    // 3. First <img> embedded in the post body
    if (preg_match('/<img[^>]+src=(["\'])([^"\']+)\1/i', (string) ($post->post_content ?? ''), $im)) {
        return (string) $im[2];
    }

    // 4. Site-wide brand fallback: wallpaper.* shipped with the plugin
    $dir  = plugin_dir_path(__FILE__);
    $base = plugin_dir_url(__FILE__);
    foreach (array('jpg', 'jpeg', 'png', 'webp', 'gif') as $ext) {
        if (file_exists($dir . 'wallpaper.' . $ext)) {
            return $base . 'wallpaper.' . $ext;
        }
    }

    // 5. Site icon as last resort
    if (function_exists('get_site_icon_url')) {
        $icon = get_site_icon_url(512);
        if ($icon) return (string) $icon;
    }

    return '';
}

/**
 * Builds a short plain-text excerpt: explicit post_excerpt -> stripped
 * shortcodes/HTML from post_content, capped at ~600 chars.
 */
function svl_bot_make_excerpt($post) {
    $raw = trim((string) ($post->post_excerpt ?? ''));
    if ($raw === '') {
        $raw = strip_shortcodes((string) ($post->post_content ?? ''));
        $raw = wp_strip_all_tags($raw);
    } else {
        $raw = wp_strip_all_tags($raw);
    }
    $raw = html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $raw = preg_replace('/\s+/u', ' ', $raw);
    $raw = trim((string) $raw);
    if (function_exists('mb_strlen') && mb_strlen($raw) > 600) {
        $raw = rtrim(mb_substr($raw, 0, 599)) . '…';
    } elseif (strlen($raw) > 600) {
        $raw = rtrim(substr($raw, 0, 599)) . '…';
    }
    return $raw;
}

function svl_bot_extract_codes($content, $default_code) {
    $codes = array();

    // Shortcode form: [vip_locker code="..."]   or  [vip_locker]  (default code)
    if (preg_match_all('/\[vip_locker\b([^\]]*)\]/i', $content, $m)) {
        foreach ($m[1] as $attrs) {
            if (preg_match('/\bcode\s*=\s*(["\'])([^"\']+)\1/i', $attrs, $cm)) {
                $codes[] = trim($cm[2]);
            } else {
                $codes[] = $default_code;
            }
        }
    }

    // Gutenberg block form: <!-- wp:svl/locker {"code":"..."} -->
    if (preg_match_all('/wp:svl\/locker(\s+(\{[^}]*\}))?\s*-->/i', $content, $bm)) {
        foreach ($bm[2] as $json) {
            if (!$json) { $codes[] = $default_code; continue; }
            $decoded = json_decode($json, true);
            if (is_array($decoded) && !empty($decoded['code'])) {
                $codes[] = (string) $decoded['code'];
            } else {
                $codes[] = $default_code;
            }
        }
    }

    return array_values(array_unique(array_filter(array_map('trim', $codes), 'strlen')));
}

// =====================================================
// 4. /issue — create a magic-link token for a subscriber
// =====================================================

function svl_bot_rest_issue($request) {
    $params = $request->get_json_params();
    if (!is_array($params)) $params = $request->get_params();

    $code     = isset($params['code'])     ? sanitize_text_field((string) $params['code']) : '';
    $post_id  = isset($params['post_id'])  ? intval($params['post_id']) : 0;
    $tg_user  = isset($params['telegram_user_id']) ? intval($params['telegram_user_id']) : 0;
    $ttl_in   = isset($params['ttl'])      ? intval($params['ttl']) : 0;

    if ($code === '' || $tg_user === 0) {
        return new WP_Error('svl_bot_bad_input', 'Missing code or telegram_user_id', array('status' => 400));
    }
    if ($post_id > 0 && !get_post($post_id)) {
        return new WP_Error('svl_bot_no_post', 'Post not found', array('status' => 404));
    }

    $ttl_default = max(60, intval(get_option(SVL_BOT_OPT_TTL, SVL_BOT_DEFAULT_TTL)));
    $ttl = $ttl_in > 0 ? max(60, min(86400, $ttl_in)) : $ttl_default;

    $token = svl_bot_create_token($code, $ttl, 'tg-bot:' . $tg_user, $post_id);
    if (!$token) {
        return new WP_Error('svl_bot_token', 'Token creation failed', array('status' => 500));
    }

    $base = ($post_id > 0) ? get_permalink($post_id) : home_url('/');
    $url = rest_url('vip/v1/redeem/' . rawurlencode($token) . '/' . max(0, $post_id));

    return rest_ensure_response(array(
        'token'      => $token,
        'url'        => $url,
        'target'     => $base,
        'code'       => $code,
        'ttl'        => $ttl,
        'expires_at' => gmdate('c', time() + $ttl),
    ));
}

/**
 * Public token redemption endpoint.
 *
 * This intentionally does not rely on the front-end ?vip_token=... handler:
 * full-page caches / reverse proxies can serve the post before WordPress gets
 * a chance to run init hooks. REST requests bypass that page-cache path, so the
 * bot link can reliably set the cookie and then redirect to the article.
 */
function svl_bot_rest_redeem($request) {
    $token = svl_bot_read_redeem_token($request);
    $post_id = intval($request->get_param('post_id'));

    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        svl_bot_set_cookie('vip_magic_status', 'invalid', time() + 60);
        return svl_bot_redirect_response(
            $post_id > 0 ? get_permalink($post_id) : home_url('/'),
            'bad-format-len-' . strlen($token) . '-' . substr(preg_replace('/[^A-Za-z0-9_-]/', '_', $token), 0, 16)
        );
    }

    $data = svl_bot_lookup_token($token);
    if (!$data || empty($data['code'])) {
        svl_bot_set_cookie('vip_magic_status', 'invalid', time() + 60);
        return svl_bot_redirect_response($post_id > 0 ? get_permalink($post_id) : home_url('/'), 'not-found');
    }

    $code = trim((string) $data['code']);
    if (!empty($data['post_id'])) {
        $post_id = intval($data['post_id']);
    }

    $cookie_name = 'vip_access_' . preg_replace('/[^a-z0-9]/', '', strtolower($code));
    $days = function_exists('svl_opt') ? intval(svl_opt('svl_cookie_days') ?: 7) : 7;
    $expires = time() + max(1, $days) * DAY_IN_SECONDS;
    $note = isset($data['note']) ? (string) $data['note'] : '';
    if (strpos($note, 'tg-bot:') === 0) {
        $access_source = 'telegram';
    } elseif (strpos($note, 'api:') === 0) {
        $access_source = 'arena';
    } else {
        $access_source = 'magic';
    }

    // hs-manacost.ru: a signed, HttpOnly grant instead of the forgeable vip_access_<code> cookie.
    svl_unlock_grant($code);
    svl_bot_set_cookie('kh_review_access_source', $access_source, $expires);
    svl_bot_set_cookie('vip_magic_status', 'success', time() + 60);

    svl_bot_burn_token($token);

    if (function_exists('svl_pro_log')) {
        svl_pro_log(array(
            'code'    => $code,
            'post_id' => $post_id,
            'referer' => 'telegram-bot',
            'is_fail' => 0,
        ));
    }

    $stats = get_option('svl_locker_stats', array());
    if (!is_array($stats)) $stats = array();
    $stats[$code] = isset($stats[$code]) ? intval($stats[$code]) + 1 : 1;
    update_option('svl_locker_stats', $stats, false);

    $target = $post_id > 0 ? get_permalink($post_id) : home_url('/');
    return svl_bot_redirect_response($target, 'success');
}

function svl_bot_read_redeem_token($request) {
    $url_params = method_exists($request, 'get_url_params') ? $request->get_url_params() : array();
    foreach (array('kha', 'v', 'svl_token', 'vip_token', 'token') as $key) {
        if (isset($url_params[$key])) {
            $value = sanitize_text_field((string) $url_params[$key]);
            if ($value !== '') return $value;
        }
    }

    $query = method_exists($request, 'get_query_params') ? $request->get_query_params() : array();
    foreach (array('kha', 'v', 'svl_token', 'vip_token', 'token') as $key) {
        $value = null;
        if (isset($query[$key])) {
            $value = $query[$key];
        } elseif (isset($_GET[$key])) {
            $value = wp_unslash($_GET[$key]);
        }
        if (is_array($value)) {
            $value = reset($value);
        }
        $value = sanitize_text_field((string) $value);
        if ($value !== '') {
            return $value;
        }
    }
    return '';
}

function svl_bot_set_cookie($name, $value, $expires) {
    $args = array(
        'expires'  => intval($expires),
        'path'     => '/',
        'secure'   => is_ssl(),
        'httponly' => false,
        'samesite' => 'Lax',
    );
    if (defined('COOKIE_DOMAIN') && COOKIE_DOMAIN) {
        $args['domain'] = COOKIE_DOMAIN;
    }
    setcookie($name, $value, $args);
    $_COOKIE[$name] = $value;
}

function svl_bot_redirect_response($url, $status = '') {
    $fallback = home_url('/');
    $target = wp_validate_redirect((string) $url, $fallback);
    $response = new WP_REST_Response(null, 302);
    $response->header('Location', $target);
    $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    $response->header('X-SVL-Bot-Version', 'redeem-direct-db-20260602');
    if ($status !== '') {
        $response->header('X-SVL-Redeem', $status);
    }
    return $response;
}

function svl_bot_get_magic_tokens_direct() {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
        'svl_magic_tokens'
    ));
    if ($raw === null) return array();
    $arr = maybe_unserialize($raw);
    return is_array($arr) ? $arr : array();
}

function svl_bot_save_magic_tokens_direct($arr) {
    if (!is_array($arr)) $arr = array();
    update_option('svl_magic_tokens', $arr, false);
    wp_cache_delete('svl_magic_tokens', 'options');
    wp_cache_delete('alloptions', 'options');
}

function svl_bot_lookup_token($token) {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return false;
    $arr = svl_bot_get_magic_tokens_direct();
    if (empty($arr[$token]) || !is_array($arr[$token])) return false;
    $t = $arr[$token];
    if (!empty($t['used_at'])) return false;
    if (!empty($t['expires']) && intval($t['expires']) < time()) return false;
    return $t;
}

function svl_bot_burn_token($token) {
    $arr = svl_bot_get_magic_tokens_direct();
    if (empty($arr[$token]) || !is_array($arr[$token])) return;
    $arr[$token]['used_at'] = time();
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    $arr[$token]['used_ip'] = mb_substr($ip, 0, 64);
    svl_bot_save_magic_tokens_direct($arr);
}

/**
 * Writes a short-lived (seconds-based) token directly into svl_magic_tokens.
 * The svl-magic.php redeem handler will pick it up on ?vip_token=... and burn it.
 */
function svl_bot_create_token($code, $ttl_seconds, $note = '', $post_id = 0) {
    $code = trim((string) $code);
    if ($code === '') return false;

    $arr   = svl_bot_get_magic_tokens_direct();
    $token = function_exists('svl_magic_generate_token') ? svl_magic_generate_token() : bin2hex(random_bytes(16));
    $arr[$token] = array(
        'code'    => $code,
        'created' => time(),
        'expires' => time() + max(60, intval($ttl_seconds)),
        'used_at' => 0,
        'used_ip' => '',
        'post_id' => max(0, intval($post_id)),
        'note'    => mb_substr((string) $note, 0, 200),
    );
    svl_bot_save_magic_tokens_direct($arr);
    return $token;
}

// Экран «VIP → Telegram-бот» — admin/bot.php.
