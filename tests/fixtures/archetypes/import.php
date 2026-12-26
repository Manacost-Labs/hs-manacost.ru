<?php
// Upgrade an existing catalogue, including entries accepted by the former, less strict parser.
(static function (array $snapshot, array $catalog): void {
    global $options, $transients, $scheduled;
    $initial = [$options, $transients, $scheduled, Manacost_Koloda_API::$files];
    $slug = 'quest-priest';
    $base = $snapshot['formats']['standard'];
    $priest = $catalog['data'][3]['decks'][0];
    $bad = $base['items']['c-thun-druid']['decks'][0];
    $good = $base['items'][$slug]['decks'][0];
    check($good['code'] === $priest['deck_code'], 'Quest Priest fixture and saved build agree');
    $foreign = array_replace($priest, ['deck_code' => $bad['code']]);
    $misnamed = array_replace($priest, ['archetype' => 'Another Priest']);
    $good['url'] = '/deck/legitimate/';
    $errors = [];
    foreach ([
        'old hero at equal time' => [[$bad], [$foreign], 0, []],
        'mixed heroes at equal time' => [[$bad, $good], [$foreign, $priest], 0, [$good]],
        'older wrong hero missing from response' => [[$bad, $good], [$priest], 0, [$good]],
        'explicitly rejected archetype' => [[$good], [$misnamed], 7200, []],
        'wrong format at equal time' => [[$good], [array_replace($priest, ['format' => 'Wild'])], 0, []],
        'older catalogue must not restore a rejected code' => [[$good], [$misnamed], 3600, [], [$priest]],
        'rejection in a fallback window' => [[$good], [], 0, [], [$misnamed]],
        'valid duplicate in same response' => [[$good], [$misnamed, $priest], 0, [$good]],
        'missing rather than rejected' => [[$good], [], 0, [$good]],
    ] as $case => $scenario) {
        [$before, $rows, $seconds, $expected] = $scenario;
        [$options, $transients, $scheduled, Manacost_Koloda_API::$files] = $initial;
        $stored = $snapshot;
        $stored['formats']['standard']['items'][$slug]['decks'] = $before;
        if ($before[0]['code'] === $bad['code']) {
            $stored['formats']['standard']['items'][$slug]['class'] = 'druid';
        }
        HS_Archetypes_Data::save($stored);
        $current = $catalog;
        $current['data'][3]['decks'] = $rows;
        $current['meta']['available_periods'] = [];
        if (isset($scenario[4])) {
            $current['meta']['available_periods'] = ['black_empire_ban'];
            $fallback = $catalog;
            $fallback['criteria']['period'] = 'black_empire_ban';
            $fallback['data'][3]['decks'] = $scenario[4];
            Manacost_Koloda_API::$files['fallback-standard-black_empire_ban'] = $fallback;
        }
        $current['meta']['fetched_at'] = gmdate('c', $base['fetched'] + $seconds);
        Manacost_Koloda_API::$files['catalog-standard'] = $current;
        HS_Archetypes_Sync::run();
        $entry = HS_Archetypes_Data::snapshot()['formats']['standard']['items'][$slug];
        $after = $entry['decks'];
        if ('priest' !== $entry['class']) {
            $errors[] = $case . ' kept the class of a rejected first build';
        }
        $html = page('/archetypes/quest-priest/');
        if ($after !== $expected) {
            $errors[] = $case . ' in snapshot';
        }
        foreach ([$bad, $good] as $deck) {
            $wanted = in_array($deck['code'], array_column($expected, 'code'), true);
            if ($wanted !== str_contains($html, $deck['code'])) {
                $errors[] = $case . ' in article';
            }
            $links = HS_Archetypes_Links::for_card($deck['cards'][0][0]);
            $found = array_filter($links, static fn($link) => $link['slug'] === $slug && $link['code'] === $deck['code']);
            if ($wanted !== (bool) $found) {
                $errors[] = $case . ' in library';
            }
        }
    }

    [$options, $transients, $scheduled, Manacost_Koloda_API::$files] = $initial;
    HS_Archetypes_Data::forget();
    $detail = HS_Archetypes_Data::detail_option('standard', $slug);
    $source = Manacost_Koloda_API::$files['analysis'];
    $legacy = HS_Archetypes_Data::parse_analysis($source);
    unset($legacy['archetype'], $legacy['format']);
    $correct = $source;
    $correct['data']['archetype'] = 'Quest Priest';
    $correct['data']['card_stats'] = [];
    $correct['data']['class_matchups'] = array_slice($correct['data']['class_matchups'], 0, 1);
    $correct['data']['updated_at'] = gmdate('c', $legacy['updated'] - 1800);
    unset($correct['data']['card_stats_updated_at']);
    $item = $base['items'][$slug];
    $refresh = new ReflectionMethod(HS_Archetypes_Sync::class, 'import_detail');
    $sync = static function ($payload) use ($refresh, $slug, &$item, $detail): array {
        Manacost_Koloda_API::$files['analysis'] = $payload;
        $refresh->invokeArgs(null, ['standard', $slug, &$item]);
        return get_option($detail)['analysis'];
    };
    // An undated or future-dated sample must never suppress a valid response after an upgrade.
    $wrongTime = $legacy + ['format' => 'standard', 'archetype' => 'Quest Priest'];
    $wrongTime['updated'] = time() + 10 * DAY_IN_SECONDS;
    $options[$detail]['analysis'] = $wrongTime;
    if ($sync($correct)['cards']) {
        $errors[] = 'A saved future timestamp blocked a dated response';
    }
    $invalidDates = [
        null, '', '0', 'yesterday', 'now', "bad\0date", '2019-02-30T00:00:00Z', '2037-01-01T00:00:00+00:00',
        '2025-11-07T10:12:07', '2025-11-07T10:12:07+85:00', '2025-11-07T10:12:07GMT',
        gmdate('c', time() + 6 * MINUTE_IN_SECONDS),
    ];
    foreach (['updated_at', 'card_stats_updated_at'] as $field) {
        foreach ($invalidDates as $stamp) {
            $badTime = $correct;
            unset($badTime['data']['updated_at']);
            $badTime['data'][$field] = $stamp;
            $options[$detail]['analysis'] = $legacy;
            if ($sync($badTime) !== $legacy) {
                $errors[] = 'Invalid analysis date accepted for ' . $field . ' at index ' . array_search($stamp, $invalidDates, true);
            }
        }
        $badTime = $source;
        $badTime['data']['archetype'] = 'Quest Priest';
        $badTime['data'][$field] = gmdate('c', time() + 10 * DAY_IN_SECONDS);
        $options[$detail]['analysis'] = $legacy;
        if ($sync($badTime) !== $legacy) {
            $errors[] = 'A second sample date must not disguise a future date for ' . $field;
        }
        $badTime = $correct;
        unset($badTime['data']['updated_at']);
        $badTime['data'][$field] = gmdate('Y-m-d\TH:i:s\Z', time() + 60);
        $options[$detail]['analysis'] = $legacy;
        if ($sync($badTime)['cards']) {
            $errors[] = 'A small clock difference is valid for ' . $field;
        }
    }
    foreach ([
        'unattributed legacy analysis' => $legacy,
        'another archetype' => $legacy + ['format' => 'standard', 'archetype' => "C'Thun Druid"],
        'another format' => $legacy + ['format' => 'wild', 'archetype' => 'Quest Priest'],
    ] as $case => $stale) {
        $options[$detail]['analysis'] = $stale;
        $fresh = $sync($correct);
        if ($fresh['cards'] || 1 !== count($fresh['classes']) || str_contains(page('/archetypes/quest-priest/'), 'id="hs-arch-mulligan"')) {
            $errors[] = $case . ' blocked the correct analysis';
        }
        $older = $source;
        $older['data']['archetype'] = 'Quest Priest';
        $older['data']['updated_at'] = gmdate('c', $legacy['updated'] - 3600);
        unset($older['data']['card_stats_updated_at']);
        if ($sync($older) !== $fresh || $sync(new WP_Error('koloda_http_503')) !== $fresh) {
            $errors[] = 'A verified, newer sample must survive delayed responses and outages';
        }
        if ($sync($source) !== $fresh) {
            $errors[] = 'A newer Druid response cannot replace the verified Priest analysis';
        }
        // The real historical analysis endpoint can flag its latest dated sample meta.stale.
        $newer = $source;
        $newer['data']['archetype'] = 'Quest Priest';
        if (!$sync($newer)['cards']) {
            $errors[] = 'A more recent matching sample can restore the mulligan section';
        }
    }
    [$options, $transients, $scheduled, Manacost_Koloda_API::$files] = $initial;
    HS_Archetypes_Data::forget();
    check(!$errors, implode(' | ', $errors));
})($snapshot, $catalog);

// The general collection can have an exact recent Standard deck even when every statistics window is empty.
(static function (array $snapshot, array $catalog): void {
    global $options, $requests, $hooks;
    $initial = $options;
    $files = Manacost_Koloda_API::$files;
    $foreign = $catalog;
    $quest = $catalog['data'][3]['decks'][0];
    $foreign['data'][3]['decks'] = [
        array_replace($quest, ['deck_code' => $catalog['data'][0]['decks'][0]['deck_code']]),
        array_replace($quest, ['class' => 'Rogue']),
        array_replace($quest, ['archetype' => 'Another Priest']),
        array_replace($quest, ['format' => 'Wild']),
    ];
    $parsed = HS_Archetypes_Data::parse_catalog($foreign, 'standard')['items']['quest-priest'];
    check($parsed['class'] === 'priest' && !$parsed['decks'], 'Foreign builds do not change the class or populate the catalogue');
    // A class-neutral archetype can legitimately include decks for several different heroes.
    $neutral = $catalog;
    $name = 'Splendiferous Whizbang';
    $druid = array_replace($catalog['data'][0]['decks'][0], ['archetype' => $name, 'class' => 'Druid']);
    $priest = array_replace($quest, ['archetype' => $name, 'class' => 'Priest']);
    $neutral['data'][3]['archetype'] = $name;
    foreach ([[$druid, $priest], [$priest, $druid]] as $order) {
        $neutral['data'][3]['decks'] = $order;
        $mixed = HS_Archetypes_Data::parse_catalog($neutral, 'standard')['items']['splendiferous-whizbang'];
        $expected = [$druid['deck_code'] => 'druid', $priest['deck_code'] => 'priest'];
        $actual = array_column($mixed['decks'], 'class', 'code');
        check('' === $mixed['class'] && $expected == $actual, 'Whizbang keeps both validated classes and never inherits a random hero');
    }
    unset($priest['class']);
    $neutral['data'][3]['decks'] = [$druid, $priest];
    $mixed = HS_Archetypes_Data::parse_catalog($neutral, 'standard')['items']['splendiferous-whizbang'];
    check('' === $mixed['class'] && $expected == array_column($mixed['decks'], 'class', 'code'),
        'A missing Whizbang class comes from the decoded hero, not the first row');
    $fresh = ['splendiferous-whizbang' => $mixed];
    $legacy = $mixed;
    $legacy['class'] = 'druid';
    $legacy['decks'][0]['url'] = '/deck/link-kept/';
    foreach (array_keys($legacy['decks']) as $n) {
        unset($legacy['decks'][$n]['class']);
    }
    $existing = ['items' => ['splendiferous-whizbang' => $legacy]];
    $extend = new ReflectionMethod(HS_Archetypes_Sync::class, 'extend_builds');
    check('updated' === $extend->invokeArgs(null, [&$existing, $fresh, 'standard', []]), 'Repair old hero attributes at equal timestamp');
    $fixed = $existing['items']['splendiferous-whizbang'];
    check('' === $fixed['class'] && $expected == array_column($fixed['decks'], 'class', 'code')
        && '/deck/link-kept/' === $fixed['decks'][0]['url']
        && 'unchanged' === $extend->invokeArgs(null, [&$existing, $fresh, 'standard', []]), 'Keep site links and apply the class repair only once');
    $neutral['data'][3]['decks'] = [$druid];
    $partial = ['splendiferous-whizbang' => HS_Archetypes_Data::parse_catalog($neutral, 'standard')['items']['splendiferous-whizbang']];
    check('unchanged' === $extend->invokeArgs(null, [&$existing, $partial, 'standard', []])
        && '' === $existing['items']['splendiferous-whizbang']['class']
        && $expected == array_column($existing['items']['splendiferous-whizbang']['decks'], 'class', 'code'),
        'An incomplete same-time response cannot turn another valid Whizbang class into an invalid build');
    $existing['items']['splendiferous-whizbang'] = array_replace($legacy, ['decks' => []]);
    check('updated' === $extend->invokeArgs(null, [&$existing, $fresh, 'standard', []])
        && '' === $existing['items']['splendiferous-whizbang']['class'], 'Class repair also applies when the builds return');
    $restore = new ReflectionMethod(HS_Archetypes_Sync::class, 'fill_builds');
    $missing = $fresh;
    $missing['splendiferous-whizbang']['decks'] = [];
    $restore->invokeArgs(null, [&$missing, 'standard', ['windows' => []], ['items' => ['splendiferous-whizbang' => $legacy]]]);
    check($expected == array_column($missing['splendiferous-whizbang']['decks'], 'class', 'code'),
        'Old neutral builds recover their individual decoded classes after an outage');
    $items = ['quest-priest' => $parsed];
    $saved = $snapshot['formats']['standard'];
    $saved['items']['quest-priest']['decks'] = [
        $saved['items']['c-thun-druid']['decks'][0],
        $snapshot['formats']['wild']['items']['shadow-priest']['decks'][0],
        $saved['items']['quest-priest']['decks'][0],
    ];
    $restore->invokeArgs(null, [&$items, 'standard', ['windows' => []], $saved]);
    check(array_column($items['quest-priest']['decks'], 'code') === [$saved['items']['quest-priest']['decks'][2]['code']],
        'A saved deck still has to match the class and format when restored after a failure');
    $refresh = new ReflectionMethod(HS_Archetypes_Sync::class, 'import_detail');
    $refreshSlice = new ReflectionMethod(HS_Archetypes_Sync::class, 'import_slice');
    $cold = [];
    check('updated' === $refreshSlice->invokeArgs(null, [&$cold, 'standard', 'all', 'week']) && empty($cold['formats']),
        'An independently available rank sample cannot manufacture a format during a cold catalogue failure');
    $hero = 'shadow-priest';
    $item = array_merge($snapshot['formats']['wild']['items'][$hero], [
        'name' => 'Жрец Тьмы', 'games' => 23430, 'decks' => [], 'ndeck' => 0,
    ]);
    $snapshot['formats']['standard']['items'][$hero] = $item;
    HS_Archetypes_Data::save($snapshot);
    $detail = HS_Archetypes_Data::detail_option('standard', $hero);
    $example = [
        'archetype' => 'Shadow Priest', 'format' => 'Standard', 'class' => 'Priest',
        'added_at' => gmdate('c', time() - DAY_IN_SECONDS), 'score' => '19-4',
        'deck_code' => 'AAECAa0GAqiWB52tBw7LoATFlAe7lgfXlwfSrweFvwebvweyxQew3wfW4Afo8Qfh+gfk+gf8iQgAAA==',
    ];
    $decoders = $hooks['hs_archetypes_decode_deck'] ?? [];
    unset($hooks['hs_archetypes_decode_deck']);
    check(null !== HS_Archetypes_Data::deck($quest, 'standard', 'priest')
        && null === HS_Archetypes_Data::example($example, $item),
        'Without a plugin decoder the catalogue remains usable but a feed example cannot be verified');
    $hooks['hs_archetypes_decode_deck'] = [static fn() => []];
    check(null === HS_Archetypes_Data::deck($quest, 'standard', 'priest'),
        'A rejected code must not be mistaken for an unavailable decoder');
    $hooks['hs_archetypes_decode_deck'] = $decoders;
    check(null !== HS_Archetypes_Data::example($example, $item), 'The complete plugin decoder permits the matched feed example');
    $invalid = [
        array_replace($example, ['archetype' => 'XL Shadow Priest']),
        array_replace($example, ['class' => 'Rogue']),
        array_replace($example, ['format' => 'Wild']),
        array_replace($example, ['deck_code' => $catalog['data'][0]['decks'][0]['deck_code']]),
        array_replace($example, ['deck_code' => $snapshot['formats']['wild']['items'][$hero]['decks'][0]['code']]),
        array_replace($example, ['deck_code' => 'AAECAR8B978HAAABARH3vwcAAA==']),
        array_replace($example, ['added_at' => "bad\0date"]),
        array_replace($example, ['added_at' => 'now']),
        array_replace($example, ['added_at' => 'yesterday']),
        array_replace($example, ['deck_code' => 'invalid']),
        array_replace($example, ['added_at' => gmdate('c', time() - 32 * DAY_IN_SECONDS)]),
        array_replace($example, ['added_at' => gmdate('c', time() + DAY_IN_SECONDS)]),
    ];
    $sync = static function ($payload) use ($refresh, $hero, &$item): void {
        Manacost_Koloda_API::$files['examples'] = $payload;
        $refresh->invokeArgs(null, ['standard', $hero, &$item]);
    };
    foreach ($invalid as $row) {
        check(null === HS_Archetypes_Data::example($row, $item), 'Reject every invalid row including relative dates');
    }
    $sync(['data' => $invalid]);
    $html = page('/archetypes/shadow-priest/');
    check(!str_contains($html, 'id="hs-arch-mulligan"') && !str_contains($html, 'class="hs-arch-heat"'),
        'The C’Thun Druid analysis returned for Shadow Priest must not cross archetypes');
    check(!str_contains($html, 'id="hs-arch-decks"'), 'A similar name, wrong class, format, stale or invalid code cannot supply a deck');
    $mislabeled = $files['analysis'];
    $mislabeled['data']['archetype'] = 'Shadow Priest';
    $mislabeled['data']['format'] = 'wild';
    Manacost_Koloda_API::$files['analysis'] = $mislabeled;
    $sync(['data' => [$example], 'meta' => ['stale' => true]]);
    $html = page('/archetypes/shadow-priest/');
    check(!str_contains($html, 'id="hs-arch-mulligan"') && !str_contains($html, 'id="hs-arch-decks"'),
        'A stale fallback and a Wild analysis for the same name cannot fill Standard sections');
    Manacost_Koloda_API::$files['analysis'] = new WP_Error('koloda_http_404');
    $micro = array_replace($example, ['added_at' => str_replace('+00:00', '.123456+00:00', $example['added_at'])]);
    $sync(['data' => [...array_slice($invalid, 0, 8), $micro, $micro], 'meta' => ['stale' => false]]);
    $calls = $requests;
    $html = page('/archetypes/shadow-priest/');
    check($GLOBALS['no_store'] && !apply_filters('do_rocket_generate_caching_files', true),
        'A cached example must not outlive its seven-day limit');
    check(substr_count($html, $example['deck_code']) === 1 && str_contains($html, 'Пример колоды')
        && str_contains($html, gmdate('d.m.Y', strtotime($example['added_at'])))
        && !str_contains($html, 'Самая популярная') && !str_contains($html, 'Лучшие колоды')
        && !str_contains($html, '19-4') && str_contains($html, '23' . "\u{00a0}" . '430'),
        'A recent exact deck has a code and date without invented popularity, games or winrate');
    check(str_contains(mb_strtolower(HS_Archetypes_Seo::page_description()), 'кодом')
        && !preg_match('/муллиган|матчап/u', mb_strtolower(HS_Archetypes_Seo::page_title() . HS_Archetypes_Seo::page_description())),
        'Example decks do not imply a guide or matchup data');
    $captured = [];
    add_filter('hs_decks_embed', static function ($html, $args) use (&$captured) {
        $captured = $args['rows'][0];
        return $html;
    });
    page('/archetypes/shadow-priest/');
    unset($hooks['hs_decks_embed']);
    check($captured['code'] === $example['deck_code'] && $captured['winrate'] === null && $captured['games'] === 0,
        'The feed receives a playable example without a fabricated sample');
    check($requests === $calls, 'A fallback build never causes a request while rendering');
    foreach (['koloda_http_401', 'koloda_http_429', 'koloda_http_503', 'koloda_unavailable'] as $error) {
        $sync(new WP_Error($error));
        check(str_contains(page('/archetypes/shadow-priest/'), $example['deck_code']), 'Transient failure preserves the dated example');
    }
    $options[$detail]['example']['added'] = time() - 32 * DAY_IN_SECONDS;
    check(!str_contains(page('/archetypes/shadow-priest/'), 'id="hs-arch-decks"'), 'Expired examples disappear during a provider outage');
    check(!$GLOBALS['no_store'] && apply_filters('do_rocket_generate_caching_files', true), 'No cache exclusion after expiry');
    $sync(['data' => [$example]]);
    $main = HS_Archetypes_Data::extra_option('standard', $hero);
    $options[$main]['decks'] = $snapshot['formats']['standard']['items']['quest-priest']['decks'];
    $html = page('/archetypes/shadow-priest/');
    check(!$GLOBALS['no_store'] && apply_filters('do_rocket_generate_caching_files', true), 'Catalogue builds remain cacheable');
    check(!str_contains($html, $example['deck_code']) && str_contains($html, 'Самая популярная сборка'),
        'Real catalogue builds take priority immediately');
    $options[$main]['decks'] = [];
    unset($options[$detail]['example']);
    $snapshot['details']['standard:shadow-priest'] = time() - 300;
    $options[HS_Archetypes_Data::STATE_OPTION] = ['details' => $snapshot['details']];
    $requests = [];
    HS_Archetypes_Sync::run(false);
    check(str_contains(page('/archetypes/shadow-priest/'), $example['deck_code'])
        && in_array(['/v1/constructed/decks', ['format_name' => 'Standard', 'q' => 'Shadow%20Priest', 'limit' => '10']], $requests, true),
        'The first sync after a deployment tries the new source even if the old analysis was checked five minutes ago');
    $requests = [];
    HS_Archetypes_Sync::run(false);
    check(!in_array('/v1/constructed/decks', array_column($requests, 0), true), 'Follow-ups honour the normal detail deadline after rollout');
    Manacost_Koloda_API::$files = $files;
    $options = $initial;
    HS_Archetypes_Data::forget();
})($snapshot, $catalog);
