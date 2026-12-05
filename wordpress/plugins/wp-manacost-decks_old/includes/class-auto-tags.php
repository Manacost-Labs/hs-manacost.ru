<?php
/**
 * Автоматические теги колоды: стиль игры и особенности, как их ставит редакция.
 *
 * Теги выводятся только из данных самой колоды, без сети:
 *  - ключевые слова названия и архетипа на русском и английском
 *    («Рено Маг» → рено, «OTK Paladin» → отк и комбо, «Control Warrior» → контроль);
 *  - состав: колода из 30+ карт по одной копии — рено (хайлендер);
 *  - цена: до BUDGET_DUST пыли — бюджетная.
 * Результат хранится в `_deck_auto_tags` отдельно от ручных `_custom_tags`:
 * редакторские теги не меняются, а пересчёт не возвращает удалённое вручную.
 * В фильтр и в карточку попадает объединение обоих списков.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Unified_HS_Auto_Tags {
    const META_KEY = '_deck_auto_tags';
    const BUDGET_DUST = 7000;
    const SINGLETON_MIN_CARDS = 30;

    /**
     * Тег → шаблон по названию и архетипам (нижний регистр, «ё» → «е»).
     * Порядок задаёт порядок тегов в карточке.
     */
    const RULES = array(
        'агро' => '(?<!\p{L})(?:aggro|агро|face|фейс)(?!\p{L})|(?<!\p{L})(?:pirate|пират)',
        'темп' => '(?<!\p{L})(?:tempo|темпо?|midrange|мидрей?н?дж)(?!\p{L})',
        'контроль' => '(?<!\p{L})(?:control|контрол|контоль)',
        'комбо' => '(?<!\p{L})(?:combo|комбо|miracle|миракл)(?!\p{L})',
        'отк' => '(?<!\p{L})(?:otk|отк)(?!\p{L})',
        'рено' => '(?<!\p{L})(?:reno|highlander|рено|хайлендер)(?!\p{L})',
        'квестлайн' => 'questline|квестлайн',
        'квест' => '(?<!\p{L})(?:quest|квест)(?!\p{L})',
        'милл' => '(?<!\p{L})(?:mill|милл)(?!\p{L})',
        'биг' => '(?<!\p{L})(?:big|биг)(?!\p{L})',
        'драконы' => '(?<!\p{L})(?:dragon|дракон)',
        "меха'ктун" => "mecha'?thun|меха'?ктун",
        'на силе героя' => 'hero power|сил\p{L}* героя',
        'хрипы' => '(?<!\p{L})(?:deathrattle|хрип)',
        'протосс' => 'protoss|протосс',
        'зерг' => '(?<!\p{L})(?:zerg|зерг)',
        'терран' => 'terran|терран',
        'звездолет' => 'starship|звездолет',
    );

    /** Тег, который тянет за собой другой: ОТК-колода всегда комбо. */
    const IMPLIES = array(
        'отк' => 'комбо',
    );

    public static function init() {
        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            WP_CLI::add_command('hs-decks auto-tags', array(__CLASS__, 'cli_backfill'));
        }
    }

    /**
     * Теги для набора данных колоды (чистая функция, удобна для тестов).
     *
     * @param string   $title      Название колоды.
     * @param string[] $archetypes Имена архетипов.
     * @param int      $dust       Стоимость в пыли; 0 — неизвестна.
     * @param string   $deck_code  Код колоды.
     * @return string[]
     */
    public static function tags_for($title, array $archetypes, $dust, $deck_code) {
        $text = self::normalize(implode(' ', array_merge(array((string) $title), $archetypes)));
        $tags = array();
        foreach (self::RULES as $tag => $pattern) {
            if ($text !== '' && preg_match('/' . $pattern . '/u', $text)) {
                $tags[$tag] = true;
            }
        }
        foreach (self::IMPLIES as $tag => $implied) {
            if (isset($tags[$tag])) {
                $tags[$implied] = true;
            }
        }
        if (self::is_singleton_deck($deck_code)) {
            $tags['рено'] = true;
        }

        $ordered = array();
        foreach (array_keys(self::RULES) as $tag) {
            if (isset($tags[$tag])) {
                $ordered[] = $tag;
            }
        }
        $dust = (int) $dust;
        if ($dust > 0 && $dust <= self::BUDGET_DUST) {
            $ordered[] = 'бюджетная';
        }

        return $ordered;
    }

    /**
     * Пересчитывает и сохраняет автотеги колоды.
     *
     * @return string[] Текущие автотеги.
     */
    public static function refresh_post($post_id) {
        $post_id = absint($post_id);
        if (!$post_id || get_post_type($post_id) !== 'hs_deck') {
            return array();
        }

        $tags = self::compute_post($post_id);
        $stored = implode(', ', $tags);
        if ((string) get_post_meta($post_id, self::META_KEY, true) !== $stored) {
            if ($stored === '') {
                delete_post_meta($post_id, self::META_KEY);
            } else {
                update_post_meta($post_id, self::META_KEY, $stored);
            }
        }

        return $tags;
    }

    /** @return string[] */
    public static function compute_post($post_id) {
        $archetypes = array();
        $terms = get_the_terms($post_id, 'deck_archetype');
        if (is_array($terms)) {
            foreach ($terms as $term) {
                $archetypes[] = (string) $term->name;
            }
        }

        return self::tags_for(
            get_the_title($post_id),
            $archetypes,
            (int) get_post_meta($post_id, '_dust_cost', true),
            (string) get_post_meta($post_id, '_deck_code', true)
        );
    }

    /** @return string[] Сохранённые автотеги колоды. */
    public static function stored_tags($post_id) {
        $raw = (string) get_post_meta(absint($post_id), self::META_KEY, true);
        return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }

    /**
     * Ручные теги плюс автотеги без повторов (без учёта регистра), ручные первыми.
     *
     * @param string[] $manual
     * @param string[] $auto
     * @return string[]
     */
    public static function merge(array $manual, array $auto) {
        $seen = array();
        $merged = array();
        foreach (array_merge($manual, $auto) as $tag) {
            $tag = trim((string) $tag);
            $key = self::normalize($tag);
            if ($tag === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $tag;
        }

        return $merged;
    }

    /**
     * WP-CLI: проставить автотеги существующим колодам.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Только посчитать, ничего не записывать.
     *
     * [--batch=<number>]
     * : Колод за проход (по умолчанию 200).
     */
    public static function cli_backfill($args, $assoc_args) {
        unset($args);
        $dry_run = !empty($assoc_args['dry-run']);
        $batch = max(1, min(1000, absint(isset($assoc_args['batch']) ? $assoc_args['batch'] : 200)));
        $totals = array('decks' => 0, 'tagged' => 0, 'changed' => 0, 'tags' => array());
        $last_id = 0;

        global $wpdb;
        do {
            $ids = array_map('absint', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_type = 'hs_deck'
                   AND post_status IN ('publish', 'private', 'draft', 'pending', 'future')
                   AND ID > %d
                 ORDER BY ID ASC
                 LIMIT %d",
                $last_id,
                $batch
            )));
            if (!$ids) {
                break;
            }
            $last_id = (int) end($ids);
            update_meta_cache('post', $ids);
            update_object_term_cache($ids, 'hs_deck');

            foreach ($ids as $post_id) {
                $tags = self::compute_post($post_id);
                $totals['decks']++;
                if ($tags) {
                    $totals['tagged']++;
                }
                foreach ($tags as $tag) {
                    $totals['tags'][$tag] = isset($totals['tags'][$tag]) ? $totals['tags'][$tag] + 1 : 1;
                }
                if (implode(', ', $tags) !== (string) get_post_meta($post_id, self::META_KEY, true)) {
                    $totals['changed']++;
                    if (!$dry_run && class_exists('HS_Decks_Manager')) {
                        HS_Decks_Manager::sync_deck_filter_taxonomies($post_id);
                    }
                }
            }
        } while (count($ids) === $batch);

        arsort($totals['tags']);
        WP_CLI::log(sprintf('Колод: %d, с автотегами: %d, изменится: %d%s', $totals['decks'], $totals['tagged'], $totals['changed'], $dry_run ? ' (dry-run, ничего не записано)' : ''));
        foreach ($totals['tags'] as $tag => $count) {
            WP_CLI::log(sprintf('  %s: %d', $tag, $count));
        }
        WP_CLI::success($dry_run ? 'Проверка завершена.' : 'Автотеги проставлены.');
    }

    private static function normalize($text) {
        $text = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
        return str_replace(array('ё', '’', '`', '´'), array('е', "'", "'", "'"), $text);
    }

    private static function is_singleton_deck($deck_code) {
        if (trim((string) $deck_code) === '' || !class_exists('Unified_HS_Deckstring_Helper')) {
            return false;
        }
        $decoded = Unified_HS_Deckstring_Helper::decode($deck_code);
        if (is_wp_error($decoded) || empty($decoded['cards']) || !is_array($decoded['cards'])) {
            return false;
        }

        return array_sum($decoded['cards']) >= self::SINGLETON_MIN_CARDS && max($decoded['cards']) === 1;
    }
}
