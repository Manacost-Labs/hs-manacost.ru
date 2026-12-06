<?php
/**
 * Tracks deck posts that still have English titles and retries translation.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Unified_HS_English_Title_Monitor {
    const CRON_HOOK = 'unified_hs_check_english_titles';
    const STATUS_META = '_hs_english_title_status';
    const SOURCE_META = '_hs_english_title_source';
    const AUTO_TITLE_META = '_hs_english_title_auto';
    const CHECKED_META = '_hs_english_title_checked_at';
    const TRANSLATED_META = '_hs_english_title_translated_at';

    public static function init() {
        add_action('init', array(__CLASS__, 'ensure_schedule'));
        add_action('admin_menu', array(__CLASS__, 'add_admin_page'), 20);
        add_action('save_post_hs_deck', array(__CLASS__, 'track_on_save'), 90, 3);
        add_action('admin_post_unified_hs_scan_english_titles', array(__CLASS__, 'handle_manual_scan'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'run_hourly_check'));
        add_action(self::CRON_HOOK . '_soon', array(__CLASS__, 'run_hourly_check'));
    }

    public static function ensure_schedule() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::CRON_HOOK);
        }
    }

    public static function add_admin_page() {
        $capability = self::capability();

        add_submenu_page(
            'edit.php?post_type=hs_deck',
            'Английские названия',
            'Английские названия',
            $capability,
            'hs-decks-english-titles',
            array(__CLASS__, 'render_admin_page')
        );

        add_submenu_page(
            'unified-hs-plugins',
            'Английские названия',
            'Английские названия',
            $capability,
            'hs-decks-english-titles',
            array(__CLASS__, 'render_admin_page')
        );
    }

    public static function capability() {
        if (class_exists('Unified_HS_Capabilities')) {
            return Unified_HS_Capabilities::CAP_MANAGE_DECKS;
        }
        return 'manage_options';
    }

    public static function track_on_save($post_id, $post = null, $update = false) {
        unset($update);

        $post_id = absint($post_id);
        if (!$post_id || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if (!$post) {
            $post = get_post($post_id);
        }
        if (!$post || $post->post_type !== 'hs_deck') {
            return;
        }

        $state = self::track_post_state($post_id, $post->post_title);
        if ($state === 'open' && $post->post_status === 'publish' && !wp_next_scheduled(self::CRON_HOOK . '_soon')) {
            // A new deck whose title is not in the cached dictionary: ask the translation service soon.
            wp_schedule_single_event(time() + 30, self::CRON_HOOK . '_soon');
        }
    }

    public static function run_hourly_check() {
        // Only fully English titles are candidates, so editorial Russian titles are
        // never touched; translations come from the shared archetype dictionary.
        return self::scan_existing(300, true, array('publish'));
    }

    public static function handle_manual_scan() {
        if (!current_user_can(self::capability())) {
            wp_die('Недостаточно прав.');
        }
        check_admin_referer('unified_hs_scan_english_titles');

        if (class_exists('Unified_HS_Archetype_Translations')) {
            Unified_HS_Archetype_Translations::refresh_dictionary(true);
        }
        $result = self::scan_existing(5000, true);
        $redirect = add_query_arg(array(
            'post_type' => 'hs_deck',
            'page' => 'hs-decks-english-titles',
            'english_scan' => '1',
            'found' => absint($result['found']),
            'translated' => absint($result['translated']),
            'kept' => absint($result['kept']),
        ), admin_url('edit.php'));
        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * @param string[] $statuses Post statuses to scan; the automatic run only touches published decks.
     */
    public static function scan_existing($limit = 1000, $translate = true, array $statuses = array('publish', 'private', 'draft', 'pending', 'future')) {
        $limit = max(1, min(10000, absint($limit)));
        $result = array(
            'checked' => 0,
            'found' => 0,
            'translated' => 0,
            'kept' => 0,
            'resolved' => 0,
        );

        $post_ids = self::get_candidate_post_ids($limit, $statuses);
        $translations = $translate ? self::load_translations_for($post_ids) : array();

        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post || $post->post_type !== 'hs_deck') {
                continue;
            }

            $result['checked']++;
            $state = self::track_post_state($post_id, $post->post_title);
            if ($state === 'open') {
                $result['found']++;
                $source_title = (string) get_post_meta($post_id, self::SOURCE_META, true);
                if ($source_title === '') {
                    $source_title = $post->post_title;
                }

                $translated = isset($translations[$source_title]) ? $translations[$source_title] : '';
                if ($translate && $translated !== '' && $translated !== $post->post_title && self::has_cyrillic($translated)) {
                    // Title only: the slug and the URL stay as they are.
                    wp_update_post(wp_slash(array(
                        'ID' => $post_id,
                        'post_title' => $translated,
                    )));
                    if (class_exists('Unified_HS_Archetype_Translations')) {
                        Unified_HS_Archetype_Translations::translate_deck_terms($post_id, $translations);
                    }
                    update_post_meta($post_id, self::AUTO_TITLE_META, $translated);
                    update_post_meta($post_id, self::STATUS_META, 'resolved');
                    update_post_meta($post_id, self::TRANSLATED_META, current_time('mysql'));
                    update_post_meta($post_id, self::CHECKED_META, current_time('mysql'));
                    $result['translated']++;
                } else {
                    update_post_meta($post_id, self::CHECKED_META, current_time('mysql'));
                    $result['kept']++;
                }
            } elseif ($state === 'resolved') {
                $result['resolved']++;
            }
        }

        update_option('unified_hs_english_titles_last_scan', array(
            'time' => current_time('mysql'),
            'result' => $result,
        ), false);

        return $result;
    }

    private static function get_candidate_post_ids($limit, array $statuses) {
        global $wpdb;

        $limit = max(1, min(10000, absint($limit)));
        $statuses = array_values(array_intersect($statuses, array('publish', 'private', 'draft', 'pending', 'future')));
        if (empty($statuses)) {
            return array();
        }
        $status_placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        $english_sql = $wpdb->prepare(
            "SELECT ID
             FROM {$wpdb->posts}
             WHERE post_type = 'hs_deck'
               AND post_status IN ($status_placeholders)
               AND post_title REGEXP '[A-Za-z]'
               AND post_title NOT REGEXP '[А-Яа-яЁё]'
             ORDER BY ID DESC
             LIMIT %d",
            array_merge($statuses, array($limit))
        );
        $ids = array_map('absint', $wpdb->get_col($english_sql));

        $open_sql = $wpdb->prepare(
            "SELECT DISTINCT pm.post_id
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s
               AND pm.meta_value = 'open'
               AND p.post_type = 'hs_deck'
               AND p.post_status IN ($status_placeholders)
             ORDER BY pm.post_id DESC
             LIMIT %d",
            array_merge(array(self::STATUS_META), $statuses, array($limit))
        );
        $open_ids = array_map('absint', $wpdb->get_col($open_sql));

        return array_values(array_unique(array_merge($ids, $open_ids)));
    }

    private static function track_post_state($post_id, $title) {
        $post_id = absint($post_id);
        $title = trim(wp_strip_all_tags((string) $title));
        $had_source = (string) get_post_meta($post_id, self::SOURCE_META, true);
        $auto_title = (string) get_post_meta($post_id, self::AUTO_TITLE_META, true);

        if (self::looks_english($title)) {
            // Respect manual English renames of an already auto-translated deck.
            if ($auto_title !== '' && $title !== $auto_title) {
                update_post_meta($post_id, self::STATUS_META, 'resolved');
                return 'ignored';
            }
            if ($had_source === '') {
                update_post_meta($post_id, self::SOURCE_META, $title);
            } elseif (class_exists('Unified_HS_Archetype_Translations')
                && Unified_HS_Archetype_Translations::key($title) !== Unified_HS_Archetype_Translations::key($had_source)) {
                update_post_meta($post_id, self::STATUS_META, 'resolved');
                return 'ignored';
            }
            update_post_meta($post_id, self::STATUS_META, 'open');
            return 'open';
        }

        if ($had_source !== '' && self::has_cyrillic($title)) {
            update_post_meta($post_id, self::STATUS_META, 'resolved');
            if ((string) get_post_meta($post_id, self::TRANSLATED_META, true) === '') {
                update_post_meta($post_id, self::TRANSLATED_META, current_time('mysql'));
            }
            return 'resolved';
        }

        return 'ignored';
    }

    public static function render_admin_page() {
        if (!current_user_can(self::capability())) {
            wp_die('Недостаточно прав.');
        }

        $open_posts = self::get_open_posts(300);
        $translations = self::load_translations_for(wp_list_pluck($open_posts, 'ID'));
        $last_scan = get_option('unified_hs_english_titles_last_scan', array());
        $scan_result = isset($last_scan['result']) && is_array($last_scan['result']) ? $last_scan['result'] : array();
        ?>
        <div class="wrap">
            <h1>Английские названия колод</h1>

            <?php if (isset($_GET['english_scan'])): ?>
                <div class="notice notice-success is-dismissible">
                    <p>
                        Проверка завершена:
                        найдено <?php echo absint(isset($_GET['found']) ? $_GET['found'] : 0); ?>,
                        переведено <?php echo absint(isset($_GET['translated']) ? $_GET['translated'] : 0); ?>,
                        оставлено <?php echo absint(isset($_GET['kept']) ? $_GET['kept'] : 0); ?>.
                    </p>
                </div>
            <?php endif; ?>

            <p>Здесь собраны колоды, у которых текущий заголовок выглядит английским. Каждые пару минут плагин сверяется с общим словарём архетипов archetype.manacost.app и автоматически обновляет новые и изменённые переводы названий и архетипов. Меняется только заголовок, адрес колоды остаётся прежним. Колоды без полного перевода остаются в списке: добавьте название в словарь.</p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:16px 0;">
                <?php wp_nonce_field('unified_hs_scan_english_titles'); ?>
                <input type="hidden" name="action" value="unified_hs_scan_english_titles">
                <?php submit_button('Собрать и проверить сейчас', 'primary', 'submit', false); ?>
            </form>

            <p>
                <strong>Ожидают перевода:</strong> <?php echo count($open_posts); ?>.
                <strong>Найдено переводов:</strong> <?php echo count($translations); ?>.
                <?php if (!empty($last_scan['time'])): ?>
                    <strong>Последняя проверка:</strong> <?php echo esc_html($last_scan['time']); ?>.
                <?php endif; ?>
                <?php if (!empty($scan_result)): ?>
                    <strong>Последний результат:</strong>
                    найдено <?php echo absint(isset($scan_result['found']) ? $scan_result['found'] : 0); ?>,
                    переведено <?php echo absint(isset($scan_result['translated']) ? $scan_result['translated'] : 0); ?>,
                    оставлено <?php echo absint(isset($scan_result['kept']) ? $scan_result['kept'] : 0); ?>.
                <?php endif; ?>
            </p>

            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Английское название</th>
                        <th>Найденный русский перевод</th>
                        <th>Дата</th>
                        <th>Последняя проверка</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($open_posts)): ?>
                    <tr><td colspan="5">Английских названий в ожидании не найдено.</td></tr>
                <?php else: ?>
                    <?php foreach ($open_posts as $post): ?>
                        <?php
                        $source_title = (string) get_post_meta($post->ID, self::SOURCE_META, true);
                        if ($source_title === '') {
                            $source_title = $post->post_title;
                        }
                        $translation = isset($translations[$source_title]) ? $translations[$source_title] : '';
                        ?>
                        <tr>
                            <td><a href="<?php echo esc_url(get_edit_post_link($post->ID)); ?>">#<?php echo absint($post->ID); ?></a></td>
                            <td><strong><?php echo esc_html($post->post_title); ?></strong><br><code><?php echo esc_html($source_title); ?></code></td>
                            <td><?php echo $translation !== '' ? esc_html($translation) : '<span style="color:#777;">пока нет</span>'; ?></td>
                            <td><?php echo esc_html(get_the_date('d.m.Y H:i', $post)); ?></td>
                            <td><?php echo esc_html((string) get_post_meta($post->ID, self::CHECKED_META, true)); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private static function get_open_posts($limit = 300) {
        return get_posts(array(
            'post_type' => 'hs_deck',
            'post_status' => array('publish', 'private', 'draft', 'pending', 'future'),
            'posts_per_page' => max(1, absint($limit)),
            'orderby' => 'date',
            'order' => 'DESC',
            'meta_query' => array(
                array(
                    'key' => self::STATUS_META,
                    'value' => 'open',
                    'compare' => '=',
                ),
            ),
        ));
    }

    /**
     * Russian names for the English source titles of the given decks, from the shared
     * archetype dictionary (archetype.manacost.app) and its batch endpoint.
     *
     * @param int[] $post_ids Deck IDs.
     * @return array<string,string> English title => Russian title.
     */
    private static function load_translations_for(array $post_ids) {
        if (!class_exists('Unified_HS_Archetype_Translations') || empty($post_ids)) {
            return array();
        }

        $names = array();
        foreach ($post_ids as $post_id) {
            $source = (string) get_post_meta($post_id, self::SOURCE_META, true);
            $names[] = $source !== '' ? $source : (string) get_post_field('post_title', $post_id);
            $terms = get_the_terms($post_id, 'deck_archetype');
            foreach ($terms && !is_wp_error($terms) ? $terms : array() as $term) {
                $names[] = html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
            }
        }

        return Unified_HS_Archetype_Translations::translate_names($names);
    }

    private static function looks_english($title) {
        $title = trim((string) $title);
        return $title !== '' && preg_match('/[A-Za-z]/', $title) && !self::has_cyrillic($title);
    }

    private static function has_cyrillic($value) {
        return (bool) preg_match('/[А-Яа-яЁё]/u', (string) $value);
    }
}
