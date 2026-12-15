<?php
define('ABSPATH', __DIR__);
define('WP_CLI', true);
$config = json_decode($argv[1], true);
$args = array_slice($argv, 2);
putenv('HS_INDEXPILOT_RECEIPT=' . $config['receipt']);
$state = $config['state'];
$writes = 0;

class WP_CLI {
    static function finish($message, $code) {
        global $state, $writes;
        echo json_encode(compact('message', 'state', 'writes'));
        exit($code);
    }
    static function success($message) { self::finish($message, 0); }
    static function error($message) { self::finish($message, 1); }
}

// The MU plugin owns taxonomy validation. This boundary only accepts one test rule.
class HS_IndexPilot_Dictionary {
    static function validated_json(string $json): string {
        $items = json_decode($json);
        if ($items === [] || $items == [(object) ['topic' => 'private fixture']]) {
            return json_encode($items);
        }
        throw new InvalidArgumentException($json);
    }
}
function current_user_can($cap) { return $GLOBALS['config']['deny'] !== $cap; }
function get_taxonomy($name) { return (object) ['cap' => (object) ['manage_terms' => "manage_$name"]]; }
function get_current_user_id() { return 73; }
function current_time($format) { return '2026-12-15 12:00:00'; }
function home_url() { return 'https://site.test'; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function wp_cache_delete($key, $group) {}
function maybe_serialize($value) { return serialize($value); }
$wpdb = new class {
    public $options = 'test_options';
    public $last_error = '';
    function suppress_errors($value = true) { return false; }
    function prepare($sql, ...$params) {
        if (!str_contains($sql, 'information_schema') && !in_array('hs_indexpilot_dictionary', $params, true)) {
            throw new RuntimeException('Missing option constraint');
        }
        return [$sql, $params];
    }
    function get_var($prepared) {
        if (!str_contains($prepared[0], 'information_schema.STATISTICS')) return 'MyISAM';
        return $GLOBALS['config']['deny'] === 'unique' ? null : '1';
    }
    function insert($table, $values) {
        global $state, $config, $writes;
        if ($table !== $this->options || $values['option_name'] !== 'hs_indexpilot_dictionary' || $values['autoload'] !== 'off') {
            throw new RuntimeException('Unexpected insert');
        }
        if ($config['race'] === 'apply') $state = ['concurrent' => true];
        if ($state !== null) return false;
        ++$writes;
        $state = unserialize($values['option_value'], ['allowed_classes' => false]);
        return 1;
    }
    function get_row($prepared) {
        global $state;
        return $state === null ? null : (object) [
            'option_id' => '19', 'option_value' => serialize($state), 'autoload' => 'off',
        ];
    }
    function query($prepared) {
        global $state, $config, $writes;
        if (is_string($prepared)) {
            return true;
        }
        [$sql, $params] = $prepared;
        if (!str_starts_with($sql, 'DELETE') || !str_contains($sql, 'BINARY')) {
            throw new RuntimeException('Expected conditional delete');
        }
        if ($config['race'] === 'rollback') {
            $state = ['concurrent' => true];
        }
        if (!in_array(serialize($state), $params, true)) {
            return 0;
        }
        ++$writes;
        $state = null;
        return 1;
    }
};
require dirname(__DIR__, 2) . '/ops/seo/indexpilot-dictionary.php';
