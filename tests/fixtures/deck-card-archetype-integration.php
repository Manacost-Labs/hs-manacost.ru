<?php
/**
 * Integration assertions for the deck card: the site archetype box (our archetype
 * page, never HearthPulse) instead of likes, chip icons and the copy button.
 */

require_once WP_PLUGIN_DIR . '/wp-manacost-decks_old/unified-hs-plugins.php';
Unified_HS_Deck_Activity_Log::install();
Unified_HS_Ad_Tracker::install();

function hs_integration_deck_ajax_html(HS_Decks_Manager $manager, array $fields): string
{
    $post = $_POST;
    $request = $_REQUEST;
    $_POST = $_REQUEST = array('nonce' => wp_create_nonce('hs_decks_nonce')) + $fields;
    $stop = static fn() => static function () { throw new RuntimeException('fixture-ajax-complete'); };
    add_filter('wp_doing_ajax', '__return_true');
    add_filter('wp_die_ajax_handler', $stop, PHP_INT_MAX);
    ob_start();
    try {
        $manager->handle_filter_decks_ajax();
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'fixture-ajax-complete') {
            throw $error;
        }
    } finally {
        $response = json_decode(ob_get_clean(), true);
        remove_filter('wp_die_ajax_handler', $stop, PHP_INT_MAX);
        remove_filter('wp_doing_ajax', '__return_true');
        $_POST = $post;
        $_REQUEST = $request;
    }
    hs_integration_assert(!empty($response['success']), 'Missing AJAX feed result');
    return $response['data']['html'];
}

function hs_integration_ad_rotation($manager, $slug, $builds, $limited, &$failures) {
    // Warm all three guest caches. Replacing the creative and removing it
    // must take effect even if none of the deck records changes.
    $_GET = array('hs_archetype' => $slug, 'hs_mode' => 'volnyj');
    foreach (array('first', 'second', '') as $creative) {
        $ad = $creative !== '' ? '<i data-test-ad="' . $creative . '"></i>' : '';
        $salt = static fn() => $creative;
        $banner = static fn() => $ad;
        add_filter('hs_decks_feed_ad_cache_salt', $salt, 99);
        add_filter('hs_decks_feed_ad_card_html', $banner, 99);
        try {
            $pages = array(
                'feed' => do_shortcode('[hs_decks deck="10"]'),
                'archive' => $manager->archetype_shortcode(array('slug' => $slug, 'per_page' => 11)),
                'ajax' => hs_integration_deck_ajax_html($manager, $_GET + array('per_page' => 12)),
            );
            foreach ($pages as $view => $markup) {
                if ($limited($markup) !== $builds || substr_count($markup, 'data-test-ad=') !== (int) ($ad !== '')
                    || ($ad !== '' && !str_contains($markup, $ad))) {
                    $failures[] = "stale creative in $view with '$creative'";
                }
            }
        } finally {
            remove_filter('hs_decks_feed_ad_cache_salt', $salt, 99);
            remove_filter('hs_decks_feed_ad_card_html', $banner, 99);
        }
    }
}

/** Warm the related lists on two deck pages in opposite orders for one shared archive slug. */
function hs_integration_related_deck_cache(HS_Decks_Manager $manager, array $fixtures, array &$failures): void
{
    $related = new ReflectionMethod($manager, 'render_related_decks');
    $link = 'href="' . esc_url(get_permalink($fixtures['few-games'])) . '"';
    foreach (array('wild' => array('POST', 'GET'), 'hidden' => array('GET', 'POST')) as $label => $methods) {
        foreach ($methods as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;
            $html = $related->invoke($manager, $fixtures[$label]);
            if ($method === 'GET' ? !str_contains($html, $link) : $html !== '') {
                $failures[] = "related decks cached the wrong term for $label in $method";
            }
        }
    }
}

$card_manager = new HS_Decks_Manager();
if (!post_type_exists('hs_deck')) {
    $card_manager->register_post_type();
    $card_manager->register_taxonomies();
}

// Upgrades can leave a scheduled refresh and a saved remote index. Neither powers the cards.
$card_legacy_hook = 'unified_hs_refresh_hearthpulse_archetypes';
$card_saved_index = array('standard' => array('old' => 'saved'));
$card_seeded = add_option('hs_decks_hearthpulse_archetypes', $card_saved_index, '', false);
$card_saved_index = get_option('hs_decks_hearthpulse_archetypes');
$card_api_calls = array();
$card_api_stub = static function ($preempt, $args, $url) use (&$card_api_calls) {
    if (str_starts_with($url, 'https://hearthpulse.net/api/constructed-archetypes/teaser')) {
        $card_api_calls[] = $url;
        return new WP_Error('unexpected_request', 'Deck cards use the local lookup');
    }
    return $preempt;
};
add_filter('pre_http_request', $card_api_stub, 10, 3);

$card_cache_version = HS_Decks_Manager::get_decks_cache_version();
do_action($card_legacy_hook);
do_action('unified_hs_hearthpulse_archetypes_updated');
hs_integration_assert(!$card_api_calls, 'retired archetype refresh still makes HTTP requests');
hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() === $card_cache_version, 'retired index still invalidates feed HTML');
do_action('hs_archetypes_lookup_updated');
hs_integration_assert(HS_Decks_Manager::get_decks_cache_version() > $card_cache_version, 'local links must invalidate feed HTML');

$card_next = time() + HOUR_IN_SECONDS;
$card_other_args = array('fixture');
wp_schedule_event($card_next, 'twicedaily', $card_legacy_hook);
wp_schedule_event($card_next + HOUR_IN_SECONDS, 'twicedaily', $card_legacy_hook);
wp_schedule_event($card_next, 'twicedaily', $card_legacy_hook, $card_other_args);
hs_integration_assert(wp_next_scheduled($card_legacy_hook) !== false, 'could not seed legacy event');
// The plugin is loaded after init in this CLI fixture. Exercise its registered cleanup twice.
$card_cleanup = array(Unified_HS_Installer::class, 'unschedule_legacy_archetypes');
hs_integration_assert(has_action('init', $card_cleanup) !== false, 'scheduler cleanup is not registered');
foreach (array(1, 2) as $card_pass) {
    call_user_func($card_cleanup);
    hs_integration_assert(false === wp_next_scheduled($card_legacy_hook), 'the retired event must not keep recurring');
    hs_integration_assert(wp_next_scheduled($card_legacy_hook, $card_other_args) === $card_next, 'unrelated scheduled arguments were cleared');
    hs_integration_assert(get_option('hs_decks_hearthpulse_archetypes') === $card_saved_index, 'saved remote index was changed');
}
wp_unschedule_event($card_next, $card_legacy_hook, $card_other_args);
if ($card_seeded) {
    delete_option('hs_decks_hearthpulse_archetypes');
}

// Like-based sorts went away with voting; stale links fall back to the newest decks.
foreach (array('likes', 'dislikes') as $card_sort) {
    $card_filters = HS_Decks_Feed_Filters::read(array(), array('hs_sort' => $card_sort));
    hs_integration_assert($card_filters['sort'] === 'date', 'public feed still accepts the ' . $card_sort . ' sort');
}

// Card rendering.
foreach (array(
    array('voin', 'Воин', 'deck_class'),
    array('mag', 'Маг', 'deck_class'),
    array('standart', 'Стандарт', 'deck_mode'),
    array('volnyj', 'Вольный', 'deck_mode'),
    array('tavern', 'Потасовка', 'deck_mode'),
) as $card_term) {
    if (!term_exists($card_term[0], $card_term[2])) {
        wp_insert_term($card_term[1], $card_term[2], array('slug' => $card_term[0]));
    }
}
if (!term_exists('chistyj-paladin', 'deck_archetype')) {
    wp_insert_term('Чистый Паладин', 'deck_archetype', array('slug' => 'chistyj-paladin'));
}

// Two provider identities shared a Russian term before the corrected catalogue arrived.
// Exercise the real card and page lookup before installing the stub used by the other cases.
if (!term_exists('paladin', 'deck_class')) {
    wp_insert_term('Паладин', 'deck_class', array('slug' => 'paladin'));
}
$shared = get_term_by('slug', 'chistyj-paladin', 'deck_archetype');
$paladins = array();
foreach (array('archmage-paladin' => 'Archmage Paladin', 'pure-paladin' => 'Pure Paladin') as $slug => $source) {
    $paladins[$slug] = array('en' => $source, 'class' => 'paladin', 'name' => 'Чистый Паладин', 'games' => 3000, 'term' => array('id' => $shared->term_id));
}
$paladin_id = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Чистый Паладин'), true);
hs_integration_assert(!is_wp_error($paladin_id), 'Cannot create Paladin fixture');
wp_set_object_terms($paladin_id, 'paladin', 'deck_class');
wp_set_object_terms($paladin_id, 'standart', 'deck_mode');
wp_set_object_terms($paladin_id, 'chistyj-paladin', 'deck_archetype');
update_post_meta($paladin_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META, 'Чистый Паладин');
$card_render = new ReflectionMethod($card_manager, 'render_deck_card');
try {
    $corrected = HS_Archetypes_Data::display_items($paladins);
    // Some historical terms carry just the old Russian key. Only Pure still matches that key.
    $russian_only = $corrected;
    unset($russian_only['archmage-paladin']['term']);
    foreach (array($corrected, $paladins, $russian_only) as $catalogue) {
        HS_Archetypes_Links::save(array('formats' => array('standard' => array('items' => $catalogue))));
        foreach ($paladins as $slug => $paladin) {
            update_post_meta($paladin_id, Unified_HS_Archetype_Translations::SOURCE_META, $paladin['en']);
            $rendered = $card_render->invoke($card_manager, $paladin_id);
            $expected = $slug === 'archmage-paladin' ? 'Паладин с Пленным верховным магом' : 'Чистый Паладин';
            hs_integration_assert(
                str_contains($rendered, '/archetypes/' . $slug . '/"')
                    && str_contains($rendered, 'deck-archetype-link-meta">' . $expected . '</span>'),
                'Shared Paladin term must not change the destination for ' . $paladin['en']
            );
        }
    }
    update_post_meta($paladin_id, Unified_HS_Archetype_Translations::SOURCE_META, 'Archmage Paladin');
    update_post_meta($paladin_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META, 'Старый перевод');
    hs_integration_assert(
        str_contains($card_render->invoke($card_manager, $paladin_id), '/archetypes/pure-paladin/"'),
        'The original title overrode a later editorial choice'
    );

    // The operator assigned a different archetype. The old source alone cannot supersede it.
    wp_update_post(array('ID' => $paladin_id, 'post_title' => 'Контроль Паладин'));
    wp_set_object_terms($paladin_id, 'Контроль Паладин', 'deck_archetype');
    $assigned = get_the_terms($paladin_id, 'deck_archetype');
    $corrected['control-paladin'] = array(
        'name' => 'Контроль Паладин', 'en' => 'Control Paladin', 'class' => 'paladin',
        'games' => 3000, 'term' => array('id' => reset($assigned)->term_id),
    );
    HS_Archetypes_Links::save(array('formats' => array('standard' => array('items' => $corrected))));
    update_post_meta($paladin_id, Unified_HS_Archetype_Translations::SOURCE_META, 'Pure Paladin');
    delete_post_meta($paladin_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META);
    foreach (array('', 'Контроль Паладин') as $auto) {
        if ($auto !== '') {
            update_post_meta($paladin_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META, $auto);
        }
        hs_integration_assert(
            str_contains($card_render->invoke($card_manager, $paladin_id), '/archetypes/control-paladin/"'),
            'Stale source must not override an assigned Control Paladin term'
        );
    }
} finally {
    HS_Archetypes_Links::save(array());
    wp_delete_post($paladin_id, true);
}

// A just-imported deck may have only the provider title until the next sync.
$unassigned_id = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Cannon Warrior'), true);
hs_integration_assert(!is_wp_error($unassigned_id), 'Cannot create unassigned deck');
try {
    wp_set_object_terms($unassigned_id, 'voin', 'deck_class');
    wp_set_object_terms($unassigned_id, 'standart', 'deck_mode');
    wp_set_object_terms($unassigned_id, array(), 'deck_archetype');
    delete_post_meta($unassigned_id, Unified_HS_Archetype_Translations::SOURCE_META);
    foreach (array('Cannon Воин', 'Воин с Главным канониром') as $indexed_name) {
        $warrior = array('en' => 'Cannon Warrior', 'name' => $indexed_name, 'class' => 'warrior', 'games' => 3000);
        $hybrid = array('en' => 'Hybrid Warrior', 'name' => 'Гибридный Воин', 'class' => 'warrior', 'games' => 3000);
        $catalogue = array('cannon-warrior' => $warrior, 'hybrid-warrior' => $hybrid);
        HS_Archetypes_Links::save(array('formats' => array('standard' => array('items' => $catalogue))));
        $rendered = $card_render->invoke($card_manager, $unassigned_id);
        hs_integration_assert(
            str_contains($rendered, '/archetypes/cannon-warrior/"')
                && str_contains($rendered, 'deck-archetype-link-meta">Воин с Главным канониром</span>'),
            'Deck link lookup must support the raw name without source meta or a term for ' . $indexed_name
        );
        update_post_meta($unassigned_id, Unified_HS_Archetype_Translations::SOURCE_META, 'Hybrid Warrior');
        update_post_meta($unassigned_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META, 'Гибридный Воин');
        hs_integration_assert(
            str_contains($card_render->invoke($card_manager, $unassigned_id), '/archetypes/cannon-warrior/"'),
            'Manual deck title must take priority over old source on ' . $indexed_name
        );
        delete_post_meta($unassigned_id, Unified_HS_Archetype_Translations::SOURCE_META);
        delete_post_meta($unassigned_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META);
    }

    // The current public label of one deck can be a different deck's old dictionary key.
    wp_update_post(array('ID' => $unassigned_id, 'post_title' => 'Herald Shaman'));
    wp_set_object_terms($unassigned_id, 'shaman', 'deck_class');
    wp_set_object_terms($unassigned_id, 'volnyj', 'deck_mode');
    wp_set_object_terms($unassigned_id, array(), 'deck_archetype');
    delete_post_meta($unassigned_id, Unified_HS_Archetype_Translations::SOURCE_META);
    delete_post_meta($unassigned_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META);
    $wild = array(
        'herald-shaman' => array('en' => 'Herald Shaman', 'name' => 'Шаман на возвещение', 'class' => 'shaman', 'games' => 3000),
        'std-harold-shaman' => array('en' => 'STD Harold Shaman', 'name' => 'Шаман на возвещении', 'class' => 'shaman', 'games' => 3000),
    );
    foreach (array($wild, array_reverse($wild, true), array_slice($wild, 1, null, true)) as $items) {
        HS_Archetypes_Links::save(array('formats' => array('wild' => array('items' => $items))));
        $html = $card_render->invoke($card_manager, $unassigned_id);
        hs_integration_assert(
            str_contains($html, '>Шаман на возвещении</a>')
                && !str_contains($html, '/archetypes/wild/std-harold-shaman/')
                && str_contains($html, '/archetypes/wild/herald-shaman/') === isset($items['herald-shaman']),
            'Display translation must never select the other Shaman guide'
        );
    }

    // The title monitor preserves both old fields when an editor renames a translated deck.
    update_post_meta($unassigned_id, Unified_HS_Archetype_Translations::SOURCE_META, 'STD Harold Shaman');
    update_post_meta($unassigned_id, Unified_HS_Archetype_Translations::AUTO_TITLE_META, 'Шаман на возвещении');
    HS_Archetypes_Links::save(array('formats' => array('wild' => array('items' => $wild))));
    $warmed_card = $card_render->invoke($card_manager, $unassigned_id);
    // WP-CLI bypasses the public title filter. Run its translation at the normal guest priority.
    $guest_title = array(HS_Archetypes_Labels::class, 'card_title');
    add_filter('the_title', $guest_title, 9, 2);
    try {
        $guest_card = $card_render->invoke($card_manager, $unassigned_id);
        hs_integration_assert(
            get_the_title($unassigned_id) === 'Шаман на возвещении'
                && $guest_card === $warmed_card
                && str_contains($guest_card, '>Шаман на возвещении</a>')
                && str_contains($guest_card, 'data-title="шаман на возвещении"')
                && str_contains($guest_card, 'data-search="шаман на возвещении ')
                && str_contains($guest_card, '/archetypes/wild/herald-shaman/')
                && get_post_field('post_title', $unassigned_id, 'raw') === 'Herald Shaman',
            'Guest and warmed HTML must agree after a manual Shaman rename'
        );
    } finally {
        remove_filter('the_title', $guest_title, 9);
    }
} finally {
    HS_Archetypes_Links::save(array());
    wp_delete_post($unassigned_id, true);
}

$card_deck_ids = array();
foreach (array(
    array('Чистый Паладин', 'standart', 'chistyj-paladin'),
    array('Неизвестный архетип', 'volnyj', ''),
    array('Колода потасовки', 'tavern', ''),
) as $card_fixture) {
    $card_deck_id = wp_insert_post(array(
        'post_type' => 'hs_deck',
        'post_status' => 'publish',
        'post_title' => $card_fixture[0],
    ), true);
    hs_integration_assert(!is_wp_error($card_deck_id), 'deck card fixture was not created');
    wp_set_object_terms($card_deck_id, 'voin', 'deck_class');
    wp_set_object_terms($card_deck_id, $card_fixture[1], 'deck_mode');
    if ($card_fixture[2] !== '') {
        wp_set_object_terms($card_deck_id, $card_fixture[2], 'deck_archetype');
    }
    update_post_meta($card_deck_id, '_dust_cost', 27840);
    update_post_meta($card_deck_id, '_deck_likes', 5);
    $card_deck_ids[] = $card_deck_id;
}

// The archetypes module answers with its own page; here a stub knows one Standard archetype by its term.
$card_page_lookups = array();
add_filter('hs_decks_archetype_page', function ($page, $deck) use (&$card_page_lookups) {
    $card_page_lookups[] = $deck;
    $term = get_term_by('slug', 'chistyj-paladin', 'deck_archetype');
    if ($deck['format'] === 'standard' && $term && in_array((int) $term->term_id, $deck['terms'], true)) {
        return array('url' => home_url('/archetypes/pure-paladin/'), 'name' => 'Чистый Паладин', 'art' => home_url('/wp-content/uploads/hs-archetypes/art/X-128.webp'));
    }
    return $page;
}, 10, 2);

$card_without_code = $card_manager->single_deck_shortcode(array('id' => $card_deck_ids[0]));
hs_integration_assert(
    str_contains($card_without_code, 'Чистый Паладин') && !str_contains($card_without_code, 'copy-code-btn') && !str_contains($card_without_code, 'deck-code-input'),
    'an illustrated deck without a code must keep its title and omit the unusable copy control'
);
update_post_meta($card_deck_ids[0], '_deck_code', 'AAECAZ8FBLSBB+XBB53dBwAA');
$card_old_label = '1 & "legacy"';
update_post_meta($card_deck_ids[0], '_deck_dislikes', $card_old_label);
$card_html = $card_render->invoke($card_manager, $card_deck_ids[0]);

hs_integration_assert(
    str_contains($card_html, 'data-likes="5"')
        && str_contains($card_html, 'data-dislikes="' . esc_attr($card_old_label) . '"')
        && get_post_meta($card_deck_ids[0], '_deck_dislikes', true) === $card_old_label,
    'historical votes must stay in post meta and be safe in existing card attributes'
);
hs_integration_assert(
    strpos($card_html, 'deck-voting') === false && strpos($card_html, 'vote-btn') === false && strpos($card_html, 'Лайк') === false,
    'deck card still renders likes and dislikes'
);
hs_integration_assert(
    (bool) preg_match('#<a class="deck-archetype-link deck-archetype-link--site" href="[^"]*/archetypes/pure-paladin/"><span class="deck-archetype-link-frame"><img class="deck-archetype-link-art" src="[^"]+-128\.webp"#', $card_html)
        && strpos($card_html, '>Об архетипе</span><span class="deck-archetype-link-meta">Чистый Паладин<') !== false,
    'standard deck card does not link to its archetype page on the site'
);
hs_integration_assert(
    stripos($card_html, 'hearthpulse') === false && strpos($card_html, 'target="_blank"') === false,
    'feed cards must not link to HearthPulse or open new tabs'
);
hs_integration_assert(
    isset($card_page_lookups[0]['names'], $card_page_lookups[0]['class']) && in_array('Чистый Паладин', $card_page_lookups[0]['names'], true) && $card_page_lookups[0]['class'] === 'warrior',
    'the archetype lookup gets the deck names and class'
);
hs_integration_assert(
    (bool) preg_match('#<span class="deck-class"><img class="deck-chip-icon" src="[^"]+/assets/images/classes/warrior\.webp"[^>]*>Воин</span>#', $card_html),
    'class chip has no class icon'
);
hs_integration_assert(
    (bool) preg_match('#<span class="deck-mode"><img class="deck-chip-icon" src="[^"]+/assets/images/formats/standard\.webp"[^>]*>Стандарт</span>#', $card_html),
    'format chip has no Standard icon'
);
hs_integration_assert(
    (bool) preg_match('#<span class="deck-dust"><img class="deck-chip-icon" src="[^"]+/assets/images/dust\.webp"[^>]*>27 840 пыли</span>#', $card_html),
    'dust chip has no dust icon'
);
hs_integration_assert(
    (bool) preg_match('#<button type="button" class="copy-code-btn" data-code="[^"]+"><span class="copy-code-icon" aria-hidden="true">.*</span><span class="copy-code-label">Скопировать код</span></button>#s', $card_html),
    'copy button has no icon and visible label'
);

$card_html = $card_render->invoke($card_manager, $card_deck_ids[1]);
hs_integration_assert(
    strpos($card_html, 'deck-archetype-link') === false && stripos($card_html, 'hearthpulse') === false && strpos($card_html, 'formats/wild.webp') !== false,
    'a deck without an archetype page on the site shows no archetype box'
);

$card_html = $card_render->invoke($card_manager, $card_deck_ids[2]);
hs_integration_assert(
    strpos($card_html, 'deck-archetype-link') === false && strpos($card_html, 'formats/tavern.webp') !== false,
    'brawl deck must show the brawl icon and no archetype box'
);

// Copy attribution must not overwrite filter terms. One wild Mage (hero DBF 637).
$copy_fixture = $card_deck_ids[1];
update_post_meta($copy_fixture, '_deck_code', base64_encode("\x00\x01\x01\x01\xfd\x04\x01\x01\x00\x00"));
wp_set_object_terms($copy_fixture, array(), 'deck_class');
$copy_html = $card_render->invoke($card_manager, $copy_fixture);
hs_integration_assert(str_contains($copy_html, 'data-class=""') && str_contains($copy_html, 'data-copy-class="mag"'), 'missing class must resolve from the hero without changing filters');
$group_html = $card_manager->deck_group_shortcode(array('ids' => (string) $copy_fixture));
hs_integration_assert(str_contains($group_html, 'data-copy-class="mag"') && str_contains($group_html, 'data-mode="volnyj"'), 'group copy must include class and mode');
wp_set_object_terms($copy_fixture, 'voin', 'deck_class');
$group_html = $card_manager->deck_group_shortcode(array('ids' => (string) $copy_fixture));
hs_integration_assert(str_contains($group_html, 'data-copy-class="voin"') && str_contains($card_render->invoke($card_manager, $copy_fixture), 'data-copy-class="voin"'), 'group and single cards must respect the same assigned class');
wp_set_object_terms($copy_fixture, array('voin', 'standart'), 'deck_class');
$copy_html = $card_render->invoke($card_manager, $copy_fixture);
hs_integration_assert(str_contains($copy_html, 'data-copy-class="mag"') && preg_match('/data-class="(?:voin,standart|standart,voin)"/', $copy_html), 'mixed legacy labels must not blank the copy class');
update_post_meta($copy_fixture, '_deck_code', 'invalid');
hs_integration_assert(str_contains($card_render->invoke($card_manager, $copy_fixture), 'data-copy-class="unknown"'), 'do not guess a class from ambiguous labels');
wp_set_object_terms($copy_fixture, 'voin', 'deck_class');
hs_integration_assert(str_contains($card_render->invoke($card_manager, $copy_fixture), 'data-copy-class="voin"'), 'a valid single class must not require a decodable code');
$group_html = $card_manager->deck_group_shortcode(array('ids' => (string) $copy_fixture));
hs_integration_assert(str_contains($group_html, 'data-copy-class="voin"') && str_contains($group_html, 'data-mode="volnyj"'), 'group cards must keep assigned class and mode without a valid code');
delete_post_meta($copy_fixture, '_deck_code');

// Own deck page: the theme already prints the title, date and image, so the panel must not repeat them.
update_post_meta($card_deck_ids[0], '_deck_streamer', 'Dmoney');
$card_page_panel = new ReflectionMethod($card_manager, 'render_deck_page_panel');
$card_page_html = $card_page_panel->invoke($card_manager, $card_deck_ids[0]);
hs_integration_assert(strpos($card_page_html, 'class="deck-card deck-single deck-page"') !== false, 'deck page panel is not marked as a deck page');
hs_integration_assert(
    strpos($card_page_html, 'deck-title') === false && strpos($card_page_html, 'deck-image') === false && strpos($card_page_html, 'deck-date') === false,
    'deck page panel repeats the title, image or date printed by the theme'
);
hs_integration_assert(
    strpos($card_page_html, 'class="copy-code-btn" data-code="AAECAZ8FBLSBB+XBB53dBwAA"') !== false
        && strpos($card_page_html, '<noscript><input aria-label="Код колоды"') !== false
        && strpos(preg_replace('#<noscript>.*?</noscript>#s', '', $card_page_html), 'deck-code-input') === false
        && substr_count($card_page_html, 'class="copy-code-btn"') === 1,
    'deck page uses one copy button and reserves the manual field for disabled JavaScript'
);
hs_integration_assert(strpos($card_page_html, '27 840 пыли') !== false, 'deck page panel must show the dust cost');
hs_integration_assert(strpos($card_page_html, '<span class="deck-meta-label">Стример</span> Dmoney') !== false, 'deck page panel must label the streamer');
hs_integration_assert(strpos($card_page_html, 'deck-archetype-link') !== false, 'deck page panel must link to the archetype');
hs_integration_assert(strpos($card_page_html, 'hs-deck-code-block') === false, 'deck page still renders the separate code block');

// Class and format chips link to the filtered feed on the deck page only.
hs_integration_assert(
    (bool) preg_match('#<a class="deck-class deck-chip-link" href="[^"]*/hearthstone-top-decks/voin/"[^>]*>.*?Воин</a>#', $card_page_html)
        && (bool) preg_match('#<a class="deck-mode deck-chip-link" href="[^"]*/hearthstone-top-decks/\?hs_mode=standart"[^>]*>.*?Стандарт</a>#', $card_page_html),
    'deck page chips must link to the feed filtered by class and format'
);
hs_integration_assert(strpos($card_html, 'deck-chip-link') === false, 'feed cards must keep plain chips');

// Related decks: same archetype and format, visible in the feed, never the deck itself.
hs_integration_assert(strpos($card_page_html, 'hs-deck-related') === false, 'related block must stay hidden without other decks');
update_post_meta($card_deck_ids[0], '_hide_from_feed', '0');
$card_related_ids = array();
foreach (array(array('chistyj-paladin', 'standart', '0'), array('chistyj-paladin', 'standart', '0'), array('chistyj-paladin', 'standart', '1'), array('chistyj-paladin', 'volnyj', '0')) as $card_related) {
    $card_related_id = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Чистый Паладин'), true);
    hs_integration_assert(!is_wp_error($card_related_id), 'related deck fixture was not created');
    wp_set_object_terms($card_related_id, 'voin', 'deck_class');
    wp_set_object_terms($card_related_id, $card_related[1], 'deck_mode');
    wp_set_object_terms($card_related_id, $card_related[0], 'deck_archetype');
    update_post_meta($card_related_id, '_hide_from_feed', $card_related[2]);
    $card_related_ids[] = $card_related_id;
}
$card_page_html = $card_page_panel->invoke($card_manager, $card_deck_ids[0]);
hs_integration_assert(
    strpos($card_page_html, '>Другие колоды архетипа «Чистый Паладин»</h2>') !== false
        && (bool) preg_match('#class="hs-deck-related-all" href="[^"]*/deck-archetype/chistyj-paladin/\?hs_mode=standart"#', $card_page_html)
        && strpos($card_page_html, '/archetypes/pure-paladin/"') !== false
        && stripos($card_page_html, 'hearthpulse') === false,
    'related block must name the archetype and link to its local pages, never to HearthPulse'
);
hs_integration_assert(substr_count($card_page_html, 'class="hs-deck-related-item"') === 2, 'related block must list only visible decks of the same archetype and format');

$related_label = static fn($name) => $name === 'Чистый Паладин' ? 'Паладин для проверки' : $name;
add_filter('hs_decks_related_archetype_name', $related_label, 99);
$related_html = $card_page_panel->invoke($card_manager, $card_deck_ids[0]);
remove_filter('hs_decks_related_archetype_name', $related_label, 99);
hs_integration_assert(
    str_contains($related_html, '>Другие колоды архетипа «Паладин для проверки»</h2>')
        && str_contains($related_html, '/deck-archetype/chistyj-paladin/?hs_mode=standart')
        && get_the_terms($card_deck_ids[0], 'deck_archetype')[0]->name === 'Чистый Паладин',
    'Changing a related heading must preserve the original term and query'
);

// The archetype term page links its statistics on the site, found by the same lookup; never HearthPulse.
$_GET['hs_mode'] = 'standart';
$card_term_html = $card_manager->archetype_shortcode(array('slug' => 'chistyj-paladin'));
hs_integration_assert(
    (bool) preg_match('#<a class="hs-archetype-page__link hs-archetype-page__link--stats" href="[^"]*/archetypes/pure-paladin/">Статистика архетипа</a>#u', $card_term_html)
        && stripos($card_term_html, 'hearthpulse') === false && strpos($card_term_html, 'target="_blank"') === false,
    'archetype term page must link the site statistics page, never HearthPulse'
);
$_GET['hs_mode'] = 'volnyj';
$card_term_html = $card_manager->archetype_shortcode(array('slug' => 'chistyj-paladin'));
hs_integration_assert(strpos($card_term_html, 'hs-archetype-page__link--stats') === false && stripos($card_term_html, 'hearthpulse') === false, 'archetype term page without a site statistics page has no statistics link');
unset($_GET['hs_mode']);
hs_integration_assert(strpos($card_page_html, 'href="' . esc_url(get_permalink($card_deck_ids[0])) . '"') === false, 'related block must not link to the deck itself');

// Decks with the placeholder archetype fall back to the same class and format.
if (!term_exists('chernovik', 'deck_archetype')) {
    wp_insert_term('Черновик', 'deck_archetype', array('slug' => 'chernovik'));
}
wp_set_object_terms($card_deck_ids[1], 'chernovik', 'deck_archetype');
update_post_meta($card_deck_ids[1], '_hide_from_feed', '0');
$card_page_html = $card_page_panel->invoke($card_manager, $card_deck_ids[1]);
hs_integration_assert(
    strpos($card_page_html, '>Другие колоды: Воин, вольный</h2>') !== false
        && (bool) preg_match('#class="hs-deck-related-all" href="[^"]*/hearthstone-top-decks/voin/\?hs_mode=volnyj"#', $card_page_html)
        && strpos($card_page_html, 'Черновик') === false,
    'placeholder archetype must fall back to decks of the same class and format'
);
foreach ($card_related_ids as $card_related_id) {
    wp_delete_post($card_related_id, true);
}

// The feed shortcode has already run. Single article decks keep their own title,
// copy action and known price regardless of the feed's selected view.
update_post_meta($card_deck_ids[0], '_use_feed_shortcode', '1');
update_post_meta($card_deck_ids[0], '_feed_shortcode', 'Only for the feed');
$card_embed_html = do_shortcode('[hs_deck id="' . (int) $card_deck_ids[0] . '"]');
delete_post_meta($card_deck_ids[0], '_use_feed_shortcode');
delete_post_meta($card_deck_ids[0], '_feed_shortcode');
hs_integration_assert(
    str_contains($card_embed_html, 'class="deck-card deck-single"')
        && !str_contains($card_embed_html, 'Only for the feed')
        && str_contains($card_embed_html, 'class="deck-title"')
        && str_contains($card_embed_html, 'href="' . esc_url(get_permalink($card_deck_ids[0])) . '"')
        && str_contains($card_embed_html, '27 840 пыли')
        && str_contains($card_embed_html, 'data-dust="27840"'),
    'article deck lost its title, link or stored price after the feed'
);

// A deck can become private after the article was published. Even in an
// article that also contains a feed, its old code and proof must stay hidden.
(static function ($code, $manager) {
    $operator = get_current_user_id();
    $editor = wp_insert_user(array('user_login' => 'deck-test-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'editor'));
    hs_integration_assert(!is_wp_error($editor), 'Could not set up a deck editor');
    $account = get_user_by('id', $editor);
    foreach (array('edit_hs_decks', 'edit_published_hs_decks', 'edit_private_hs_decks', 'publish_hs_decks') as $cap) {
        $account->add_cap($cap);
    }
    // An editable shortcode inside a public deck must never populate the shared
    // feed, archive, or AJAX cache with its editor's preview.
    $wrapper = wp_insert_post(array('post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Публичный контейнер'));
    $sample = wp_insert_term('Visibility sample', 'deck_class', array('slug' => 'visibility-sample'));
    hs_integration_assert(!is_wp_error($sample), 'Could not scope the random row to the public control and the test deck');
    wp_set_object_terms($wrapper, (int) $sample['term_id'], 'deck_class');
    wp_set_object_terms($wrapper, 'chistyj-paladin', 'deck_archetype');
    wp_set_object_terms($wrapper, 'standart', 'deck_mode');
    update_post_meta($wrapper, '_deck_code', 'AAECAZ8FBLSBB+XBB53dBwAA');
    update_post_meta($wrapper, '_hide_from_feed', '0');
    update_post_meta($wrapper, '_use_feed_shortcode', '1');
    $filters = HS_Decks_Feed_Filters::read(array(), array());
    $render = new ReflectionMethod($manager, 'render_decks_feed');
    $views = static function () use ($manager, $render, $filters) {
        return array(
            'server' => $render->invoke($manager, $filters, 31)['html'],
            'random' => do_shortcode('[hs_decks random_row="2" class="visibility-sample"]'),
            'archive' => $manager->archetype_shortcode(array('slug' => 'chistyj-paladin', 'per_page' => 34)),
            'ajax' => hs_integration_deck_ajax_html($manager, array('per_page' => 33)),
        );
    };
    $leaks = array();
    foreach (array('hs_deck', 'top_deck_legend') as $type) {
        $temporary = !post_type_exists($type);
        if ($temporary) {
            register_post_type($type, array('public' => true));
        }
        wp_set_current_user($editor);
        $id = wp_insert_post(array('post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Эталон доступа'), true);
        hs_integration_assert(!is_wp_error($id), 'Could not set up a deck for access checks');
        if ('hs_deck' === $type) {
            wp_set_object_terms($id, (int) $sample['term_id'], 'deck_class');
        }
        update_post_meta($id, '_deck_code', $code);
        update_post_meta($id, '_use_feed_shortcode', '1');
        update_post_meta($id, '_feed_shortcode', 'Подмена ленты');
        update_post_meta($id, '_show_proof_single', '1');
        update_post_meta($id, '_hide_from_feed', '0');
        update_post_meta($wrapper, '_feed_shortcode', '[hs_deck id="' . $id . '"]');
        wp_set_current_user(0);
        $manager->bump_decks_cache_version();
        $public = $views();
        foreach ($public as $name => $html) {
            hs_integration_assert(str_contains($html, 'data-deck-id="' . $wrapper . '"')
                && str_contains($html, 'Эталон доступа'), "Missing public controls in $name");
        }
        foreach (array('publish', 'draft', 'pending', 'private', 'password', 'archive') as $state) {
            wp_set_current_user($editor);
            wp_update_post(array(
                'ID' => $id,
                'post_status' => in_array($state, array('draft', 'pending', 'private'), true) ? $state : 'publish',
                'post_password' => 'password' === $state ? 'fixture-only' : '',
            ));
            update_post_meta($id, '_hs_deck_archived', 'archive' === $state ? '1' : '0');
            if ('publish' !== $state) {
                $views();
                wp_set_current_user(0);
                foreach ($views() as $name => $html) {
                    if (!str_contains($html, 'data-deck-id="' . $wrapper . '"') || str_contains($html, 'Эталон доступа')
                        || str_contains($html, 'data-deck-id="' . $id . '"')) {
                        $leaks[] = "$type/$name/$state/after-editor";
                    }
                }
            }
            foreach (array(0, $editor) as $visitor) {
                wp_set_current_user($visitor);
                if (!$visitor && 'publish' !== $state) {
                    if ('hs_deck' === $type) {
                        $panel = (new ReflectionMethod($manager, 'render_deck_page_panel'))->invoke($manager, $id);
                        if (str_contains($panel, 'data-code="' . $code . '"') || str_contains($panel, 'Эталон доступа')) {
                            $leaks[] = "$type/single-page/$state/guest";
                        }
                        if ('password' === $state) {
                            add_filter('post_password_required', '__return_false');
                            try {
                                $panel = (new ReflectionMethod($manager, 'render_deck_page_panel'))->invoke($manager, $id);
                                hs_integration_assert(str_contains($panel, 'data-code="' . $code . '"')
                                    && !str_contains(do_shortcode('[hs_deck id="' . $id . '"]'), $code), 'Unlock only the requested single post');
                            } finally {
                                remove_filter('post_password_required', '__return_false');
                            }
                        }
                    }
                    foreach (array('grid', 'list') as $view) {
                        $group = do_shortcode('[hs_deck_group ids="' . $id . '" view="' . $view . '"]');
                        hs_integration_assert(!str_contains($group, $code) && !str_contains($group, 'Эталон доступа'), 'No hidden deck in ' . $view);
                    }
                }
                foreach (array('hs_deck', 'tape-deck') as $tag) {
                    $html = do_shortcode('[' . $tag . ' id="' . $id . '"]');
                    $expected = $visitor || 'publish' === $state;
                    if ($expected ? !str_contains($html, 'data-code="' . $code . '"')
                        : (str_contains($html, $code) || str_contains($html, 'Эталон доступа') || str_contains($html, 'class="deck-card'))) {
                        $leaks[] = $type . '/' . $tag . '/' . $state . '/' . ($visitor ? 'editor' : 'guest');
                    }
                }
            }
        }
        wp_delete_post($id, true);
        if ($temporary) {
            unregister_post_type($type);
        }
    }
    wp_set_current_user($operator);
    wp_delete_post($wrapper, true);
    wp_delete_term((int) $sample['term_id'], 'deck_class');
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($editor);
    hs_integration_assert(!$leaks, 'Published decks only for guests, editable decks for editors: ' . implode(', ', $leaks));
})($list_code, $card_manager);

require __DIR__ . '/deck-archive.php';

// Use the feed fixture's known cards and sideboards in a long article. Leave
// 500 kB for the theme and surrounding copy within a 1.8 MB HTML budget.
$article_id = $card_deck_ids[1];
$article_shortcode = '[hs_deck id="' . (int) $article_id . '"]';
update_post_meta($article_id, '_deck_code', $list_code);
update_post_meta($article_id, '_dust_cost', 0);
$article_card_path = static fn($path, $dbf) => 1000 === $dbf ? '/library/test-card/' : $path;
add_filter('hs_deck_card_path', $article_card_path, 20, 2);
$article_html = do_shortcode(str_repeat($article_shortcode, 152));
remove_filter('hs_deck_card_path', $article_card_path, 20);
hs_integration_assert(
    strlen($article_html) <= 1300000
        && substr_count($article_html, 'class="copy-code-btn" data-code="' . $list_code . '"') === 152
        && str_contains($article_html, 'href="/library/test-card/">Карта А</a>')
        && str_contains($article_html, 'Модуль А')
        && str_contains($article_html, 'Музыкант Б')
        && str_contains($article_html, '×3'),
    'article must fit every code and linked card list, including sideboards, before the HTML cutoff (' . strlen($article_html) . ' bytes)'
);
hs_integration_assert(
    !str_contains($article_html, 'data-dust=') && !str_contains($article_html, ' пыли'),
    'missing dust must not be presented as a free deck'
);

// The ten codes and the price labels on the corresponding December 2026 budget diagrams, in reading order.
$article_examples = array(
    array('AAECAZICBN3YB/zuB+X2B6f3Bw31gQfXlwfIrgeqrwfWwAffwAep2Af92QfK5wet9gep+AeggQicgggAAA==', '4 360 пыли'),
    array('AAECAf0EBLKHB4i+B63aB+H2Bw2zhwf5mwfopQeLsQfWsgfWvAeSxAesxgeqyQed2QeT2gf79Qe/jAgAAA==', '3 580 пыли'),
    array('AAECAfHhBALtnweI3QcOkeQEhfYEsvcE1J4G1uUGyIwHupUHopcH0q0H4rEH/78H9sEHrNoHptwHAAA=', '2 400 пыли'),
    array('AAECAR8EmacHmqcHm6cHhesHDamfBM6bB+6fB7TAB9faB9vaB8XwB4D2B5z2B532B572B6SBCNGICAAA', '4 640 пыли'),
    array('AAECAQcE4+YG69YHstgH3fEHDaWFB8eHB+iHB9CyB5XCB5vCB5zCB6ngB/vgB5L3B5v3B4f8B7WLCAAA', '4 640 пыли'),
    array('AAECAea5AwLTngbziQgO4fgF0J4G3v8GtpcH4rEH6LEHkr8Hlb8H1+kH+PwHqf0HvoEI6III+4kIAAA=', '4 480 пыли'),
    array('AAECAea5AwaYoASongbjyAeD2gen9wfziQgM4fgF0J4G3v8GtpcHzpsHm7AHlb8H1+kHqvoHqf0HvoEI+4kIAAA=', '5 000 пыли'),
    array('AAECAaoIBOCdB9DbB4jdB6f3Bw3t5gbIhwfOmweYrAexsAe1wAfJwAfI5Qe16AfX6Qfm/Qe3/gfA/wcAAA==', '4 300 пыли'),
    array('AAECAaoIBNPAB83bB9DbB+D2Bw2vnwTRmwfQnQfwqgf8rQe8sQfLtgfDwAfH2wfK2wfa3we3/gf1/wcAAA==', '4 800 пыли'),
    array('AAECAa0GAqiWB9z7Bw7FlAfkngfSrwebvweyxQevyQeT3wew3wfV4AfZ4Af04Afo8Qfh+gfk+gcAAA==', '4 540 пыли'),
);
foreach ($article_examples as [$article_code, $article_price]) {
    update_post_meta($article_id, '_deck_code', $article_code);
    $article_html = do_shortcode('[tape-deck id="' . (int) $article_id . '"]');
    hs_integration_assert(
        str_contains($article_html, $article_price)
            && str_contains($article_html, 'data-dust="' . str_replace(array(' ', 'пыли'), '', $article_price) . '"')
            && str_contains($article_html, 'data-code="' . $article_code . '"')
            && str_contains($article_html, 'readonly value="' . $article_code . '"'),
        'the article is missing the verified price (' . $article_price . ') or complete code for manual copying'
    );
}
update_post_meta($article_id, '_dust_cost', 4000);
hs_integration_assert(str_contains(do_shortcode($article_shortcode), '4 000 пыли'), 'a saved price must supersede the diagram');
delete_post_meta($article_id, '_dust_cost');
update_post_meta($article_id, '_deck_code', $list_code);
hs_integration_assert(!str_contains(do_shortcode($article_shortcode), ' пыли'), 'changing a deck must retire its diagram price');

// Decks embedded in another section (archetype pages) open their image in the site lightbox, not the feed modal.
$card_image_id = wp_insert_attachment(array('post_title' => 'Disposable deck image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'));
update_post_meta($card_image_id, '_wp_attached_file', '2026/12/deck-image-fixture.png');
wp_update_attachment_metadata($card_image_id, array('file' => '2026/12/deck-image-fixture.png', 'width' => 1200, 'height' => 800, 'sizes' => array()));
set_post_thumbnail($card_deck_ids[0], $card_image_id);
$card_embedded = apply_filters('hs_decks_embed', '', array('posts' => array($card_deck_ids[0])));
hs_integration_assert(
    (bool) preg_match('#<a class="deck-image-link" href="[^"]*deck-image-fixture\.png" data-hs-lightbox data-caption="[^"]+" aria-label="[^"]+"><img [^>]*src="[^"]*deck-image-fixture\.png"#', $card_embedded)
        && strpos($card_embedded, 'deck-img-clickable') === false,
    'embedded deck image must open in the site lightbox: ' . substr($card_embedded, 0, 300)
);
hs_integration_assert(strpos($card_render->invoke($card_manager, $card_deck_ids[0]), 'deck-img-clickable') !== false, 'feed deck image keeps the feed modal');

// Decks as rows in an article: always the list view, whatever view the reader saved in the feed.
$card_rows = do_shortcode('[hs_deck_group ids="' . implode(',', array_map('intval', $card_deck_ids)) . '" view="list"]');
hs_integration_assert(
    strpos($card_rows, 'class="hs-decks-container-server hs-view-list hs-deck-group-list" data-hs-decks-embed') !== false
        && substr_count($card_rows, 'class="deck-list-row"') === count($card_deck_ids)
        && strpos($card_rows, 'localStorage') === false
        && strpos($card_rows, 'hs-view-deckview') === false,
    'deck rows must keep the list view: ' . substr($card_rows, 0, 300)
);
update_post_meta($card_deck_ids[0], '_hs_deck_archived', '1');
hs_integration_assert(
    !str_contains(do_shortcode('[hs_deck id="' . (int) $card_deck_ids[0] . '"]'), 'data-code='),
    'the article shortcode leaked an archived code'
);
hs_integration_assert(
    substr_count(do_shortcode('[hs_deck_group ids="' . implode(',', array_map('intval', $card_deck_ids)) . '" view="list"]'), 'class="deck-list-row"') === count($card_deck_ids) - 1,
    'an archived deck must not appear among the rows'
);
delete_post_meta($card_deck_ids[0], '_hs_deck_archived');
hs_integration_assert(
    strpos(do_shortcode('[hs_deck_group ids="' . (int) $card_deck_ids[0] . '"]'), 'hs-deck-group-card') !== false,
    'a deck group without a view keeps its grid'
);
$card_embed_wrapped = apply_filters('hs_decks_embed', '', array('posts' => array($card_deck_ids[0]), 'wrap' => 'fixture'));
hs_integration_assert(
    strpos($card_embed_wrapped, 'hs-view-deckview fixture') !== false && strpos($card_embed_wrapped, 'localStorage') !== false,
    'an embed without a view follows the view saved in the feed'
);
delete_post_thumbnail($card_deck_ids[0]);
wp_delete_attachment($card_image_id, true);

remove_filter('pre_http_request', $card_api_stub, 10);
hs_integration_assert(!$card_api_calls, 'deck and archetype rendering fetched the retired index');
foreach ($card_deck_ids as $card_deck_id) {
    wp_delete_post($card_deck_id, true);
}
