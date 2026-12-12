<?php
// Copied to the disposable test site's MU directory only.
if ('local' !== wp_get_environment_type() || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    return;
}
add_filter('hs_decks_current_patch', static fn() => '0.1');
add_filter('hs_decks_editorial_picks', static function () {
    return array_map(static fn($id) => [
        'deck_id' => $id, 'why' => 'Для проверки фильтров', 'author' => 'Тест',
        'reviewed_at' => time() - 60, 'expires_at' => time() + 180, 'format' => 'standart', 'patch' => '0.1',
    ], get_option('local_test_deck_ids', []));
});
