<?php
/**
 * SVL Magic Links — одноразовые ссылки автоматической разблокировки.
 * URL формат: ?vip_token=XXXXXXXX (32 символа). Открытие = установка cookie + сжигание токена.
 */
if (!defined('ABSPATH')) exit;

// =====================================================
// 1. ХРАНИЛИЩЕ ТОКЕНОВ
// Структура: array(token => array('code'=>, 'created'=>, 'expires'=>, 'used_at'=>0, 'used_ip'=>'', 'note'=>''))
// =====================================================

function svl_magic_get_all() {
    $arr = get_option('svl_magic_tokens', array());
    return is_array($arr) ? $arr : array();
}

function svl_magic_save_all($arr) {
    update_option('svl_magic_tokens', $arr, false);
}

function svl_magic_generate_token() {
    return bin2hex(random_bytes(16)); // 32 hex chars
}

/**
 * Создаёт токен. $code обязателен, $expires_days — срок действия (0 = бессрочно).
 */
function svl_magic_create_token($code, $expires_days = 30, $note = '') {
    $code = trim($code);
    if ($code === '') return false;
    $arr = svl_magic_get_all();
    $token = svl_magic_generate_token();
    $arr[$token] = array(
        'code'    => $code,
        'created' => time(),
        'expires' => $expires_days > 0 ? time() + $expires_days * DAY_IN_SECONDS : 0,
        'used_at' => 0,
        'used_ip' => '',
        'note'    => mb_substr($note, 0, 200),
    );
    svl_magic_save_all($arr);
    return $token;
}

/**
 * Находит и валидирует токен. Возвращает данные либо false.
 */
function svl_magic_lookup_token($token) {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return false;
    $arr = svl_magic_get_all();
    if (empty($arr[$token])) return false;
    $t = $arr[$token];
    if (!empty($t['used_at'])) return false;
    if (!empty($t['expires']) && $t['expires'] < time()) return false;
    return $t;
}

/**
 * Сжигает токен (помечает использованным).
 */
function svl_magic_burn_token($token) {
    $arr = svl_magic_get_all();
    if (empty($arr[$token])) return;
    $arr[$token]['used_at'] = time();
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    $arr[$token]['used_ip'] = mb_substr($ip, 0, 64);
    svl_magic_save_all($arr);
}

// =====================================================
// 2. ОБРАБОТКА ?vip_token=XXX в URL
// Делается на early hook чтобы поставить cookie до отдачи страницы
// =====================================================

add_action('init', 'svl_magic_handle_url', 5);
function svl_magic_handle_url() {
    if (empty($_GET['vip_token'])) return;
    $token = sanitize_text_field(wp_unslash($_GET['vip_token']));
    $data  = svl_magic_lookup_token($token);
    if (!$data) {
        // Токен невалиден — устанавливаем флаг, чтобы показать сообщение
        if (!headers_sent()) setcookie('vip_magic_status', 'invalid', time() + 60, '/');
        return;
    }
    $code = $data['code'];
    $cookie_name = 'vip_access_' . preg_replace('/[^a-z0-9]/', '', strtolower($code));
    $days = (int) (svl_opt('svl_cookie_days') ?: 7);
    if (!headers_sent()) {
        nocache_headers();
        svl_unlock_grant($code); // signed, HttpOnly grant (hs-manacost.ru)
        setcookie('kh_review_access_source', 'magic', time() + $days * DAY_IN_SECONDS, '/');
        setcookie('vip_magic_status', 'success', time() + 60, '/');
    }
    svl_magic_burn_token($token);

    // Логируем как успешную разблокировку
    if (function_exists('svl_pro_log')) {
        svl_pro_log(array(
            'code'    => $code,
            'post_id' => 0,
            'referer' => 'magic-link',
            'is_fail' => 0,
        ));
    }
    // Инкрементим основную статистику
    $stats = get_option('svl_locker_stats', array());
    $stats[$code] = isset($stats[$code]) ? $stats[$code] + 1 : 1;
    update_option('svl_locker_stats', $stats);

    // Чистим URL от token, чтобы пользователь не делился ссылкой
    if (!headers_sent()) {
        $clean = remove_query_arg('vip_token');
        wp_safe_redirect($clean);
        exit;
    }
}

// Показываем баннер «активирован/невалиден» в шорткоде через классы (рендерится в JS)
add_action('wp_footer', 'svl_magic_status_notice');
function svl_magic_status_notice() {
    if (empty($_COOKIE['vip_magic_status'])) return;
    $status = sanitize_text_field(wp_unslash($_COOKIE['vip_magic_status']));
    if (!in_array($status, array('success','invalid'), true)) return;
    // Очищаем cookie
    if (!headers_sent()) setcookie('vip_magic_status', '', time() - 3600, '/');
    ?>
    <script>
    (function(){
        var status = <?php echo wp_json_encode($status); ?>;
        document.querySelectorAll('.svl-wrapper').forEach(function(w){
            var msg = w.querySelector('.svl-body');
            if (!msg) return;
            var el = document.createElement('div');
            el.className = 'svl-magic-badge';
            if (status === 'success') {
                el.style.background = 'linear-gradient(135deg,#bbf7d0,#86efac)';
                el.style.color = '#166534';
                el.innerHTML = '✨ Доступ активирован по одноразовой ссылке';
            } else {
                el.style.background = 'linear-gradient(135deg,#fecaca,#fca5a5)';
                el.style.color = '#991b1b';
                el.innerHTML = '⚠️ Ссылка недействительна или уже использована';
            }
            msg.insertBefore(el, msg.firstChild);
        });
    })();
    </script>
    <?php
}

// Экран «VIP → Ссылки доступа» — admin/links.php.
