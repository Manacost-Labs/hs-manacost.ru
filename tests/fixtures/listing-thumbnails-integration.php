<?php
/** Missing Newspaper thumbnail fallback with real WordPress image metadata. */

$thumbnail_previous_query = $GLOBALS['wp_query'];
$thumbnail_previous_user = get_current_user_id();
$thumbnail_previous_sizes = $GLOBALS['_wp_additional_image_sizes'];
add_image_size('td_696x0', 696, 0, ['center', 'top']);
add_image_size('td_485x360', 485, 360, ['center', 'top']);
$thumbnail_id = wp_insert_attachment([
    'post_title' => 'Disposable thumbnail fallback fixture',
    'post_mime_type' => 'image/png',
    'post_status' => 'inherit',
]);
$thumbnail_metadata = [
    'file' => '2026/09/thumbnail-fixture.png',
    'width' => 1176,
    'height' => 597,
    'sizes' => [
        'medium_large' => ['file' => 'thumbnail-fixture-768x390.png', 'width' => 768, 'height' => 390, 'mime-type' => 'image/png'],
    ],
];
update_post_meta($thumbnail_id, '_wp_attached_file', $thumbnail_metadata['file']);
wp_update_attachment_metadata($thumbnail_id, $thumbnail_metadata);
$thumbnail_numeric = wp_get_attachment_image_src($thumbnail_id, [696, 0]);
$thumbnail_filter_registered = remove_filter('wp_get_attachment_image_src', ['Manacost_Listing_Thumbnails', 'fallback'], 10);
$thumbnail_unmodified = wp_get_attachment_image_src($thumbnail_id, 'td_696x0');
if ($thumbnail_filter_registered) {
    add_filter('wp_get_attachment_image_src', ['Manacost_Listing_Thumbnails', 'fallback'], 10, 4);
}
wp_set_current_user(0);
$GLOBALS['wp_query'] = new WP_Query(['post_type' => 'post']);
$GLOBALS['wp_query']->is_home = true;

try {
    /** WP Rocket removes native lazy loading even from excluded thumbnails. */
    $reader_posts = static fn() => 'posts';
    add_filter('pre_option_show_on_front', $reader_posts);
    $promo_widget = new WP_Widget_Block();
    $promo_widget->id = 'block-37';
    $promo = Manacost_Boosty_Promo::replace_legacy_sidebar_banner(
        '<img src="/wp-content/uploads/2026/01/64b4112a-4bbb-4093-a12a-1f92b1b1defc.jpg">', [], $promo_widget
    );
    $native_promo = new WP_HTML_Tag_Processor(Manacost_Performance_Optimizer::restore_image_sizes(str_replace('loading="lazy"', '', $promo)));
    hs_integration_assert($native_promo->next_tag('IMG') && 'lazy' === $native_promo->get_attribute('loading')
        && str_contains($native_promo->get_attribute('srcset'), '400w'), 'Boosty fallback must stay responsive and lazy after Rocket');
    $reader_row = '<img data-no-lazy="1" class="hs-cat-row__img" src="row.png" sizes="auto, 218px">';
    // Hidden deck list portrait as Rocket leaves it: native lazy loading removed.
    $reader_portrait = '<img class="deck-list-card-img" src="portrait.webp" alt="Card" width="40" height="40" decoding="async" data-no-lazy="1">';
    $reader_deck = '<img class="deck-img-clickable" data-lazy-src="deck.jpg" data-lazy-srcset="small.jpg 696w, deck.jpg 1920w" data-lazy-sizes="auto, (max-width: 767px) calc(100vw - 28px), 560px">';
    $reader_untouched = '<img class="hs-cat-row__img" data-no-lazy="1" loading="eager" src="hero.png">'
        . '<img class="hs-cat-row__img" data-no-lazy="1" fetchpriority="high" src="first.png">'
        . '<img class="other" data-no-lazy="1" src="other.png">'
        . '<script>const text = \'<img class="hs-cat-row__img" data-no-lazy="1">\';</script>';
    // The disposable stack intentionally disables the guest optimizer.
    hs_integration_assert(Manacost_Performance_Optimizer::filter_rocket_images($reader_row) === $reader_row, 'disabled guest optimizer changed Rocket output');
    $reader_output = Manacost_Performance_Optimizer::restore_image_sizes($reader_row . $reader_portrait . $reader_deck . $reader_untouched);
    hs_integration_assert(substr_count($reader_output, 'loading="lazy"') === 2 && str_contains($reader_output, 'sizes="auto, 218px"'), 'missing native thumbnail loading');
    $reader_tags = new WP_HTML_Tag_Processor($reader_output);
    hs_integration_assert($reader_tags->next_tag(['tag_name' => 'IMG', 'class_name' => 'deck-list-card-img']) && 'lazy' === $reader_tags->get_attribute('loading'), 'hidden deck list portraits load eagerly');
    hs_integration_assert(str_contains($reader_output, 'data-lazy-sizes="(max-width: 767px) calc(100vw - 28px), 560px"'), 'Rocket deck lost its explicit slot width');
    hs_integration_assert(str_ends_with($reader_output, $reader_untouched), 'priority, unrelated or scripted markup changed');
    hs_integration_assert(Manacost_Performance_Optimizer::restore_image_sizes($reader_output) === $reader_output, 'image correction not idempotent');
    // Rocket strips loading="lazy" from excluded tile art. The hidden view must stay idle.
    $strip = '<img class="hs-alg-tile__art" src="card.webp" data-fallback="backup.webp">';
    $other_strips = '<img class="hs-alg-tile__art" loading="eager" src="first.webp">'
        . '<img class="hs-alg-tile__art" src="placeholder.svg" data-lazy-src="other.webp">';
    $fixed = Manacost_Performance_Optimizer::restore_image_sizes($strip . $other_strips, true);
    $tile = new WP_HTML_Tag_Processor($fixed);
    hs_integration_assert($tile->next_tag('IMG') && 'lazy' === $tile->get_attribute('loading')
        && 'card.webp' === $tile->get_attribute('src') && 'backup.webp' === $tile->get_attribute('data-fallback'),
        'hidden deck art must stay lazy with a working fallback');
    hs_integration_assert(str_ends_with($fixed, $other_strips) && Manacost_Performance_Optimizer::restore_image_sizes($strip) === $strip,
        'eager, JS-managed and non-feed strips stay untouched');
    $banner = '<img class="hs-decks-head__art" fetchpriority="high" src="banner.webp">';
    $preview = '<img class="deck-img-clickable" src="deck.jpg" loading="eager" fetchpriority="high" srcset="small.jpg 696w, deck.jpg 1920w">';
    $hint = '<link rel="preload" data-rocket-preload as="image" href="/wp-content/uploads/2026/12/deck-abcdef123456.jpg.webp" imagesrcset="old.jpg 768w">';
    $keep = '<link rel="preload" as="image" href="partner.webp"><link rel="preload" data-rocket-preload as="font" href="font.woff2">';
    $feed = '<head>' . $hint . $keep . '</head>' . $banner . $preview;
    $optimized = Manacost_Listing_Images::prioritize_deck_banner($feed);
    $links = new WP_HTML_Tag_Processor($optimized);
    hs_integration_assert($links->next_tag('LINK') && 'not all' === $links->get_attribute('media')
        && str_contains($optimized, $keep) && str_contains($optimized, $banner),
        'only the stale Rocket deck preload should be suppressed');
    $cover = new WP_HTML_Tag_Processor($optimized);
    hs_integration_assert($cover->next_tag(['class_name' => 'deck-img-clickable']) && null === $cover->get_attribute('fetchpriority')
        && 'lazy' === $cover->get_attribute('loading') && 'small.jpg 696w, deck.jpg 1920w' === $cover->get_attribute('srcset'),
        'below-fold cover must no longer compete with the feed banner');
    hs_integration_assert(Manacost_Listing_Images::prioritize_deck_banner($hint . $preview) === $hint . $preview,
        'no banner on class pages, leave the first preview alone');
    $excluded_preview = '<img class="deck-img-clickable" src="first.jpg">';
    $restored = new WP_HTML_Tag_Processor(Manacost_Performance_Optimizer::restore_image_sizes($excluded_preview, true));
    hs_integration_assert($restored->next_tag('IMG') && 'lazy' === $restored->get_attribute('loading'),
        'a current preview excluded by Rocket must still use native lazy loading');
    $reader_small = '<span class="entry-thumb td-thumb-css rocket-lazyload" data-bg="/card-696x353.png"></span>';
    $reader_large = '<span class="entry-thumb td-thumb-css rocket-lazyload" data-bg="/card-1068x542.png"></span>';
    $reader_card = '<a class="td-image-wrap">' . $reader_large . '</a>';
    $reader_page = '<html><head></head><body><div class="td-big-grid-flex">' . str_repeat($reader_card, 3) . '</div>';
    $reader_render = static fn($html) => Manacost_Performance_Optimizer::optimize_html(Manacost_Performance_Optimizer::restore_image_sizes($html));
    $reader_grid = $reader_render($reader_page . $reader_small . '</body></html>');
    hs_integration_assert(substr_count($reader_grid, '<img src="/card-1068x542.png"') === 2, 'critical cards lost full desktop sources');
    hs_integration_assert(str_contains($reader_grid, 'href="/card-1068x542.png"'), 'critical preload lost desktop source');
    hs_integration_assert(substr_count($reader_grid, 'data-bg="/card-696x353.png"') === 2 && substr_count($reader_grid, 'data-bg-hidpi="/card-1068x542.png"') === 1, 'homepage crop reuse lost a density');
    hs_integration_assert(str_contains($reader_render($reader_page . '</body></html>'), 'data-bg="/card-1068x542.png"'), 'guessed missing homepage crop');
    remove_filter('pre_option_show_on_front', $reader_posts);

    $thumbnail_full = wp_get_attachment_image_src($thumbnail_id, 'full');
    $thumbnail_medium = wp_get_attachment_image_src($thumbnail_id, 'medium_large');
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'td_696x0') === $thumbnail_medium, 'missing Newspaper size still downloads original PNG');
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'td_485x360') === $thumbnail_medium, 'missing cropped card size still downloads original PNG');
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'full') === $thumbnail_full, 'original image API changed');
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'td_1068x0') === $thumbnail_full, 'unrelated Newspaper size changed');
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, [696, 0]) === $thumbnail_numeric, 'numeric size request changed');

    wp_set_current_user(1);
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'td_696x0') === $thumbnail_unmodified, 'authenticated image request changed');
    wp_set_current_user(0);
    $GLOBALS['wp_query']->is_preview = true;
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'td_696x0') === $thumbnail_unmodified, 'preview image changed');
    $GLOBALS['wp_query']->is_preview = false;
    $GLOBALS['wp_query'] = new WP_Query(['p' => $postId]);
    hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'td_696x0') === $thumbnail_unmodified, 'article image changed');
    $GLOBALS['wp_query'] = new WP_Query(['post_type' => 'post']);
    $GLOBALS['wp_query']->is_home = true;

    $thumbnail_existing = $thumbnail_metadata;
    $thumbnail_existing['sizes']['td_696x0'] = ['file' => 'thumbnail-fixture-696x353.png', 'width' => 696, 'height' => 353, 'mime-type' => 'image/png'];
    wp_update_attachment_metadata($thumbnail_id, $thumbnail_existing);
    $thumbnail_exact = wp_get_attachment_image_src($thumbnail_id, 'td_696x0');
    hs_integration_assert($thumbnail_exact[1] === 696 && str_contains($thumbnail_exact[0], '-696x353.png'), 'existing theme thumbnail replaced');

    foreach (['missing', 'cropped', 'too-small', 'not-smaller'] as $thumbnail_case) {
        $thumbnail_invalid = $thumbnail_metadata;
        if ($thumbnail_case === 'missing') {
            $thumbnail_invalid['sizes'] = [];
        } elseif ($thumbnail_case === 'cropped') {
            $thumbnail_invalid['sizes']['medium_large']['height'] = 768;
        } elseif ($thumbnail_case === 'too-small') {
            $thumbnail_invalid['sizes']['medium_large']['width'] = 300;
            $thumbnail_invalid['sizes']['medium_large']['height'] = 152;
        } else {
            $thumbnail_invalid['width'] = 768;
            $thumbnail_invalid['height'] = 390;
        }
        wp_update_attachment_metadata($thumbnail_id, $thumbnail_invalid);
        remove_filter('wp_get_attachment_image_src', ['Manacost_Listing_Thumbnails', 'fallback'], 10);
        $thumbnail_core = wp_get_attachment_image_src($thumbnail_id, 'td_696x0');
        add_filter('wp_get_attachment_image_src', ['Manacost_Listing_Thumbnails', 'fallback'], 10, 4);
        hs_integration_assert(wp_get_attachment_image_src($thumbnail_id, 'td_696x0') === $thumbnail_core, 'unsafe thumbnail fallback: ' . $thumbnail_case);
    }
    hs_integration_assert(wp_get_attachment_image_src(0, 'td_696x0') === false, 'missing attachment no longer returns false');
} finally {
    wp_delete_attachment($thumbnail_id, true);
    $GLOBALS['wp_query'] = $thumbnail_previous_query;
    $GLOBALS['_wp_additional_image_sizes'] = $thumbnail_previous_sizes;
    wp_set_current_user($thumbnail_previous_user);
}

echo "Listing thumbnail integration assertions: OK\n";
