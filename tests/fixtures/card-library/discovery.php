<?php
// The same catalog imported again must not look like thousands of edited pages.
foreach ([HS_Card_Library_Snapshot::CARDS_OPTION, HS_Card_Library_Snapshot::BG_OPTION] as $option) {
    $options[$option]['fetched'] += HOUR_IN_SECONDS;
    HS_Card_Library_Snapshot::forget();
    check($xml === HS_Card_Library_Sitemap::sitemap_xml(), 'Import time alone cannot change the sitemap: ' . $option);
    $options[$option]['fetched'] -= HOUR_IN_SECONDS;
}
HS_Card_Library_Snapshot::forget();
check(!str_contains($xml, '<lastmod>'), 'No page-level modification times are available in these snapshots');

// Give IndexPilot the page identity before it generates the graph, including pagination.
require_once WPMU_PLUGIN_DIR . '/../plugins/indexpilot/src/Schema/Graph.php';
foreach (['/library/', '/library/wild/?page=2', '/library/ebyssian-122871/', '/library/battlegrounds/', $warpPath, $bgpath] as $path) {
    request($path);
    $graph = new IndexPilot\Schema\Graph();
    $own = apply_filters('indexpilot_own_url', home_url('/'), null);
    check(home_url($path) === $own, 'Each library entry owns its page node: ' . $path);
    $graph->add(['@type' => 'WebPage', '@id' => $own . '#webpage', 'url' => $own, 'dateModified' => '2024-01-02']);
    HS_Card_Library_Seo::graph($graph);
    $node = $graph->node($own . '#webpage');
    check(!empty($node['breadcrumb']) && !empty($node['primaryImageOfPage']) && !$graph->node(home_url('/') . '#webpage'),
        'Enrich the canonical node without claiming the home ID: ' . $path);
    check(home_url($path) === $node['url'] && !isset($node['dateModified']), 'Do not date the page from the import or the home page: ' . $path);
}

/** Follow only navigable HTML links, without running the client or entering a filtered list. */
function library_links(string $html): array {
    $document = new DOMDocument();
    $document->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $links = [];
    foreach ($document->getElementsByTagName('a') as $link) {
        $href = $link->getAttribute('href');
        if (!str_starts_with($href, home_url('/library/')) || str_contains($link->getAttribute('rel'), 'nofollow')) {
            continue;
        }
        $path = substr($href, strlen(home_url('')));
        if (preg_match('~^/library/[^?#]*(?:\?page=[1-9][0-9]*)?$~D', $path) && trim($link->textContent) !== '') {
            $links[$path] = true;
        }
    }
    return $links;
}

// A Wild list the size of the live catalog should not take dozens of steps to reach the middle.
$depth = [1 => 0];
$queue = [1];
while ($queue) {
    $page = array_shift($queue);
    $nav = HS_Card_Library_Render::pages('/library/wild/', ['page' => $page], $page, 136);
    foreach (library_links($nav) as $path => $_) {
        $to = '/library/wild/' === $path ? 1 : (int) substr($path, strlen('/library/wild/?page='));
        check($to >= 1 && $to <= 136, 'A pager link must stay in the list: ' . $path);
        if (!isset($depth[$to])) {
            $depth[$to] = 1 + $depth[$page];
            $queue[] = $to;
        }
    }
}
check(count($depth) === 136 && max($depth) <= 6, 'Reach every Wild page within six clicks, got ' . max($depth));
$minionList = '/library/battlegrounds/minions/';
$shortList = library_links(HS_Card_Library_Render::pages($minionList, [], 1, 6));
foreach (range(2, 6) as $page) {
    check(isset($shortList[$minionList . '?page=' . $page]), 'Reach the whole six-page minion pool directly, missing page ' . $page);
}

// Enlarge one archive past a single preview. Separate cards with effects by empty cards,
// so the ordinary previous/next links alone would require going through noindex pages.
$beforeDiscovery = $options;
$bgManifest = $options[HS_Card_Library_Snapshot::BG_OPTION];
$bgIndex = $bgManifest['index'];
$position = $options[$bgIndex]['minion'][$minion['dbf']];
$chunkName = $bgManifest['chunks'][$position][0];
for ($n = 1; $n <= 160; ++$n) {
    $dbf = 800000 + $n;
    $options[$chunkName][$dbf] = array_replace($minion, [
        'dbf' => $dbf, 'id' => 'TEST_' . $dbf, 'slug' => 'sample-' . $dbf, 'pool' => false,
        'name' => 'Существо ' . $n, 'text' => $n % 2 ? 'Боевой клич: возьмите карту.' : '',
    ]);
    $options[$bgIndex]['minion'][$dbf] = $position;
}
HS_Card_Library_Snapshot::forget();
// Discover the cards from the library alone. Use the sitemap as an expectation, never as an entry point.
$lists = ['/library/' => true, '/library/wild/' => true, '/library/battlegrounds/' => true];
$archives = [];
foreach (HS_Card_Library_Data::BG_KINDS as $slug => [$kind]) {
    $lists['/library/battlegrounds/' . $slug . '/'] = true;
    foreach (HS_Card_Library_Snapshot::bg_cards($kind) as $row) {
        if (!$row['pool'] && '' !== $row['text']) {
            $archives[HS_Card_Library_Page::bg_card_path($row)] = true;
        }
    }
}
$seen = ['/library/' => 0];
$queue = ['/library/'];
while ($queue) {
    $path = array_shift($queue);
    $body = request($path);
    check($body && HS_Card_Library_Meta::indexable() && home_url($path) === HS_Card_Library_Seo::canonical(''), 'Clean discovery path: ' . $path);
    $links = library_links($body);
    if ('/library/battlegrounds/minions/' === $path) {
        $preview = array_intersect_key($links, $archives);
        check($preview && count($preview) <= 12, 'A bounded set of direct links into the archive, separate from the pool');
        check(!isset($links[$path . 'sample-800002/']), 'An empty archived card is not promoted in the preview');
    }
    foreach (array_diff_key($links, $seen) as $href => $_) {
        $seen[$href] = $seen[$path] + 1;
        if (isset($lists[explode('?', $href)[0]]) || isset($archives[$href])) {
            $queue[] = $href;
        }
    }
}
$expected = simplexml_load_string($xml);
check(false !== $expected, 'The library sitemap is valid XML');
foreach ($expected->url as $entry) {
    $path = substr((string) $entry->loc, strlen(home_url('')));
    check(isset($seen[$path]), 'Missing a crawlable path to ' . $path);
}
check(!array_diff_key($archives, $seen) && max(array_intersect_key($seen, $archives)) <= 5, 'Reach every archived effect from the library in five clicks or fewer');
foreach ($options[$chunkName] as $dbf => $row) {
    $options[$chunkName][$dbf]['pool'] = false;
}
$archiveOnly = request('/library/battlegrounds/minions/');
check(!str_contains($archiveOnly, 'Сбросить фильтры') && array_intersect_key(library_links($archiveOnly), $archives), 'An archive-only kind leads to cards instead of a reset loop');
$options = $beforeDiscovery;
HS_Card_Library_Snapshot::forget();

// Statistics that the card page never shows must not promote a thin page into the sitemap.
$trinketChunk = $bgManifest['chunks'][$options[$bgIndex]['trinket'][$trinket['dbf']]][0];
$options[$trinketChunk][$trinket['dbf']]['text'] = '';
$key = HS_Card_Library_Snapshot::window_key('standard', HS_Card_Library_Data::DEFAULT_RANK, HS_Card_Library_Snapshot::default_period('standard'));
$part = HS_Card_Library_Snapshot::stats_part($key, $options[HS_Card_Library_Snapshot::STATS_OPTION][$key]['gen'], $vanilla['dbf'] % HS_Card_Library_Snapshot::STATS_PARTS);
$options[$part][$vanilla['dbf']] = ['played' => 100];
foreach ([HS_Card_Library_Page::bg_card_path($trinket), HS_Card_Library_Page::card_path($vanilla)] as $path) {
    request($path);
    check(!HS_Card_Library_Meta::indexable(), 'Hidden statistics leave the card noindex: ' . $path);
    check(!str_contains(HS_Card_Library_Sitemap::sitemap_xml(), $path . '</loc>'), 'Hidden statistics must not put a noindex card in the sitemap: ' . $path);
}
$options = $beforeDiscovery;
HS_Card_Library_Snapshot::forget();
