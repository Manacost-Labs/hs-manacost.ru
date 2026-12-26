<?php
/**
 * Массовое редактирование, архив и управление метками колод.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Admin_Actions {
    public function register_bulk_actions($bulk_actions) {
        $bulk_actions['generate_shortcode'] = 'Сформировать шорткод группы';
        $bulk_actions['hs_hide_from_feed'] = 'Скрыть из ленты';
        $bulk_actions['hs_show_in_feed'] = 'Показать в ленте';
        $bulk_actions['hs_exclude_from_random'] = 'Исключить из рандома';
        $bulk_actions['hs_include_in_random'] = 'Вернуть в рандом';
        $bulk_actions['hs_archive_deck'] = 'Переместить в архив';
        $bulk_actions['hs_restore_deck'] = 'Восстановить из архива';
        $bulk_actions['hs_assign_class'] = 'Назначить класс';
        $bulk_actions['hs_assign_mode'] = 'Назначить режим';
        return $bulk_actions;
    }

    public function add_archive_row_action($actions, $post) {
        if (!$post || $post->post_type !== 'hs_deck' || !current_user_can('edit_post', $post->ID)) {
            return $actions;
        }

        $archived = get_post_meta($post->ID, '_hs_deck_archived', true) === '1';
        $target_value = $archived ? '0' : '1';
        $label = $archived ? 'Восстановить' : 'В архив';
        $action_key = $archived ? 'hs_restore_deck' : 'hs_archive_deck';
        $url = add_query_arg(array(
            'action' => 'hs_deck_archive_toggle',
            'deck_id' => $post->ID,
            'archive' => $target_value,
        ), admin_url('admin-post.php'));

        $actions[$action_key] = sprintf(
            '<a href="%s">%s</a>',
            esc_url(wp_nonce_url($url, 'hs_deck_archive_toggle_' . $post->ID)),
            esc_html($label)
        );

        return $actions;
    }

    public function handle_archive_row_action() {
        $post_id = isset($_GET['deck_id']) ? absint($_GET['deck_id']) : 0;
        if (!$post_id || get_post_type($post_id) !== 'hs_deck') {
            wp_die('Колода не найдена.');
        }

        check_admin_referer('hs_deck_archive_toggle_' . $post_id);

        if (!current_user_can('edit_post', $post_id)) {
            wp_die('Недостаточно прав для изменения этой колоды.');
        }

        $archive = isset($_GET['archive']) && (string) wp_unslash($_GET['archive']) === '1';
        $old_value = get_post_meta($post_id, '_hs_deck_archived', true);
        update_post_meta($post_id, '_hs_deck_archived', $archive ? '1' : '0');

        $updated = (string) $old_value !== ($archive ? '1' : '0') ? 1 : 0;
        if ($updated) {
            $this->bump_decks_cache_version($post_id);
        }

        $redirect_to = wp_get_referer();
        if (!$redirect_to) {
            $redirect_to = admin_url('edit.php?post_type=hs_deck');
        }

        wp_safe_redirect(add_query_arg(array(
            'hs_decks_bulk_action' => $archive ? 'hs_archive_deck' : 'hs_restore_deck',
            'hs_decks_bulk_updated' => $updated,
        ), $redirect_to));
        exit;
    }

    public function render_bulk_term_controls($post_type, $which = 'top') {
        if ($post_type !== 'hs_deck' || $which !== 'top') {
            return;
        }
        if (!current_user_can(Unified_HS_Capabilities::CAP_ASSIGN_TERMS)) {
            return;
        }

        $classes = get_terms(array(
            'taxonomy' => 'deck_class',
            'hide_empty' => false,
        ));
        $modes = get_terms(array(
            'taxonomy' => 'deck_mode',
            'hide_empty' => false,
        ));
        if (is_wp_error($classes)) {
            $classes = array();
        }
        if (is_wp_error($modes)) {
            $modes = array();
        }
        ?>
        <select name="hs_decks_bulk_class" id="hs-decks-bulk-class">
            <option value="">Класс для назначения</option>
            <?php foreach ($classes as $term): ?>
                <option value="<?php echo esc_attr($term->term_id); ?>"><?php echo esc_html($term->name); ?></option>
            <?php endforeach; ?>
        </select>
        <select name="hs_decks_bulk_mode" id="hs-decks-bulk-mode">
            <option value="">Режим для назначения</option>
            <?php foreach ($modes as $term): ?>
                <option value="<?php echo esc_attr($term->term_id); ?>"><?php echo esc_html($term->name); ?></option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    public function handle_bulk_actions($redirect_to, $action, $post_ids) {
        $supported_actions = array(
            'generate_shortcode',
            'hs_hide_from_feed',
            'hs_show_in_feed',
            'hs_exclude_from_random',
            'hs_include_in_random',
            'hs_archive_deck',
            'hs_restore_deck',
            'hs_assign_class',
            'hs_assign_mode',
        );

        if (!in_array($action, $supported_actions, true)) {
            return $redirect_to;
        }

        if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_DECKS)) {
            return $redirect_to;
        }

        $post_ids = array_values(array_filter(array_map('absint', (array) $post_ids)));

        if ($action === 'generate_shortcode') {
            $shortcode = '[hs_deck_group ids="' . implode(',', $post_ids) . '"]';
            $redirect_to = add_query_arg('bulk_shortcode_generated', urlencode($shortcode), $redirect_to);
            return $redirect_to;
        }

        $updated = 0;
        $error = '';

        if ($action === 'hs_assign_class' || $action === 'hs_assign_mode') {
            if (!current_user_can(Unified_HS_Capabilities::CAP_ASSIGN_TERMS)) {
                return add_query_arg('hs_decks_bulk_error', 'terms_capability', $redirect_to);
            }

            $taxonomy = $action === 'hs_assign_class' ? 'deck_class' : 'deck_mode';
            $request_key = $action === 'hs_assign_class' ? 'hs_decks_bulk_class' : 'hs_decks_bulk_mode';
            $term_id = isset($_REQUEST[$request_key]) ? absint($_REQUEST[$request_key]) : 0;
            $term = $term_id ? get_term($term_id, $taxonomy) : null;

            if (!$term_id || !$term || is_wp_error($term)) {
                $error = $action === 'hs_assign_class' ? 'missing_class' : 'missing_mode';
            } else {
                foreach ($post_ids as $post_id) {
                    if (get_post_type($post_id) !== 'hs_deck' || !current_user_can('edit_post', $post_id)) {
                        continue;
                    }
                    $result = wp_set_object_terms($post_id, array($term_id), $taxonomy, false);
                    if (!is_wp_error($result)) {
                        $updated++;
                    }
                }
            }
        } else {
            $meta_map = array(
                'hs_hide_from_feed' => array('_hide_from_feed', '1'),
                'hs_show_in_feed' => array('_hide_from_feed', '0'),
                'hs_exclude_from_random' => array('_exclude_from_random', '1'),
                'hs_include_in_random' => array('_exclude_from_random', '0'),
                'hs_archive_deck' => array('_hs_deck_archived', '1'),
                'hs_restore_deck' => array('_hs_deck_archived', '0'),
            );
            list($meta_key, $meta_value) = $meta_map[$action];

            foreach ($post_ids as $post_id) {
                if (get_post_type($post_id) !== 'hs_deck' || !current_user_can('edit_post', $post_id)) {
                    continue;
                }
                $old_value = get_post_meta($post_id, $meta_key, true);
                update_post_meta($post_id, $meta_key, $meta_value);
                if ((string) $old_value !== (string) $meta_value) {
                    $updated++;
                }
            }
        }

        if ($updated > 0) {
            $this->bump_decks_cache_version();
        }

        if ($error !== '') {
            $redirect_to = add_query_arg('hs_decks_bulk_error', $error, $redirect_to);
        } else {
            $redirect_to = add_query_arg(array(
                'hs_decks_bulk_action' => $action,
                'hs_decks_bulk_updated' => $updated,
            ), $redirect_to);
        }

        return $redirect_to;
    }

    public function bulk_action_admin_notice() {
        // Только админы, которые редактируют колоды, могут видеть это уведомление.
        if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_DECKS)) {
            return;
        }

        if (!empty($_REQUEST['hs_decks_bulk_error'])) {
            $error = sanitize_key(wp_unslash($_REQUEST['hs_decks_bulk_error']));
            $messages = array(
                'missing_class' => 'Выберите класс в выпадающем списке перед массовым действием.',
                'missing_mode' => 'Выберите режим в выпадающем списке перед массовым действием.',
                'terms_capability' => 'Недостаточно прав для назначения классов или режимов.',
            );
            $message = isset($messages[$error]) ? $messages[$error] : 'Массовое действие не выполнено.';
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }

        if (isset($_REQUEST['hs_decks_bulk_updated'], $_REQUEST['hs_decks_bulk_action'])) {
            $updated = absint($_REQUEST['hs_decks_bulk_updated']);
            $action = sanitize_key(wp_unslash($_REQUEST['hs_decks_bulk_action']));
            $labels = array(
                'hs_hide_from_feed' => 'скрыто из ленты',
                'hs_show_in_feed' => 'показано в ленте',
                'hs_exclude_from_random' => 'исключено из рандома',
                'hs_include_in_random' => 'возвращено в рандом',
                'hs_archive_deck' => 'перемещено в архив',
                'hs_restore_deck' => 'восстановлено из архива',
                'hs_assign_class' => 'получило новый класс',
                'hs_assign_mode' => 'получило новый режим',
            );
            if (isset($labels[$action])) {
                printf(
                    '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                    esc_html(sprintf('Колод обработано: %d, действие: %s.', $updated, $labels[$action]))
                );
            }
        }

        if (empty($_REQUEST['bulk_shortcode_generated'])) {
            return;
        }

        // Раскодируем + снимаем magic quotes + санитизируем как обычный текст.
        $raw = wp_unslash($_REQUEST['bulk_shortcode_generated']);
        $raw = is_string($raw) ? urldecode($raw) : '';
        $raw = sanitize_text_field($raw);

        // Жёсткий allow-list: показываем уведомление ТОЛЬКО для нашего шорткода.
        // Любая другая строка (XSS-payload, чужой шорткод) игнорируется.
        if (!preg_match('/^\[hs_deck_group ids="[\d,]+"(?: columns="[\d]+")?\]$/', $raw)) {
            return;
        }
        ?>
        <div class="notice notice-success is-dismissible">
            <p><strong><?php esc_html_e('Шорткод группы колод сформирован!', 'unified-hs-plugins'); ?></strong></p>
            <p><?php esc_html_e('Скопируйте шорткод ниже:', 'unified-hs-plugins'); ?></p>
            <input type="text" readonly value="<?php echo esc_attr($raw); ?>" style="width:100%; padding:8px; font-family:monospace; background:#f0f0f0;" onclick="this.select();">
        </div>
        <?php
    }

    public function render_tags_manager_page() {
        if (!current_user_can(Unified_HS_Capabilities::CAP_MANAGE_TAGS)) {
            wp_die(esc_html__('Недостаточно прав', 'unified-hs-plugins'));
        }

        $message = '';
        $tags_data = $this->get_all_custom_tags_with_counts();

        if (!empty($_POST['hs_decks_manage_tags_action'])) {
            check_admin_referer('hs_decks_manage_tags');
            $action = sanitize_text_field(wp_unslash($_POST['hs_decks_manage_tags_action']));
            $selected_tag = isset($_POST['hs_decks_selected_tag']) ? sanitize_text_field(wp_unslash($_POST['hs_decks_selected_tag'])) : '';

            if ($action === 'delete_tag' && !empty($selected_tag)) {
                $affected = $this->remove_tag_from_all_decks($selected_tag);
                $message = sprintf('Тег "%s" удалён из %d колод.', esc_html($selected_tag), $affected);
                $tags_data = $this->get_all_custom_tags_with_counts();
            } elseif ($action === 'normalize_tags') {
                $affected = $this->normalize_tags_for_all_decks();
                $message = sprintf('Теги нормализованы в %d колодах: дубли убраны, разделители приведены к запятым.', $affected);
                $tags_data = $this->get_all_custom_tags_with_counts();
            }
        }

        ?>
        <div class="wrap">
            <h1>Управление тегами колод</h1>
            <p>Теги берутся из поля «Теги» у каждой колоды и хранятся как текст. Здесь вы можете удалить любой тег сразу из всех колод.</p>

            <form method="post" style="margin:16px 0 20px;">
                <?php wp_nonce_field('hs_decks_manage_tags'); ?>
                <input type="hidden" name="hs_decks_manage_tags_action" value="normalize_tags">
                <?php submit_button('Убрать дубли тегов во всех колодах', 'secondary', 'submit', false); ?>
            </form>

            <?php if ($message): ?>
            <div class="notice notice-success is-dismissible">
                <p><?php echo esc_html($message); ?></p>
            </div>
            <?php endif; ?>

            <?php if (empty($tags_data)): ?>
                <p>Теги не найдены.</p>
            <?php else: ?>
                <form method="post">
                    <?php wp_nonce_field('hs_decks_manage_tags'); ?>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><label for="hs_decks_selected_tag">Выберите тег</label></th>
                            <td>
                                <select id="hs_decks_selected_tag" name="hs_decks_selected_tag" style="min-width:250px;">
                                    <option value="">— Выберите тег —</option>
                                    <?php foreach ($tags_data as $tag => $count): ?>
                                        <option value="<?php echo esc_attr($tag); ?>"><?php echo esc_html($tag); ?> (<?php echo intval($count); ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">В скобках указано количество колод, в которых есть тег.</p>
                            </td>
                        </tr>
                    </table>
                    <input type="hidden" name="hs_decks_manage_tags_action" value="delete_tag">
                    <?php submit_button('Удалить тег из всех колод', 'delete'); ?>
                </form>

                <h2>Список тегов</h2>
                <table class="widefat striped" style="max-width:600px;">
                    <thead>
                        <tr>
                            <th>Тег</th>
                            <th>Кол-во колод</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tags_data as $tag => $count): ?>
                        <tr>
                            <td><?php echo esc_html($tag); ?></td>
                            <td><?php echo intval($count); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    private function get_all_custom_tags_with_counts() {
        $tags = array();

        $this->for_each_deck_id_batch(function($deck_ids) use (&$tags) {
            update_meta_cache('post', $deck_ids);

            foreach ($deck_ids as $deck_id) {
                $raw_tags = get_post_meta($deck_id, '_custom_tags', true);
                if (!$raw_tags) {
                    continue;
                }
                $tags_array = self::custom_tags_to_array($raw_tags);
                foreach ($tags_array as $tag) {
                    if (empty($tag)) continue;
                    $tags[$tag] = isset($tags[$tag]) ? $tags[$tag] + 1 : 1;
                }
            }
        });

        ksort($tags, SORT_NATURAL | SORT_FLAG_CASE);
        return $tags;
    }

    private function remove_tag_from_all_decks($tag_to_remove) {
        $removed = 0;
        $target = hs_mb_lower($tag_to_remove);

        $this->for_each_deck_id_batch(function($deck_ids) use (&$removed, $target) {
            update_meta_cache('post', $deck_ids);

            foreach ($deck_ids as $deck_id) {
                $raw_tags = get_post_meta($deck_id, '_custom_tags', true);
                if (!$raw_tags) {
                    continue;
                }
                $tags_array = self::custom_tags_to_array($raw_tags);
                $new_tags = array();
                $changed = false;

                foreach ($tags_array as $tag) {
                    if (hs_mb_lower($tag) === $target) {
                        $changed = true;
                        continue;
                    }
                    $new_tags[] = $tag;
                }

                if ($changed) {
                    $removed++;
                    update_post_meta($deck_id, '_custom_tags', self::normalize_custom_tags($new_tags));
                }
            }
        });

        return $removed;
    }

    private function normalize_tags_for_all_decks() {
        $updated = 0;

        $this->for_each_deck_id_batch(function($deck_ids) use (&$updated) {
            update_meta_cache('post', $deck_ids);

            foreach ($deck_ids as $deck_id) {
                $raw_tags = get_post_meta($deck_id, '_custom_tags', true);
                $normalized = self::normalize_custom_tags($raw_tags);
                if ((string) $raw_tags !== $normalized) {
                    update_post_meta($deck_id, '_custom_tags', $normalized);
                    $updated++;
                }
            }
        });

        return $updated;
    }

    private function for_each_deck_id_batch($callback, $batch_size = 500) {
        $batch_size = max(1, min(1000, (int) $batch_size));
        $paged = 1;

        do {
            $deck_ids = get_posts(array(
                'post_type' => 'hs_deck',
                'posts_per_page' => $batch_size,
                'paged' => $paged,
                'fields' => 'ids',
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
                'ignore_sticky_posts' => true,
            ));

            if (empty($deck_ids)) {
                break;
            }

            call_user_func($callback, $deck_ids);
            $paged++;
        } while (count($deck_ids) === $batch_size);
    }
}
