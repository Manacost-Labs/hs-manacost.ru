<?php
/**
 * Server-side unlock for [vip_locker] (hs-manacost.ru).
 *
 * The Koloda locker shipped the locked HTML inside every page (Base64+ROT13)
 * and the access code in a data attribute, so anyone could read a locked
 * article from the page source or the REST API. Now the page carries neither:
 *
 * - POST /wp-json/svl/v1/unlock {post_id, index, code?} renders the locked
 *   part of one locker only when the code matches, the visitor holds a signed
 *   access grant for that code, or the user can edit the post.
 * - Grants live in the HttpOnly cookie `svl_access`, signed with an HMAC of
 *   the site salts, so they cannot be forged or carried to another code.
 *   Bot and magic links issue the same grant.
 * - The readable cookie `svl_has_access` only tells the page script that an
 *   automatic unlock request is worth sending; it grants nothing.
 * - Attempts are limited per IP.
 *
 * Pages stay identical for every visitor, so page and edge caches keep working.
 *
 * @package Manacost
 */

if (!defined('ABSPATH')) {
    exit;
}

const SVL_ACCESS_COOKIE = 'svl_access';
const SVL_ACCESS_HINT   = 'svl_has_access';
const SVL_ACCESS_MAX    = 40;   // codes kept in one grant cookie
const SVL_RATE_FAILS    = 10;   // wrong codes per IP per window
const SVL_RATE_CALLS    = 120;  // unlock calls per IP per window
const SVL_RATE_WINDOW   = 900;  // seconds

function svl_unlock_normalize_code($code) {
    return strtolower(trim((string) $code));
}

function svl_unlock_secret() {
    return wp_salt('secure_auth') . '|svl-access';
}

/** Short keyed digest of a code: the cookie never contains the code itself. */
function svl_unlock_code_key($code) {
    return substr(hash_hmac('sha256', svl_unlock_normalize_code($code), svl_unlock_secret()), 0, 20);
}

/**
 * @return array<string, int> code key => expiry timestamp
 */
function svl_unlock_read_grants() {
    $raw = isset($_COOKIE[SVL_ACCESS_COOKIE]) ? (string) wp_unslash($_COOKIE[SVL_ACCESS_COOKIE]) : '';
    $parts = explode('.', $raw);
    if (count($parts) !== 2 || strlen($raw) > 4096) {
        return array();
    }
    list($payload, $sig) = $parts;
    if (!hash_equals(hash_hmac('sha256', $payload, svl_unlock_secret()), $sig)) {
        return array();
    }
    $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
    if (!is_array($data)) {
        return array();
    }
    $now = time();
    $grants = array();
    foreach ($data as $key => $exp) {
        if (is_string($key) && preg_match('/^[a-f0-9]{20}$/', $key) && (int) $exp > $now) {
            $grants[$key] = (int) $exp;
        }
    }
    return $grants;
}

/** Adds a signed grant for $code and the readable hint cookie. */
function svl_unlock_grant($code) {
    $days = function_exists('svl_opt') ? (int) (svl_opt('svl_cookie_days') ?: 7) : 7;
    $exp = time() + max(1, $days) * DAY_IN_SECONDS;
    $grants = svl_unlock_read_grants();
    $grants[svl_unlock_code_key($code)] = $exp;
    arsort($grants);
    $grants = array_slice($grants, 0, SVL_ACCESS_MAX, true);
    $payload = rtrim(strtr(base64_encode((string) wp_json_encode($grants)), '+/', '-_'), '=');
    $value = $payload . '.' . hash_hmac('sha256', $payload, svl_unlock_secret());
    $cookie_exp = max($grants);
    $base = array(
        'expires'  => $cookie_exp,
        'path'     => '/',
        'secure'   => is_ssl(),
        'samesite' => 'Lax',
    );
    if (defined('COOKIE_DOMAIN') && COOKIE_DOMAIN) {
        $base['domain'] = COOKIE_DOMAIN;
    }
    if (!headers_sent()) {
        setcookie(SVL_ACCESS_COOKIE, $value, $base + array('httponly' => true));
        setcookie(SVL_ACCESS_HINT, '1', $base + array('httponly' => false));
    }
    $_COOKIE[SVL_ACCESS_COOKIE] = $value;
}

function svl_unlock_has_grant($code) {
    $grants = svl_unlock_read_grants();
    return isset($grants[svl_unlock_code_key($code)]);
}

function svl_unlock_client_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
}

/** Counts one event against the per-IP budget; true when the budget is exhausted. */
function svl_unlock_rate_hit($kind, $limit) {
    $ip = svl_unlock_client_ip();
    if ($ip === '') {
        return false;
    }
    $key = 'svl_rl_' . $kind . '_' . md5($ip);
    $count = (int) get_transient($key);
    if ($count >= $limit) {
        return true;
    }
    set_transient($key, $count + 1, SVL_RATE_WINDOW);
    return false;
}

function svl_unlock_rate_blocked($kind, $limit) {
    $ip = svl_unlock_client_ip();
    return $ip !== '' && (int) get_transient('svl_rl_' . $kind . '_' . md5($ip)) >= $limit;
}

/**
 * The $index-th [vip_locker] of a post, in rendering order.
 *
 * @return array{code: string, content: string}|null
 */
function svl_unlock_find_locker($post, $index) {
    $content = (string) $post->post_content;
    if (!has_shortcode($content, 'vip_locker')) {
        return null;
    }
    // The pattern is not anchored, so lockers nested in the parchment su_note
    // frame are found too; textual order is the rendering order.
    if (!preg_match_all('/' . get_shortcode_regex(array('vip_locker')) . '/s', $content, $matches, PREG_SET_ORDER)) {
        return null;
    }
    $found = array();
    foreach ($matches as $m) {
        if ($m[1] === '[' && $m[6] === ']') {
            continue; // escaped [[vip_locker]]
        }
        $atts = shortcode_parse_atts($m[3]);
        $found[] = array(
            'code'    => is_array($atts) && isset($atts['code']) ? (string) $atts['code'] : '',
            'content' => (string) $m[5],
        );
    }
    if (!isset($found[$index])) {
        return null;
    }
    $locker = $found[$index];
    if (trim($locker['code']) === '') {
        $locker['code'] = (string) (function_exists('svl_opt') ? (svl_opt('svl_default_code') ?: '12345') : '12345');
    }
    return $locker;
}

add_action('rest_api_init', 'svl_unlock_register_route');
function svl_unlock_register_route() {
    register_rest_route('svl/v1', '/unlock', array(
        'methods'             => 'POST',
        'callback'            => 'svl_unlock_rest',
        'permission_callback' => '__return_true',
        'args'                => array(
            'post_id' => array('type' => 'integer', 'required' => true, 'minimum' => 1),
            'index'   => array('type' => 'integer', 'required' => false, 'minimum' => 0, 'default' => 0),
            'code'    => array('type' => 'string', 'required' => false, 'default' => ''),
        ),
    ));
}

function svl_unlock_response($data, $status = 200) {
    $response = new WP_REST_Response($data, $status);
    $response->header('Cache-Control', 'no-store, private, max-age=0');
    $response->header('Vary', 'Cookie');
    return $response;
}

function svl_unlock_rest(WP_REST_Request $request) {
    if (svl_unlock_rate_hit('call', SVL_RATE_CALLS)) {
        return svl_unlock_response(array('ok' => false, 'reason' => 'rate'), 429);
    }

    $post = get_post((int) $request->get_param('post_id'));
    if (!$post || $post->post_status !== 'publish' || post_password_required($post) || !is_post_publicly_viewable($post)) {
        return svl_unlock_response(array('ok' => false, 'reason' => 'not_found'), 404);
    }
    $locker = svl_unlock_find_locker($post, (int) $request->get_param('index'));
    if (!$locker) {
        return svl_unlock_response(array('ok' => false, 'reason' => 'not_found'), 404);
    }

    $code = (string) $request->get_param('code');
    $via = '';
    if ($code !== '') {
        if (svl_unlock_rate_blocked('fail', SVL_RATE_FAILS)) {
            return svl_unlock_response(array('ok' => false, 'reason' => 'rate'), 429);
        }
        $code = mb_substr($code, 0, 64);
        if (hash_equals(svl_unlock_normalize_code($locker['code']), svl_unlock_normalize_code($code))) {
            $via = 'code';
            svl_unlock_grant($locker['code']);
        } else {
            svl_unlock_rate_hit('fail', SVL_RATE_FAILS);
            svl_unlock_log_attempt($locker['code'], $post->ID, $request, $code);
            return svl_unlock_response(array('ok' => false, 'reason' => 'wrong_code'), 403);
        }
    } elseif (svl_unlock_has_grant($locker['code'])) {
        $via = 'grant';
    } elseif (current_user_can('edit_post', $post->ID)) {
        $via = 'editor';
    } else {
        return svl_unlock_response(array('ok' => false, 'reason' => 'locked'), 403);
    }

    if ($via === 'code') {
        svl_unlock_log_attempt($locker['code'], $post->ID, $request, '');
    }

    return svl_unlock_response(array(
        'ok'   => true,
        'via'  => $via,
        'html' => svl_unlock_render($post, $locker['content']),
    ));
}

/** Renders the locked part as the article page would. */
function svl_unlock_render($post, $content) {
    $previous = $GLOBALS['post'] ?? null;
    $GLOBALS['post'] = $post;
    setup_postdata($post);
    $GLOBALS['svl_rendering_unlocked'] = true;
    ob_start();
    echo do_shortcode(wpautop(shortcode_unautop($content)));
    $html = (string) ob_get_clean();
    $GLOBALS['svl_rendering_unlocked'] = false;
    $html = (string) apply_filters('svl_inner_content', $html);
    if ($previous) {
        $GLOBALS['post'] = $previous;
        setup_postdata($previous);
    } else {
        wp_reset_postdata();
    }
    return $html;
}

/** Keeps the locker statistics the Koloda admin screens read. */
function svl_unlock_log_attempt($code, $post_id, WP_REST_Request $request, $attempted) {
    $referer = esc_url_raw((string) $request->get_param('referer'));
    if ($attempted === '') {
        $stats = get_option('svl_locker_stats', array());
        $stats[$code] = isset($stats[$code]) ? $stats[$code] + 1 : 1;
        update_option('svl_locker_stats', $stats);
    } else {
        $fails = get_option('svl_failed_attempts', array());
        $fails[] = array('t' => time(), 'a' => mb_substr(sanitize_text_field($attempted), 0, 64), 'c' => $code, 'p' => (int) $post_id);
        if (count($fails) > 1000) {
            $fails = array_slice($fails, -1000);
        }
        update_option('svl_failed_attempts', $fails, false);
    }
    if (function_exists('svl_pro_log')) {
        $row = array('code' => $code, 'post_id' => (int) $post_id, 'referer' => $referer, 'is_fail' => $attempted === '' ? 0 : 1);
        if ($attempted !== '') {
            $row['attempted'] = mb_substr(sanitize_text_field($attempted), 0, 64);
        }
        svl_pro_log($row);
    }
}
