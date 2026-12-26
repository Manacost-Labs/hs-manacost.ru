<?php
/**
 * Тип записи колоды, таксономии, REST-метаданные и правила маршрутов.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Deck_Type {
    /**
     * Обработка принудительного сброса rewrite rules
     */
    public function handle_flush_rewrite_rules() {
        if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_SETTINGS)) {
            wp_die('Недостаточно прав для выполнения этого действия.');
        }

        check_admin_referer('hs_decks_flush_rewrite_rules');

        flush_rewrite_rules();

        wp_redirect(add_query_arg(array(
            'page' => 'hs-decks-help',
            'flushed' => '1'
        ), admin_url('admin.php')));
        exit;
    }

    /**
     * Принудительный сброс rewrite rules
     */
    public function force_flush_rewrite_rules() {
        // Проверяем, нужно ли сбросить правила
        $needs_flush = get_option('hs_decks_rewrite_flush_needed', false);

        if ($needs_flush) {
            flush_rewrite_rules(false);
            delete_option('hs_decks_rewrite_flush_needed');
        }
    }

    /**
     * Автоматическое связывание с архетипом при сохранении колоды
     */
    public function register_post_type() {
        $labels = array(
            'name' => 'Колоды',
            'singular_name' => 'Колода',
            'add_new' => 'Добавить колоду',
            'add_new_item' => 'Добавить новую колоду',
            'edit_item' => 'Редактировать колоду',
            'new_item' => 'Новая колода',
            'view_item' => 'Просмотреть колоду',
            'search_items' => 'Искать колоды',
            'not_found' => 'Колоды не найдены',
            'menu_name' => 'Колоды HS'
        );

        $args = array(
            'labels' => $labels,
            'public' => true,
            'has_archive' => true,
            'menu_icon' => 'dashicons-images-alt2',
            'supports' => array('title', 'thumbnail'),
            'show_in_rest' => true,
            'show_in_menu' => false, // Скрываем отдельное меню, используем подменю в "База колод"
            'rewrite' => array(
                'slug' => 'deck',
                'with_front' => false,
                'feeds' => true,
                'pages' => true,
            ),
            'publicly_queryable' => true,
            'query_var' => true,
            'capability_type' => array('hs_deck', 'hs_decks'),
            'capabilities' => Unified_HS_Capabilities::post_type_capabilities(),
            'map_meta_cap' => true,
            'hierarchical' => false,
        );

        register_post_type('hs_deck', $args);

        // Устанавливаем флаг для сброса rewrite rules при следующей загрузке админки
        // Это нужно, если post type был изменен
        $current_version = get_option('hs_decks_post_type_version', '0');
        $new_version = '1.2'; // Увеличиваем версию при изменении параметров

        if ($current_version !== $new_version) {
            update_option('hs_decks_rewrite_flush_needed', true);
            update_option('hs_decks_post_type_version', $new_version);
        }
    }

    public function register_taxonomies() {
        register_taxonomy('deck_class', 'hs_deck', array(
            'label' => 'Класс',
            'hierarchical' => true,
            'show_admin_column' => true,
            'show_in_rest' => true,
            'capabilities' => Unified_HS_Capabilities::taxonomy_capabilities(),
        ));

        register_taxonomy('deck_mode', 'hs_deck', array(
            'label' => 'Режим',
            'hierarchical' => true,
            'show_admin_column' => true,
            'show_in_rest' => true,
            'capabilities' => Unified_HS_Capabilities::taxonomy_capabilities(),
        ));

        register_taxonomy('deck_archetype', 'hs_deck', array(
            'label' => 'Архетип',
            'hierarchical' => false,
            'show_admin_column' => true,
            'show_in_rest' => true,
            'rewrite' => array('slug' => 'deck-archetype'),
            'capabilities' => Unified_HS_Capabilities::taxonomy_capabilities(),
        ));

        register_taxonomy('deck_streamer', 'hs_deck', array(
            'label' => 'Стример',
            'hierarchical' => false,
            'show_admin_column' => true,
            'show_in_rest' => true,
            'rewrite' => false,
            'capabilities' => Unified_HS_Capabilities::taxonomy_capabilities(),
        ));

        register_taxonomy('deck_custom_tag', 'hs_deck', array(
            'label' => 'Теги колоды',
            'hierarchical' => false,
            'show_admin_column' => false,
            'show_in_rest' => true,
            'rewrite' => false,
            'capabilities' => Unified_HS_Capabilities::taxonomy_capabilities(),
        ));

        register_taxonomy('deck_source', 'hs_deck', array(
            'label' => 'Источник колоды',
            'hierarchical' => false,
            'show_admin_column' => false,
            'show_in_rest' => true,
            'rewrite' => false,
            'capabilities' => Unified_HS_Capabilities::taxonomy_capabilities(),
        ));
    }

    public function register_rest_meta() {
        // REST meta writes are limited to users who can edit the specific deck.
        $auth_callback = function($allowed, $meta_key, $post_id, $user_id, $cap, $caps) {
            // Allow if user can edit the specific post
            return user_can($user_id, 'edit_post', $post_id);
        };

        // Sanitize callback for strings
        $sanitize_string = function($value) {
            return sanitize_text_field($value);
        };

        $sanitize_tags = function($value) {
            return self::normalize_custom_tags($value);
        };

        // Sanitize callback for deck code (preserve special chars)
        $sanitize_deck_code = function($value) {
            return sanitize_textarea_field($value);
        };

        // Sanitize callback for integers
        $sanitize_int = function($value) {
            return absint($value);
        };

        $sanitize_bool_flag = function($value) {
            return rest_sanitize_boolean($value) ? '1' : '0';
        };

        $sanitize_winrate = function($value) {
            return self::sanitize_winrate_meta($value);
        };

        register_post_meta('hs_deck', '_deck_code', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_deck_code,
        ));

        register_post_meta('hs_deck', '_dust_cost', array(
            'type' => 'integer',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_int,
        ));

        register_post_meta('hs_deck', '_custom_tags', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_tags,
        ));

        register_post_meta('hs_deck', '_deck_streamer', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_string,
        ));

        register_post_meta('hs_deck', '_deck_player', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_string,
        ));

        register_post_meta('hs_deck', '_deck_source_url', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => 'esc_url_raw',
        ));

        // Статистика побед и поражений
        register_post_meta('hs_deck', '_deck_wins', array(
            'type' => 'integer',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_int,
        ));

        register_post_meta('hs_deck', '_deck_losses', array(
            'type' => 'integer',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_int,
        ));

        register_post_meta('hs_deck', '_deck_games', array(
            'type' => 'integer',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_int,
        ));

        register_post_meta('hs_deck', '_deck_winrate', array(
            'type' => 'number',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_winrate,
        ));

        // Ранги (Peak, Latest, Worst)
        register_post_meta('hs_deck', '_deck_peak', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_string,
        ));

        register_post_meta('hs_deck', '_deck_latest', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_string,
        ));

        register_post_meta('hs_deck', '_deck_worst', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_string,
        ));

        register_post_meta('hs_deck', '_hide_from_feed', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_bool_flag,
        ));

        register_post_meta('hs_deck', '_exclude_from_random', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_bool_flag,
        ));

        register_post_meta('hs_deck', '_hs_deck_archived', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_bool_flag,
        ));

        register_post_meta('hs_deck', '_show_all_class_modes', array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => true,
            'auth_callback' => $auth_callback,
            'sanitize_callback' => $sanitize_bool_flag,
        ));
    }

    public static function sanitize_winrate_meta($value) {
        $value = str_replace(',', '.', (string) $value);
        if (!is_numeric($value)) {
            return 0;
        }

        $value = (float) $value;
        if ($value < 0) {
            return 0;
        }
        if ($value > 100) {
            return 100;
        }

        return round($value, 1);
    }

    public function register_archetype_image_sizes() {
        add_image_size('hs_archetype_card', 640, 360, true);
        add_image_size('hs_archetype_hero', 960, 360, true);
    }
}
