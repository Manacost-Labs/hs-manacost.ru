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
// Known missing separators and intro art must not issue even the initial request.
foreach ([['2016/07/karazhan1', 'jpg', '696x247', 38494], ['2015/08/nav-swirl-small', 'png', '696x20', 15367],
          ['2015/08/card-background-top', 'png', '696x31', 15418], ['2015/08/card-background-bottom', 'png', '696x31', 15445]] as [$file, $ext, $size, $attachment]) {
    $base = 'https://hs-manacost.com/wp-content/uploads/' . $file;
    $decor = '<img class="wp-image-' . $attachment . '" src="' . $base . '.' . $ext . '" srcset="' . $base . '-' . $size . '.' . $ext . ' 696w">';
    $clean = HS_Manacost_Archive_Media::repair($decor, 39357);
    $img = new WP_HTML_Tag_Processor($clean);
    if (!$img->next_tag('IMG') || !$img->has_class('hs-lost') || $img->get_attribute('src') !== null || $img->get_attribute('srcset') !== null
        || HS_Manacost_Archive_Media::repair($clean, 39357) !== $clean) {
        throw new RuntimeException('Lost decoration was requested again.');
    }
    foreach ([
        str_replace('hs-manacost.com', 'other.invalid', $decor),
        str_replace('-' . $size, '-new', $decor),
        str_replace('wp-image-', 'other-', $decor),
        '<picture><source srcset="/new.webp">' . $decor . '</picture>',
        str_replace('<img ', '<img data-srcset="/new.jpg 696w" ', $decor),
        str_replace('<img ', '<img data-lazy-srcset="/new.jpg 696w" ', $decor),
    ] as $replacement) {
        if (HS_Manacost_Archive_Media::repair($replacement, 39357) !== $replacement) {
            throw new RuntimeException('Changed replacement or external image.');
        }
        if (HS_Manacost_Archive_Media::repair($replacement . $decor, 39357) !== $replacement . $clean) {
            throw new RuntimeException('Adjacent standalone image must still be suppressed.');
        }
    }
}

$up = '/wp-content/uploads/2016/04/UP-1';
$button = '<a href="#top"><img class="alignright wp-image-32996" alt="Наверх" src="' . $up . '.png" srcset="' . $up . '.png 320w, ' . $up . '-198x66.png 198w, ' . $up . '-300x99.png 300w" width="100" height="33"></a>';
$stable = '<a href="#top"><img class="alignright wp-image-32996" alt="Наверх" src="' . $up . '-198x66.png" srcset="' . $up . '-198x66.png 198w" width="100" height="33"></a>';
$remote = str_replace($up, 'https://other.invalid' . $up, $button);
$nav = HS_Manacost_Archive_Media::repair($button . $remote . $button, 98001);
if ($stable . $remote . $stable !== $nav || $nav !== HS_Manacost_Archive_Media::repair($nav, 98001)) {
    throw new RuntimeException('Each back-to-top link must keep its working 198px image without broken 300px and 320px candidates.');
}
// Only historical crops survived for these slides. Never request one under the original filename.
foreach ([
    [37567, '2016/07/6.gif', '2016/07/6-600x360.gif'],
    [37786, '2016/07/14.jpg', '2016/07/14-600x360.jpg'],
    [34363, '2016/05/Koloda_Ktun_Voina_1.jpg', '2016/05/Koloda_Ktun_Voina_1-600x360.jpg'],
    [50678, '2016/12/АвианаКунМиниатюра.jpg', '2016/12/АвианаКунМиниатюра-198x101.jpg'],
    [51730, '2016/12/Gayd_Controll_Miracle_Rogue.jpg', '2016/12/Gayd_Controll_Miracle_Rogue-218x150.jpg'],
] as [$article, $original, $survivor]) {
    $source = '<a href="https://hs-manacost.com/wp-content/uploads/' . $original . '">'
        . '<img src="blur.gif" data-lazy-src="/wp-content/uploads/' . $original . '" alt="Слайд"></a>';
    $expectedSlide = str_replace($original, $survivor, $source);
    $outside = '<img src="https://example.org/wp-content/uploads/' . $original . '">';
    if (HS_Manacost_Archive_Media::repair($source . $outside, $article) !== $expectedSlide . $outside
        || HS_Manacost_Archive_Media::repair($expectedSlide, $article) !== $expectedSlide
        || HS_Manacost_Archive_Media::repair($source, 39357) !== $source) {
        throw new RuntimeException("Wrong archive slide for $article.");
    }
}
$base = '/wp-content/uploads/2016/07/';
$photo = '<img src="' . $base . '15.jpg" srcset="' . $base . '15-240x300.jpg 240w, ' . $base . '15.jpg 1729w">';
$absent = '<img src="' . $base . '14.gif">';
if (HS_Manacost_Archive_Media::repair($photo . $absent, 37567) !== str_replace($base . '15-240x300.jpg 240w, ', '', $photo) . $absent) {
    throw new RuntimeException('Do not substitute another DreamHack photograph for the missing fourteenth one.');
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
// These thumbnails in the C'Thun guide are missing. Their own original PNGs still load.
foreach ([
    ['https://hs-manacost.ru/wp-content/uploads/2016/03/', 'огненная-секира', '198x300', '277x420', 307],
    ['https://hs-manacost.com/wp-content/uploads/2016/02/', 'мастер-брони', '198x300', '277x420', 307],
    ['/wp-content/uploads/2016/04/', 'cthun-ru-ru', '198x281', '212x300', 220],
] as [$base, $name, $first, $second, $width]) {
    $full = $base . $name . '.png';
    $thumb = $base . rawurlencode("$name-$first.png");
    $other = $base . "$name-$second.png";
    $set = "$thumb 198w, $other " . (int) $second . "w, $full {$width}w";
    $html = '<a href="' . $full . '"><img src="' . $thumb . '" srcset="' . $set . '" alt="Карта"></a>';
    $fixed = '<a href="' . $full . '"><img src="' . $full . '" srcset="' . $full . ' ' . $width . 'w" alt="Карта"></a>';
    $lazy = '<img src="blur.gif" data-lazy-src="' . $other . '" data-lazy-srcset="' . $set . '">';
    $foreign = '<img src="https://example.org' . parse_url($thumb, PHP_URL_PATH) . '">';
    if (HS_Manacost_Archive_Media::repair($html, 34363) !== $fixed
        || HS_Manacost_Archive_Media::repair($fixed, 34363) !== $fixed
        || HS_Manacost_Archive_Media::repair($lazy, 34363) !== '<img src="blur.gif" data-lazy-src="' . $full . '" data-lazy-srcset="' . $full . ' ' . $width . 'w">'
        || HS_Manacost_Archive_Media::repair($html, 39357) !== $html
        || HS_Manacost_Archive_Media::repair($foreign, 34363) !== $foreign) {
        throw new RuntimeException("Guide must use the original card image for $name only in article 34363.");
    }
}
// Exact pairs on the defunct proxy. The links and images must agree on the attachment.
$proxy = 'http://nbzs23lbnzqwg33toqxhe5i.cmle.ru/wp-content/uploads/';
$uploads = '/wp-content/uploads/';
foreach ([
    [20501, 1116, '2015/02/Доктор-Бум.png', '', ''],
    [20501, 243, '2015/02/Ноздорму.png', '198x300', ''],
    [20501, 317, '2015/02/Хранитель-истории-Чо.png', '198x300', 'EX1_100'],
    [20501, 337, '2015/02/EX1_557.png', '198x300', ''],
    [20501, 14312, '2015/08/fine.png', '', ''],
    [21867, 14312, '2015/08/fine.png', '', ''],
    [21867, 10615, '2015/05/Paladinicon.png', '', ''],
    [21867, 10611, '2015/05/hunter_4.png', '', ''],
    [22287, 10615, '2015/05/Paladinicon.png', '', ''],
    [22287, 10611, '2015/05/hunter_4.png', '', ''],
] as [$post, $attachment, $file, $size, $card]) {
    $src = $size ? str_replace('.png', "-$size.png", $file) : $file;
    $url = $proxy . dirname($file) . '/' . rawurlencode(basename($file));
    $image = '<img class="alignleft wp-image-' . $attachment . '" alt="Пример" src="' . $proxy . $src . '">';
    $pair = '<a href="' . $url . '">' . $image . '</a>';
    $expectedImage = $card ? HS_Card_Renders::url($card, 512) : $uploads . $src;
    $expectedLink = $card ? HS_Card_Renders::url($card, 0) : ($attachment === 243 ? null : $uploads . $file);
    $fixed = HS_Manacost_Archive_Media::repair($pair, $post);
    $tags = new WP_HTML_Tag_Processor($fixed);
    if (!$tags->next_tag('A') || $tags->get_attribute('href') !== $expectedLink
        || !$tags->next_tag('IMG') || !$expectedImage || $tags->get_attribute('src') !== $expectedImage
        || $tags->get_attribute('alt') !== 'Пример' || ($card && !str_contains((string) $tags->get_attribute('title'), 'библиотеки'))
        || HS_Manacost_Archive_Media::repair($fixed, $post) !== $fixed
        || HS_Manacost_Archive_Media::repair($pair, 39357) !== $pair) {
        throw new RuntimeException("Unexpected legacy image or link for $attachment on article $post.");
    }
    foreach ([str_replace('wp-image-', 'wp-image-9', $pair), str_replace('.cmle.ru/', '.cmle.ru.invalid/', $pair),
              str_replace($proxy . $src, $proxy . $src . '?v=2', $pair)] as $unrelated) {
        if (HS_Manacost_Archive_Media::repair($unrelated, $post) !== $unrelated) {
            throw new RuntimeException("Do not guess a proxy match for $attachment.");
        }
    }
}
$nat = $proxy . '2015/02/EX1_557';
$local = 'https://hs-manacost.ru/wp-content/uploads/2015/02/EX1_557';
$pair = '<a href="' . $nat . '.png"><img class="wp-image-337" src="placeholder.gif" data-lazy-src="' . $nat . '-198x300.png"'
    . ' data-lazy-srcset="' . $local . '-198x300.png 198w, ' . $local . '-236x357.png 236w, ' . $local . '.png 307w" data-lazy-sizes="100vw"></a>';
$tags = new WP_HTML_Tag_Processor(HS_Manacost_Archive_Media::repair($pair, 20501));
$wrongCard = str_replace('wp-image-337', 'wp-image-317', $pair);
if (!$tags->next_tag('IMG') || $tags->get_attribute('src') !== 'placeholder.gif'
    || $tags->get_attribute('data-lazy-src') !== '/wp-content/uploads/2015/02/EX1_557-198x300.png'
    || $tags->get_attribute('data-lazy-srcset') !== $local . '-198x300.png 198w, ' . $local . '.png 307w'
    || $tags->get_attribute('data-lazy-sizes') !== '100vw' || $tags->get_attribute('title') !== null
    || HS_Manacost_Archive_Media::repair($wrongCard, 20501) !== $wrongCard) {
    throw new RuntimeException('Do not let lazy loading select a missing Nat Pagle PNG.');
}
$icon = '2015/05/hunter_4';
$local = $uploads . $icon;
$pair = '<a href="' . $proxy . $icon . '.png"><img class="wp-image-10611" src="' . $proxy . $icon . '.png"'
    . ' srcset="' . $local . '.png 256w, ' . $local . '-198x198.png 198w, ' . $local . '-210x210.png 210w"></a>';
$tags = new WP_HTML_Tag_Processor(HS_Manacost_Archive_Media::repair($pair . $pair, 21867));
foreach ([1, 2] as $position) {
    if (!$tags->next_tag('IMG') || $tags->get_attribute('srcset') !== $local . '.png 256w') {
        throw new RuntimeException("Keep the full icon at occurrence $position.");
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
