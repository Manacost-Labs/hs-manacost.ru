<?php
/** Seed the dataset left by the functional tests without replaying those tests. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
    || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1'
    || get_option('hs_integration_post_id') || !get_user_by('login', 'integration-admin')) {
    throw new RuntimeException('Fresh disposable WordPress fixture required.');
}

require_once ABSPATH . 'wp-admin/includes/post.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
wp_set_current_user(1);

$checked = static function ($result) {
    if (is_wp_error($result) || !$result) {
        throw new RuntimeException('Failed to seed performance dataset.');
    }
    return $result;
};

$category = $checked(wp_insert_term('Integration category', 'category', ['slug' => 'integration-category']));
$postId = $checked(wp_insert_post([
    'post_title' => 'Integration article',
    'post_name' => 'integration-article',
    'post_content' => '[spoiler]Hidden integration text[/spoiler]',
    'post_status' => 'publish',
    'post_category' => [$category['term_id']],
], true));
update_option('hs_integration_post_id', $postId, false);
update_post_meta($postId, '_manacost_seo_custom_title', 'Historical addon title');
update_post_meta($postId, '_manacost_seo_custom_description', 'Historical addon description');
update_post_meta($postId, 'post_views_count', 41);
$checked(wp_insert_post([
    'post_title' => 'RSYA manual page',
    'post_name' => 'rsya-manual-page',
    'post_status' => 'publish',
    'post_type' => 'page',
], true));
$checked(wp_update_post(['ID' => $postId, 'post_content' => '[spoiler]Revised integration text[/spoiler]'], true));
$checked(wp_create_post_autosave([
    'post_ID' => $postId, 'post_type' => 'post', 'post_status' => 'publish',
    'post_title' => 'Integration article autosave', 'post_content' => 'Autosaved integration content',
]));

// The media library includes two real attachments before browser measurements.
foreach (['duplicate-image.png', 'duplicate-image-1.png'] as $name) {
    $file = wp_tempnam($name);
    $checked(file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true)));
    $checked(media_handle_sideload(['name' => $name, 'tmp_name' => $file], $postId, 'Integration image'));
}

// Editor AI deletes its published test article but leaves a subscriber and two authors with drafts.
$checked(wp_create_user('ai-subscriber', wp_generate_password(), 'ai-subscriber@example.invalid'));
foreach (['ai-author' => 'Author draft', 'ai-preview-author' => 'Shared draft fixture'] as $login => $title) {
    $author = $checked(wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => 'author']));
    $checked(wp_insert_post(['post_title' => $title, 'post_status' => 'draft', 'post_author' => $author], true));
}
echo $postId;
