<?php
// Metadata and navigation must describe the actual, non-empty sections of this particular page.
(static function (array $analysis): void {
    global $options, $requests;
    $initial = $options;
    $calls = $requests;
    $slug = 'c-thun-druid';
    $url = '/archetypes/' . $slug . '/';
    $detail = HS_Archetypes_Data::detail_option('standard', $slug);
    $extra = HS_Archetypes_Data::extra_option('standard', $slug);
    $matrix = HS_Archetypes_Matchups::row_option('standard', $slug);
    $options[$extra]['decks'] = []; // The catalogue can report a non-zero deck_count without a usable code.
    $options[$detail] = ['history' => [], 'analysis' => null];
    $options[$matrix] = [];
    $html = page($url);
    $meta = static fn() => mb_strtolower(HS_Archetypes_Seo::page_title() . ' ' . HS_Archetypes_Seo::page_description());
    check(str_contains($html, 'id="hs-arch-ranks"') && !str_contains($html, 'id="hs-arch-decks"')
        && !preg_match('/колод|сборк|муллиган|матчап|динамик/u', $meta()) && str_contains($meta(), 'винрейт')
        && str_contains($meta(), 'рангам') && str_contains($meta(), '197' . "\u{00a0}" . '729'),
        'A ranks-only archetype advertises real statistics, without promising decks, mulligan, matchups or charts: ' . $meta());
    check(HS_Archetypes_Seo::indexable(), 'A well-sampled page stays indexable without a deck');

    $options[$extra] = $initial[$extra];
    $options[$detail]['analysis'] = ['cards' => [array_merge($analysis['cards'][0], ['mn' => 3, 'kn' => 1])], 'classes' => []];
    $options[$detail]['history'] = array_fill(0, 3, ['wr' => null, 'pop' => null]);
    $options[$matrix] = ['Chef Druid' => 55, 'Zee Shaman' => 43, 'No Such Opponent' => 30];
    $html = page($url);
    check(str_contains($meta(), 'колод') && !preg_match('/муллиган|матчап|динамик/u', $meta())
        && !preg_match('/(?:href="#|id=")hs-arch-(mulligan|matchups|history)"/', $html),
        'Insufficient samples, unknown opponents and empty chart series yield neither empty sections nor dead links');
    preg_match_all('/href="#(hs-arch-[^"]+)"/', $html, $anchors);
    check(in_array('hs-arch-decks', $anchors[1], true) && in_array('hs-arch-ranks', $anchors[1], true),
        'Usable sections stay linked in the detail navigation');
    $options[$matrix]['Quest Priest'] = 53;
    $html = page($url);
    check(str_contains($html, 'id="hs-arch-matchups"') && str_contains($meta(), 'матчап')
        && !str_contains($meta(), 'против классов') && !str_contains($meta(), 'муллиган'),
        'An opponents-only matrix is a real matchup section, without claiming class statistics');

    $summary = HS_Archetypes_Matchups::PREFIX . 'standard';
    $payload = Manacost_Koloda_API::$files['matchups-legend'];
    unset($payload['fetched_at'], $payload['data']['fetched_at']);
    $options[$summary]['fetched'] = HS_Archetypes_Matchups::parse($payload)['fetched'];
    $html = page($url);
    check(str_contains($html, '<p class="hs-arch-sample">Легенда</p>') && str_contains($html, ', Легенда</caption>'),
        'An undated matchup table must not present a placeholder as 1 January in either label');
    $options[$summary]['fetched'] = strtotime('2026-12-14T06:21:00Z');
    $html = page($url);
    $sample = 'Легенда · ' . wp_date('j F, H:i', $options[$summary]['fetched']);
    check(str_contains($html, $sample . '</p>') && str_contains($html, ', ' . $sample . '</caption>'),
        'Both matchup labels show the real sample date when available');
    $options[$summary] = $initial[$summary];

    $options[$detail]['analysis'] = $analysis;
    $html = page($url);
    check(str_contains($html, 'id="hs-arch-mulligan"') && str_contains($meta(), 'муллиган')
        && str_contains($meta(), 'матчап') && str_contains($meta(), 'кодами'),
        'A complete guide still advertises its decks, mulligan and matchups');

    $wild = 'shadow-priest';
    $options[HS_Archetypes_Data::detail_option('wild', $wild)] = [];
    $options[HS_Archetypes_Data::extra_option('wild', $wild)]['decks'] = [];
    page('/archetypes/wild/' . $wild . '/');
    check(str_contains($meta(), 'вольн') && !preg_match('/колод|динамик|муллиган/u', $meta()),
        'Wild titles and descriptions respect the displayed sections too');
    check($calls === $requests, 'Preparing sections and metadata never fetches a live fallback');
    $options = $initial;
    HS_Archetypes_Data::forget();
})($analysis);

// Refresh from the actual term keys. A shared archive must stay public, an unambiguous one must still redirect.
(static function (): void {
    global $options, $transients, $sitemap_terms, $wpdb;
    $initial = [$options, $transients, $sitemap_terms, $wpdb];
    $sitemap_terms = [
        801 => new WP_Term(801, 'Чистый Паладин', 'chistyj-paladin'),
        802 => new WP_Term(802, 'Cannon Воин', 'cannon-voin'),
    ];
    $wpdb = new class {
        public string $termmeta = 'termmeta';
        public string $term_taxonomy = 'term_taxonomy';
        public array $keys = ['чистый паладин' => 801, 'cannon воин' => 802];
        public function prepare($sql, $keys) { return $keys; }
        public function get_results($keys, $mode) {
            $rows = [];
            foreach (array_intersect_key($this->keys, array_flip($keys)) as $key => $id) {
                $rows[] = ['k' => $key, 'id' => $id, 'n' => 1];
            }
            return $rows;
        }
    };
    $items = [];
    foreach (['Archmage Paladin' => 801, 'Pure Paladin' => 801, 'Cannon Warrior' => 802] as $en => $id) {
        $slug = HS_Archetypes_Data::slug($en);
        $items[$slug] = compact('slug', 'en') + ['name' => $sitemap_terms[$id]->name,
            'class' => HS_Archetypes_Data::class_of($en), 'games' => 3000, 'decks' => []];
    }
    foreach (['Russian keys only', 'additional English key'] as $case) {
        $failures = [];
        $linked = HS_Archetypes_Links::link(HS_Archetypes_Links::translate($items));
        HS_Archetypes_Data::save(['formats' => ['standard' => ['items' => $linked]]]);
        HS_Archetypes_Links::save(HS_Archetypes_Data::snapshot());
        foreach (['', 'standart'] as $mode) {
            if (HS_Archetypes_Links::archive_path(801, $mode) !== '') $failures[] = 'shared 301';
            if (HS_Archetypes_Links::archive_path(802, $mode) !== '/archetypes/cannon-warrior/') $failures[] = 'missing 301';
        }
        delete_transient('hs_seo_archetype_sitemap_urls_v2');
        if (HS_Manacost_SEO_Sections_Sitemap::archetype_urls() !== [home_url('/deck-archetype/chistyj-paladin/')]) {
            $failures[] = 'changed sitemap';
        }
        foreach ([[802], []] as $terms) {
            $page = HS_Archetypes_Links::deck_page(null, ['format' => 'standard', 'class' => 'warrior',
                'terms' => $terms, 'names' => ['Cannon Воин']]);
            if (($page['url'] ?? '') !== home_url('/archetypes/cannon-warrior/')) $failures[] = 'missing old deck link';
        }
        check(!$failures, 'Catalogue refresh changed historical routes (' . $case . '): ' . implode(', ', array_unique($failures)));
        $wpdb->keys['pure paladin'] = 801;
        $items = array_reverse($items, true);
    }
    [$options, $transients, $sitemap_terms, $wpdb] = $initial;
    HS_Archetypes_Data::forget();
})();

// These pairs used to collapse to one translation, including a Priest described as a Rogue.
(static function (array $snapshot): void {
    global $options, $graph;
    $initial = $options;
    $pairs = [
        ['standard', 'Archmage Paladin', 'Pure Paladin', 'Чистый Паладин', 'Пленным верховным магом', 'Чистый'],
        ['standard', 'Void Soul DH', 'Void DH', 'Охотник на демонов Бездны', 'Душой Бездны', 'демонов Бездны'],
        ['wild', 'STD Pirate Warrior', 'Pirate Warrior', 'Пират Воин', 'Стандарта', 'Пират'],
        ['wild', 'XL Highlander Warlock', 'Highlander Warlock', 'Хайландер Чернокнижник', 'Ренатал', 'Хайландер'],
        ['standard', "Void C'Thun DH", "C'Thun DH", "К'Тун Охотник на демонов", 'Бездны', 'демонов'],
        ['wild', 'XL HL Thief Priest', 'XL HL Thief Rogue', 'Ренатал Хайландер Разбойник на воровстве', 'Жрец', 'Разбойник'],
        ['wild', 'XL HL Leoroxx Hunter', 'XL Highlander Hunter', 'Ренатал Хайландер Охотник', 'Леорокс', 'Охотник'],
    ];
    foreach ($pairs as [$format, $lhs, $rhs, $label]) {
        foreach ([$lhs, $rhs] as $english) {
            $slug = HS_Archetypes_Data::slug($english);
            $snapshot['formats'][$format]['items'][$slug] = array_merge($snapshot['formats']['standard']['items']['chef-druid'], [
                'slug' => $slug, 'en' => $english, 'class' => HS_Archetypes_Data::class_of($english),
                'name' => $label, 'decks' => [], 'pop' => 12,
            ]);
            $snapshot['slices'][$format . ':all:patch']['rows'][$slug] = ['en' => $english, 'pop' => 12, 'wr' => 54, 'games' => 12345];
        }
    }
    foreach (['xl-hl-thief-priest', 'xl-hl-thief-rogue'] as $slug) {
        $snapshot['formats']['wild']['items'][$slug]['term'] = ['id' => 508, 'url' => '/deck-archetype/thief/'];
        $snapshot['formats']['wild']['items'][$slug]['games'] = 3000;
    }
    HS_Archetypes_Data::save($snapshot);
    foreach ([false, true] as $reverse) {
        if ($reverse) {
            $snapshot['formats']['wild']['items'] = array_reverse($snapshot['formats']['wild']['items'], true);
        }
        HS_Archetypes_Links::save($snapshot);
        check('' === HS_Archetypes_Links::archive_path(508, '') && '' === HS_Archetypes_Links::archive_path(508, 'volnyj')
            && null === HS_Archetypes_Links::target(508), 'A shared term must not redirect based on the order of the catalogue');
    }
    // Both the index and the separate card lookup already exist when the release goes live.
    $prior = time() - DAY_IN_SECONDS;
    foreach ($pairs as [$format, $lhs, $rhs]) {
        unset($options[HS_Archetypes_Links::LOOKUP][$format]['redirects']);
        foreach ([$lhs, $rhs] as $english) {
            $options[HS_Archetypes_Data::OPTION]['formats'][$format]['items'][HS_Archetypes_Data::slug($english)]['modified'] = $prior;
        }
    }
    HS_Archetypes_Data::forget();
    require_once dirname(__DIR__, 3) . '/wordpress/mu-plugins/hs-meta/source.php';
    require_once dirname(__DIR__, 3) . '/wordpress/mu-plugins/hs-meta/data.php';
    require_once dirname(__DIR__, 3) . '/wordpress/mu-plugins/hs-matchups/data.php';
    $duel = ['archmage-paladin' => ['pure-paladin' => 51.3], 'pure-paladin' => ['archmage-paladin' => 48.7]];
    $options['hs_matchups_standard_legend'] = [
        'rows' => $duel, 'pop' => ['pure-paladin' => 7, 'archmage-paladin' => 3], 'fetched' => $prior, 'totals' => [],
    ];
    $matrix = HS_Matchups_Data::view('standard', ['rank' => 'legend', 'class' => '', 'q' => '', 'deck' => 'archmage-paladin']);
    $meta = HS_Meta_Data::view('standard', HS_Meta_Data::selection(['rank' => 'all', 'period' => 'patch']));
    $rows = array_column($meta['rows'], null, 'slug');
    foreach (['pure-paladin' => 'Чистый Паладин', 'archmage-paladin' => 'Паладин с Пленным верховным магом'] as $slug => $label) {
        check($matrix['items'][$slug]['name'] === $label && $matrix['rows'][$slug] === $duel[$slug], 'Distinct names on the original matchup axes for ' . $slug);
        check(($rows[$slug]['name'] ?? '') === $label && $rows[$slug]['games'] === 12345, 'Meta keeps each population under its own name for ' . $slug);
    }
    $card = HS_Archetypes_Links::deck_page(null, ['format' => 'wild', 'names' => ['XL HL Thief Priest'], 'class' => 'priest']);
    check(str_contains($card['name'], 'Жрец'), 'An existing feed lookup must not describe a priest as a rogue before the first sync');
    $corrected = HS_Archetypes_Data::snapshot();
    HS_Archetypes_Data::save($corrected);
    HS_Archetypes_Links::save($corrected);
    // Morph can give two guides the same list label. Check each label against its own URL.
    $listNames = [
        'archmage-paladin' => 'Чистый Паладин', 'pure-paladin' => 'Чистый Паладин',
        'void-soul-dh' => 'Охотник на демонов Бездны', 'void-dh' => 'Охотник на демонов Бездны',
        'std-pirate-warrior' => 'Пират Воин', 'pirate-warrior' => 'Пират Воин',
        'xl-highlander-warlock' => 'Ренатал Рено Чернокнижник', 'highlander-warlock' => 'Рено Чернокнижник',
        'void-c-thun-dh' => "К'Тун Охотник на демонов Бездны", 'c-thun-dh' => "К'Тун Охотник на демонов",
        'xl-hl-thief-priest' => 'Ренатал Рено Азалина Жрец', 'xl-hl-thief-rogue' => 'Ренатал Рено Разбойник на воровстве',
        'xl-hl-leoroxx-hunter' => 'Ренатал Рено Леорокс Охотник', 'xl-highlander-hunter' => 'Ренатал Рено Охотник',
    ];
    foreach ($pairs as [$format, $lhs, $rhs, $label, $distinctive, $common]) {
        $modified = HS_Archetypes_Data::modified($format, HS_Archetypes_Data::slug($lhs));
        if (in_array($lhs, ["Void C'Thun DH", 'XL HL Thief Priest', 'XL HL Leoroxx Hunter'], true)) {
            check($modified > $prior, 'Previously persisted corrections still update affected details');
        } else {
            check($modified === $prior && $corrected['formats'][$format]['items'][HS_Archetypes_Data::slug($lhs)]['name'] === $label,
                'Display labels must leave the saved dictionary and modification times alone');
        }
        check(HS_Archetypes_Data::modified($format, HS_Archetypes_Data::slug($rhs)) === $prior,
            'An unchanged guide keeps its original date');
        $list = html_entity_decode(page(HS_Archetypes_Page::list_path($format)), ENT_QUOTES);
        $names = [];
        foreach ([$lhs => $distinctive, $rhs => $common] as $english => $word) {
            $slug = HS_Archetypes_Data::slug($english);
            $url = HS_Archetypes_Page::detail_url($format, $slug);
            $item = HS_Archetypes_Data::item($format, $slug);
            $name = $item['name'];
            $names[] = $name;
            check(str_contains($name, $word) && ($item['class'] !== 'priest' || !str_contains($name, 'Разбойник')),
                'Russian name reflects the English identity and class of ' . $english . ': ' . $name);
            $html = html_entity_decode(page(wp_make_link_relative($url)), ENT_QUOTES);
            $graph->added = [];
            HS_Archetypes_Seo::graph($graph);
            $nodes = array_column($graph->added, null, '@type');
            $crumbs = $nodes['BreadcrumbList']['itemListElement'];
            $card = HS_Archetypes_Links::deck_page(null, ['format' => $format, 'names' => [$english], 'class' => $item['class']]);
            check(1 === preg_match('~class="hs-arch-name" href="' . preg_quote($url, '~') . '">(?:(?!</a>).)*<span>' . preg_quote($listNames[$slug], '~') . '</span></a>~s', $list),
                'Morph list name links to the original guide for ' . $english);
            check(str_contains($html, '<h1 class="hs-cat-head__title">' . $name . '</h1>')
                && str_contains($html, 'aria-current="page">' . $name . '</span>')
                && str_contains(HS_Archetypes_Seo::page_title(), $name) && str_contains(HS_Archetypes_Seo::page_description(), $name)
                && $nodes['WebPage']['about']['name'] === $name && end($crumbs)['name'] === $name
                && $nodes['WebPage']['description'] === HS_Archetypes_Seo::page_description()
                && $card['url'] === $url && $card['name'] === $name,
                'Consistent feed, heading, title, description and breadcrumbs for ' . $english);
            check(mb_strlen(HS_Archetypes_Seo::page_title()) <= 65, 'Long Wild names fit without a misleading or truncated topic');
        }
        check($names[0] !== $names[1], 'Two distinct guides must not share a name: ' . $label);
    }
    $options = $initial;
    HS_Archetypes_Data::forget();
})($snapshot);
(static function (): void {
    $items = $expected = [];
    foreach ([
        ['Hybrid Warrior', 'Hybrid Warrior', 'Гибридный Воин'],
        ['Magmaw Hunter', 'Magmaw Hunter', 'Охотник с Магмарем'],
        ['Beast DH', 'Beast DH', 'Охотник на демонов со зверями'],
        ['Burn Rogue', 'Агро Разбойник', 'Берн Разбойник'],
        ['Garona Rogue', 'Агро Разбойник', 'Разбойник с Гароной'],
        ['Mug Shaman', 'Граб Шаман', "Шаман с Граб'Зи на заклинаниях"],
        ['Zee Shaman', 'Зи Шаман', "Шаман с Граб'Зи на существах"],
        ['XL HL LC Quest Death Knight', 'Ренатал Рено Квест Рыцарь смерти с Затерянного города', 'Ренатал Рено ДК с «Возрождением кошмара»'],
        ['STD Quest Priest', 'STD Quest Priest', 'Квест Жрец из Стандарта'],
        ['XL Paladin', 'XL Paladin', 'Ренатал Паладин'],
        ['Big LC Quest Priest', 'Биг Квест Жрец', 'Биг Квест Жрец из Затерянного города'],
        ['Big SoU Quest Priest', 'Биг Квест Жрец', 'Биг Квест Жрец из Ульдума'],
        ['Barnes Druid', 'ОТК Друид', 'ОТК Друид с Барнсом'],
        ['Champions Druid', 'ОТК Друид', 'Друид с Защитниками Азерота'],
        ['XL Champions Druid', 'ОТК Друид', 'Ренатал Друид с Защитниками Азерота'],
        ['Archmage Paladin', 'Паладин мага из башни', 'Паладин мага из башни'],
        ['Highlander Shaman', 'Рено Шаман', 'Рено Шаман'],
        ['Unknown Mage', 'Новое название', 'Новое название'],
    ] as $i => [$en, $name, $label]) {
        $slug = HS_Archetypes_Data::slug($en);
        $items[$slug] = compact('en', 'name', 'slug') + ['wr' => 51.2, 'games' => 1000 + $i];
        $expected[$slug] = array_replace($items[$slug], ['name' => $label]);
    }
    $imported = HS_Archetypes_Links::translate($items);
    check($imported === array_replace($items, ['hybrid-warrior' => $expected['hybrid-warrior']]),
        'The original Hybrid Warrior correction remains in the import, with all other search keys intact');
    check(HS_Archetypes_Data::display_items($imported) === $expected, 'Public labels keep English identities, measurements and newer translations');
    check(HS_Archetypes_Data::display_items($expected) === $expected, 'Reading a corrected snapshot twice keeps each label stable');
    $different = ['beast-dh' => ['en' => 'Another DH', 'name' => 'Beast DH']];
    check(HS_Archetypes_Data::display_items($different) === $different, 'A slug alone cannot override a conflicting provider identity');
})();
