<?php
/** Behaviour checks executed inside the disposable integration WordPress. */

function hs_integration_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rocket_clean_minify(): void
{
    update_option('hs_integration_rocket_minify_called', 1, false);
}

function rocket_clean_cache_busting(): void
{
    update_option('hs_integration_rocket_busting_called', 1, false);
}

function rocket_clean_used_css(): void
{
    update_option('hs_integration_rocket_used_css_called', 1, false);
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/post.php';
wp_set_current_user(1);

$category = wp_insert_term('Integration category', 'category', ['slug' => 'integration-category']);
$categoryId = is_wp_error($category)
    ? (int) get_term_by('slug', 'integration-category', 'category')->term_id
    : (int) $category['term_id'];

$postId = wp_insert_post([
    'post_title' => 'Integration article',
    'post_name' => 'integration-article',
    'post_content' => '[spoiler]Hidden integration text[/spoiler]',
    'post_status' => 'publish',
    'post_category' => [$categoryId],
], true);
hs_integration_assert(!is_wp_error($postId), 'article publication failed');
$postId = (int) $postId;
update_option('hs_integration_post_id', $postId, false);

// Retiring the custom SEO addon leaves AIOSEO and historical metadata authoritative.
update_post_meta($postId, '_manacost_seo_custom_title', 'Historical addon title');
update_post_meta($postId, '_manacost_seo_custom_description', 'Historical addon description');
$seoInput = (object) ['post_id' => $postId, 'title' => '', 'description' => '', 'keywords' => ''];
$seoBefore = clone $seoInput;
hs_integration_assert(
    apply_filters('aioseo_get_post', $seoInput) == $seoBefore,
    'retired SEO addon still overrides AIOSEO fields'
);
$postColumns = apply_filters('manage_post_posts_columns', ['title' => 'Title']);
hs_integration_assert(!isset($postColumns['manacost_seo_addon']), 'retired SEO column is still registered');
do_action('add_meta_boxes_post', get_post($postId));
foreach ($GLOBALS['wp_meta_boxes']['post'] ?? [] as $priorities) {
    foreach ($priorities as $boxes) {
        hs_integration_assert(!isset($boxes['manacost-aioseo-addon']), 'retired SEO editor panel is still registered');
    }
}

$rsyaPostId = wp_insert_post([
    'post_title'   => 'RSYA manual page',
    'post_name'    => 'rsya-manual-page',
    'post_content' => '<p>Рекламный тестовый материал.</p>[manacost_rsya format="banner"]<p>Продолжение материала.</p>',
    'post_status'  => 'publish',
    'post_type'    => 'page',
], true);
hs_integration_assert(!is_wp_error($rsyaPostId), 'manual RSYA page publication failed');

// Historical comments stay stored even when public submissions and rendering close.
wp_update_post(['ID' => $postId, 'comment_status' => 'open', 'ping_status' => 'open']);
$historicalCommentId = wp_insert_comment([
    'comment_post_ID' => $postId,
    'comment_author' => 'Integration historical commenter',
    'comment_author_email' => 'historical@example.invalid',
    'comment_content' => 'Preserved historical integration comment',
    'comment_approved' => 1,
]);
hs_integration_assert((bool) $historicalCommentId, 'historical comment fixture was not stored');
$historicalCommentBefore = get_comment($historicalCommentId)->to_array();
$commentCountBefore = (int) get_comments(['post_id' => $postId, 'count' => true, 'status' => 'all']);
hs_integration_assert(!comments_open($postId), 'public comments were not closed');
hs_integration_assert(!pings_open($postId), 'public pings were not closed');

$previousUserId = get_current_user_id();
wp_set_current_user(0);
$commentSubmission = wp_handle_comment_submission([
    'comment_post_ID' => $postId,
    'author' => 'Integration rejected commenter',
    'email' => 'rejected@example.invalid',
    'comment' => 'This public submission must not create a row',
]);
wp_set_current_user($previousUserId);
hs_integration_assert(
    is_wp_error($commentSubmission) && $commentSubmission->get_error_code() === 'comment_closed',
    'core public comment submission was not rejected as closed'
);
hs_integration_assert(
    (int) get_comments(['post_id' => $postId, 'count' => true, 'status' => 'all']) === $commentCountBefore,
    'closed comment submission changed the stored comment count'
);
hs_integration_assert(
    get_comment($historicalCommentId)->to_array() === $historicalCommentBefore,
    'comment policy modified the historical stored comment'
);
hs_integration_assert((int) get_comments_number($postId) === $commentCountBefore, 'raw comment count was hidden');
wp_delete_comment($historicalCommentId, true); // Remove only this disposable test fixture before visual checks.

wp_update_post([
    'ID' => $postId,
    'post_content' => '[spoiler]Revised integration text[/spoiler]',
]);
$revisions = wp_get_post_revisions($postId);
hs_integration_assert(count($revisions) >= 1, 'wp_get_post_revisions returned no revision');
hs_integration_assert(get_post_meta($postId, '_manacost_seo_custom_title', true) === 'Historical addon title', 'article save changed historical SEO title');
hs_integration_assert(get_post_meta($postId, '_manacost_seo_custom_description', true) === 'Historical addon description', 'article save changed historical SEO description');

$autosaveId = wp_create_post_autosave([
    'post_ID' => $postId,
    'post_type' => 'post',
    'post_status' => 'publish',
    'post_title' => 'Integration article autosave',
    'post_content' => 'Autosaved integration content',
]);
hs_integration_assert(!is_wp_error($autosaveId), 'wp_create_post_autosave failed');
hs_integration_assert(wp_get_post_autosave($postId) instanceof WP_Post, 'autosave cannot be read back');

$fixtureA = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
$fixtureB = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZQmcAAAAASUVORK5CYII=', true);
hs_integration_assert(is_string($fixtureA) && is_string($fixtureB), 'image fixtures are invalid');

$upload = static function (string $bytes) use ($postId): int {
    $directory = wp_tempnam('integration-image-directory');
    @unlink($directory);
    wp_mkdir_p($directory);
    $path = $directory . '/duplicate-image.png';
    file_put_contents($path, $bytes);
    $attachmentId = media_handle_sideload(
        ['name' => 'duplicate-image.png', 'tmp_name' => $path],
        $postId,
        'Integration image'
    );
    hs_integration_assert(
        !is_wp_error($attachmentId),
        'media_handle_sideload failed: ' . (is_wp_error($attachmentId) ? $attachmentId->get_error_message() : '')
    );
    return (int) $attachmentId;
};

$firstAttachment = $upload($fixtureA);
$firstRelative = (string) get_post_meta($firstAttachment, '_wp_attached_file', true);
$firstFile = get_attached_file($firstAttachment, true);
hs_integration_assert(is_string($firstFile) && file_exists($firstFile), 'first upload missing');
unlink($firstFile); // Simulate the offload worker removing the original from local SSD.

$secondAttachment = $upload($fixtureB);
$secondRelative = (string) get_post_meta($secondAttachment, '_wp_attached_file', true);
hs_integration_assert($firstRelative !== $secondRelative, 'duplicate image replaced an offloaded attachment');
hs_integration_assert(str_contains(basename($secondRelative), '-1.'), 'duplicate image has no numeric suffix');

add_filter(
    'pre_http_request',
    static function ($preempt, array $arguments, string $url) use ($fixtureA) {
        if (!str_contains($url, HS_MANACOST_S3_UPLOAD_PREFIX)) {
            return $preempt;
        }
        $target = $arguments['filename'] ?? '';
        hs_integration_assert(is_string($target) && $target !== '', 'S3 stream filename missing');
        file_put_contents($target, $fixtureA);
        return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => []];
    },
    10,
    3
);
$restoredFile = hs_manacost_s3_restore_file($firstFile);
hs_integration_assert(is_string($restoredFile) && file_exists($restoredFile), 'S3 hydration failed');
hs_integration_assert(hash_file('sha256', $restoredFile) === hash('sha256', $fixtureA), 'S3 restore bytes differ');

foreach (['spoiler', 'hs_deck_link'] as $shortcode) {
    hs_integration_assert(shortcode_exists($shortcode), "missing {$shortcode} shortcode");
}
hs_integration_assert(do_shortcode('[spoiler]Visible contract[/spoiler]') !== '', 'shortcode rendering failed');

update_post_meta($postId, 'post_views_count', 41);
hs_integration_assert((int) get_post_meta($postId, 'post_views_count', true) === 41, 'post_views_count write failed');
hs_integration_assert(
    str_contains((string) file_get_contents(get_template_directory() . '/functions.php'), '/views/hit'),
    'frontend views writer is not wired'
);

hs_integration_assert(class_exists('Manacost_Domain_Mirror'), 'mirror contract is not loaded');
$canonical = Manacost_Domain_Mirror::primary_url('https://hs-manacost.com/integration-article/');
hs_integration_assert($canonical === 'https://hs-manacost.ru/integration-article/', 'primary canonical is wrong');

$cacheFixture = WP_CONTENT_DIR . '/cache/wp-rocket/integration/cache.html';
wp_mkdir_p(dirname($cacheFixture));
file_put_contents($cacheFixture, 'stale integration cache');
hs_integration_assert(file_exists($cacheFixture), 'cache fixture was not created');
Manacost_Cache_Purge::run_async_purge('integration');
hs_integration_assert(!file_exists($cacheFixture), 'local WP Rocket cache was not purged');
foreach (['minify', 'busting', 'used_css'] as $rocketStep) {
    hs_integration_assert(
        (int) get_option("hs_integration_rocket_{$rocketStep}_called") === 1,
        "WP Rocket {$rocketStep} purge integration was not called"
    );
}
$purgeState = get_option('manacost_cache_purge_last_results');
hs_integration_assert(
    is_array($purgeState) && ($purgeState['source'] ?? '') === 'auto:integration',
    'manacost_cache_purge_last_results was not recorded'
);

// The reader bridge is additive and disabled here: no native user/comment activation.
$readerUsersBefore = count_users()['total_users'];
hs_manacost_reader_bootstrap();
hs_integration_assert(count_users()['total_users'] === $readerUsersBefore, 'reader bootstrap created a WordPress user');
hs_integration_assert(!shortcode_exists('hs_manacost_reader_account'), 'disabled reader registered an account shell');

// Recreate the enabled Reader lifecycle state needed by the route policy.
add_shortcode('hs_manacost_reader_account', static fn (): string => '');
$readerAccountId = wp_insert_post([
    'post_title' => 'Integration reader account',
    'post_name' => 'account',
    'post_content' => '[hs_manacost_reader_account]',
    'post_status' => 'publish',
    'post_type' => 'page',
], true);
hs_integration_assert(!is_wp_error($readerAccountId), 'reader account fixture creation failed');
$readerAccountId = (int) $readerAccountId;
$previousQuery = $GLOBALS['wp_query'];
$previousHost = $_SERVER['HTTP_HOST'] ?? null;
$previousUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['HTTP_HOST'] = 'hs-manacost.ru';
$_SERVER['REQUEST_URI'] = '/?page_id=' . $readerAccountId;
$GLOBALS['wp_query'] = new WP_Query(['page_id' => $readerAccountId]);
hs_integration_assert(is_page($readerAccountId), 'reader numeric alias did not resolve to the account page');
hs_manacost_reader_account_route_policy();
hs_integration_assert($GLOBALS['wp_query']->is_404(), 'reader numeric alias was not rejected as 404');
hs_integration_assert(
    PHP_INT_MAX === has_filter('redirect_canonical', '__return_false'),
    'reader route policy did not install the canonical redirect guard'
);
hs_integration_assert(
    false === apply_filters(
        'redirect_canonical',
        home_url('/account/'),
        home_url('/?page_id=' . $readerAccountId)
    ),
    'reader canonical redirect guard did not cancel the redirect URL'
);
hs_integration_assert(
    null === redirect_canonical(home_url('/?page_id=' . $readerAccountId), false),
    'core canonical redirect escaped the reader alias 404'
);
remove_filter('redirect_canonical', '__return_false', PHP_INT_MAX);
$GLOBALS['wp_query'] = $previousQuery;
if ($previousHost === null) {
    unset($_SERVER['HTTP_HOST']);
} else {
    $_SERVER['HTTP_HOST'] = $previousHost;
}
if ($previousUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $previousUri;
}
remove_shortcode('hs_manacost_reader_account');
wp_delete_post($readerAccountId, true);

require_once WPMU_PLUGIN_DIR . '/hs-manacost-reader/comments-editorial.php';
$readerRequest = new WP_REST_Request('POST', '/manacost-reader/v1/threads');
hs_integration_assert($readerRequest->get_header('origin') === null, 'fixture must preserve the actual nullable REST header contract');
$readerDenied = hs_reader_editorial_permission($readerRequest);
hs_integration_assert(is_wp_error($readerDenied) && $readerDenied->get_error_data()['status'] === 403, 'disabled editorial adapter granted access');
hs_reader_editorial_routes();
hs_integration_assert(!isset(rest_get_server()->get_routes()['/manacost-reader/v1/threads']), 'disabled editorial route was registered');
hs_integration_assert(!comments_open($postId), 'reader bridge enabled native comments');

// Category artwork keeps its original crop and changes resolution on standard-density desktops only.
$bg_art = 'https://hs-manacost.ru/wp-content/uploads/2026/09/polya-srazhenij-v2.png';
$bg_page = '<html><head><style>body { background-image:url("' . $bg_art . '"); background-position:center top; }</style></head><body></body></html>';
$bg_result = hs_manacost_apply_partner_wallpaper($bg_page);
hs_integration_assert(str_contains($bg_result, 'polya-srazhenij-v2-1536x960.png') && str_contains($bg_result, 'polya-srazhenij-v2-1920x1200.png'), 'category wallpaper always loads full size');
hs_integration_assert(str_contains($bg_result, '2400px 1500px') && str_contains($bg_result, $bg_art) && !str_contains($bg_result, 'mc-wallpaper-link'), 'category artwork lost its crop or became a campaign');
hs_integration_assert(hs_manacost_apply_partner_wallpaper($bg_result) === $bg_result, 'category artwork should be prepared once');
foreach ([str_replace('body {', '.entry-thumb {', $bg_page), str_replace('hs-manacost.ru', 'other.invalid', $bg_page), str_replace('.png', '-new.png', $bg_page)] as $bg_other) {
    hs_integration_assert(hs_manacost_apply_partner_wallpaper($bg_other) === $bg_other, 'unrelated artwork changed');
}

// Only the active boxed wallpaper gets responsive artwork. Keep other campaigns and page content intact.
$wallpaper = '/wp-content/uploads/2026/11/neverest_manacost_wallpaper_2400x1500.png.webp?rev=4';
$body_rule = '<style>/* custom css */ body {background-color:#010101;background-image:url("' . $wallpaper . '");}</style>';
$wallpaper_css = hs_manacost_partner_wallpaper_css('<html><head>' . $body_rule . '</head><body></body></html>');
hs_integration_assert(str_contains($wallpaper_css, '--mc-full-art:url("' . $wallpaper . '")'), 'wallpaper lost the configured media URL');
hs_integration_assert(str_contains($wallpaper_css, 'neverest_manacost_wallpaper_2400x1500-768x480.png.webp?rev=4'), 'compact wallpaper lost the preview URL or revision');
// The admin promises 720px side fields to uploaded artwork; the Neverest crop would cut another advertiser's poster.
hs_integration_assert(str_contains($wallpaper_css, '--mc-left-art'), 'the built-in poster lost its scene');
$uploaded_css = hs_manacost_partner_wallpaper_style($wallpaper, $wallpaper);
hs_integration_assert(str_contains($uploaded_css, ' 168 720 0 fill') && !str_contains($uploaded_css, '--mc-left-art'), 'uploaded artwork lost its 720px side fields');
hs_integration_assert(str_contains($wallpaper_css, '(max-width: 1439.98px) {/* The news column') && str_contains($uploaded_css, '(max-width: 1319.98px) {/* The news column'), 'masthead widths of a wallpaper scene changed');
hs_integration_assert(hs_manacost_partner_wallpaper_css('<head>' . $wallpaper_css . $body_rule . '</head>') === '', 'duplicate wallpaper style');
$wallpaper_decoys = '<!-- <div id="td-outer-wrap"> --><script>const wrapper = \'<div id="td-outer-wrap">\';</script>';
$wallpaper_page = '<html><head>' . $body_rule . '</head><body>' . $wallpaper_decoys . '<div class="td-theme-wrap" id="td-outer-wrap"><main>News</main></div></body></html>';
$wallpaperAdminId = get_current_user_id();
wp_set_current_user(0);
$linked_wallpaper = hs_manacost_apply_partner_wallpaper($wallpaper_page);
$boxed_wallpaper = str_replace('<body>', '<body class="td-boxed-layout">', $wallpaper_page);
$wallpaper_hints = hs_manacost_apply_partner_wallpaper($boxed_wallpaper);
hs_integration_assert(substr_count($wallpaper_hints, 'data-mc-wallpaper-preload') === 1, 'missing wallpaper hint');
hs_integration_assert(substr_count($wallpaper_hints, 'fetchpriority="low"') === 1, 'wallpaper competed with LCP');
hs_integration_assert(str_contains($wallpaper_hints, '(min-width: 1165px)" href="' . $wallpaper . '"'), 'wallpaper hint or its revision changed');
hs_integration_assert(!str_contains($linked_wallpaper, 'data-mc-wallpaper-preload'), 'unboxed layout preloaded artwork');
hs_integration_assert(str_contains($linked_wallpaper, $wallpaper_decoys . '<div class="td-theme-wrap" id="td-outer-wrap"><a '), 'link was inserted outside the theme wrapper');
$header_page = str_replace('<main>News', '<div class="td-header-wrap td-header-style-1"></div><main>News', $wallpaper_page);
hs_integration_assert(str_contains(hs_manacost_apply_partner_wallpaper($header_page), '<div class="td-header-wrap td-header-style-1"><a '), 'header menu must paint above the wallpaper link');
$wallpaper_link = new WP_HTML_Tag_Processor($linked_wallpaper);
hs_integration_assert($wallpaper_link->next_tag(array('tag_name' => 'A', 'class_name' => 'mc-wallpaper-link')), 'missing native wallpaper link');
hs_integration_assert(HS_Ad_Slots_Route::click_id((string) $wallpaper_link->get_attribute('href')) === HS_Ad_Slots_Partners::BUILTIN_IDS['branding'], 'wallpaper does not use its own click counter');
hs_integration_assert(HS_Ad_Slots_Partners::builtin_link('branding') === 'https://sirus.cc/hsmanacost', 'Sirus wallpaper landing page changed');
hs_integration_assert($wallpaper_link->get_attribute('rel') === 'sponsored noopener noreferrer' && $wallpaper_link->get_attribute('target') === '_blank', 'registration link attributes changed');
hs_integration_assert(hs_manacost_apply_partner_wallpaper($linked_wallpaper) === $linked_wallpaper, 'duplicate wallpaper link');
$unbranded_page = str_replace('neverest_manacost_wallpaper', 'other_campaign', $wallpaper_page);
hs_integration_assert(hs_manacost_apply_partner_wallpaper($unbranded_page) === $unbranded_page, 'unrelated campaign got a registration link');
hs_integration_assert(hs_manacost_partner_wallpaper_css('<head></head><body>' . $body_rule . '</body>') === '', 'article content activated the wallpaper');
hs_integration_assert(hs_manacost_partner_wallpaper_css('<head>' . str_replace('body {', '.entry-thumb {', $body_rule) . '</head>') === '', 'thumbnail activated the wallpaper');
hs_integration_assert(hs_manacost_partner_wallpaper_css('<head>' . str_replace('neverest_manacost_wallpaper', 'another_campaign', $body_rule) . '</head>') === '', 'unrelated campaign was changed');
wp_set_current_user($wallpaperAdminId);
hs_integration_assert(current_user_can('manage_options'), 'wallpaper admin fixture lost manage_options');
$admin_wallpaper = hs_manacost_apply_partner_wallpaper($header_page);
hs_integration_assert(!str_contains($admin_wallpaper, 'sirus.cc') && !str_contains($admin_wallpaper, '<a class="mc-wallpaper-link"'), 'signed-in administrator got the registration link');
hs_integration_assert(!str_contains($admin_wallpaper, 'data-hs-ad-wallpaper'), 'signed-in administrator got a wallpaper measurement marker');
hs_integration_assert(str_contains($admin_wallpaper, '<div class="td-header-wrap td-header-style-1"><span class="mc-wallpaper-link" aria-hidden="true">'), 'administrator lost the wallpaper artwork');
hs_integration_assert(hs_manacost_apply_partner_wallpaper($admin_wallpaper) === $admin_wallpaper, 'duplicate administrator wallpaper');

require __DIR__ . '/article-cover.php';
require __DIR__ . '/deck-image.php';
require __DIR__ . '/deck-events-schema.php';
require __DIR__ . '/listing-thumbnails.php';
require __DIR__ . '/optimizer-missed.php';
require __DIR__ . '/image-edge-purge.php';
require __DIR__ . '/english-edition.php';
require __DIR__ . '/dashboard-latest-decks.php';
require __DIR__ . '/deck-feed-layout.php';
require __DIR__ . '/deck-card-archetype.php';
require __DIR__ . '/deck-feed-index.php';
require __DIR__ . '/deck-archetype-translation.php';
require __DIR__ . '/morph-decks.php';

echo "WordPress PHP integration assertions: OK\n";
