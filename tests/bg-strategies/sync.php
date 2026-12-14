<?php
// The only mocked boundary is WordPress and the upstream JSON client.
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
function expect($ok, $what) { if (!$ok) throw new RuntimeException($what); }
function add_shortcode(...$args) {}
function add_filter(...$args) {}
function add_action($name, $callback) { $GLOBALS['hooks'][$name] = $callback; }
function wp_get_environment_type() { return 'staging'; }
function wp_next_scheduled($name) { return $GLOBALS['scheduled'][$name] ?? false; }
function wp_schedule_event($time, $interval, $name) { $GLOBALS['scheduled'][$name] = $interval; }
function wp_clear_scheduled_hook($name) { unset($GLOBALS['scheduled'][$name]); }
function wp_json_file_decode($path, $args) { return json_decode(file_get_contents($path), true); }
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option($name, $value, $autoload) {
    expect(false === $autoload, 'No autoload');
    if ($value === get_option($name)) return false;
    $GLOBALS['options'][$name] = $value;
    return true;
}
function get_transient($name) { return $GLOBALS['locks'][$name] ?? false; }
function set_transient($name, $value, $ttl) { $GLOBALS['locks'][$name] = $value; }
function delete_transient($name) { unset($GLOBALS['locks'][$name]); }
function home_url($path = '') { return 'https://hs-manacost.ru' . $path; }
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function rocket_clean_files($urls) { $GLOBALS['purges'][] = $urls; }
function is_wp_error($v) { return $v instanceof WP_Error; }
class WP_Error {}
class Manacost_Koloda_API {
    public static function get($path, $query, $keep) {
        global $catalog, $calls, $now, $fault;
        ++$calls;
        $hs = str_starts_with($path, '/datasets/');
        $feed = basename($path);
        $stamp = gmdate('c', $now);
        $rows = [];
        foreach ($catalog['rows'] as $entry) {
            $source = $entry['sources'][$hs ? 'hs' : 'fs'] ?? null;
            if (!$source) continue;
            $id = $source['id'];
            if ($hs) $rows[] = ['comp_id'=>$id, 'source'=>'hsreplay', 'tier'=>'C', 'difficulty'=>'Hard'];
            elseif ($feed === 'composition-strategies') $rows[] = ['id'=>$id, 'metrics'=>['power_level'=>'A','difficulty'=>'Easy']];
            else $rows[] = ['id'=>$id, 'average_placement'=>3.688, 'sample_size'=> $query['mmr'] + $now % 10000];
        }
        if ($hs) {
            $data = ['source_id'=>$feed, 'fetched_at'=>$stamp, 'data'=>['structured'=>['type'=>'bg_comps', 'blocked'=>false, 'comps'=>$rows]]];
        } else {
            $meta = ['feed'=>$feed,'provider'=>'firestone','stale'=>false,'fetched_at'=>$stamp,'source_id'=>'firestone_bg_composition_strategies'];
            if ($feed === 'compositions') {
                $meta['source_id'] = 'firestone_bg_compositions_' . str_replace('-', '_', $query['period']);
                $meta += ['period'=>$query['period'],'mmr_percentile'=>$query['mmr'],'mode'=>'solo','updated_at'=>$stamp];
                if ($query['mmr'] === 1 && $query['period'] === 'last-patch') {
                    if ($fault === 'timeout') return new WP_Error();
                    if ($fault === 'wrong') $meta['mmr_percentile'] = 10;
                    if ($fault === 'mixed') $meta['updated_at'] = gmdate('c', $now - 100);
                    if ($fault === 'partial') array_pop($rows);
                    if ($fault === 'duplicate') $rows[] = $rows[0];
                    if ($fault === 'bounds') $rows[0]['average_placement'] = 9;
                    if ($fault === 'stale') $meta['stale'] = true;
                }
            }
            $data = compact('meta') + ['data'=>$rows];
        }
        return ['data'=>$data, 'stale'=>false];
    }
}
require dirname(__DIR__, 2) . '/wordpress/mu-plugins/hs-bg-strategies.php';
$catalog = HS_BG_Strategies::catalog();
$hook = 'hs_bg_strategies_sync';
$hooks['init']();
expect(wp_next_scheduled($hook) === 'hourly' && empty($calls), 'Scheduled without frontend network calls');
$now = time() - 300;
$fault = '';
$calls = 0;
$hooks[$hook]();
expect($calls === 17 && count($purges) === 1, 'Import all slices');
$live = HS_BG_Strategies_Sync::apply($catalog);
foreach ($catalog['rows'] as $slug => $row) {
    foreach (['desc', 'plan', 'tech', 'tip'] as $field) {
        expect($live['rows'][$slug][$field] === $row[$field], "Preserve guide $slug/$field");
    }
}
$entry = $live['rows']['undead-attack'];
expect($entry['sources']['hs']['tier'] === 'C' && $entry['sources']['fs']['diff'] === 'Easy', 'Both ratings');
expect($entry['boards'] === $catalog['rows']['undead-attack']['boards'], 'Keep editorial content');
$stats = $entry['sources']['fs']['stats'];
expect($stats[7][50] === [3.69, 50 + $now % 10000], 'Placement and games');
$hooks[$hook]();
$now -= 10;
$hooks[$hook]();
expect(count($purges) === 1, 'No purge on replay or older snapshot');
foreach (['timeout','wrong','mixed','partial','duplicate','bounds','stale'] as $fault) {
    $now += 15;
    $hooks[$hook]();
    $updated = HS_BG_Strategies_Sync::apply($catalog)['rows']['undead-attack']['sources']['fs']['stats'];
    expect($updated['patch'] === $stats['patch'] && $updated[3] !== $stats[3], 'Isolate bad period ' . $fault);
}
$fault = '';
$hooks[$hook]();
expect(HS_BG_Strategies_Sync::apply($catalog)['rows']['undead-attack']['sources']['fs']['stats']['patch'] !== $stats['patch'], 'Recovery');
// Retiring a provider ID should not freeze every other strategy after a patch.
$prior = $catalog;
unset($catalog['rows']['beast-blessing']);
$old = HS_BG_Strategies_Sync::apply($prior)['rows'];
$now += 60;
$hooks[$hook]();
$after = HS_BG_Strategies_Sync::apply($prior)['rows'];
expect($after['beast-blessing']['sources'] === $old['beast-blessing']['sources'], 'Retain previous sample for missing ID');
expect($after['undead-attack']['sources']['fs']['stats'] !== $old['undead-attack']['sources']['fs']['stats'], 'Advance the active set');
$catalog = $prior;
define('HS_BG_STRATEGIES_SYNC_DISABLED', true);
$calls = 0;
$hooks[$hook]();
expect(!wp_next_scheduled($hook) && !$calls, 'Disable');
