<?php
/*
Plugin Name: Hearthstone Decks Manager
Description: Управление колодами Hearthstone и фильтрация ленты (модуль Manacost: Decks)
Version: 1.0.19
Author: Manacost Dev
*/

if (!defined('ABSPATH')) exit;

if (!function_exists('hs_mb_lower')) {
    function hs_mb_lower($value) {
        $value = (string) $value;
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }
        return strtr(strtolower($value), array(
            'А' => 'а', 'Б' => 'б', 'В' => 'в', 'Г' => 'г', 'Д' => 'д',
            'Е' => 'е', 'Ё' => 'е', 'Ж' => 'ж', 'З' => 'з', 'И' => 'и',
            'Й' => 'й', 'К' => 'к', 'Л' => 'л', 'М' => 'м', 'Н' => 'н',
            'О' => 'о', 'П' => 'п', 'Р' => 'р', 'С' => 'с', 'Т' => 'т',
            'У' => 'у', 'Ф' => 'ф', 'Х' => 'х', 'Ц' => 'ц', 'Ч' => 'ч',
            'Ш' => 'ш', 'Щ' => 'щ', 'Ъ' => 'ъ', 'Ы' => 'ы', 'Ь' => 'ь',
            'Э' => 'э', 'Ю' => 'ю', 'Я' => 'я',
        ));
    }
}

// Менеджер также подключают напрямую из тем, служебных скриптов и тестов.
require_once __DIR__ . '/data/class-card-catalog.php';
require_once __DIR__ . '/data/trait-deck-type.php';
require_once __DIR__ . '/data/trait-feed-index.php';
require_once __DIR__ . '/data/trait-deck-mode.php';
require_once __DIR__ . '/data/trait-archetypes.php';
require_once __DIR__ . '/feed/class-filters.php';
require_once __DIR__ . '/feed/trait-query.php';
require_once __DIR__ . '/feed/trait-pagination.php';
require_once __DIR__ . '/feed/trait-archetype-archive.php';
require_once __DIR__ . '/feed/trait-random-row.php';
require_once __DIR__ . '/feed/trait-events.php';
require_once __DIR__ . '/cards/trait-labels.php';
require_once __DIR__ . '/cards/trait-list.php';
require_once __DIR__ . '/cards/trait-card.php';
require_once __DIR__ . '/cards/trait-images.php';
require_once __DIR__ . '/cards/trait-embeds.php';
require_once __DIR__ . '/cards/trait-deck-page.php';
require_once __DIR__ . '/seo/trait-robots.php';
require_once __DIR__ . '/seo/trait-archetype-data.php';
require_once __DIR__ . '/seo/trait-archetype-meta.php';
require_once __DIR__ . '/admin/trait-editor.php';
require_once __DIR__ . '/admin/trait-settings.php';
require_once __DIR__ . '/admin/trait-actions.php';

/**
 * Точка входа плагина колод. Шорткоды и хуки WordPress привязаны к одному объекту,
 * в том числе при загрузке из admin-ajax.php. Разделы используют общий контекст
 * рендера, каталог карт и разбор параметров ленты доступны отдельно.
 */
class HS_Decks_Manager {
    use HS_Decks_Deck_Type;
    use HS_Decks_Feed_Index;
    use HS_Decks_Deck_Mode;
    use HS_Decks_Archetypes;
    use HS_Decks_Feed_Query;
    use HS_Decks_Pagination;
    use HS_Decks_Archetype_Archive;
    use HS_Decks_Random_Row;
    use HS_Decks_Feed_Events;
    use HS_Decks_Card_Labels;
    use HS_Decks_Card_List;
    use HS_Decks_Card;
    use HS_Decks_Card_Images;
    use HS_Decks_Embeds;
    use HS_Decks_Deck_Page;
    use HS_Decks_Robots;
    use HS_Decks_Archetype_SEO_Data;
    use HS_Decks_Archetype_SEO_Meta;
    use HS_Decks_Deck_Editor;
    use HS_Decks_Settings;
    use HS_Decks_Admin_Actions;

    // 16 колод + рекламная карточка после каждой 8-й = 18 ячеек: ровные ряды в сетке на 2 и 3 колонки.
    const DEFAULT_PER_PAGE = 16;
    const FEED_AD_INTERVAL = 8;
    // Архетипы-заглушки: колоды без настоящего архетипа, «похожими» их не считаем.
    const PLACEHOLDER_ARCHETYPE_SLUGS = array('chernovik', 'bez-arhetipa', 'other', 'draft');

    /**
     * Checks whether an archetype term slug is a non-indexable placeholder.
     *
     * @param string $slug Term slug.
     * @return bool
     */
    public static function is_placeholder_archetype_slug($slug) {
        $normalized = strtolower(trim((string) $slug));
        return $normalized === '' || in_array($normalized, self::PLACEHOLDER_ARCHETYPE_SLUGS, true);
    }
    const RELATED_DECKS_LIMIT = 4;
    const MOBILE_IMAGE_MIN_WIDTH = 640;
    const MOBILE_IMAGE_MAX_WIDTH = 768;
    // Игры и винрейт с карточки для сортировки и фильтров ленты; заполняет Unified_HS_Deck_Feed_Index.
    const FEED_SORT_GAMES_META = '_hs_deck_sort_games';
    const FEED_SORT_WINRATE_META = '_hs_deck_sort_winrate';
    // Минимум игр в ленте включительно. Deckview сравнивает число игр со строгой
    // нижней границей HSGURU_MIN_GAMES (по умолчанию > 9 для рейтинговых колод).
    // Колоды без статистики остаются в ленте.
    const FEED_MIN_GAMES = 10;
    /** Смена версии однократно обновляет кэш HTML при изменении разметки или отбора колод. */
    const FEED_MARKUP_VERSION = '2026-12-21.shared-deck-tiles';

    public function __construct() {
        $this->register_data_hooks();
        if (class_exists('Unified_HS_Deck_Events')) {
            Unified_HS_Deck_Events::register_cron();
        }

        // --- Шорткоды и фронт-AJAX (нужны и на фронте, и при wp-admin/admin-ajax.php) ---
        add_shortcode('hs_decks', array($this, 'decks_shortcode'));
        add_shortcode('hs_deck', array($this, 'single_deck_shortcode'));
        add_shortcode('tape-deck', array($this, 'single_deck_shortcode'));
        add_shortcode('hs_deck_group', array($this, 'deck_group_shortcode'));
        add_shortcode('hs_decks_random', array($this, 'decks_random_shortcode'));
        add_shortcode('hs_deck_archetype', array($this, 'archetype_shortcode'));
        // Read-only embed for other sections (archetype statistics): the feed's own list rows and cards.
        add_filter('hs_decks_embed', array($this, 'embed_markup'), 10, 2);
        // Share the archive's decoded format and cache with the statistics page.
        add_filter('hs_decks_archetype_ids', function ($ids, $term_id, $mode) {
            return $this->get_archetype_deck_ids_for_decoded_mode($term_id, $mode);
        }, 10, 3);
        // Mana costs of the feed's card database (dbf => cost) for sections whose card names come without costs.
        add_filter('hs_decks_card_mana', array($this, 'card_mana_filter'));
        add_action('wp_ajax_copy_deck_code', array($this, 'track_copy'));
        add_action('wp_ajax_nopriv_copy_deck_code', array($this, 'track_copy'));
        add_action('wp_ajax_hs_decks_filter', array($this, 'handle_filter_decks_ajax'));
        add_action('wp_ajax_nopriv_hs_decks_filter', array($this, 'handle_filter_decks_ajax'));
        add_action('wp_ajax_hs_decks_track_event', array($this, 'track_event'));
        add_action('wp_ajax_nopriv_hs_decks_track_event', array($this, 'track_event'));

        if (is_admin()) {
            $this->register_admin_hooks();
            return;
        }

        add_filter('the_content', array($this, 'inject_deck_into_single'));
        add_action('template_redirect', array($this, 'prepare_deck_image_alt'));
        $this->register_seo_hooks();
    }

    /** @return array<int, array<string, string>> Свойства карт основной колоды по dbfId. */
    public static function get_deck_style_cards(array $ids) {
        return HS_Decks_Card_Catalog::get_deck_style_cards($ids);
    }

    public function save_meta_boxes($post_id) {
        if (!isset($_POST['hs_deck_nonce']) || !wp_verify_nonce($_POST['hs_deck_nonce'], 'hs_deck_nonce')) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'hs_deck') {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (isset($_POST['deck_code'])) {
            $deck_code = sanitize_textarea_field(wp_unslash($_POST['deck_code']));
            update_post_meta($post_id, '_deck_code', $deck_code);
            if ($deck_code !== '' && class_exists('Unified_HS_Deckstring_Helper')) {
                Unified_HS_Deckstring_Helper::assign_terms_from_code($post_id, $deck_code);
            }
        }

        if (isset($_POST['dust_cost'])) {
            update_post_meta($post_id, '_dust_cost', intval($_POST['dust_cost']));
        }

        if (isset($_POST['deck_games'])) {
            $deck_games = trim((string) wp_unslash($_POST['deck_games']));
            if ($deck_games === '') {
                delete_post_meta($post_id, '_deck_games');
            } else {
                update_post_meta($post_id, '_deck_games', absint($deck_games));
            }
        }

        if (isset($_POST['deck_winrate'])) {
            $deck_winrate = trim((string) wp_unslash($_POST['deck_winrate']));
            if ($deck_winrate === '') {
                delete_post_meta($post_id, '_deck_winrate');
            } else {
                update_post_meta($post_id, '_deck_winrate', self::sanitize_winrate_meta($deck_winrate));
            }
        }

        if (isset($_POST['custom_tags'])) {
            update_post_meta($post_id, '_custom_tags', self::normalize_custom_tags($_POST['custom_tags']));
        }

        if (isset($_POST['deck_streamer'])) {
            update_post_meta($post_id, '_deck_streamer', sanitize_text_field(wp_unslash($_POST['deck_streamer'])));
        }

        if (isset($_POST['deck_player'])) {
            update_post_meta($post_id, '_deck_player', sanitize_text_field(wp_unslash($_POST['deck_player'])));
        }

        if (isset($_POST['deck_source_url'])) {
            update_post_meta($post_id, '_deck_source_url', esc_url_raw(wp_unslash($_POST['deck_source_url'])));
        }

        if (isset($_POST['rank_proof'])) {
            update_post_meta($post_id, '_rank_proof', esc_url_raw($_POST['rank_proof']));
        }

        $show_proof = isset($_POST['show_proof_single']) ? '1' : '0';
        update_post_meta($post_id, '_show_proof_single', $show_proof);

        $hide_from_feed = isset($_POST['hide_from_feed']) ? '1' : '0';
        update_post_meta($post_id, '_hide_from_feed', $hide_from_feed);

        $use_feed_shortcode = isset($_POST['use_feed_shortcode']) ? '1' : '0';
        update_post_meta($post_id, '_use_feed_shortcode', $use_feed_shortcode);

        if (isset($_POST['feed_shortcode']) && is_string($_POST['feed_shortcode'])) {
            $shortcode_content = wp_unslash($_POST['feed_shortcode']);
            if (!current_user_can('unfiltered_html')) {
                $shortcode_content = wp_kses_post($shortcode_content);
            }
            $shortcode_content = trim($shortcode_content);
            if ($shortcode_content !== '') {
                update_post_meta($post_id, '_feed_shortcode', $shortcode_content);
            } else {
                delete_post_meta($post_id, '_feed_shortcode');
            }
        }

        $show_all_class_modes = isset($_POST['show_all_class_modes']) ? '1' : '0';
        update_post_meta($post_id, '_show_all_class_modes', $show_all_class_modes);

        $exclude_from_random = isset($_POST['exclude_from_random']) ? '1' : '0';
        update_post_meta($post_id, '_exclude_from_random', $exclude_from_random);

        $archived = isset($_POST['hs_deck_archived']) ? '1' : '0';
        update_post_meta($post_id, '_hs_deck_archived', $archived);

        $show_announcement_single = isset($_POST['show_announcement_single']) ? '1' : '0';
        update_post_meta($post_id, '_show_announcement_single', $show_announcement_single);
    }

    /**
     * Версия фронт-рендера/ассетов. Отдельна от UNIFIED_HS_PLUGINS_VERSION,
     * потому что версия плагина запускает DB-миграции через installer.
     */
    private function get_frontend_version($fallback = false) {
        $version = '';
        if (defined('UNIFIED_HS_ASSETS_VERSION')) {
            $version = (string) UNIFIED_HS_ASSETS_VERSION;
        } elseif (defined('UNIFIED_HS_PLUGINS_VERSION')) {
            $version = (string) UNIFIED_HS_PLUGINS_VERSION;
        }

        $render_stamp = file_exists(__FILE__) ? (string) filemtime(__FILE__) : '';
        if ($version !== '') {
            return $render_stamp !== '' ? $version . '-' . $render_stamp : $version;
        }

        if ($render_stamp !== '') {
            return $render_stamp;
        }

        return $fallback;
    }

    /**
     * Регистрация фронт-ассетов. Сами enqueue вызываются позже из шорткодов,
     * чтобы CSS/JS грузились ТОЛЬКО на страницах, где есть [hs_decks*] / [hs_deck*].
     * wp_enqueue_*() из shortcode-callback'а корректно отрабатывает: WP выведет
     * зарегистрированные ассеты в wp_head/wp_footer.
     */
    public function enqueue_scripts() {
        // A deploy can preserve mtimes. Immutable URLs must follow the actual bytes.
        $version = function ($file) {
            $path = defined('UNIFIED_HS_PLUGINS_DIR') ? UNIFIED_HS_PLUGINS_DIR . $file : '';
            $hash = is_readable($path) ? hash_file('sha256', $path) : false;
            return $hash === false ? $this->get_frontend_version(false) : substr($hash, 0, 16);
        };
        $front_css_ver = $version('assets/css/hs-decks-front.css');
        $front_js_ver = $version('assets/js/hs-decks-front.js');

        wp_register_style(
            'hs-decks-front',
            UNIFIED_HS_PLUGINS_URL . 'assets/css/hs-decks-front.css',
            array(),
            $front_css_ver
        );

        wp_register_script(
            'hs-decks-front',
            UNIFIED_HS_PLUGINS_URL . 'assets/js/hs-decks-front.js',
            array('jquery'),
            $front_js_ver,
            true // в футер
        );

        wp_localize_script('hs-decks-front', 'hsDecks', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('hs_decks_nonce'),
            'adImpressionAction' => 'hs_decks_ad_impression',
            'filterAction' => 'hs_decks_filter',
            'eventAction' => 'hs_decks_track_event',
        ));
    }

    /**
     * Гарантирует, что фронт-ассеты подключены. Идемпотентно — wp_enqueue_*
     * безопасно вызывать несколько раз. Используется во всех шорткодах.
     */
    private function enqueue_front_assets() {
        // Регистрируем на лету при первом реальном shortcode-render. Это также
        // покрывает do_shortcode() в admin-ajax/REST-контексте.
        if (!wp_style_is('hs-decks-front', 'registered')) {
            $this->enqueue_scripts();
        }
        wp_enqueue_style('hs-decks-front');
        wp_enqueue_script('hs-decks-front');
        if (defined('HS_SMART_TOOLTIP_VERSION') && defined('HS_SMART_TOOLTIP_FRONTEND_SCRIPT')) {
            // Подсказки карт в виде «Список» — тот же скрипт, что в статьях.
            $tooltip_base = plugins_url('hs-tooltip/assets/');
            wp_enqueue_style('hs-smart-tooltip', $tooltip_base . 'hs-tooltip.css', array(), HS_SMART_TOOLTIP_VERSION);
            wp_enqueue_script('hs-smart-tooltip', $tooltip_base . HS_SMART_TOOLTIP_FRONTEND_SCRIPT, array(), HS_SMART_TOOLTIP_VERSION, true);
        }

        // Один modal на страницу. Он выводится непосредственно в footer/body,
        // поэтому не наследует overflow/visibility от spoiler-контейнеров.
        if (!has_action('wp_footer', array($this, 'render_image_modal'))) {
            add_action('wp_footer', array($this, 'render_image_modal'), 5);
        }
    }

    /**
     * Единый lightbox для всех deck-shortcode на странице.
     * JS также умеет создать его лениво для AJAX/REST-контекстов без wp_footer.
     */
    public function render_image_modal() {
        ?>
        <div id="image-modal" class="hs-modal" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Просмотр изображения колоды">
            <button type="button" class="hs-modal-close" aria-label="Закрыть просмотр изображения">
                <span aria-hidden="true">&times;</span>
            </button>
            <img class="hs-modal-content" id="modal-image" alt="">
        </div>
        <?php
    }

    public function settings_capability($capability = '') {
        return Unified_HS_Capabilities::CAP_MANAGE_SETTINGS;
    }

    public function announcement_capability($capability = '') {
        return Unified_HS_Capabilities::CAP_MANAGE_ANNOUNCEMENTS;
    }

    public function layout_capability($capability = '') {
        return Unified_HS_Capabilities::CAP_MANAGE_LAYOUT;
    }

    public function add_help_page() {
        add_submenu_page(
            'edit.php?post_type=hs_deck',
            'Помощь',
            'Помощь',
            Unified_HS_Capabilities::CAP_MANAGE_SETTINGS,
            'hs-decks-help',
            array($this, 'render_help_page')
        );
    }

    public function add_about_page() {
        add_submenu_page(
            'edit.php?post_type=hs_deck',
            'О плагине',
            'О плагине',
            Unified_HS_Capabilities::CAP_VIEW_SHORTCODES,
            'hs-decks-about',
            array($this, 'render_about_page')
        );
    }

    public function add_announcement_page() {
        add_submenu_page(
            'edit.php?post_type=hs_deck',
            'Глобальное объявление',
            'Объявление',
            Unified_HS_Capabilities::CAP_MANAGE_ANNOUNCEMENTS,
            'hs-decks-announcement',
            array($this, 'render_announcement_page')
        );
    }

    public function add_layout_settings_page() {
        add_submenu_page(
            'edit.php?post_type=hs_deck',
            'Конфигурация колод',
            'Конфигурация',
            Unified_HS_Capabilities::CAP_MANAGE_LAYOUT,
            'hs-decks-layout',
            array($this, 'render_layout_settings_page')
        );
    }

    public function add_tags_manager_page() {
        add_submenu_page(
            'edit.php?post_type=hs_deck',
            'Управление тегами колод',
            'Теги',
            Unified_HS_Capabilities::CAP_MANAGE_TAGS,
            'hs-decks-tags',
            array($this, 'render_tags_manager_page')
        );
    }

    private function should_insert_feed_ad_after($deck_index) {
        return $deck_index > 0 && $deck_index % self::FEED_AD_INTERVAL === 0;
    }

    /** Use the saved picture instead of showing an incomplete set of cards. */
    private function render_feed_tiles(array $list, string $title): string {
        if (empty($list['cards']) || !empty($list['incomplete']) || !function_exists('hs_deck_tiles')) {
            return '';
        }
        return $this->render_tile_image(hs_deck_tiles($list['cards'], $title));
    }

    private function render_decks_feed(array $filters, $per_page, array $shortcode_atts = array(), &$cache_key = null) {
        $query_args = $this->build_deck_feed_query_args($filters, $per_page, $shortcode_atts);
        $cache_ttl = (int) apply_filters('hs_decks_server_feed_cache_ttl', 12 * HOUR_IN_SECONDS);
        $cache_key = 'hs_decks_server_' . md5(wp_json_encode($this->with_feed_ad_salt(array(
            'v' => self::get_decks_cache_version(),
            'plugin' => $this->get_frontend_version(''),
            'args' => $query_args,
        ))));

        if ($cache_ttl > 0) {
            $cached = get_transient($cache_key);
            if (is_array($cached) && isset($cached['html'], $cached['pagination'], $cached['total'], $cached['pages'])) {
                return $cached;
            }
        }

        $page_data = $this->get_filtered_feed_page_data($query_args, $per_page);
        $deck_ids = $page_data['post_ids'];
        $total_items = $page_data['total'];
        $total_pages = $page_data['pages'];

        if (empty($deck_ids) && $page_data['raw_total'] > 0 && !$page_data['exhaustive']) {
            $query = new WP_Query($query_args);
            $deck_ids = $this->filter_deck_feed_flags(wp_list_pluck((array) $query->posts, 'ID'));
            $total_items = (int) $query->found_posts;
            $total_pages = max(1, (int) $query->max_num_pages);
        }

        ob_start();
        if (!empty($deck_ids)) {
            $deck_index = 0;
            $ad_index = 0;
            foreach ($deck_ids as $post_id) {
                $deck_index++;
                echo $this->render_deck_card($post_id, true, true, $filters['page'] <= 1 && $deck_index === 1, false, feed_card: true);
                if ($this->should_render_feed_ads($query_args, $shortcode_atts) && $this->should_insert_feed_ad_after($deck_index)) {
                    $ad_index++;
                    echo $this->render_feed_ad_card($ad_index);
                }
            }
        } else {
            echo '<p class="no-decks">Колоды не найдены</p>';
        }
        $result = array(
            'updated' => $deck_ids && $filters['sort'] === 'date' ? (int) get_post_time('U', true, reset($deck_ids)) : 0,
            'html' => ob_get_clean(),
            'pagination' => $this->render_decks_feed_pagination($filters['page'], $total_pages, $total_items, $per_page, $filters, $shortcode_atts),
            'total' => $total_items,
            'pages' => $total_pages,
            'page' => max(1, absint($filters['page'])),
        );

        if ($cache_ttl > 0) {
            set_transient($cache_key, $result, $cache_ttl);
        }

        return $result;
    }

    private function normalize_deck_feed_filters_for_cache(array $filters) {
        sort($filters['tags']);
        sort($filters['tag_ids']);
        ksort($filters);

        return $filters;
    }

    private function get_filter_decks_ajax_cache_key(array $filters, $per_page) {
        return 'hs_decks_filter_ajax_' . md5(wp_json_encode($this->with_feed_ad_salt(array(
            'v' => self::get_decks_cache_version(),
            'plugin' => $this->get_frontend_version(''),
            'filters' => $this->normalize_deck_feed_filters_for_cache($filters),
            'per_page' => max(1, absint($per_page)),
        ))));
    }

    /**
     * Adds the managed feed creative to a cache key, so cached feed HTML never keeps
     * a stale advertisement; without one the key stays exactly as before.
     */
    private function with_feed_ad_salt(array $parts) {
        $salt = (string) apply_filters('hs_decks_feed_ad_cache_salt', '');
        if ($salt !== '') {
            $parts['ad'] = $salt;
        }
        return $parts;
    }

    public function handle_filter_decks_ajax() {
        check_ajax_referer('hs_decks_nonce', 'nonce');

        $filters = HS_Decks_Feed_Filters::read(array(), $_POST);
        $per_page = isset($_POST['per_page']) ? absint($_POST['per_page']) : (int) get_option('hs_decks_per_page', self::DEFAULT_PER_PAGE);
        if ($per_page < 1) {
            $per_page = self::DEFAULT_PER_PAGE;
        }

        $cache_ttl = (int) apply_filters('hs_decks_filter_ajax_cache_ttl', 12 * HOUR_IN_SECONDS);
        $cache_key = '';
        if ($cache_ttl > 0) {
            $cache_key = $this->get_filter_decks_ajax_cache_key($filters, $per_page);
            $cached_response = get_transient($cache_key);
            if (is_array($cached_response) && isset($cached_response['html'], $cached_response['pagination'], $cached_response['total'], $cached_response['pages'])) {
                if (!headers_sent()) {
                    header('X-HS-Decks-Filter-Cache: HIT');
                }
                wp_send_json_success($cached_response);
            }
        }

        if (class_exists('Unified_HS_Deck_Events')) {
            Unified_HS_Deck_Events::record(0, Unified_HS_Deck_Events::EVENT_FILTER_APPLY, $filters, 'feed');
        }

        $response = $this->render_decks_feed($filters, $per_page);
        if ($cache_ttl > 0 && $cache_key !== '') {
            set_transient($cache_key, $response, $cache_ttl);
        }
        if (!headers_sent()) {
            header('X-HS-Decks-Filter-Cache: MISS');
        }
        wp_send_json_success($response);
    }

    public function decks_shortcode($atts) {
        // Устанавливаем флаг, что был вызван основной шорткод
        do_action('hs_decks_shortcode_called');

        $default_per_page = (int) get_option('hs_decks_per_page', self::DEFAULT_PER_PAGE);
        if ($default_per_page < 1) {
            $default_per_page = self::DEFAULT_PER_PAGE;
        }
        $atts = shortcode_atts(array(
            'per_page' => $default_per_page,
            'deck' => $default_per_page,
            'class' => '',
            'time' => '',
            'random_row' => '',
            'ads' => '1',
        ), $atts);

        // Приоритет параметру deck если он указан
        $per_page = !empty($atts['deck']) ? intval($atts['deck']) : intval($atts['per_page']);
        $random_count = (int) $atts['random_row'];
        if ($random_count > 0) {
            return $this->render_random_row($atts, $per_page, $random_count);
        }

        $filters = HS_Decks_Feed_Filters::read($atts);
        $classes = HS_Decks_Feed_Filters::terms('deck_class');
        $modes = HS_Decks_Feed_Filters::terms('deck_mode');
        $archetypes = HS_Decks_Feed_Filters::terms('deck_archetype');
        $streamers = HS_Decks_Feed_Filters::terms('deck_streamer');
        $sources = HS_Decks_Feed_Filters::terms('deck_source');
        $tags = HS_Decks_Feed_Filters::tag_terms(HS_Decks_Feed_Filters::terms('deck_custom_tag'), $streamers, $filters['tags']);
        $help_text = get_option('hs_decks_help_text', 'Используйте фильтры для поиска колод по классу, режиму или тегам.');
        $feed = $this->render_decks_feed($filters, $per_page, $atts);

        $this->enqueue_front_assets();
        if (function_exists('hs_card_tile_enqueue')) {
            hs_card_tile_enqueue();
        }

        // Only the full feed has mode filters. A random deck row needs no control styles.
        do_action('hs_enqueue_tool_controls', 'hs-decks-front');

        usort($modes, static function ($left, $right) {
            return (int) $right->count <=> (int) $left->count;
        });
        $advanced_active = count(array_filter(array(
            $filters['games_min'] > 0,
            $filters['winrate_min'] > 0,
            $filters['dust_max'] > 0,
            $filters['archetype'] !== '',
            $filters['streamer'] !== '',
            $filters['source'] !== '',
            !empty($filters['tags']),
        )));
        $active_labels = array(
            'archetype' => HS_Decks_Feed_Filters::term_name_by_slug($archetypes, $filters['archetype']),
            'streamer' => HS_Decks_Feed_Filters::term_name_by_slug($streamers, $filters['streamer']),
            'source' => HS_Decks_Feed_Filters::source_label(HS_Decks_Feed_Filters::term_name_by_slug($sources, $filters['source'])),
        );
        $tag_names = array();
        foreach ($tags as $tag) {
            $tag_names[$tag->slug] = $tag->name;
        }
        list($style_tags, $tags) = HS_Decks_Feed_Filters::split_style_tags($tags);
        $budget_dust = class_exists('Unified_HS_Auto_Tags') ? Unified_HS_Auto_Tags::BUDGET_DUST : 7000;
        $budget_active = $filters['dust_max'] > 0 && $filters['dust_max'] <= $budget_dust;
        // On a class landing the path itself selects a class. A native GET must be able to clear it.
        $filter_action = '' !== (string) apply_filters('hs_decks_route_class', '')
            ? wp_make_link_relative($this->get_decks_feed_url()) : '?';

        ob_start();
        ?>
        <div class="hs-decks-container hs-decks-container-server hs-view-deckview">
            <script>try{const v=localStorage.getItem('hs-decks-feed-view-v2');if(v==='list'||v==='cards')document.currentScript.parentNode.classList.replace('hs-view-deckview','hs-view-'+v);}catch(e){}</script>
            <?php do_action('hs_decks_feed_before', $filters + array('updated' => $feed['updated'] ?? 0), $atts); ?>
            <form class="hs-decks-filters hs-decks-filters-server" id="hs-decks-filter-form" method="get" action="<?php echo esc_url($filter_action); ?>" role="search" aria-label="Фильтры колод">
                <input type="hidden" id="hs-page" value="<?php echo esc_attr($filters['page']); ?>">
                <input type="hidden" name="hs_tags" id="hs-tags-value" value="<?php echo esc_attr(implode(',', $filters['tags'])); ?>">
                <input type="hidden" name="hs_tags_mode" id="hs-tags-mode-value" value="<?php echo esc_attr($filters['tags_mode']); ?>">

                <div class="hs-filters-bar">
                    <label class="hs-filter-field hs-filter-search">
                        <span>Поиск</span>
                        <span class="hs-filter-search-box">
                            <svg class="hs-filter-search-icon" aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 18 18"><circle cx="8" cy="8" r="5.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="m12.2 12.2 3.8 3.8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                            <input type="search" id="deck-search" name="hs_search" value="<?php echo esc_attr($filters['search']); ?>" placeholder="Название, код, тег или автор" autocomplete="off" enterkeyhint="search">
                        </span>
                    </label>

                    <label class="hs-filter-field">
                        <span>Период</span>
                        <select id="filter-period" name="hs_period">
                            <option value=""<?php selected($filters['period'], 0); ?>>За всё время</option>
                            <option value="1"<?php selected($filters['period'], 1); ?>>24 часа</option>
                            <option value="3"<?php selected($filters['period'], 3); ?>>3 дня</option>
                            <option value="7"<?php selected($filters['period'], 7); ?>>7 дней</option>
                            <option value="14"<?php selected($filters['period'], 14); ?>>2 недели</option>
                            <option value="30"<?php selected($filters['period'], 30); ?>>Месяц</option>
                            <option value="90"<?php selected($filters['period'], 90); ?>>90 дней</option>
                            <option value="365"<?php selected($filters['period'], 365); ?>>Год</option>
                        </select>
                    </label>

                    <label class="hs-filter-field">
                        <span>Сортировка</span>
                        <select id="filter-sort" name="hs_sort">
                            <option value="date"<?php selected($filters['sort'], 'date'); ?>>Сначала новые</option>
                            <option value="games"<?php selected($filters['sort'], 'games'); ?>>Больше игр</option>
                            <option value="winrate"<?php selected($filters['sort'], 'winrate'); ?>>Выше winrate</option>
                            <option value="copies"<?php selected($filters['sort'], 'copies'); ?>>Больше копий</option>
                            <option value="dust"<?php selected($filters['sort'], 'dust'); ?>>Дешевле</option>
                        </select>
                    </label>
                </div>

                <div class="hs-filter-chips hs-filter-chips--modes hs-tools" role="radiogroup" aria-labelledby="hs-filter-mode-label">
                    <span class="hs-filter-chips-label" id="hs-filter-mode-label">Режим</span>
                    <div class="hs-chip-row" data-hs-modes>
                        <label class="hs-chip"><input type="radio" name="hs_mode" value=""<?php checked($filters['mode'], ''); ?>><span class="hs-chip-body" data-hs-mode="">Все</span></label>
                        <?php foreach ($modes as $mode): ?>
                        <label class="hs-chip"><input type="radio" name="hs_mode" value="<?php echo esc_attr($mode->slug); ?>"<?php checked($filters['mode'], $mode->slug); ?>><span class="hs-chip-body" data-hs-mode="<?php echo esc_attr($mode->slug); ?>"><?php echo esc_html($mode->name); ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="hs-filter-chips hs-filter-chips--classes" role="radiogroup" aria-labelledby="hs-filter-class-label">
                    <span class="hs-filter-chips-label" id="hs-filter-class-label">Класс</span>
                    <div class="hs-chip-row">
                        <label class="hs-chip"><input type="radio" name="hs_class" value=""<?php checked($filters['class'], ''); ?>><span class="hs-chip-body">Все</span></label>
                        <?php foreach ($classes as $class): ?>
                        <?php $class_icon_url = $this->get_filter_class_icon_url(array($class->slug), array($class->name)); ?>
                        <label class="hs-chip hs-chip--class"><input type="radio" name="hs_class" value="<?php echo esc_attr($class->slug); ?>"<?php checked($filters['class'], $class->slug); ?>><span class="hs-chip-body"><?php if ($class_icon_url): ?><img class="hs-chip-icon" src="<?php echo esc_url($class_icon_url); ?>" alt="" width="22" height="22" loading="lazy" decoding="async"><?php endif; ?><?php echo esc_html($class->name); ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="hs-filter-chips hs-filter-chips--styles" role="group" aria-labelledby="hs-filter-style-label">
                    <span class="hs-filter-chips-label" id="hs-filter-style-label">Стиль</span>
                    <div class="hs-chip-row">
                        <?php foreach ($style_tags as $style): ?>
                        <?php $style_on = in_array($style['term']->slug, $filters['tags'], true); ?>
                        <button type="button" class="tag-filter-btn hs-style-chip<?php echo $style_on ? ' active' : ''; ?>" data-tag="<?php echo esc_attr($style['term']->slug); ?>" aria-pressed="<?php echo $style_on ? 'true' : 'false'; ?>"><?php echo esc_html($style['label']); ?></button>
                        <?php endforeach; ?>
                        <button type="button" class="hs-style-chip hs-budget-chip<?php echo $budget_active ? ' active' : ''; ?>" data-dust="<?php echo esc_attr($budget_dust); ?>" aria-pressed="<?php echo $budget_active ? 'true' : 'false'; ?>" title="<?php echo esc_attr('До ' . number_format($budget_dust, 0, ',', ' ') . ' пыли'); ?>">Бюджетные</button>
                    </div>
                </div>

                <div class="hs-filters-footer">
                    <noscript><button type="submit" class="hs-filter-toggle">Применить фильтры</button></noscript>
                    <noscript><a class="hs-filter-link" href="<?php echo esc_url($filter_action); ?>">Сбросить фильтры</a></noscript>
                    <button type="button" class="hs-filter-toggle<?php echo $advanced_active ? ' active' : ''; ?>" id="hs-advanced-toggle" aria-expanded="<?php echo $advanced_active ? 'true' : 'false'; ?>" aria-controls="hs-advanced-filters">
                        <svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16"><path d="M2 4h7M13 4h1M2 12h1M7 12h7" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><circle cx="11" cy="4" r="2" fill="none" stroke="currentColor" stroke-width="1.6"/><circle cx="5" cy="12" r="2" fill="none" stroke="currentColor" stroke-width="1.6"/></svg>
                        <span>Ещё фильтры</span>
                        <span class="hs-filter-badge" id="hs-advanced-count"<?php echo $advanced_active ? '' : ' hidden'; ?>><?php echo esc_html($advanced_active); ?></span>
                    </button>
                    <p class="hs-filters-summary" id="hs-filters-count" aria-live="polite"><?php echo esc_html('Найдено: ' . self::format_deck_count($feed['total'])); ?></p>
                    <?php if (function_exists('hs_deck_view_switch')) {
                        echo hs_deck_view_switch(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the shared renderer.
                    } ?>
                    <div class="hs-filters-actions">
                        <button type="button" class="hs-filter-link" onclick="document.getElementById('help-modal').style.display='flex'">Помощь</button>
                        <button type="button" class="hs-filter-link hs-filter-reset" id="hs-filter-reset">Сбросить</button>
                    </div>
                </div>

                <?php echo HS_Decks_Feed_Filters::render_active_filters($filters, $active_labels, $tag_names, wp_list_pluck(wp_list_pluck($style_tags, 'term'), 'slug'), $budget_dust); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_active_filters() экранирует сам. ?>

                <div class="hs-advanced-filters" id="hs-advanced-filters"<?php echo $advanced_active ? '' : ' hidden'; ?>>
                    <label class="hs-filter-field">
                        <span>Игр от</span>
                        <input type="number" id="filter-games" name="hs_games_min" value="<?php echo esc_attr($filters['games_min'] ?: ''); ?>" placeholder="20" min="0" step="1" inputmode="numeric">
                    </label>
                    <label class="hs-filter-field">
                        <span>Winrate от, %</span>
                        <input type="number" id="filter-winrate" name="hs_winrate_min" value="<?php echo esc_attr($filters['winrate_min'] ?: ''); ?>" placeholder="55" min="0" max="100" step="0.1" inputmode="decimal">
                    </label>
                    <label class="hs-filter-field">
                        <span>Пыль до</span>
                        <input type="number" id="filter-dust" name="hs_dust_max" value="<?php echo esc_attr($filters['dust_max'] ?: ''); ?>" placeholder="4000" min="0" step="100" inputmode="numeric">
                    </label>

                    <label class="hs-filter-field">
                        <span>Архетип</span>
                        <input type="search" id="filter-archetype" name="hs_archetype" list="hs-archetype-options" value="<?php echo esc_attr($active_labels['archetype'] !== '' ? $active_labels['archetype'] : $filters['archetype']); ?>" placeholder="Например, Coin Rogue" autocomplete="off" spellcheck="false" enterkeyhint="search">
                        <datalist id="hs-archetype-options">
                            <?php foreach ($archetypes as $archetype): ?>
                                <option value="<?php echo esc_attr($archetype->name); ?>" data-slug="<?php echo esc_attr($archetype->slug); ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </label>

                    <label class="hs-filter-field hs-filter-streamer">
                        <span>Стример / автор</span>
                        <input type="search" id="filter-streamer" name="hs_streamer" list="hs-streamer-options" value="<?php echo esc_attr($active_labels['streamer'] !== '' ? $active_labels['streamer'] : $filters['streamer']); ?>" placeholder="Начните вводить имя" autocomplete="off" spellcheck="false" enterkeyhint="search">
                        <datalist id="hs-streamer-options">
                            <?php foreach ($streamers as $streamer): ?>
                                <option value="<?php echo esc_attr($streamer->name); ?>" data-slug="<?php echo esc_attr($streamer->slug); ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </label>

                    <label class="hs-filter-field">
                        <span>Источник</span>
                        <select id="filter-source" name="hs_source">
                            <option value="">Все источники</option>
                            <?php foreach ($sources as $source): ?>
                                <option value="<?php echo esc_attr($source->slug); ?>"<?php selected($filters['source'], $source->slug); ?>><?php echo esc_html(HS_Decks_Feed_Filters::source_label($source->name)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <div class="hs-tags-filter" id="tags-filter"<?php echo empty($tags) ? ' hidden' : ''; ?>>
                        <div class="tags-filter-header">
                            <div class="tags-filter-title">Ещё теги</div>
                            <label class="tags-filter-logic" id="tags-logic-label"<?php echo count($filters['tags']) >= 2 ? '' : ' style="display:none;"'; ?>>
                                <input type="checkbox" id="tags-all-checkbox"<?php checked($filters['tags_mode'], 'all'); ?>>
                                <span>Только колоды со всеми выбранными тегами</span>
                            </label>
                        </div>
                        <div class="tags-filter-list">
                            <?php foreach ($tags as $tag): ?>
                                <button type="button" class="tag-filter-btn<?php echo in_array($tag->slug, $filters['tags'], true) ? ' active' : ''; ?>" data-tag="<?php echo esc_attr($tag->slug); ?>">
                                    <?php echo esc_html($tag->name); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </form>

            <div class="hs-decks-grid" id="decks-grid" data-server-feed="1" data-per-page="<?php echo esc_attr($per_page); ?>">
                <?php echo $feed['html']; ?>
            </div>
            <div class="hs-load-more-container" id="hs-load-more"><?php echo $feed['pagination']; ?></div>
            <?php do_action('hs_decks_feed_after', $filters, $atts); ?>
        </div>

        <div id="help-modal" class="hs-help-modal" onclick="if(event.target === this) this.style.display='none'">
            <div class="hs-help-modal-content">
                <span class="hs-help-modal-close" onclick="document.getElementById('help-modal').style.display='none'">&times;</span>
                <h3>Помощь</h3>
                <div class="hs-help-modal-text"><?php echo wp_kses_post($help_text); ?></div>
            </div>
        </div>

        <?php
        return ob_get_clean();
    }

    private function should_render_feed_ads(array $args, array $shortcode_atts) {
        if (!empty($shortcode_atts['random_row'])) {
            return false;
        }
        if (isset($args['orderby']) && $args['orderby'] === 'rand') {
            return false;
        }
        if (isset($shortcode_atts['ads']) && in_array((string) $shortcode_atts['ads'], array('0', 'false', 'no'), true)) {
            return false;
        }

        return (bool) apply_filters('hs_decks_feed_ads_enabled', true, $args, $shortcode_atts);
    }

    private function render_feed_ad_card($slot) {
        return (string) apply_filters('hs_decks_feed_ad_card_html', '', absint($slot));
    }

    /** Warm the shared server result without a synthetic AJAX event or page view. */
    public function warm_public_feed(string $class_slug): bool {
        if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || is_user_logged_in()
            || $class_slug !== sanitize_title($class_slug)
            || ($class_slug !== '' && !get_term_by('slug', $class_slug, 'deck_class'))) {
            return false;
        }
        $filters = HS_Decks_Feed_Filters::read(array(), array('hs_class' => $class_slug, 'hs_page' => 1));
        $per_page = (int) get_option('hs_decks_per_page', self::DEFAULT_PER_PAGE);
        $key = null;
        $feed = $this->render_decks_feed($filters, $per_page > 0 ? $per_page : self::DEFAULT_PER_PAGE, array(), $key);
        return is_string($key) && get_transient($key) === $feed;
    }
}

// Инициализация и хук активации находятся в unified-hs-plugins.php.
