<?php
// A single Git revision supplies both formats. One failed download must never replace half the dictionary.
$head = 'https://api.github.com/repos/Manacost-Labs/Morph/commits/main';
$sha = str_repeat('a', 40);
$base = "https://raw.githubusercontent.com/Manacost-Labs/Morph/$sha/data/names/";
$github = [$head => ['code' => 200, 'body' => $sha]];
foreach (['standard', 'wild'] as $mode) {
    $data = json_decode(file_get_contents(__DIR__ . "/../../../wordpress/mu-plugins/hs-archetypes/morph-$mode.json"), true);
    $data['Burn Rogue'] = ['ru' => 'Новое имя'];
    $github[$base . $mode . '.json'] = ['code' => 200, 'body' => json_encode($data)];
}
check(HS_Archetypes_Data::display_name('burn-rogue', 'Old') === 'Агро Разбойник' && empty($fetches), 'Read bundled labels offline');
$purged = [];
HS_Archetypes_Sync::cron();
$urls = array_merge(...$purged);
foreach (['/meta/', '/meta/wild/', '/matchups/', '/matchups/wild/', '/archetypes/', '/vs-radar/'] as $path) {
    check(in_array('https://hs-manacost.ru' . $path, $urls, true) && in_array('https://hs-manacost.com' . $path, $urls, true), 'Purge both hosts for ' . $path);
}
$key = 'hs_archetypes_morph_names';
check(($options[$key]['sha'] ?? '') === $sha && $autoload[$key] === false && count($fetches) === 3, 'Hourly import stores a single non-autoloaded revision');
check(HS_Archetypes_Data::display_name('burn-rogue', 'Old') === 'Новое имя', 'Warm compact cache reflects new name');
$last = $options[$key];
check(!HS_Archetypes_Morph_Sync::refresh() && count($fetches) === 4, 'Unchanged revision only checks HEAD');
$next = str_repeat('b', 40);
$github[$head]['body'] = $next;
$other = str_replace($sha, $next, $base);
$github[$other . 'standard.json'] = $github[$base . 'standard.json'];
foreach ([null, '{', '{}', str_replace('Burn Rogue', '<script>', $github[$base . 'wild.json']['body'])] as $body) {
    if ($body !== null) $github[$other . 'wild.json'] = ['code' => 200, 'body' => $body];
    check(!HS_Archetypes_Morph_Sync::refresh() && $options[$key] === $last, 'Reject partial, malformed, truncated and unsafe revisions');
}
$github[$head]['body'] = '../other';
$count = count($fetches);
check(!HS_Archetypes_Morph_Sync::refresh() && count($fetches) === $count + 1 && $options[$key] === $last, 'Reject invalid commit before forming URLs');
check('Новое имя' === apply_filters('hs_decks_related_archetype_name', 'Burn Rogue'), 'Related deck heading uses the latest Morph version');
foreach ([403, 429] as $status) {
    $github[$head] = ['code' => $status, 'body' => '', 'retry-after' => '7200'];
    $count = count($fetches);
    check(!HS_Archetypes_Morph_Sync::refresh() && $transient_ttl['hs_archetypes_morph_wait'] === 7200, 'Honour Retry-After');
    check(!HS_Archetypes_Morph_Sync::refresh() && count($fetches) === $count + 1 && $options[$key] === $last, 'No requests while throttled');
    delete_transient('hs_archetypes_morph_wait');
}
$options['hs_archetypes_morph_disabled'] = 1;
$count = count($fetches);
check(!HS_Archetypes_Morph_Sync::refresh() && count($fetches) === $count && $options[$key] === $last, 'Disable remote sync without losing names');
