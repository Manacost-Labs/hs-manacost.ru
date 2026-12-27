<?php
/**
 * Поля карточки в редакторе и ресурсы админки.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Deck_Editor {
    private function register_admin_hooks() {
        add_action('add_meta_boxes', array($this, 'add_meta_boxes'));
        add_action('admin_menu', array($this, 'add_help_page'));
        add_action('admin_menu', array($this, 'add_about_page'));
        add_action('admin_menu', array($this, 'add_announcement_page'));
        add_action('admin_menu', array($this, 'add_layout_settings_page'));
        add_action('admin_menu', array($this, 'add_tags_manager_page'));
        add_action('admin_init', array($this, 'register_help_settings'));
        add_action('admin_init', array($this, 'register_plugin_settings'));
        add_action('admin_init', array($this, 'register_announcement_settings'));
        add_action('admin_init', array($this, 'register_layout_settings'));
        add_action('admin_init', array($this, 'force_flush_rewrite_rules'));
        add_filter('option_page_capability_hs_decks_help_settings', array($this, 'settings_capability'));
        add_filter('option_page_capability_hs_decks_plugin_settings', array($this, 'settings_capability'));
        add_filter('option_page_capability_hs_decks_announcement_settings', array($this, 'announcement_capability'));
        add_filter('option_page_capability_hs_decks_layout_settings', array($this, 'layout_capability'));
        add_filter('bulk_actions-edit-hs_deck', array($this, 'register_bulk_actions'));
        add_filter('handle_bulk_actions-edit-hs_deck', array($this, 'handle_bulk_actions'), 10, 3);
        add_action('restrict_manage_posts', array($this, 'render_bulk_term_controls'), 10, 2);
        add_action('admin_notices', array($this, 'bulk_action_admin_notice'));
        // Колонки «Списка колод» — includes/class-deck-list-table.php.
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('admin_post_hs_decks_flush_rewrite_rules', array($this, 'handle_flush_rewrite_rules'));
        add_filter('post_row_actions', array($this, 'add_archive_row_action'), 10, 2);
        add_action('admin_post_hs_deck_archive_toggle', array($this, 'handle_archive_row_action'));
    }

    public function add_meta_boxes() {
        add_meta_box(
            'deck_details',
            'Информация о колоде',
            array($this, 'render_meta_box'),
            'hs_deck',
            'normal',
            'high'
        );

    }

    public function render_meta_box($post) {
        wp_nonce_field('hs_deck_nonce', 'hs_deck_nonce');

        $deck_code = get_post_meta($post->ID, '_deck_code', true);
        $rank_proof = get_post_meta($post->ID, '_rank_proof', true);
        $custom_tags = get_post_meta($post->ID, '_custom_tags', true);
        $dust_cost = get_post_meta($post->ID, '_dust_cost', true);
        $deck_streamer = get_post_meta($post->ID, '_deck_streamer', true);
        $deck_player = get_post_meta($post->ID, '_deck_player', true);
        $deck_source_url = get_post_meta($post->ID, '_deck_source_url', true);
        $deck_games = get_post_meta($post->ID, '_deck_games', true);
        $deck_winrate = get_post_meta($post->ID, '_deck_winrate', true);
        $show_proof = get_post_meta($post->ID, '_show_proof_single', true);
        $hide_from_feed = get_post_meta($post->ID, '_hide_from_feed', true);
        // Для новых колод (auto-draft) по умолчанию включаем скрытие из ленты.
        // Существующие записи не затрагиваем — их значение читается как есть.
        if ($hide_from_feed === '' && isset($post->post_status) && $post->post_status === 'auto-draft') {
            $hide_from_feed = '1';
        }
        $use_feed_shortcode = get_post_meta($post->ID, '_use_feed_shortcode', true);
        $feed_shortcode = get_post_meta($post->ID, '_feed_shortcode', true);
        $show_all_class_modes = get_post_meta($post->ID, '_show_all_class_modes', true);
        $exclude_from_random = get_post_meta($post->ID, '_exclude_from_random', true);
        $archived = get_post_meta($post->ID, '_hs_deck_archived', true);
        $show_announcement_single = get_post_meta($post->ID, '_show_announcement_single', true);
        $likes = get_post_meta($post->ID, '_deck_likes', true) ?: 0;
        $dislikes = get_post_meta($post->ID, '_deck_dislikes', true) ?: 0;
        ?>
        <table class="form-table">
            <tr>
                <th><label>Шорткод для этой колоды</label></th>
                <td>
                    <input type="text" value='[hs_deck id="<?php echo $post->ID; ?>"]' readonly style="width:100%; background:#f0f0f0; padding:8px; border-radius:4px; font-family:monospace;">
                    <p class="description">Скопируйте этот шорткод для вставки колоды в статью или на страницу</p>
                </td>
            </tr>
            <tr>
                <th><label for="hide_from_feed">Не публиковать в ленту колод</label></th>
                <td>
                    <label>
                        <input type="checkbox" id="hide_from_feed" name="hide_from_feed" value="1" <?php checked($hide_from_feed, '1'); ?>>
                        Скрыть эту колоду из ленты всех колод
                    </label>
                    <p class="description">Если включено, колода не будет отображаться в шортkoде [hs_decks], но будет доступна через прямой шортkод [hs_deck]</p>
                </td>
            </tr>
            <tr>
                <th><label for="hs_deck_archived">Архив плагина</label></th>
                <td>
                    <label>
                        <input type="checkbox" id="hs_deck_archived" name="hs_deck_archived" value="1" <?php checked($archived, '1'); ?>>
                        Переместить колоду в архив
                    </label>
                    <p class="description">Архивные колоды не показываются в ленте, случайных подборках и публичном одиночном шорткоде. Редакторы могут восстановить их позже.</p>
                </td>
            </tr>
            <tr>
                <th><label for="show_proof_single">Показывать доказательство</label></th>
                <td>
                    <label>
                        <input type="checkbox" id="show_proof_single" name="show_proof_single" value="1" <?php checked($show_proof, '1'); ?>>
                        Показывать кнопку "Доказательство Легенды" в одиночном шортkoде
                    </label>
                    <p class="description">Если включено, кнопка доказательства будет отображаться при использовании шортkода [hs_deck]</p>
                </td>
            </tr>
            <tr>
                <th><label for="deck_code">Код колоды</label></th>
                <td>
                    <textarea id="deck_code" name="deck_code" rows="3" style="width:100%"><?php echo esc_textarea($deck_code); ?></textarea>
                    <p class="description">Вставьте код колоды из Hearthstone. При сохранении класс и режим будут заполнены автоматически из deckstring.</p>
                </td>
            </tr>
            <tr>
                <th><label for="dust_cost">Стоимость в пыли</label></th>
                <td>
                    <input type="number" id="dust_cost" name="dust_cost" value="<?php echo esc_attr($dust_cost); ?>" min="0" step="20" style="width:200px;">
                    <p class="description">Укажите стоимость колоды в пыли (например: 3200, 8000, 12400)</p>
                </td>
            </tr>
            <tr>
                <th><label for="deck_games">Количество игр</label></th>
                <td>
                    <input type="number" id="deck_games" name="deck_games" value="<?php echo esc_attr($deck_games); ?>" min="0" step="1" style="width:200px;">
                    <p class="description">Общее число сыгранных игр. Если оставить пустым, плагин попробует посчитать игры из побед и поражений.</p>
                </td>
            </tr>
            <tr>
                <th><label for="deck_winrate">Winrate (%)</label></th>
                <td>
                    <input type="number" id="deck_winrate" name="deck_winrate" value="<?php echo esc_attr($deck_winrate); ?>" min="0" max="100" step="0.1" style="width:200px;">
                    <p class="description">Процент побед от 0 до 100. Если оставить пустым, плагин посчитает winrate из побед и поражений.</p>
                </td>
            </tr>
            <tr>
                <th><label for="custom_tags">Теги (через запятую)</label></th>
                <td>
                    <input type="text" id="custom_tags" name="custom_tags" value="<?php echo esc_attr($custom_tags); ?>" style="width:100%">
                    <p class="description">Например: агро, контроль, комбо, бюджетная, мета</p>
                </td>
            </tr>
            <tr>
                <th><label for="deck_streamer">Стример / автор</label></th>
                <td>
                    <input type="text" id="deck_streamer" name="deck_streamer" value="<?php echo esc_attr($deck_streamer); ?>" style="width:100%">
                    <p class="description">Имя стримера, автора сборки или канала-источника.</p>
                </td>
            </tr>
            <tr>
                <th><label for="deck_player">Игрок</label></th>
                <td>
                    <input type="text" id="deck_player" name="deck_player" value="<?php echo esc_attr($deck_player); ?>" style="width:100%">
                    <p class="description">Ник игрока, если отличается от автора или стримера.</p>
                </td>
            </tr>
            <tr>
                <th><label for="deck_source_url">Ссылка на источник</label></th>
                <td>
                    <input type="url" id="deck_source_url" name="deck_source_url" value="<?php echo esc_attr($deck_source_url); ?>" style="width:100%" placeholder="https://">
                    <p class="description">Опциональная ссылка на пост, видео, твит или страницу с колодой.</p>
                </td>
            </tr>
            <tr>
                <th><label for="rank_proof">Доказательство ранга</label></th>
                <td>
                    <?php if ($rank_proof): ?>
                        <img src="<?php echo esc_url($rank_proof); ?>" style="max-width:300px;display:block;margin-bottom:10px;">
                    <?php endif; ?>
                    <input type="text" id="rank_proof" name="rank_proof" value="<?php echo esc_attr($rank_proof); ?>" style="width:70%">
                    <button type="button" class="button" id="upload_rank_proof">Загрузить изображение</button>
                    <p class="description">Загрузите скриншот доказательства ранга</p>
                </td>
            </tr>
            <tr>
                <th><label for="use_feed_shortcode">Шорткод вместо карточки</label></th>
                <td>
                    <label style="display:block;margin-bottom:8px;">
                        <input type="checkbox" id="use_feed_shortcode" name="use_feed_shortcode" value="1" <?php checked($use_feed_shortcode, '1'); ?>>
                        В ленте колод выводить шорткод вместо карточки этой колоды
                    </label>
                    <textarea id="feed_shortcode" name="feed_shortcode" rows="4" style="width:100%;" placeholder="[my_shortcode]"><?php echo esc_textarea($feed_shortcode); ?></textarea>
                    <p class="description">Содержимое будет обработано как шорткод и показано только в шорткоде [hs_decks]. В одиночной странице колоды карточка останется стандартной.</p>
                </td>
            </tr>
            <tr>
                <th><label for="show_all_class_modes">Отображение во всех классах/режимах</label></th>
                <td>
                    <label>
                        <input type="checkbox" id="show_all_class_modes" name="show_all_class_modes" value="1" <?php checked($show_all_class_modes, '1'); ?>>
                        Показывать эту колоду при выборе любого класса и режима в фильтрах
                    </label>
                    <p class="description">Полезно для общих гайдов: колода будет попадать во все фильтры без привязки к конкретному классу и режиму.</p>
                </td>
            </tr>
            <tr>
                <th><label for="exclude_from_random">Исключить из случайных подборок</label></th>
                <td>
                    <label>
                        <input type="checkbox" id="exclude_from_random" name="exclude_from_random" value="1" <?php checked($exclude_from_random, '1'); ?>>
                        Не показывать эту колоду в шорткодах с параметром random_row и [hs_decks_random]
                    </label>
                    <p class="description">Колода останется в основной ленте [hs_decks], но не попадёт в виджеты со случайными колодами.</p>
                </td>
            </tr>
            <tr>
                <th><label for="show_announcement_single">Показывать объявление в шорткоде колоды</label></th>
                <td>
                    <label>
                        <input type="checkbox" id="show_announcement_single" name="show_announcement_single" value="1" <?php checked($show_announcement_single, '1'); ?>>
                        Отображать глобальное объявление в [hs_deck id="..."] и на странице записи
                    </label>
                    <p class="description">По умолчанию объявление показывается только в основной ленте. Отметьте, если нужно показать его для этой колоды отдельно.</p>
                </td>
            </tr>
            <tr>
                <th>Голосование</th>
                <td>
                    <p>👍 Лайков: <strong><?php echo esc_html($likes); ?></strong> | 👎 Дизлайков: <strong><?php echo esc_html($dislikes); ?></strong></p>
                </td>
            </tr>
        </table>

        <script>
        jQuery(document).ready(function($){
            var mediaUploader;
            $('#upload_rank_proof').click(function(e) {
                e.preventDefault();
                if (mediaUploader) {
                    mediaUploader.open();
                    return;
                }
                mediaUploader = wp.media({
                    title: 'Выберите изображение',
                    button: { text: 'Использовать это изображение' },
                    multiple: false
                });
                mediaUploader.on('select', function() {
                    var attachment = mediaUploader.state().get('selection').first().toJSON();
                    $('#rank_proof').val(attachment.url);
                });
                mediaUploader.open();
            });
        });
        </script>
        <?php
    }

    /**
     * Подключение скриптов для админки
     */
    public function enqueue_admin_scripts($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== 'hs_deck') {
            return;
        }

        // The file's own mtime busts browser caches when the admin styles change.
        $css = 'assets/css/hs-decks-admin.css';
        wp_enqueue_style(
            'hs-decks-admin',
            UNIFIED_HS_PLUGINS_URL . $css,
            array(),
            (string) filemtime(UNIFIED_HS_PLUGINS_DIR . $css)
        );

        if ($hook === 'post.php' || $hook === 'post-new.php') {
            wp_enqueue_media();
            // В админке WordPress ajaxurl доступен автоматически, но на всякий случай добавляем
            wp_add_inline_script('jquery', 'var ajaxurl = ajaxurl || "' . admin_url('admin-ajax.php') . '";', 'before');
        }
    }
}
