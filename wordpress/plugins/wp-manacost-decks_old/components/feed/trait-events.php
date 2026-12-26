<?php
/**
 * Учёт копирования кода и событий ленты, ограничение повторных запросов.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Feed_Events {
    public function track_copy() {
        check_ajax_referer('hs_decks_nonce', 'nonce');

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        if (!$post_id || get_post_type($post_id) !== 'hs_deck') {
            wp_send_json_error(array('message' => 'Колода не найдена'));
            return;
        }

        // Анти-флуд: один копир от одного клиента не чаще раза в минуту.
        $voter_id = $this->get_voter_id();
        $lock_key = 'hs_copied_' . $post_id . '_' . $voter_id;
        if (!$this->acquire_event_lock($lock_key, MINUTE_IN_SECONDS)) {
            wp_send_json_success(); // молчаливо ок — пользователь уже зачёлся
            return;
        }

        $copies = (int) get_post_meta($post_id, '_deck_copies', true);
        update_post_meta($post_id, '_deck_copies', $copies + 1);
        if (class_exists('Unified_HS_Deck_Copy_Events')) {
            Unified_HS_Deck_Copy_Events::record($post_id);
        }
        if (class_exists('Unified_HS_Deck_Events')) {
            Unified_HS_Deck_Events::record($post_id, Unified_HS_Deck_Events::EVENT_DECK_COPY, array(), 'copy_button');
        }

        wp_send_json_success();
    }

    public function track_event() {
        check_ajax_referer('hs_decks_nonce', 'nonce');

        if (!class_exists('Unified_HS_Deck_Events')) {
            wp_send_json_success();
            return;
        }

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $event_type = isset($_POST['event_type']) ? sanitize_key(wp_unslash($_POST['event_type'])) : '';
        $source = isset($_POST['source']) ? sanitize_text_field(wp_unslash($_POST['source'])) : 'frontend';
        $context = array();

        if (isset($_POST['context']) && is_array($_POST['context'])) {
            foreach ($_POST['context'] as $key => $value) {
                $context[sanitize_key((string) $key)] = is_array($value)
                    ? array_map('sanitize_text_field', array_map('strval', $value))
                    : sanitize_text_field((string) wp_unslash($value));
            }
        }

        if ($event_type === Unified_HS_Deck_Events::EVENT_DECK_VIEW && isset($_POST['post_ids']) && is_array($_POST['post_ids'])) {
            $post_ids = array();
            foreach ((array) wp_unslash($_POST['post_ids']) as $batch_post_id) {
                $batch_post_id = absint($batch_post_id);
                if ($batch_post_id) {
                    $post_ids[] = $batch_post_id;
                }
            }
            $post_ids = array_slice(array_values(array_unique($post_ids)), 0, 30);
            $unlocked_ids = array();
            $voter_id = $this->get_voter_id();

            foreach ($post_ids as $batch_post_id) {
                $lock_key = 'hs_viewed_' . $batch_post_id . '_' . $voter_id;
                if (!$this->acquire_event_lock($lock_key, HOUR_IN_SECONDS)) {
                    continue;
                }
                $unlocked_ids[] = $batch_post_id;
            }

            $batch_result = Unified_HS_Deck_Events::record_batch($unlocked_ids, $event_type, $context, $source);
            if ($batch_result === false) {
                // Сохраняем прежнее поведение, если multi-row INSERT недоступен.
                $recorded = 0;
                foreach ($unlocked_ids as $batch_post_id) {
                    if (Unified_HS_Deck_Events::record($batch_post_id, $event_type, $context, $source)) {
                        $recorded++;
                    }
                }
            } else {
                $recorded = (int) $batch_result;
            }

            wp_send_json_success(array('recorded' => $recorded));
            return;
        }

        if ($event_type === Unified_HS_Deck_Events::EVENT_DECK_VIEW && $post_id) {
            $lock_key = 'hs_viewed_' . $post_id . '_' . $this->get_voter_id();
            if (!$this->acquire_event_lock($lock_key, HOUR_IN_SECONDS)) {
                wp_send_json_success();
                return;
            }
        }

        Unified_HS_Deck_Events::record($post_id, $event_type, $context, $source);
        wp_send_json_success();
    }

    /**
     * Атомарная дедупликация событий через Redis object cache (без лишних записей в wp_options).
     */
    private function acquire_event_lock($lock_key, $ttl) {
        $lock_key = (string) $lock_key;
        $ttl = max(1, (int) $ttl);
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache() && function_exists('wp_cache_add')) {
            return (bool) wp_cache_add($lock_key, 1, 'hs_decks_locks', $ttl);
        }

        if (get_transient($lock_key)) {
            return false;
        }
        set_transient($lock_key, 1, $ttl);
        return true;
    }

    /**
     * Стабильный идентификатор посетителя для serverside rate-limit / lock.
     * Для залогиненных — user_id; для гостей — хеш IP+UA (короткий, безопасный).
     */
    private function get_voter_id() {
        if (is_user_logged_in()) {
            return 'u' . get_current_user_id();
        }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
        return 'g' . substr(md5($ip . '|' . $ua), 0, 12);
    }
}
