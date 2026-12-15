<?php
/**
 * Minimal WordPress stand-in for rendering the arena feed shortcode offline.
 *
 * Input (JSON on stdin): options, get, rows, max_created, week_count,
 * class_counts, hero_counts, records, call ("shortcode" | "ajax_filter" |
 * "sanitize_patch_date"), value,
 * atts, post.
 * Output (JSON): html, ajax payload or sanitized value, plus every SQL statement issued.
 */

$input = json_decode(stream_get_contents(STDIN), true);
if (!is_array($input)) {
    fwrite(STDERR, "invalid input\n");
    exit(2);
}

define('ABSPATH', '/unused/');
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);
define('ARRAY_A', 'ARRAY_A');

$GLOBALS['maf_options'] = isset($input['options']) ? $input['options'] : array();
$GLOBALS['maf_json'] = null;
$GLOBALS['maf_slot_html'] = isset($input['slot_html']) ? $input['slot_html'] : array();

function add_filter() {}
function add_action() {}
function add_shortcode() {}
function apply_filters($hook, $value, ...$args) { return isset($GLOBALS['maf_slot_html'][$args[0] ?? '']) ? $value . $GLOBALS['maf_slot_html'][$args[0]] : $value; }
function register_activation_hook() {}
function register_deactivation_hook() {}
function wp_register_style() {}
function wp_register_script() {}
function wp_enqueue_style() {}
function wp_enqueue_script() {}
function wp_localize_script() {}
function wp_create_nonce() { return 'nonce'; }
function check_ajax_referer() { return true; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function plugin_dir_url($file) { return 'https://example.test/wp-content/plugins/manacost-arena-feed/'; }
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['maf_options']) ? $GLOBALS['maf_options'][$name] : $default; }
function get_transient($key) { return false; }
function set_transient($key, $value, $ttl = 0) { return true; }
function delete_transient($key) { return true; }
function is_user_logged_in() { return false; }
function get_current_user_id() { return 0; }
function wp_salt($scheme = '') { return 'salt'; }
function wp_timezone() { return new DateTimeZone('Europe/Moscow'); }
function wp_date($format, $timestamp = null) {
    $date = new DateTimeImmutable('@' . (int) $timestamp);
    return $date->setTimezone(wp_timezone())->format($format);
}
function current_time($type) { return gmdate('Y-m-d H:i:s'); }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_url($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw($value) { return (string) $value; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function wp_unslash($value) { return $value; }
function number_format_i18n($number, $decimals = 0) { return number_format((float) $number, $decimals, ',', ' '); }
function is_page($slug) { return ($GLOBALS['input']['page'] ?? '') === $slug; }
function shortcode_atts($defaults, $atts) { return array_merge($defaults, is_array($atts) ? $atts : array()); }
function checked($a, $b) { echo (string) $a === (string) $b ? " checked='checked'" : ''; }
function selected($a, $b) { echo (string) $a === (string) $b ? " selected='selected'" : ''; }
function disabled($value) { echo $value ? " disabled='disabled'" : ''; }
function wp_send_json_success($data) { $GLOBALS['maf_json'] = $data; }
function add_settings_error($setting, $code, $message) { $GLOBALS['maf_settings_errors'][] = $code; }

final class Maf_Fake_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $queries = array();
    private $input;

    public function __construct(array $input) {
        $this->input = $input;
    }

    public function prepare($sql, ...$args) {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $sql = str_replace(array('%d', '%s', '%f'), array('%d', "'%s'", '%F'), $sql);
        return vsprintf($sql, $args);
    }

    public function esc_like($text) {
        return addcslashes($text, '_%\\');
    }

    public function get_var($sql) {
        $this->queries[] = $sql;
        if (strpos($sql, 'MAX(created_at)') !== false) {
            return $this->input['max_created'] ?? 0;
        }
        if (strpos($sql, 'SHOW TABLES') !== false) {
            return 'wp_manacost_arena_images';
        }
        if (strpos($sql, 'REPLACE(record_label') !== false) {
            return $this->input['perfect_count'] ?? 0;
        }
        if (strpos($sql, 'WHERE created_at >=') !== false) {
            return $this->input['week_count'] ?? 0;
        }
        return count($this->input['rows'] ?? array()) ?: 1;
    }

    public function get_results($sql, $output = null) {
        $this->queries[] = $sql;
        if (strpos($sql, 'GROUP BY class_slug') !== false) {
            return $this->group_rows($this->input['class_counts'] ?? array());
        }
        if (strpos($sql, 'GROUP BY hero_power_class_slug') !== false) {
            return $this->group_rows($this->input['hero_counts'] ?? array());
        }
        if (strpos($sql, 'manacost_arena_votes') !== false) {
            return array();
        }
        $rows = array();
        foreach ($this->input['rows'] ?? array() as $row) {
            $rows[] = (object) $row;
        }
        return $rows;
    }

    public function get_col($sql) {
        $this->queries[] = $sql;
        return $this->input['records'] ?? array();
    }

    public function query($sql) {
        $this->queries[] = $sql;
        return 1;
    }

    private function group_rows(array $counts) {
        $rows = array();
        foreach ($counts as $slug => $total) {
            $rows[] = (object) array('slug' => $slug, 'total' => $total);
        }
        return $rows;
    }
}

$GLOBALS['wpdb'] = new Maf_Fake_Wpdb($input);

require dirname(__DIR__, 2) . '/wordpress/plugins/manacost-arena-feed/manacost-arena-feed.php';

$_GET = isset($input['get']) ? $input['get'] : array();
$_POST = isset($input['post']) ? $input['post'] : array();
$call = isset($input['call']) ? $input['call'] : 'shortcode';
$output = array();

if ($call === 'ajax_filter') {
    Manacost_Arena_Feed::ajax_filter();
    $output['json'] = $GLOBALS['maf_json'];
} elseif ($call === 'sanitize_patch_date') {
    $output['value'] = Manacost_Arena_Feed::sanitize_patch_date($input['value']);
    $output['settings_errors'] = $GLOBALS['maf_settings_errors'] ?? array();
} else {
    $output['html'] = Manacost_Arena_Feed::shortcode(isset($input['atts']) ? $input['atts'] : array());
}

$output['queries'] = $GLOBALS['wpdb']->queries;
echo json_encode($output, JSON_UNESCAPED_UNICODE);
