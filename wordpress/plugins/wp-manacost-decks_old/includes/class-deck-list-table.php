<?php
/**
 * «Список колод» (edit.php?post_type=hs_deck): columns, row actions and the date cell.
 *
 * Every value comes from the post, its meta and its terms that WP_Query already primed for
 * the page, so the table adds no per-row queries.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Unified_HS_Deck_List_Table {

    const POST_TYPE = 'hs_deck';

    /** Row actions that stay in the row; everything else goes under «Ещё». */
    const PRIMARY_ACTIONS = array(
        'edit',
        'inline hide-if-no-js',
        'trash',
        'untrash',
        'delete',
        'view',
        'preview',
        'hs_archive_deck',
        'hs_restore_deck',
    );

    /** Taxonomies merged into the «Класс и архетип» and «Стример» columns. */
    const MERGED_TAXONOMIES = array('deck_class', 'deck_mode', 'deck_archetype', 'deck_streamer');

    public static function init() {
        add_filter('manage_taxonomies_for_' . self::POST_TYPE . '_columns', array(__CLASS__, 'drop_merged_taxonomy_columns'));
        add_filter('manage_' . self::POST_TYPE . '_posts_columns', array(__CLASS__, 'columns'));
        add_action('manage_' . self::POST_TYPE . '_posts_custom_column', array(__CLASS__, 'render_column'), 10, 2);
        add_filter('post_row_actions', array(__CLASS__, 'compact_row_actions'), 1000, 2);
        add_filter('post_date_column_status', array(__CLASS__, 'date_status'), 10, 2);
        add_filter('post_date_column_time', array(__CLASS__, 'date_details'), 10, 2);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_assets'));
    }

    public static function drop_merged_taxonomy_columns($taxonomies) {
        return array_values(array_diff((array) $taxonomies, self::MERGED_TAXONOMIES));
    }

    /**
     * One column per question: status, class and archetype, streamer, numbers, shortcode, date.
     */
    public static function columns($columns) {
        $legacy = array('feed_status', 'deck_author', 'streamer', 'stats', 'engagement', 'last_updated', 'shortcode', 'deck_terms');
        $result = array();
        foreach ((array) $columns as $key => $label) {
            if (in_array($key, $legacy, true)) {
                continue;
            }
            $result[$key] = $label;
            if ($key === 'title') {
                $result['feed_status'] = 'Статус';
                $result['deck_terms'] = 'Класс и архетип';
                $result['streamer'] = 'Стример';
                $result['stats'] = 'Статистика';
                $result['shortcode'] = 'Шорткод';
            }
        }
        return $result;
    }

    public static function render_column($column, $post_id) {
        $post_id = absint($post_id);
        switch ($column) {
            case 'feed_status':
                self::render_status($post_id);
                break;
            case 'deck_terms':
                self::render_terms($post_id);
                break;
            case 'streamer':
                self::render_streamer($post_id);
                break;
            case 'stats':
                self::render_stats($post_id);
                break;
            case 'shortcode':
                self::render_shortcode($post_id);
                break;
        }
    }

    private static function render_status($post_id) {
        $archived = get_post_meta($post_id, '_hs_deck_archived', true) === '1';
        $hidden = get_post_meta($post_id, '_hide_from_feed', true) === '1';
        $no_random = get_post_meta($post_id, '_exclude_from_random', true) === '1';

        if ($archived) {
            $state = array('archive', 'В архиве');
        } elseif ($hidden) {
            $state = array('hidden', 'Скрыта');
        } else {
            $state = array('live', 'В ленте');
        }
        printf('<span class="hs-deck-state is-%s">%s</span>', esc_attr($state[0]), esc_html($state[1]));

        if ($archived) {
            return;
        }
        $random = $no_random ? 'без рандома' : ($hidden ? '' : 'в рандоме');
        if ($random !== '') {
            printf('<span class="hs-deck-cell-note">%s</span>', esc_html($random));
        }
    }

    private static function render_terms($post_id) {
        $first_line = array_filter(array(
            self::term_links($post_id, 'deck_class'),
            self::term_links($post_id, 'deck_mode'),
        ));
        $archetype = self::term_links($post_id, 'deck_archetype');

        if (!$first_line && $archetype === '') {
            self::render_empty();
            return;
        }
        if ($first_line) {
            // Term links are built and escaped in term_links().
            echo '<span class="hs-deck-cell-line">' . implode(' · ', $first_line) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        if ($archetype !== '') {
            echo '<span class="hs-deck-cell-line">' . $archetype . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
    }

    /**
     * The streamer from the deck card, linked to the list filtered by that streamer; the player
     * goes below when it is someone else. Both also live in the deck_streamer taxonomy.
     */
    private static function render_streamer($post_id) {
        $streamer = trim((string) get_post_meta($post_id, '_deck_streamer', true));
        $player = trim((string) get_post_meta($post_id, '_deck_player', true));
        $terms = self::terms($post_id, 'deck_streamer');

        if ($streamer === '' && $terms) {
            $streamer = $terms[0]->name;
        }
        if ($streamer === '') {
            self::render_empty();
            return;
        }

        echo '<span class="hs-deck-cell-line">' . self::name_link($streamer, $terms) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        if ($player !== '' && hs_mb_lower($player) !== hs_mb_lower($streamer)) {
            echo '<span class="hs-deck-cell-note">игрок ' . self::name_link($player, $terms) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
    }

    private static function render_stats($post_id) {
        $stats = HS_Decks_Manager::get_deck_stats($post_id);
        $copies = (int) get_post_meta($post_id, '_deck_copies', true);
        $likes = (int) get_post_meta($post_id, '_deck_likes', true);
        $dislikes = (int) get_post_meta($post_id, '_deck_dislikes', true);

        if (!$stats['has_stats'] && !$copies && !$likes && !$dislikes) {
            self::render_empty();
            return;
        }

        if ($stats['has_stats']) {
            $games = (int) $stats['games'];
            printf(
                '<span class="hs-deck-cell-line%1$s"><strong>%2$s</strong> %3$s · %4$s%%</span>',
                $games > 0 && $games < 10 ? ' is-low' : '',
                esc_html(number_format_i18n($games)),
                esc_html(self::plural($games, 'игра', 'игры', 'игр')),
                esc_html(number_format_i18n((float) $stats['winrate'], fmod((float) $stats['winrate'], 1.0) ? 1 : 0))
            );
            if ($stats['has_record']) {
                printf(
                    '<span class="hs-deck-cell-note">%s–%s</span>',
                    esc_html(number_format_i18n((int) $stats['wins'])),
                    esc_html(number_format_i18n((int) $stats['losses']))
                );
            }
        }
        if ($copies) {
            printf('<span class="hs-deck-cell-note">копий %s</span>', esc_html(number_format_i18n($copies)));
        }
        if ($likes || $dislikes) {
            printf(
                '<span class="hs-deck-cell-note">оценки +%s / −%s</span>',
                esc_html(number_format_i18n($likes)),
                esc_html(number_format_i18n($dislikes))
            );
        }
    }

    private static function render_shortcode($post_id) {
        $shortcode = '[hs_deck id="' . $post_id . '"]';
        printf(
            '<code class="hs-deck-shortcode">%1$s</code><button type="button" class="button-link hs-deck-copy hide-if-no-js" data-copy="%2$s">Копировать<span class="screen-reader-text"> шорткод колоды «%3$s»</span></button>',
            esc_html($shortcode),
            esc_attr($shortcode),
            esc_html(wp_strip_all_tags(get_the_title($post_id)))
        );
    }

    private static function render_empty() {
        echo '<span aria-hidden="true">—</span><span class="screen-reader-text">нет данных</span>';
    }

    /**
     * Core shows «Опубликовано» above every published deck; the post state already marks drafts,
     * so the line only stays for scheduled and unpublished decks.
     */
    public static function date_status($status, $post) {
        if ($post instanceof WP_Post && $post->post_type === self::POST_TYPE && $post->post_status === 'publish') {
            return '';
        }
        return $status;
    }

    /**
     * Under the date: when the deck was last changed (if later than published) and its author —
     * the former «Обновлено» and «Автор» columns.
     */
    public static function date_details($time, $post) {
        if (!$post instanceof WP_Post || $post->post_type !== self::POST_TYPE) {
            return $time;
        }

        $details = '';
        $published = (int) get_post_time('U', true, $post);
        $modified = (int) get_post_modified_time('U', true, $post);
        if ($post->post_status === 'publish' && $modified - $published > HOUR_IN_SECONDS) {
            $details .= '<span class="hs-deck-cell-note">обновлено ' . esc_html(get_post_modified_time('d.m.Y', false, $post)) . '</span>';
        }

        $author = get_userdata((int) $post->post_author);
        if ($author) {
            $name = $author->display_name !== '' ? $author->display_name : $author->user_login;
            $url = add_query_arg(array('post_type' => self::POST_TYPE, 'author' => (int) $post->post_author), admin_url('edit.php'));
            $details .= '<span class="hs-deck-cell-note"><a href="' . esc_url($url) . '">' . esc_html($name) . '</a></span>';
        }

        return $time . $details;
    }

    /**
     * Keeps the everyday actions in the row and folds the rest (cache, script manager, short link,
     * search checks…) into one «Ещё» disclosure, so the title cell stays one or two lines tall.
     */
    public static function compact_row_actions($actions, $post) {
        if (!$post instanceof WP_Post || $post->post_type !== self::POST_TYPE || !is_array($actions)) {
            return $actions;
        }

        $primary = array();
        $secondary = array();
        foreach ($actions as $key => $html) {
            if (in_array($key, self::PRIMARY_ACTIONS, true)) {
                $primary[$key] = $html;
            } else {
                $secondary[$key] = $html;
            }
        }
        if (!$secondary) {
            return $actions;
        }

        $menu_id = 'hs-deck-more-' . (int) $post->ID;
        $items = '';
        foreach ($secondary as $key => $html) {
            // Plugins return these links already escaped, as for core's row actions.
            $items .= '<span class="hs-deck-more__item ' . esc_attr((string) $key) . '">' . $html . '</span>';
        }

        $primary['hs_more'] = sprintf(
            '<span class="hs-deck-more"><button type="button" class="button-link hs-deck-more__toggle hide-if-no-js" aria-expanded="false" aria-controls="%1$s">Ещё<span class="screen-reader-text"> — действия с колодой «%2$s»</span></button><span class="hs-deck-more__menu" id="%1$s">%3$s</span></span>',
            esc_attr($menu_id),
            esc_html(wp_strip_all_tags(get_the_title($post))),
            $items
        );

        return $primary;
    }

    public static function enqueue_assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($hook !== 'edit.php' || !$screen || $screen->post_type !== self::POST_TYPE) {
            return;
        }
        $script = 'assets/js/hs-decks-list.js';
        wp_enqueue_script(
            'hs-decks-list',
            UNIFIED_HS_PLUGINS_URL . $script,
            array(),
            (string) filemtime(UNIFIED_HS_PLUGINS_DIR . $script),
            true
        );
    }

    /**
     * @return WP_Term[]
     */
    private static function terms($post_id, $taxonomy) {
        $terms = get_the_terms($post_id, $taxonomy);
        return is_array($terms) ? array_values($terms) : array();
    }

    /**
     * Links that filter the list by the term, as core's taxonomy columns do.
     */
    private static function term_links($post_id, $taxonomy) {
        $links = array();
        foreach (self::terms($post_id, $taxonomy) as $term) {
            $links[] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(self::filter_url($taxonomy, $term->slug)),
                esc_html(sanitize_term_field('name', $term->name, $term->term_id, $taxonomy, 'display'))
            );
        }
        return implode(', ', $links);
    }

    /**
     * @param WP_Term[] $terms
     */
    private static function name_link($name, array $terms) {
        foreach ($terms as $term) {
            if (hs_mb_lower($term->name) === hs_mb_lower($name)) {
                return sprintf('<a href="%s">%s</a>', esc_url(self::filter_url('deck_streamer', $term->slug)), esc_html($name));
            }
        }
        return esc_html($name);
    }

    private static function filter_url($taxonomy, $slug) {
        $taxonomy_object = get_taxonomy($taxonomy);
        $args = array('post_type' => self::POST_TYPE);
        if ($taxonomy_object && $taxonomy_object->query_var) {
            $args[$taxonomy_object->query_var] = $slug;
        } else {
            $args['taxonomy'] = $taxonomy;
            $args['term'] = $slug;
        }
        return add_query_arg($args, admin_url('edit.php'));
    }

    private static function plural($number, $one, $few, $many) {
        $mod100 = $number % 100;
        $mod10 = $number % 10;
        if ($mod100 >= 11 && $mod100 <= 14) {
            return $many;
        }
        if ($mod10 === 1) {
            return $one;
        }
        if ($mod10 >= 2 && $mod10 <= 4) {
            return $few;
        }
        return $many;
    }
}
