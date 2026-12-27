<?php
// The patch list, its structured data and real links must cover eligible details even during a partial refresh.
(static function (array $snapshot): void {
    global $options, $graph;
    $initial = $options;
    $slug = 'c-thun-druid';
    $url = home_url('/archetypes/' . $slug . '/');
    $snapshot['formats']['standard']['items'][$slug]['pop'] = 66;
    unset($snapshot['slices']['standard:all:patch']['rows'][$slug], $snapshot['slices']['standard:legend:week']['rows'][$slug]);
    HS_Archetypes_Data::save($snapshot);
    $list = page('/archetypes/');
    check(str_contains($list, 'href="' . $url . '"'), 'A partial all-ranks slice must not orphan an eligible detail');
    $graph->added = [];
    HS_Archetypes_Seo::graph($graph);
    $nodes = array_column($graph->added, null, '@type');
    check($nodes['ItemList']['itemListElement'][0]['url'] === $url, 'Structured list follows the real default links');
    check(!str_contains(page('/archetypes/?rank=legend&period=week'), 'href="' . $url . '"')
        && !in_array($slug, array_column(HS_Archetypes_Data::rows('standard', 'all', 'patch'), 'slug'), true),
        'Neither a filtered view nor the meta consumer inherits all-ranks catalogue rows');
    $group = [];
    foreach (range(1, 13) as $position) {
        $key = 'new-druid-' . $position;
        $snapshot['formats']['standard']['items'][$key] = array_replace($snapshot['formats']['standard']['items'][$slug], [
            'slug' => $key, 'en' => 'New Druid ' . $position, 'name' => 'Друид ' . $position,
            'pop' => 14 - $position, 'games' => $position > 1 ? 1100 : 999, 'decks' => [],
        ]);
        if ($position > 1) {
            $group[] = $key;
        }
    }
    HS_Archetypes_Data::save($snapshot);
    $inbound = [];
    foreach ($group as $key) {
        $html = page('/archetypes/' . $key . '/');
        preg_match_all('~href="https://hs-manacost.ru/archetypes/(new-druid-[0-9]+)/"~', $html, $matches);
        $others = array_diff($matches[1], [$key]);
        check(!in_array('new-druid-1', $others, true), 'Related slots prefer eligible guides before thin ones');
        $inbound = array_merge($inbound, $others);
    }
    check(!array_diff($group, $inbound), 'Even the least popular eligible guide receives a sibling link');
    $options = $initial;
    HS_Archetypes_Data::forget();
})($snapshot);

// A successful catalogue poll by itself is not a content update to every detail.
(static function (array $snapshot, array $catalog): void {
    global $options, $graph, $purged, $host, $requests, $option_reads, $transients;
    $initial = $options;
    $cache = $transients;
    $files = Manacost_Koloda_API::$files;
    $path = '/archetypes/c-thun-druid/';
    $other = '/archetypes/quest-priest/';
    $gone = '/archetypes/mug-shaman/';
    $dates = static function (): array {
        preg_match_all('~<loc>https://hs-manacost.ru([^<]+)</loc><lastmod>([^<]+)</lastmod>~', HS_Archetypes_Seo::sitemap_xml(), $rows);
        return array_combine($rows[1], array_map('strtotime', $rows[2]));
    };
    $snapshot['formats']['standard']['items']['c-thun-druid']['games'] = 999;
    // Simulate an existing deployment with no record of the first date of inclusion.
    HS_Archetypes_Data::save($snapshot);
    $index = HS_Archetypes_Data::OPTION;
    foreach (array_keys($options[$index]['formats']['standard']['items']) as $slug) {
        unset($options[$index]['formats']['standard']['items'][$slug]['listed_at'], $options[$index]['formats']['standard']['items'][$slug]['modified']);
    }
    HS_Archetypes_Data::forget();
    $prior = $dates();
    check(!isset($prior[$path]) && isset($prior[$other], $prior[$gone]), 'Known prior sitemap membership');
    array_pop($catalog['data']);
    $catalog['meta']['count'] = count($catalog['data']);
    $catalog['data'][0]['games'] = 1000;
    $catalog['meta']['fetched_at'] = gmdate('c', time() - HOUR_IN_SECONDS);
    Manacost_Koloda_API::$files['catalog-standard'] = $catalog;
    $purged = [];
    $requests = [];
    $start = time();
    HS_Archetypes_Sync::run();
    $option_reads = [];
    HS_Archetypes_Data::forget();
    $after = $dates();
    check(isset($after[$path]) && $after[$path] >= $start && $after[$path] <= time() && !isset($after[$gone]),
        'The sitemap uses the actual promotion time and drops pages that left the catalogue');
    check($after[$other] === $prior[$other], 'Unchanged guides keep their own lastmod at a new catalogue timestamp');
    check(array_keys($option_reads) === [$index], 'Sitemap freshness is in the index, with no per-detail option reads');
    $item = HS_Archetypes_Data::item('standard', 'c-thun-druid');
    check($item['listed_at'] === $after[$path] && empty(HS_Archetypes_Data::item('standard', 'quest-priest')['listed_at']),
        'Record newly observed eligibility without inventing historical inclusion dates');
    check(in_array(['/v1/hsguru/archetypes/analysis', ['archetype' => rawurlencode("C'Thun Druid"), 'format' => 'standard']], $requests, true),
        'Newly eligible details are refreshed with an encoded query before their normal deadline');
    page($path);
    $graph->added = [];
    HS_Archetypes_Seo::graph($graph);
    $nodes = array_column($graph->added, null, '@type');
    check(strtotime($nodes['WebPage']['dateModified']) === $after[$path], 'The WebPage and sitemap agree on data freshness');
    $cleared = array_merge(...$purged);
    foreach (['https://hs-manacost.ru', 'https://hs-manacost.com'] as $site) {
        foreach ([$path, $gone, '/archetypes/', '/sitemap-archetypes.xml'] as $route) {
            check(in_array($site . $route, $cleared, true), 'Cached route invalidated on threshold crossing: ' . $site . $route);
        }
    }
    $catalog['meta']['fetched_at'] = gmdate('c', time() - 300);
    Manacost_Koloda_API::$files['catalog-standard'] = $catalog;
    HS_Archetypes_Sync::run();
    check($after === $dates(), 'An identical data refresh leaves page and list modification dates untouched');
    $item = HS_Archetypes_Data::item('standard', 'c-thun-druid');
    check($item['listed_at'] === $after[$path], 'Later imports preserve the inclusion date while the guide remains eligible');
    $catalog['data'][0]['games'] = 999;
    $catalog['meta']['fetched_at'] = gmdate('c', time() - 60);
    Manacost_Koloda_API::$files['catalog-standard'] = $catalog;
    HS_Archetypes_Sync::run();
    check(!isset($dates()[$path]) && empty(HS_Archetypes_Data::item('standard', 'c-thun-druid')['listed_at']),
        'Demotion ends this eligibility interval');
    $host = 'https://hs-manacost.com';
    HS_Archetypes_Page::purge([$path]);
    check(in_array('https://hs-manacost.ru' . $path, end($purged), true), 'A mirror-initiated refresh also purges the primary');
    $host = 'https://fixture.invalid';
    HS_Archetypes_Page::purge([$path]);
    check(end($purged) === [$host . $path], 'An isolated fixture never purges the public domains');
    $host = 'https://hs-manacost.ru';
    Manacost_Koloda_API::$files = $files;
    $options = $initial;
    $transients = $cache;
    HS_Archetypes_Data::forget();
})($snapshot, $catalog);

// Neither a high count in a rank slice nor a legacy term may bypass the 1,000 game catalogue threshold.
(static function (array $snapshot) use ($seo): void {
    global $options, $sitemap_terms, $transients, $no_store;
    $initial = $options;
    $cache = $transients;
    $path = '/archetypes/c-thun-druid/';
    $old = '/standard/archetypes/standard/c-thun-druid/';
    $archive = home_url('/deck-archetype/druid/');
    $sitemap_terms = [(object)['term_id' => 77, 'slug' => 'druid', 'count' => 4]];
    $snapshot['formats']['standard']['items']['c-thun-druid']['term'] = ['id' => 77, 'url' => '/deck-archetype/druid/'];
    $snapshot['slices']['standard:all:patch']['rows']['c-thun-druid']['wr'] = 99;
    foreach ([999, 1000, 999] as $games) {
        $snapshot['formats']['standard']['items']['c-thun-druid']['games'] = $games;
        HS_Archetypes_Data::save($snapshot);
        HS_Archetypes_Links::save($snapshot);
        $eligible = $games >= 1000;
        [, , $canonical, $robots, $ip] = $seo($path);
        check($canonical === home_url($path) && empty($robots['noindex']) === $eligible && in_array('index', $ip, true) === $eligible
            && str_contains(HS_Archetypes_Seo::sitemap_xml(), '<loc>' . home_url($path) . '</loc>') === $eligible,
            'The same sample controls robots and sitemap for ' . $games);
        check($no_store === !$eligible && apply_filters('do_rocket_generate_caching_files', true) === $eligible
            && apply_filters('do_rocket_generate_caching_files', false) === false, 'Thin HTML must not outlive promotion in WP Rocket or an HTTP cache');
        check((HS_Archetypes_Links::archive_path(77, '') === $path) === $eligible
            && (HS_Archetypes_Links::archive_path(77, 'standart') === $path) === $eligible
            && HS_Archetypes_Links::archive_path(77, 'volnyj') === ''
            && HS_Archetypes_Links::target(77)['url'] === home_url($path),
            'Keep direct links, redirect only to eligible pages of the requested format');
        check(in_array($archive, HS_Manacost_SEO_Sections_Sitemap::archetype_urls(), true) === !$eligible,
            'The legacy sitemap follows an eligibility change without waiting for its transient to expire');
        check(in_array('c-thun-druid', array_column(HS_Archetypes_Data::leaders()['top'], 'slug'), true) === $eligible,
            'Leaders must not promote a thin page just because its rank slice is older');
        if ($eligible) {
            check(redirect_of($old) === '301 ' . $path, 'Eligible legacy aliases use a permanent redirect');
        } else {
            check(str_contains(page($old), 'id="hs-archetypes"') && !HS_Archetypes_Seo::indexable() && HS_Archetypes_Seo::url() === home_url($path),
                'Thin legacy aliases remain useful without a permanent redirect');
        }
    }
    check(request('/standard/archetypes/wild/not-in-the-catalogue/') === ['error' => '404'], 'No guessed redirect to a missing detail');
    page('/archetypes/');
    check(!$no_store && apply_filters('do_rocket_generate_caching_files', true), 'Caching stays enabled on a public list');
    $sitemap_terms = [];
    $options = $initial;
    $transients = $cache;
    HS_Archetypes_Data::forget();
})($snapshot);
