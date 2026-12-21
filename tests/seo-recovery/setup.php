<?php
// WP-CLI eval-file in a fresh disposable integration site only.
if (!defined('WP_CLI') || !WP_CLI || 'local' !== wp_get_environment_type()
    || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1' || get_bloginfo('name') !== 'Manacost Integration'
    || !post_type_exists('hs_deck') || get_page_by_path('hearthstone-top-decks')) {
    throw new RuntimeException('Expected an empty local integration site with the decks plugin active.');
}
// Run against the actual WordPress HTML processor, including a lazy-loaded image.
$prefix = 'https://hs-manacost.com/wp-content/uploads/2015/02/';
$old = $prefix . 'Колода-мага.jpg';
$good = $prefix . 'Колода-мага-532x483.jpg';
$small = $prefix . 'Колода-мага-300x272.jpg';
$gone = $prefix . 'Колода-мага-394x357.jpg';
$markup = '<a href="' . $old . '"><img alt="Маг" src="' . $old . '" srcset="' . $old . ' 700w, ' . $small . ' 300w, ' . $gone . ' 394w, ' . $good . ' 532w"></a>';
$expected = '<a href="' . $good . '"><img alt="Маг" src="' . $good . '" srcset="' . $small . ' 300w, ' . $good . ' 532w"></a>';
$lazy = '<img src="placeholder.gif" data-lazy-src="' . $old . '" data-lazy-srcset="' . $gone . ' 394w" data-lazy-sizes="100vw">';
$processed = new WP_HTML_Tag_Processor(HS_Manacost_Archive_Media::repair($lazy, 1449));
$unrelated = str_replace('hs-manacost.com', 'hs-manacost.com.invalid', $markup) . '<a href="' . $old . '?download">Скачать</a>';
$thumbnail = '<img src="/wp-content/uploads/2015/03/AlAkir-198x300.jpg">';
$broken = '<a href="/wp-content/uploads/2015/03/AlAkir.jpg">' . $thumbnail . '</a>';
$link = new WP_HTML_Tag_Processor(HS_Manacost_Archive_Media::repair($broken, 6569));
if (!$link->next_tag('A') || $link->get_attribute('href') !== null || !str_contains($link->get_updated_html(), $thumbnail)) {
    throw new RuntimeException('Keep only the verified thumbnail when the full image is missing.');
}
if (HS_Manacost_Archive_Media::repair($markup, 1449) !== $expected
    || HS_Manacost_Archive_Media::repair($expected, 1449) !== $expected
    || HS_Manacost_Archive_Media::repair($markup, 1450) !== $markup
    || HS_Manacost_Archive_Media::repair($unrelated, 1449) !== $unrelated
    || !$processed->next_tag('IMG') || $processed->get_attribute('src') !== 'placeholder.gif'
    || $processed->get_attribute('data-lazy-src') !== $good || $processed->get_attribute('data-lazy-srcset') !== null
    || $processed->get_attribute('data-lazy-sizes') !== null
    || HS_Manacost_Archive_Media::repair('<img src="' . $prefix . rawurlencode('Колода-мага.jpg') . '">', 1449) !== '<img src="' . $good . '">') {
    throw new RuntimeException('Unexpected archive media replacement.');
}
// Missing 2015 card thumbnails must resolve only in the reviewed articles.
foreach ([
    'Огненный-шар-227x300.png' => [11893, 14119, 16647, 18176, 19385, 61691],
    'Заступница-синдорай-221x300.png' => [810, 16875],
    'Друид-когтя-198x300.png' => [42944],
    'Огненный-бес-221x300.png' => [18528],
] as $filename => $articles) {
    $source = '<img src="' . $prefix . rawurlencode($filename) . '">';
    $fixed = $prefix . preg_replace('/-\d+x300\.png$/', '.png', $filename);
    if (!str_contains($filename, '198x300')) {
        $size = str_contains($filename, '227x300') ? 271 : 263;
        $secondary = preg_replace('/-\d+x300\.png$/', "-{$size}x357.png", $filename);
        $source = str_replace('">', '" srcset="' . $prefix . $secondary . ' ' . $size . 'w">', $source);
    }
    foreach ($articles as $article) {
        $image = new WP_HTML_Tag_Processor(HS_Manacost_Archive_Media::repair($source, $article));
        if (!$image->next_tag("IMG") || $image->get_attribute("srcset") !== null
            || $image->get_attribute("src") !== $fixed
            || HS_Manacost_Archive_Media::repair($source, 1449) !== $source) {
            throw new RuntimeException("Unexpected legacy card image for article $article.");
        }
    }
}
// The remaining candidates must retain the original image, including lazy loading.
foreach ([
    ['2015/02/Дворф-Черного-Железа.png', [12884], ['221x300', '263x357']],
    ['2015/02/Жонглер-кинжалами.png', [810, 4665, 10738, 13315, 13464, 18288], ['221x300', '263x357']],
    ['2015/02/Земной-шок.png', [49225], ['227x300', '271x357']],
    ['2015/02/Зубцевик.png', [10691], ['198x300']],
    ['2015/05/Paladinicon.png', [18583, 54710, 61681, 104519], ['198x198', '210x210']],
    ['2019/11/2e4eee24e1f76c4c38bad49d0578e470f73eab360f9135a154eaea2226d55f9f.png', [135364], ['217x300', '187x258', '272x376', '304x420']],
    ['2019/11/5651127f1321c6bb94a809e433bdbc2e4ddeca6ddba4ce1dc51d51c07833ece9.png', [135364], ['217x300', '187x258', '272x376', '304x420']],
    ['2019/12/natisk_dragons_den_2.jpg', [136517, 137238], ['300x152', '1068x542', '258x131', '376x191', '696x353', '768x390', '827x420']],
] as [$file, $articles, $sizes]) {
    $original = '/wp-content/uploads/' . $file;
    $variants = [];
    foreach ($sizes as $size) {
        $url = substr($original, 0, -4) . '-' . $size . substr($original, -4);
        $variants[] = $url . ' ' . (int) $size . 'w';
    }
    $src = explode(' ', $variants[0])[0];
    $source = '<img data-lazy-src="' . $src . '" data-lazy-srcset="' . implode(', ', $variants) . ', ' . $original . ' 900w">';
    foreach ($articles as $article) {
        $image = new WP_HTML_Tag_Processor(HS_Manacost_Archive_Media::repair($source, $article));
        if (!$image->next_tag('IMG') || $image->get_attribute('data-lazy-src') !== $original
            || $image->get_attribute('data-lazy-srcset') !== $original . ' 900w'
            || HS_Manacost_Archive_Media::repair($source, 1449) !== $source) {
            throw new RuntimeException("Unexpected archive image in article $article.");
        }
    }
}
$id = wp_insert_post(['import_id' => 1449, 'post_status' => 'publish', 'post_type' => 'post',
    'post_title' => 'Тест изображения', 'post_content' => $markup], true);
if ($id !== 1449 || HS_Manacost_Archive_Media::content($markup) !== $markup) {
    throw new RuntimeException('Archive media must be scoped to its article.');
}
global $wp_query, $wp_the_query;
$original_query = $wp_the_query;
$wp_the_query = new WP_Query(['p' => $id]);
$wp_query = $wp_the_query;
the_post();
$rendered = apply_filters('the_content', get_the_content());
$wp_the_query = $original_query;
wp_reset_query();
if (!str_contains($rendered, $good) || str_contains($rendered, $old) || str_contains($rendered, $gone)
    || get_post_field('post_content', $id, 'raw') !== $markup) {
    throw new RuntimeException('Expected filtered image output without stored post changes.');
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
