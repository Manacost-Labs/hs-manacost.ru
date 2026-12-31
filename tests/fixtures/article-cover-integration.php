<?php
/** Article cover checks using the installed WordPress HTML parser. */

$cover_url = 'https://hs-manacost.ru/wp-content/uploads/2026/09/cover.jpg';
$cover_srcset = $cover_url . ' 1176w, https://hs-manacost.ru/wp-content/uploads/2026/09/cover-768x390.jpg 768w';
$cover_sizes = '(max-width: 1176px) 100vw, 1176px';
$cover_preload = '<link rel="preload" data-rocket-preload as="image" href="' . $cover_url . '.webp" imagesrcset="old.webp 1176w" imagesizes="100vw">';
$cover_tag = '<img class="entry-thumb" width="1176" height="597" alt="Обложка &amp; колоды" src="data:image/svg+xml,placeholder" data-lazy-src="' . $cover_url . '" data-lazy-srcset="' . $cover_srcset . '" data-lazy-sizes="' . $cover_sizes . '" loading="lazy">';
$cover_body_image = '<img src="placeholder.gif" data-lazy-src="https://hs-manacost.ru/body.jpg" loading="lazy">';
$cover_module_url = 'https://hs-manacost.ru/wp-content/uploads/2026/09/related-768x390.jpg';
$cover_module_image = '<div class="td-module-thumb"><a href="https://hs-manacost.ru/related/"><img data-no-lazy="1" class="entry-thumb" src="' . $cover_module_url . '" loading="auto"></a></div>';
$cover_page = '<html><head>' . $cover_preload . '<link rel="preload" as="image" href="https://hs-manacost.ru/banner.webp"></head><body><div class="td-post-featured-image"><a href="' . $cover_url . '">' . $cover_tag . '</a><noscript><img src="' . $cover_url . '"></noscript></div>' . $cover_body_image . $cover_module_image . '</body></html>';
$cover_result = class_exists('Manacost_Article_Cover') ? Manacost_Article_Cover::optimize_html($cover_page) : $cover_page;
$cover_parser = new WP_HTML_Tag_Processor($cover_result);
$cover_parser->next_tag('IMG');
hs_integration_assert($cover_parser->get_attribute('loading') === 'eager', 'article cover remains lazy-loaded');
hs_integration_assert($cover_parser->get_attribute('fetchpriority') === 'high', 'article cover lacks high priority');
hs_integration_assert($cover_parser->get_attribute('src') === $cover_url, 'article cover URL changed');
hs_integration_assert($cover_parser->get_attribute('srcset') === $cover_srcset, 'responsive cover candidates changed');
hs_integration_assert($cover_parser->get_attribute('sizes') === $cover_sizes, 'cover sizes changed');
hs_integration_assert($cover_parser->get_attribute('data-lazy-src') === null, 'cover still owned by lazyloader');
hs_integration_assert($cover_parser->get_attribute('data-no-lazy') === '1', 'Rocket may lazyload the cover again');
hs_integration_assert($cover_parser->get_attribute('alt') === 'Обложка & колоды', 'cover alt text changed');
hs_integration_assert($cover_parser->get_attribute('width') === '1176' && $cover_parser->get_attribute('height') === '597', 'cover dimensions changed');
hs_integration_assert(str_contains($cover_result, $cover_body_image), 'below-fold image was changed');
// WP Rocket marks the cover before it is promoted. hs-smooth-loading hides only lazy pictures, and this one is not lazy any more.
$cover_marked = HS_Smooth_Loading::mark_image($cover_tag);
hs_integration_assert($cover_marked !== $cover_tag, 'the cover has no skeleton mark before the promotion');
$cover_parser = new WP_HTML_Tag_Processor(Manacost_Article_Cover::optimize_html(str_replace($cover_tag, $cover_marked, $cover_page)));
$cover_parser->next_tag('IMG');
hs_integration_assert($cover_parser->get_attribute('loading') === 'eager' && $cover_parser->get_attribute('data-lazy-src') === null, 'a marked cover stays hidden');
$cover_lazy_priority_image = '<img class="wp-image-123 size-full" src="placeholder.gif" data-lazy-src="https://hs-manacost.ru/body-priority.jpg" data-lazy-srcset="body-small.jpg 300w, body.jpg 1200w" width="1200" height="600" fetchpriority="high">';
$cover_native_lazy_image = '<img class="wp-image-124" src="native-lazy.jpg" loading="lazy" fetchpriority="high">';
$cover_eager_image = '<img class="wp-image-125" src="eager.jpg" loading="eager" fetchpriority="high">';
$cover_optout_image = '<img class="wp-image-126" src="optout.jpg" loading="lazy" data-no-lazy="1" fetchpriority="high">';
$cover_inert_image = '<template>' . $cover_native_lazy_image . '</template><noscript>' . $cover_native_lazy_image . '</noscript>';
$cover_priority_page = str_replace('</body>', $cover_lazy_priority_image . $cover_native_lazy_image . $cover_eager_image . $cover_optout_image . $cover_inert_image . '</body>', $cover_page);
$cover_priority_result = Manacost_Article_Cover::optimize_html($cover_priority_page);
$cover_parser = new WP_HTML_Tag_Processor($cover_priority_result);
$cover_parser->next_tag(['tag_name' => 'IMG', 'class_name' => 'wp-image-123']);
hs_integration_assert($cover_parser->get_attribute('fetchpriority') === null, 'lazy body image competes with the cover');
hs_integration_assert($cover_parser->get_attribute('data-lazy-src') === 'https://hs-manacost.ru/body-priority.jpg', 'body source URL changed');
hs_integration_assert($cover_parser->get_attribute('data-lazy-srcset') === 'body-small.jpg 300w, body.jpg 1200w', 'body responsive candidates changed');
hs_integration_assert($cover_parser->get_attribute('width') === '1200' && $cover_parser->get_attribute('height') === '600', 'body dimensions changed');
$cover_parser->next_tag(['tag_name' => 'IMG', 'class_name' => 'wp-image-124']);
hs_integration_assert($cover_parser->get_attribute('fetchpriority') === null, 'native lazy image retains contradictory high priority');
hs_integration_assert($cover_parser->get_attribute('loading') === 'lazy', 'native image no longer lazy');
$cover_card_page = str_replace('</body>', '<img fetchpriority="high" decoding="async" class="hs-article-card__image" src="data:image/svg+xml,%3Csvg%3E%3C/svg%3E" alt="" width="640" height="360" data-lazy-src="https://hs-manacost.ru/card.jpg" /></body>', $cover_page);
$cover_parser = new WP_HTML_Tag_Processor(Manacost_Article_Cover::optimize_html($cover_card_page));
$cover_parser->next_tag(['tag_name' => 'IMG', 'class_name' => 'hs-article-card__image']);
hs_integration_assert($cover_parser->get_attribute('fetchpriority') === null, 'lazy article card image competes with the cover');
hs_integration_assert($cover_parser->get_attribute('data-lazy-src') === 'https://hs-manacost.ru/card.jpg', 'article card source URL changed');
hs_integration_assert(str_contains($cover_priority_result, $cover_eager_image), 'eager body image lost its priority');
hs_integration_assert(str_contains($cover_priority_result, $cover_optout_image), 'explicit lazy-load exclusion lost its priority');
hs_integration_assert(str_contains($cover_priority_result, $cover_inert_image), 'inert image markup changed');
foreach ([
    '<template></noscript>' . $cover_native_lazy_image . '</template>',
    '<noscript></template>' . $cover_native_lazy_image . '</noscript>',
    '<template><template>' . $cover_native_lazy_image . '</template></template>',
    '<img class="wp-image-127" src="eager-case.jpg" data-lazy-src="eager-case.jpg" loading="Eager" fetchpriority="high">',
] as $cover_protected_markup) {
    $cover_edge_page = str_replace('</body>', $cover_protected_markup . '</body>', $cover_page);
    hs_integration_assert(str_contains(Manacost_Article_Cover::optimize_html($cover_edge_page), $cover_protected_markup), 'inert markup or case-insensitive eager image was changed');
}
$cover_case_page = str_replace('</body>', '<img class="wp-image-128" src="lazy-case.jpg" loading="LAZY" fetchpriority="HIGH"></body>', $cover_page);
$cover_case_parser = new WP_HTML_Tag_Processor(Manacost_Article_Cover::optimize_html($cover_case_page));
$cover_case_parser->next_tag(['tag_name' => 'IMG', 'class_name' => 'wp-image-128']);
hs_integration_assert($cover_case_parser->get_attribute('fetchpriority') === null, 'case-insensitive lazy image retains high priority');
$cover_attachment_page = str_replace('class="entry-thumb"', 'class="entry-thumb wp-image-129"', $cover_page);
$cover_attachment_parser = new WP_HTML_Tag_Processor(Manacost_Article_Cover::optimize_html($cover_attachment_page));
$cover_attachment_parser->next_tag(['tag_name' => 'IMG', 'class_name' => 'wp-image-129']);
hs_integration_assert($cover_attachment_parser->get_attribute('fetchpriority') === 'high' && $cover_attachment_parser->get_attribute('loading') === 'eager', 'attachment cover lost priority');
hs_integration_assert(Manacost_Article_Cover::optimize_html($cover_priority_result) === $cover_priority_result, 'priority normalization is not idempotent');
hs_integration_assert(str_contains($cover_result, $cover_module_image), 'desktop module thumbnail was changed');
hs_integration_assert(str_contains($cover_result, '<noscript><img src="' . $cover_url . '"></noscript>'), 'no-JS fallback changed');
$cover_parser = new WP_HTML_Tag_Processor($cover_result);
$cover_parser->next_tag('LINK');
hs_integration_assert($cover_parser->get_attribute('href') === $cover_url, 'preload still downloads a different format URL');
hs_integration_assert($cover_parser->get_attribute('imagesrcset') === $cover_srcset, 'preload candidates differ from IMG');
hs_integration_assert($cover_parser->get_attribute('imagesizes') === $cover_sizes, 'preload sizes differ from IMG');
$cover_parser->next_tag('LINK');
hs_integration_assert($cover_parser->get_attribute('href') === 'https://hs-manacost.ru/banner.webp', 'unrelated banner preload changed');
hs_integration_assert(Manacost_Article_Cover::optimize_html($cover_result) === $cover_result, 'cover processing is not idempotent');

// A cold/uncached response must not eagerly download the whole article.
$cover_uncached_image = '<img class="aligncenter wp-image-130 size-full" src="https://hs-manacost.ru/body.jpg" srcset="body-small.jpg 300w, body.jpg 1200w" sizes="100vw" width="1200" height="600" alt="Кириллица &amp; изображение" fetchpriority="high">';
$cover_uncached_page = str_replace('</body>', $cover_uncached_image . '</body>', $cover_page);
$cover_uncached_result = Manacost_Article_Cover::optimize_html($cover_uncached_page);
$cover_parser = new WP_HTML_Tag_Processor($cover_uncached_result);
$cover_parser->next_tag(['tag_name' => 'IMG', 'class_name' => 'wp-image-130']);
hs_integration_assert($cover_parser->get_attribute('loading') === 'lazy', 'uncached content image still loads eagerly');
hs_integration_assert($cover_parser->get_attribute('decoding') === 'async', 'uncached content image blocks decoding');
hs_integration_assert($cover_parser->get_attribute('fetchpriority') === null, 'uncached content image competes with cover');
foreach (['src' => 'https://hs-manacost.ru/body.jpg', 'srcset' => 'body-small.jpg 300w, body.jpg 1200w', 'sizes' => '100vw', 'width' => '1200', 'height' => '600', 'alt' => 'Кириллица & изображение'] as $cover_attribute => $cover_expected) {
    hs_integration_assert($cover_parser->get_attribute($cover_attribute) === $cover_expected, 'native loading changed content image ' . $cover_attribute);
}
hs_integration_assert(Manacost_Article_Cover::optimize_html($cover_uncached_result) === $cover_uncached_result, 'native content loading is not idempotent');
foreach (['skip-lazy', 'no-lazy', 'nolazyload'] as $cover_exclusion) {
    $cover_excluded_image = str_replace('aligncenter', $cover_exclusion, $cover_uncached_image);
    $cover_excluded_page = str_replace('</body>', $cover_excluded_image . '</body>', $cover_page);
    hs_integration_assert(str_contains(Manacost_Article_Cover::optimize_html($cover_excluded_page), $cover_excluded_image), 'explicit content image exclusion changed');
}

// Verified archive losses must not send readers through a chain of failed cover requests.
foreach (['hs-manacost.ru', 'hs-manacost.com'] as $archive_host) {
    $archive_base = 'https://' . $archive_host . '/wp-content/uploads/';
    foreach (['2018/08/prohogdenie-golovolomky-doktora-buma', '2016/08/vse-karti-karazan'] as $archive_stem) {
        $archive_src = $archive_base . $archive_stem . '.jpg';
        $archive_candidate = $archive_base . $archive_stem . '-696x353.jpg';
        $archive_page = str_replace([$cover_url, 'https://hs-manacost.ru/wp-content/uploads/2026/09/cover-768x390.jpg 768w'],
            [$archive_src, $archive_candidate . ' 696w'], $cover_page);
        $archive_result = Manacost_Article_Cover::optimize_html($archive_page);
        $archive_tags = new WP_HTML_Tag_Processor($archive_result);
        $archive_tags->next_tag('LINK');
        $archive_hint = $archive_tags->get_attribute('href');
        hs_integration_assert(null === $archive_tags->get_attribute('imagesrcset'), 'missing archive preload sizes are still requested');
        $archive_tags->next_tag('IMG');
        hs_integration_assert(null === $archive_tags->get_attribute('srcset') && $archive_tags->get_attribute('src') === $archive_hint, 'archive cover and preload disagree');
        if (str_starts_with($archive_stem, '2016/')) {
            hs_integration_assert($archive_tags->has_class('hs-lost-cover') && $archive_hint === '/wp-content/mu-plugins/hs-lost-images/cover.svg' && is_readable(WPMU_PLUGIN_DIR . '/hs-lost-images/cover.svg'), 'lost cover must use the existing section art');
        } else {
            hs_integration_assert($archive_hint === $archive_src, 'preserve the surviving article image');
        }
        hs_integration_assert(Manacost_Article_Cover::optimize_html($archive_result) === $archive_result, 'archive repair is not idempotent');
        $archive_other = str_replace($archive_host, 'other.invalid', $archive_page);
        hs_integration_assert(str_contains(Manacost_Article_Cover::optimize_html($archive_other), '696w'), 'external image was rewritten');
        $archive_repaired = str_replace($archive_candidate, $archive_base . '2026/09/new-image.jpg', $archive_page);
        hs_integration_assert(str_contains(Manacost_Article_Cover::optimize_html($archive_repaired), 'new-image.jpg'), 'new editorial image must win');
    }
}

$cover_previous_user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';
$cover_mobile_result = Manacost_Article_Cover::optimize_html($cover_page);
$cover_mobile_src = 'https://hs-manacost.ru/wp-content/uploads/2026/09/cover-768x390.jpg';
$cover_parser = new WP_HTML_Tag_Processor($cover_mobile_result);
$cover_parser->next_tag('IMG');
hs_integration_assert($cover_parser->get_attribute('src') === $cover_mobile_src, 'mobile cover still downloads the original');
hs_integration_assert($cover_parser->get_attribute('srcset') === $cover_mobile_src . ' 768w', 'mobile cover candidates are not bounded');
$cover_parser = new WP_HTML_Tag_Processor($cover_mobile_result);
$cover_parser->next_tag('LINK');
hs_integration_assert($cover_parser->get_attribute('href') === $cover_mobile_src, 'mobile preload still downloads the original');
hs_integration_assert($cover_parser->get_attribute('imagesrcset') === $cover_mobile_src . ' 768w', 'mobile preload candidates differ from IMG');
$cover_parser = new WP_HTML_Tag_Processor($cover_mobile_result);
$cover_parser->next_tag(['tag_name' => 'DIV', 'class_name' => 'td-module-thumb']);
$cover_parser->next_tag('IMG');
hs_integration_assert($cover_parser->get_attribute('src') === $cover_module_url, 'mobile module thumbnail URL changed');
hs_integration_assert($cover_parser->get_attribute('loading') === 'lazy', 'mobile module thumbnail is not lazy');
hs_integration_assert($cover_parser->get_attribute('decoding') === 'async', 'mobile module thumbnail is not async-decoded');
hs_integration_assert($cover_parser->get_attribute('data-no-lazy') === null, 'mobile module thumbnail still opts out of lazy-loading');
$cover_small_srcset = $cover_url . ' 1176w, https://hs-manacost.ru/wp-content/uploads/2026/09/cover-300x152.jpg 300w';
$cover_small_page = str_replace($cover_srcset, $cover_small_srcset, $cover_page);
$cover_small_result = Manacost_Article_Cover::optimize_html($cover_small_page);
$cover_parser = new WP_HTML_Tag_Processor($cover_small_result);
$cover_parser->next_tag('IMG');
hs_integration_assert($cover_parser->get_attribute('src') === $cover_url, 'mobile cover fell back to an undersized candidate');
hs_integration_assert($cover_parser->get_attribute('srcset') === $cover_small_srcset, 'mobile srcset changed without an adequate candidate');
$compact_cover_url = 'https://hs-manacost.ru/wp-content/uploads/2026/09/mobile-art-696x353.png.webp';
$compact_cover_variant = 'https://hs-manacost.ru/wp-content/uploads/2026/09/mobile-art-696x353.manacost-mobile-v1.png';
$compact_cover_dir = sys_get_temp_dir() . '/mc-cover-' . wp_generate_uuid4();
$compact_cover_upload = static function (array $uploads) use ($compact_cover_dir): array {
    $uploads['basedir'] = $compact_cover_dir;
    return $uploads;
};
wp_mkdir_p($compact_cover_dir . '/2026/09');
touch($compact_cover_dir . '/2026/09/mobile-art-696x353.manacost-mobile-v1.png');
add_filter('upload_dir', $compact_cover_upload);
$compact_cover_page = str_replace($cover_srcset, $cover_srcset . ', ' . $compact_cover_url . ' 696w', $cover_page);
hs_integration_assert(!str_contains(Manacost_Article_Cover::optimize_html($compact_cover_page), $compact_cover_variant), 'incomplete cover files are in public markup');
touch($compact_cover_dir . '/2026/09/mobile-art-696x353.manacost-mobile-v1.png.webp');
$compact_cover_page = str_replace('</body>', '<img class="wp-image-99" width="160" height="173" src="placeholder" '
    . 'data-lazy-src="https://hs-manacost.ru/uploads/art.webp" '
    . 'data-lazy-srcset="https://hs-manacost.ru/uploads/art.webp 1107w, https://hs-manacost.ru/uploads/art-small.webp 277w, https://hs-manacost.ru/uploads/art-medium.webp 768w" '
    . 'data-lazy-sizes="(max-width: 160px) 100vw, 160px"></body>', $compact_cover_page);
$compact_cover_result = Manacost_Article_Cover::optimize_html($compact_cover_page);
$compact_cover_parser = new WP_HTML_Tag_Processor($compact_cover_result);
$compact_cover_parser->next_tag('LINK');
hs_integration_assert($compact_cover_parser->get_attribute('href') === $compact_cover_variant, 'mobile cover preload did not pick the verified compact assets');
$compact_cover_parser->next_tag('IMG');
hs_integration_assert($compact_cover_parser->get_attribute('srcset') === $compact_cover_variant . ' 696w', 'mobile art still offers heavyweight candidates');
$compact_cover_parser->next_tag(['tag_name' => 'IMG', 'class_name' => 'wp-image-99']);
hs_integration_assert($compact_cover_parser->get_attribute('src') === 'placeholder', 'Rocket inline placeholder changed');
hs_integration_assert($compact_cover_parser->get_attribute('data-lazy-src') === 'https://hs-manacost.ru/uploads/art-small.webp', 'small inline illustration retained a heavyweight source');
hs_integration_assert($compact_cover_parser->get_attribute('fetchpriority') === 'low', 'small illustration still competes with the cover');
hs_integration_assert(Manacost_Article_Cover::optimize_html($compact_cover_result) === $compact_cover_result, 'compact mobile markup is not stable across Rocket passes');
$stale_cover_hint = 'https://hs-manacost.ru/wp-content/uploads/2026/09/mobile-art-768x390.png.webp';
$other_cover_hint = 'https://hs-manacost.ru/wp-content/uploads/2026/09/related-art-768x390.png.webp';
$compact_stale_page = str_replace('<head>', '<head>'
    . '<link id="stale-cover" rel="preload" as="image" href="' . $stale_cover_hint . '" imagesrcset="' . $stale_cover_hint . ' 768w">'
    . '<link id="other-preload" rel="preload" as="image" href="' . $other_cover_hint . '">', $compact_cover_result);
$compact_stale_result = Manacost_Article_Cover::optimize_html($compact_stale_page);
$compact_stale_parser = new WP_HTML_Tag_Processor($compact_stale_result);
$compact_stale_parser->next_tag('LINK');
hs_integration_assert($compact_stale_parser->get_attribute('href') === $compact_cover_variant, 'a stale same-cover preload is still heavyweight');
hs_integration_assert($compact_stale_parser->get_attribute('imagesrcset') === $compact_cover_variant . ' 696w', 'a stale same-cover preload keeps old candidates');
$compact_stale_parser->next_tag('LINK');
hs_integration_assert($compact_stale_parser->get_attribute('href') === $other_cover_hint, 'compacting a cover changed an unrelated preload');

// Rocket can pin the image, its responsive candidates and the hint to WebP.
$mobile_file = $compact_cover_dir . '/2026/09/cover-768x390.jpg';
file_put_contents($mobile_file, 'original');
file_put_contents($mobile_file . '.webp', 'webp');
file_put_contents($mobile_file . '.avif', 'larger');
$webp_page = str_replace($cover_mobile_src, $cover_mobile_src . '.webp', $cover_page);
hs_integration_assert(str_contains(Manacost_Article_Cover::optimize_html($webp_page), $cover_mobile_src . '.webp 768w'), 'a larger AVIF replaced WebP');
file_put_contents($mobile_file . '.avif', 'av');
$negotiated_page = Manacost_Article_Cover::optimize_html($webp_page);
$negotiated_parser = new WP_HTML_Tag_Processor($negotiated_page);
foreach (['LINK' => ['href', 'imagesrcset'], 'IMG' => ['src', 'srcset']] as $element => [$source, $set]) {
    $negotiated_parser->next_tag($element);
    hs_integration_assert($negotiated_parser->get_attribute($source) === $cover_mobile_src . '?mc-cover=1', 'cover or preload still forces WebP');
    hs_integration_assert($negotiated_parser->get_attribute($set) === $cover_mobile_src . '?mc-cover=1 768w', 'cover responsive sources diverge');
}
hs_integration_assert(Manacost_Article_Cover::optimize_html($negotiated_page) === $negotiated_page, 'second cover pass changed delivery');
$single_webp = '<html><head><link rel="preload" as="image" href="' . $cover_mobile_src . '.webp"></head><body><div class="td-post-featured-image"><img src="' . $cover_mobile_src . '.webp"></div></body></html>';
$single_result = Manacost_Article_Cover::optimize_html($single_webp);
hs_integration_assert(str_contains($single_result, 'src="' . $cover_mobile_src . '?mc-cover=1"') && str_contains($single_result, 'href="' . $cover_mobile_src . '?mc-cover=1"'), 'single-size cover still forces WebP');

$mixed_hint = str_replace('href="' . $cover_mobile_src . '.webp"', 'type="image/webp" href="' . $cover_mobile_src . '"', $single_webp);
$mixed_parser = new WP_HTML_Tag_Processor(Manacost_Article_Cover::optimize_html($mixed_hint));
$mixed_parser->next_tag('LINK');
hs_integration_assert($mixed_parser->get_attribute('href') === $cover_mobile_src . '?mc-cover=1' && null === $mixed_parser->get_attribute('type'), 'original hint no longer matches negotiated cover');

$card = '<span class="hs-hdr__card-media"><img fetchpriority="high" src="' . $cover_mobile_src . '.webp" width="300"></span>';
$with_menu = str_replace('<body>', '<body>' . $card, $single_webp);
$menu_result = Manacost_Article_Cover::optimize_html($with_menu);
$menu_parser = new WP_HTML_Tag_Processor($menu_result);
$menu_parser->next_tag('IMG');
hs_integration_assert($menu_parser->get_attribute('src') === $cover_mobile_src . '?mc-cover=1', 'hidden menu downloads the cover a second time');
hs_integration_assert($menu_parser->get_attribute('loading') === 'lazy' && null === $menu_parser->get_attribute('fetchpriority'), 'hidden menu competes with the cover');
$rocket_grid = '<html><head><link rel="preload" as="image" href="' . $cover_mobile_src . '.webp?mc-cover=1"></head><body><picture class="manacost-lcp-picture"><source srcset="' . $cover_mobile_src . '.webp?mc-cover=1"><img src="' . $cover_mobile_src . '.webp?mc-cover=1"></picture></body></html>';
$grid_result = Manacost_Performance_Optimizer::restore_image_sizes($rocket_grid);
hs_integration_assert(str_replace('.webp?mc-cover=1', '?mc-cover=1', $rocket_grid) === $grid_result, 'Rocket forced the negotiated grid back to WebP');

remove_filter('upload_dir', $compact_cover_upload);
if (null === $cover_previous_user_agent) {
    unset($_SERVER['HTTP_USER_AGENT']);
} else {
    $_SERVER['HTTP_USER_AGENT'] = $cover_previous_user_agent;
}

foreach (['<div class="td-module-thumb">' . $cover_tag . '</div>', '<div class="td-post-featured-image"></div>' . $cover_tag, '<div class="td-post-featured-image"><picture><source srcset="art.webp">' . $cover_tag . '</picture></div>'] as $cover_unsupported) {
    $cover_unmodified = '<html><head></head><body>' . $cover_unsupported . '</body></html>';
    hs_integration_assert(Manacost_Article_Cover::optimize_html($cover_unmodified) === $cover_unmodified, 'unrelated or unsupported markup was changed');
}

$cover_plain = '<html><head><link rel="preload" as="image" href="' . $cover_url . '.webp" imagesrcset="stale.webp 2x" imagesizes="100vw"></head><body><div class="td-post-featured-image"><img src="' . $cover_url . '" width="1176" height="597"></div></body></html>';
$cover_plain_result = Manacost_Article_Cover::optimize_html($cover_plain);
$cover_parser = new WP_HTML_Tag_Processor($cover_plain_result);
$cover_parser->next_tag('LINK');
hs_integration_assert($cover_parser->get_attribute('imagesrcset') === null && $cover_parser->get_attribute('imagesizes') === null, 'stale responsive preload attributes remain');

// Test actual query/user boundaries; restore the integration caller's globals.
$cover_previous_query = $GLOBALS['wp_query'];
$cover_previous_user = get_current_user_id();
$GLOBALS['wp_query'] = new WP_Query(['p' => $postId, 'post_type' => 'post']);
wp_set_current_user(0);
hs_integration_assert(has_filter('rocket_buffer', ['Manacost_Article_Cover', 'filter_html']) === PHP_INT_MAX, 'final cacheable Rocket pass is missing');
hs_integration_assert(apply_filters('rocket_buffer', $cover_page) !== $cover_page, 'anonymous article not optimized through Rocket');
$article_query = $GLOBALS['wp_query'];
$deck_query = clone $article_query;
$deck_query->queried_object = clone get_post($postId);
$deck_query->queried_object->post_type = 'hs_deck';
$GLOBALS['wp_query'] = $deck_query;
hs_integration_assert(is_singular('hs_deck'), 'single-deck test setup failed');
add_filter('wp_is_mobile', '__return_true');
$single_deck = Manacost_Article_Cover::filter_html($cover_page);
$deck_parser = new WP_HTML_Tag_Processor($single_deck);
$deck_parser->next_tag('IMG');
hs_integration_assert($deck_parser->get_attribute('loading') === 'eager' && $deck_parser->get_attribute('fetchpriority') === 'high', 'single deck cover remains deferred');
hs_integration_assert($deck_parser->get_attribute('srcset') === 'https://hs-manacost.ru/wp-content/uploads/2026/09/cover-768x390.jpg 768w', 'single deck still downloads oversized candidates');
hs_integration_assert(str_contains($single_deck, '<a href="' . $cover_url . '">'), 'full size deck link changed');
hs_integration_assert(str_contains($single_deck, $cover_module_image) && str_contains($single_deck, $cover_body_image), 'single deck changed unrelated images');
hs_integration_assert(Manacost_Article_Cover::filter_html($single_deck) === $single_deck, 'deck second pass changed markup');
remove_filter('wp_is_mobile', '__return_true');
add_filter('wp_is_mobile', '__return_false');
$desktop_deck = new WP_HTML_Tag_Processor(Manacost_Article_Cover::filter_html($cover_page));
$desktop_deck->next_tag('IMG');
hs_integration_assert($desktop_deck->get_attribute('srcset') === $cover_srcset, 'desktop deck lost its high resolution source');
remove_filter('wp_is_mobile', '__return_false');
wp_set_current_user(1);
hs_integration_assert(Manacost_Article_Cover::filter_html($cover_page) === $cover_page, 'signed-in deck changed');
wp_set_current_user(0);
$GLOBALS['wp_query'] = $article_query;
$mobile_font_page = '<html><head><link rel="preload" as="style" data-rocket-preload '
    . 'data-wpr-hosted-gf-parameters="family=Roboto" href="/wp-content/cache/fonts/1/font.css">'
    . '<link rel="stylesheet" media="print" onload="this.media=&#39;all&#39;" data-wpr-hosted-gf-parameters="family=Roboto" '
    . 'href="/wp-content/cache/perfmatters/font.min.css">'
    . '<noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Roboto"></noscript></head><body></body></html>';
hs_integration_assert(has_filter('rocket_buffer', ['Manacost_Performance_Optimizer', 'filter_font_delivery']) === PHP_INT_MAX, 'Rocket font delivery pass missing');
hs_integration_assert(has_filter('perfmatters_output_buffer', ['Manacost_Performance_Optimizer', 'filter_font_delivery']) === PHP_INT_MAX, 'Perfmatters font delivery pass missing');
hs_integration_assert(apply_filters('rocket_buffer', $mobile_font_page) === $mobile_font_page, 'integration performance kill switch was bypassed');
$mobile_font_result = Manacost_Performance_Optimizer::prioritize_mobile_fonts($mobile_font_page);
$mobile_font_parser = new WP_HTML_Tag_Processor($mobile_font_result);
$mobile_font_parser->next_tag('LINK');
hs_integration_assert($mobile_font_parser->get_attribute('media') === 'not all', 'duplicate hosted font preload remains active');
$mobile_font_parser->next_tag('LINK');
hs_integration_assert($mobile_font_parser->get_attribute('fetchpriority') === 'low', 'hosted font stylesheet still competes with mobile LCP');
hs_integration_assert($mobile_font_parser->get_attribute('onload') === "this.media='all'", 'mobile fonts no longer activate');
hs_integration_assert(str_contains($mobile_font_result, '<noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Roboto"></noscript>'), 'font no-JS fallback changed');
hs_integration_assert(Manacost_Performance_Optimizer::prioritize_mobile_fonts($mobile_font_result) === $mobile_font_result, 'font priority processing is not idempotent');
$home_fonts_page = str_replace(
    'family=Roboto',
    'family=Roboto%3A400%7CMerriweather%3A300%2C400%7COpen%20Sans%3A400%2C600%2C700&amp;display=swap',
    $mobile_font_page
);
$home_fonts_result = Manacost_Performance_Optimizer::compact_homepage_fonts($home_fonts_page);
hs_integration_assert(substr_count($home_fonts_result, '<style id="manacost-home-fonts">') === 1, 'home font overrides missing');
hs_integration_assert(str_contains($home_fonts_result, 'open-sans-400-latin-v44.woff2'), 'static Open Sans override missing');
hs_integration_assert(str_contains($home_fonts_result, 'merriweather-300-cyrillic-v33.woff2'), 'static Cyrillic Merriweather override missing');
hs_integration_assert(str_contains($home_fonts_result, '<noscript><link rel="stylesheet"'), 'home font no-JS fallback changed');
hs_integration_assert(strpos($home_fonts_result, 'manacost-home-fonts') > strpos($home_fonts_result, 'font.min.css'), 'home overrides must follow hosted CSS');
hs_integration_assert(Manacost_Performance_Optimizer::compact_homepage_fonts($home_fonts_result) === $home_fonts_result, 'home font pass is not idempotent');
hs_integration_assert(Manacost_Performance_Optimizer::compact_homepage_fonts($mobile_font_page) === $mobile_font_page, 'unrelated font sets must stay unchanged');
$home_fonts_other_display = str_replace('display=swap', 'display=optional', $home_fonts_page);
hs_integration_assert(Manacost_Performance_Optimizer::compact_homepage_fonts($home_fonts_other_display) === $home_fonts_other_display, 'different font display must stay unchanged');
$home_fonts_preload_only = str_replace('rel="stylesheet" media="print"', 'rel="preload" media="print"', $home_fonts_page);
hs_integration_assert(Manacost_Performance_Optimizer::compact_homepage_fonts($home_fonts_preload_only) === $home_fonts_preload_only, 'font overrides require an actual hosted stylesheet');
$direct_fonts = 'https://fonts.googleapis.com/css?family=Open%20Sans%3A400%2C600%2C700%7CMerriweather%3A300%2C400&#038;display=swap';
$direct_sheet = '<link href="' . $direct_fonts . '" media="print" onload="this.media=&#039;all&#039;" rel="stylesheet">';
$direct_page = '<html><head>' . $direct_sheet . '</head><body></body></html>';
$direct_result = Manacost_Performance_Optimizer::compact_homepage_fonts($direct_page);
hs_integration_assert(str_contains($direct_result, 'merriweather-300-cyrillic-v33.woff2') && str_contains($direct_result, $direct_sheet), 'direct Google Fonts missed the static faces or lost its fallback');
hs_integration_assert(Manacost_Performance_Optimizer::compact_homepage_fonts($direct_result) === $direct_result, 'direct font override duplicated');
foreach (['fonts.googleapis.com.evil.example', 'cdn.example.org'] as $other_host) {
    $other_page = str_replace('fonts.googleapis.com', $other_host, $direct_page);
    hs_integration_assert(Manacost_Performance_Optimizer::compact_homepage_fonts($other_page) === $other_page, 'unrelated font sheet changed');
}

wp_set_current_user(1);
hs_integration_assert(Manacost_Article_Cover::filter_html($cover_page) === $cover_page, 'authenticated page was changed');
wp_set_current_user(0);
$GLOBALS['wp_query']->is_preview = true;
hs_integration_assert(Manacost_Article_Cover::filter_html($cover_page) === $cover_page, 'preview was changed');
// Reproduce Rocket disabling WordPress native image loading on previews.
$cover_old_post = $GLOBALS['post'] ?? null;
$GLOBALS['post'] = get_post($postId);
add_filter('wp_lazy_loading_enabled', '__return_false', 10);
hs_integration_assert(!wp_lazy_loading_enabled('img', 'the_content'), 'anonymous loading policy changed');
wp_set_current_user(1);
hs_integration_assert(wp_lazy_loading_enabled('img', 'the_content'), 'article preview did not restore native image loading');
$preview_images = '';
for ($image_index = 0; $image_index < 20; $image_index++) {
    $preview_images .= '<img src="card-' . $image_index . '.jpg" width="300" height="400">';
}
$preview_images .= '<img src="priority-card.jpg" width="300" height="400" loading="eager" fetchpriority="high">';
$preview_parser = new WP_HTML_Tag_Processor(wp_filter_content_tags($preview_images, 'the_content'));
$preview_lazy = 0;
while ($preview_parser->next_tag('IMG')) {
    if ($preview_parser->get_attribute('src') === 'priority-card.jpg') {
        hs_integration_assert($preview_parser->get_attribute('loading') === 'eager', 'explicit priority image deferred in preview');
    } elseif ($preview_parser->get_attribute('loading') === 'lazy') {
        $preview_lazy++;
    }
}
hs_integration_assert($preview_lazy >= 16, 'distant cards eagerly loaded in preview');
hs_integration_assert(!wp_lazy_loading_enabled('iframe', 'the_content'), 'preview iframe policy changed');
hs_integration_assert(!wp_lazy_loading_enabled('img', 'wp_get_attachment_image'), 'preview cover policy changed');
$GLOBALS['wp_query']->is_preview = false;
hs_integration_assert(!wp_lazy_loading_enabled('img', 'the_content'), 'published content loading policy changed');
remove_filter('wp_lazy_loading_enabled', '__return_false', 10);
$GLOBALS['post'] = $cover_old_post;
wp_set_current_user(0);
$GLOBALS['wp_query'] = new WP_Query(['post_type' => 'post']);
hs_integration_assert(Manacost_Article_Cover::filter_html($cover_page) === $cover_page, 'listing was changed');
$GLOBALS['wp_query'] = $cover_previous_query;
wp_set_current_user($cover_previous_user);

echo "Article cover integration assertions: OK\n";
