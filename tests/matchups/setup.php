<?php
/** Disposable catalogue and deterministic Data API behind the real HTTP client. */
if (wp_get_environment_type() !== 'local' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Requires disposable local WordPress');
}
if (in_array('reset', $args, true)) {
    delete_option('hs_matchups_disabled');
    delete_option('hs_matchups_standard_legend');
    return;
}
update_option('hs_manacost_site_header', '1', false);
$decks = [
    ['Frost Mage', 'Фрост Маг', 'mage'], ['Shadow Priest', 'Жрец Тьмы', 'priest'],
    ['Quest Rogue', 'Квест Разбойник', 'rogue'], ['Blood DK', 'Рыцарь смерти на крови', 'deathknight'],
    ['Zee Shaman', 'Шаман Зи', 'shaman'], ['Big Druid', 'Биг Друид', 'druid'],
    ['Secret Hunter', 'Секрет Охотник', 'hunter'], ['Zoo Warlock', 'Зоолок', 'warlock'],
    ['Holy Paladin', 'Холи Паладин', 'paladin'], ['Control Warrior', 'Контроль Воин', 'warrior'],
    ['Aggro DH', 'Агро Охотник на демонов', 'demonhunter'],
];
$names = $items = $volumes = [];
for ($i = 0; $i < 96; ++$i) {
    [$en, $ru, $class] = $decks[$i % count($decks)];
    $suffix = $i < count($decks) ? '' : ' ' . (1 + intdiv($i, count($decks)));
    $en .= $suffix;
    $names[$en] = $ru . $suffix;
    $slug = HS_Archetypes_Data::slug($en);
    $items[$slug] = compact('en', 'slug', 'class') + ['name' => $en, 'games' => 6000 - $i * 60];
    $volumes['week'][$slug] = ['games' => 4000 - $i * 41];
    $volumes['day'][$slug] = ['games' => 1100 - $i * 10];
}
add_filter('hs_archetypes_russian_name', static fn($name, $en) => $names[$en] ?? $name, 20, 2);
$catalogue = ['items' => HS_Archetypes_Links::translate($items), 'fetched' => time()];
update_option(HS_Archetypes_Data::OPTION, ['formats' => ['standard' => $catalogue, 'wild' => $catalogue]], false);
foreach (['standard', 'wild'] as $format) {
    foreach ($volumes as $period => $data) {
        update_option(HS_Archetypes_Data::slice_option($format, 'all', $period), ['rows' => $data, 'fetched' => time()], false);
    }
}
$sources = ['hsguru_matchups_legend' => 60, 'hsguru_matchups_diamond_4to1' => 34, 'hsguru_matchups_wild_legend' => 96];
$requests = [];
foreach ($sources as $source => $size) {
    delete_transient('hs_koloda_' . hash('sha256', 'https://api.kolodahearthstone.com/datasets/' . $source));
}
add_filter('pre_http_request', static function ($pre, $args, $url) use ($sources, $names, &$requests) {
    $id = basename($url);
    if (!isset($sources[$id]) || $url !== 'https://api.kolodahearthstone.com/datasets/' . $id) {
        return new WP_Error('unexpected_request');
    }
    $requests[] = $id;
    $columns = array_slice(array_keys($names), 0, $sources[$id]);
    $rows = [array_map(static fn($i) => round(18 / ($i + 1), 2) . '%', array_keys($columns))];
    foreach ($columns as $i => $name) {
        $row = ['51.0', $name];
        foreach ($columns as $j => $unused) {
            $row[] = $i === $j ? '' : (string) (50 + (($j - $i) % 7) * 3.5);
        }
        $rows[] = $row;
    }
    $table = ['headers' => array_merge(['Winrate', 'Archetype'], $columns), 'rows' => $rows];
    $body = ['state' => 'ok', 'fetched_at' => gmdate('c', time() - 300), 'data' => ['source_id' => $id, 'tables' => [$table]]];
    return ['headers' => ['content-type' => 'application/json'], 'body' => wp_json_encode($body),
        'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);
delete_option('hs_matchups_disabled');
HS_Matchups_Sync::schedule();
if ('hourly' !== wp_get_scheduled_event('hs_matchups_sync')->schedule) {
    throw new RuntimeException('Hourly event missing');
}
do_action('hs_matchups_sync');
if ($requests !== array_keys($sources)) {
    throw new RuntimeException('Expected exactly three matrix requests');
}
foreach (['standard_legend', 'standard_diamond', 'wild_legend'] as $key) {
    $option = 'hs_matchups_' . $key;
    if (!get_option($option) || isset(wp_load_alloptions()[$option])) {
        throw new RuntimeException('Missing or autoloaded ' . $option);
    }
}
echo "Hourly import and non-autoloaded snapshots OK\n";
