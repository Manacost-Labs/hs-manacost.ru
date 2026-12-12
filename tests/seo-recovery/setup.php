<?php
// WP-CLI eval-file in a fresh disposable integration site only.
if (!defined('WP_CLI') || !WP_CLI || 'local' !== wp_get_environment_type()
    || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1' || get_bloginfo('name') !== 'Manacost Integration'
    || !post_type_exists('hs_deck') || get_page_by_path('hearthstone-top-decks')) {
    throw new RuntimeException('Expected an empty local integration site with the decks plugin active.');
}
$slugs = [
    '5-absolyutno-novyh-silnyh-strategij-polej-srazhenij',
    'luchshie-i-xudshie-geroi-polej-srazhenij',
    '10-strategij-iz-rannego-dostupa-15-go-sezona-polej-srazhenij',
    'hearthstone-top-decks',
];
foreach ($slugs as $index => $slug) {
    $id = wp_insert_post([
        'post_type' => $index === 3 ? 'page' : 'post', 'post_status' => 'publish', 'post_name' => $slug,
        'post_title' => $index === 3 ? 'Лента' : 'Тестовый гайд БГ',
        'post_content' => $index === 3 ? '[hs_decks]' : '<p>Введение</p>' . ($index === 0
            ? '<h1 id="one">Стратегия</h1><h2>Пример</h2>' : '<h2>Данные</h2>'),
    ], true);
    if (is_wp_error($id) || get_post_field('post_name', $id) !== $slug) {
        throw new RuntimeException('Could not seed a test route.');
    }
}
$examples = [];
foreach (HS_Manacost_SEO_Audit::CLASSES as $slug => $info) {
    if (!term_exists($slug, 'deck_class')) {
        wp_insert_term($info[0], 'deck_class', ['slug' => $slug]);
    }
    $id = wp_insert_post(['post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Колода ' . $info[0]], true);
    if (is_wp_error($id)) {
        throw new RuntimeException('Could not seed a test deck.');
    }
    wp_set_object_terms($id, $slug, 'deck_class');
    update_post_meta($id, '_hide_from_feed', '0');
    if (count($examples) < 3) {
        wp_set_object_terms($id, 'standart', 'deck_mode');
        wp_set_object_terms($id, 'arch-' . $id, 'deck_archetype');
        update_post_meta($id, '_deck_code', 'sample');
        $examples[] = $id;
    }
}
update_option('local_test_deck_ids', $examples, false);
