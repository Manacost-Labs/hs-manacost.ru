<?php
/**
 * Единая обработка параметров ленты из URL, AJAX и шорткодов, а также вариантов для формы.
 */

defined('ABSPATH') || exit;

final class HS_Decks_Feed_Filters {
    /** Место игрока в Легенде: наибольшее место => подпись в списке. */
    const RANKS = array(0 => 'Вся Легенда', 10 => 'Топ-10', 100 => 'Топ-100', 500 => 'Топ-500', 1000 => 'Топ-1000');
    /** Период в днях => подпись в списке и в выбранных фильтрах. */
    const PERIODS = array(0 => 'За всё время', 1 => '24 часа', 3 => '3 дня', 7 => '7 дней', 14 => '2 недели', 30 => 'Месяц', 90 => '90 дней', 365 => 'Год');
    const SORTS = array('date' => 'Сначала новые', 'rank' => 'Выше место', 'games' => 'Больше игр', 'winrate' => 'Выше винрейт', 'copies' => 'Больше копий', 'dust' => 'Дешевле');

    /**
     * Одна дата в time задаёт начало периода, две — включительный диапазон.
     * При неполном диапазоне сохраняем исходный период, в том числе у случайной подборки.
     */
    public static function with_shortcode_dates(array $args, array $atts) {
        if (empty($atts['time'])) {
            return $args;
        }

        $parts = array_map('trim', explode(',', $atts['time']));
        if (count($parts) > 2) {
            return $args;
        }

        $range = array();
        foreach ($parts as $index => $part) {
            $date = DateTime::createFromFormat('d.m.Y', $part);
            if (!$date) {
                return $args;
            }
            $range[$index === 0 ? 'after' : 'before'] = $date->format('Y-m-d');
        }

        $range['inclusive'] = true;
        $args['date_query'] = array($range);
        return $args;
    }

    public static function terms($taxonomy) {
        if (!taxonomy_exists($taxonomy)) {
            return array();
        }

        $terms = get_terms(array(
            'taxonomy' => $taxonomy,
            'hide_empty' => true,
            'orderby' => 'name',
            'order' => 'ASC',
        ));

        return is_wp_error($terms) ? array() : $terms;
    }

    /**
     * Slug термина фильтра по slug или по точному имени (без учёта регистра).
     * Неизвестное значение остаётся своим slug: лента честно покажет 0 колод.
     */
    private static function resolve_filter_term_slug($taxonomy, $raw) {
        $raw = is_scalar($raw) ? trim(sanitize_text_field((string) $raw)) : '';
        if ($raw === '') {
            return '';
        }

        $slug = sanitize_title($raw);
        if ($slug !== '' && get_term_by('slug', $slug, $taxonomy)) {
            return $slug;
        }

        $term = get_term_by('name', $raw, $taxonomy);
        if ($term && !is_wp_error($term)) {
            return (string) $term->slug;
        }

        // An archetype merged into its Russian twin: old filter links keep working.
        if ($taxonomy === 'deck_archetype' && $slug !== '' && class_exists('Unified_HS_Archetype_Translations')) {
            $redirects = get_option(Unified_HS_Archetype_Translations::REDIRECTS_OPTION, array());
            if (is_array($redirects) && !empty($redirects[$slug])) {
                $target = get_term((int) $redirects[$slug], $taxonomy);
                if ($target instanceof WP_Term) {
                    return (string) $target->slug;
                }
            }
        }

        return $slug;
    }

    /**
     * Теги для панели фильтров: только тематические, то есть русские слова.
     * Имена стримеров и игроков (их ищут полем «Стример»), латинские и
     * иероглифические ники и служебные «… (Score: …)» убраны, порядок — по числу
     * колод. Выбранный тег показывается всегда, чтобы его можно было снять.
     *
     * @param WP_Term[] $tags
     * @param WP_Term[] $streamers
     * @param string[]  $active_slugs
     * @return WP_Term[]
     */
    public static function tag_terms(array $tags, array $streamers, array $active_slugs) {
        $streamer_names = array();
        foreach ($streamers as $streamer) {
            $streamer_names[hs_mb_lower(trim((string) $streamer->name))] = true;
        }

        $visible = array();
        foreach ($tags as $tag) {
            $name = trim((string) $tag->name);
            $is_service = $name === ''
                || !preg_match('/\p{Cyrillic}/u', $name)
                || isset($streamer_names[hs_mb_lower($name)])
                || stripos($name, '(score') !== false;
            if (!$is_service || in_array($tag->slug, $active_slugs, true)) {
                $visible[] = $tag;
            }
        }

        usort($visible, static function ($left, $right) {
            return ((int) $right->count <=> (int) $left->count) ?: strcmp((string) $left->name, (string) $right->name);
        });

        return $visible;
    }

    /**
     * Стили идут первой строкой «Ещё фильтров» в постоянном порядке, остальные теги — последней.
     *
     * @param WP_Term[] $tags
     * @return array{0: array<int, array{term: WP_Term, label: string}>, 1: WP_Term[]}
     */
    public static function split_style_tags(array $tags) {
        $labels = array(
            'агро' => 'Агро',
            'темп' => 'Темп',
            'контроль' => 'Контроль',
            'комбо' => 'Комбо',
            'отк' => 'ОТК',
            'рено' => 'Рено',
            'квест' => 'Квест',
        );
        $styles = array();
        $rest = array();
        foreach ($tags as $tag) {
            $key = hs_mb_lower(trim((string) $tag->name));
            if (isset($labels[$key]) && !isset($styles[$key])) {
                $styles[$key] = array('term' => $tag, 'label' => $labels[$key]);
            } else {
                $rest[] = $tag;
            }
        }
        $ordered = array();
        foreach (array_keys($labels) as $key) {
            if (isset($styles[$key])) {
                $ordered[] = $styles[$key];
            }
        }

        return array($ordered, $rest);
    }

    /** Название источника вместо домена в фильтре и в выбранных фильтрах. */
    public static function source_label($name) {
        $labels = array(
            'hsguru.com' => 'HSGuru',
            'hsreplay.net' => 'HSReplay',
            'hearthstone-decks.net' => 'Hearthstone-Decks',
            'vicioussyndicate.com' => 'Vicious Syndicate',
        );
        $key = strtolower(trim((string) $name));

        return isset($labels[$key]) ? $labels[$key] : (string) $name;
    }

    /** Имя термина по slug из уже загруженного списка терминов. */
    public static function term_name_by_slug(array $terms, $slug) {
        foreach ($terms as $term) {
            if ((string) $term->slug === (string) $slug) {
                return (string) $term->name;
            }
        }

        return '';
    }

    private static function active_chips(array $filters, array $labels) {
        $chips = array();
        if ($filters['period'] > 0) {
            $chips[] = array('period', '', 'Период: ' . self::PERIODS[$filters['period']]);
        }
        foreach (array('archetype' => 'Архетип', 'streamer' => 'Стример', 'source' => 'Источник') as $key => $title) {
            if ($filters[$key] !== '') {
                $chips[] = array($key, '', $title . ': ' . ($labels[$key] !== '' ? $labels[$key] : $filters[$key]));
            }
        }
        if ($filters['games_min'] > 0) {
            $chips[] = array('games', '', 'Игр от ' . $filters['games_min']);
        }
        if ($filters['winrate_min'] > 0) {
            $chips[] = array('winrate', '', 'Винрейт от ' . rtrim(rtrim(number_format((float) $filters['winrate_min'], 1, ',', ''), '0'), ',') . '%');
        }
        if ($filters['dust_max'] > 0) {
            $chips[] = array('dust', '', 'Пыль до ' . number_format((int) $filters['dust_max'], 0, ',', ' '));
        }
        return $chips;
    }

    /**
     * Выбранные фильтры из «Ещё фильтров» — видны и при свёрнутой панели.
     * Тот же набор строит JS после каждого изменения (renderActiveFilters).
     *
     * @param array<string, mixed> $filters
     * @param array<string, string> $labels archetype, streamer, source → видимое имя.
     * @param array<string, string> $tag_labels slug → подпись «Стиль: …» или «Тег: …».
     */
    public static function render_active_filters(array $filters, array $labels, array $tag_labels) {
        $chips = self::active_chips($filters, $labels);
        foreach ($filters['tags'] as $tag_slug) {
            $chips[] = array('tag', $tag_slug, $tag_labels[$tag_slug] ?? 'Тег: ' . $tag_slug);
        }
        // Без скриптов кнопки не работают: те же фильтры стоят строкой текста.
        $summary = array_column($chips, 2);
        if (count($filters['tags']) > 1) {
            $summary[] = $filters['tags_mode'] === 'all' ? 'Все выбранные теги' : 'Любой из выбранных тегов';
        }

        $html = $summary ? '<noscript><span class="hs-filter-summary">' . esc_html(implode(', ', $summary)) . '</span></noscript>' : '';
        $html .= '<div class="hs-active-filters" id="hs-active-filters" role="group" aria-label="Выбранные фильтры"' . (empty($chips) ? ' hidden' : '') . '>';
        foreach ($chips as $chip) {
            $html .= '<button type="button" class="hs-active-chip" data-clear="' . esc_attr($chip[0]) . '"'
                . ($chip[1] !== '' ? ' data-value="' . esc_attr($chip[1]) . '"' : '') . '>'
                . '<span>' . esc_html($chip[2]) . '</span>'
                . '<span class="hs-active-chip-x" aria-hidden="true">×</span>'
                . '<span class="screen-reader-text">, убрать фильтр</span>'
                . '</button>';
        }

        return $html . '</div>';
    }

    /** Selected slug => taxonomy ID. Only hs_tags accepts an array. */
    private static function selected_tags($tags) {
        $tags = is_array($tags) ? $tags : explode(',', (string) $tags);
        $slugs = array_filter(array_map('sanitize_title_for_query', array_filter($tags, 'is_string')));
        $by_slug = $by_name = array();
        foreach ($slugs ? self::terms('deck_custom_tag') : array() as $term) {
            $by_slug[$term->slug] = $term;
            $by_name[hs_mb_lower($term->name)] = $term;
        }
        $selected = array();
        foreach ($slugs as $slug) {
            // Сначала точный slug кнопки. Имя работает и на GET без транслитерации.
            $term = $by_slug[$slug] ?? $by_name[rawurldecode($slug)] ?? $by_slug[sanitize_title($slug)] ?? null;
            $selected[$term->slug ?? $slug] = (int) ($term->term_taxonomy_id ?? 0);
        }
        return $selected;
    }

    public static function read(array $atts = array(), ?array $source = null, bool $inherit_route = true) {
        $route_class = $source === null && $inherit_route ? (string) apply_filters('hs_decks_route_class', '') : '';
        $source = $source === null ? $_GET : $source;
        $read = static function($key, $default = '') use ($source) {
            $value = $source[$key] ?? null;
            return is_scalar($value) ? wp_unslash($value) : $default;
        };
        $tags = $source['hs_tags'] ?? array();
        $selected = self::selected_tags(is_array($tags) ? $tags : $read('hs_tags'));
        $default_class = isset($atts['class']) && $atts['class'] !== '' ? $atts['class'] : $route_class;

        $filters = array(
            'search' => sanitize_text_field((string) $read('hs_search')),
            'period' => absint($read('hs_period')),
            'class' => sanitize_title((string) $read('hs_class', $default_class)),
            'mode' => sanitize_title((string) $read('hs_mode')),
            // Поля с подсказками присылают slug, а без JS — введённое имя.
            'archetype' => self::resolve_filter_term_slug('deck_archetype', $read('hs_archetype')),
            'streamer' => self::resolve_filter_term_slug('deck_streamer', $read('hs_streamer')),
            'source' => sanitize_title((string) $read('hs_source')),
            'tags' => array_map('strval', array_keys($selected)),
            'tag_ids' => array_values($selected),
            'tags_mode' => $read('hs_tags_mode') === 'all' ? 'all' : 'any',
            'dust_max' => absint($read('hs_dust_max')),
            'games_min' => absint($read('hs_games_min')),
            'winrate_min' => max(0, min(100, (float) str_replace(',', '.', (string) $read('hs_winrate_min')))),
            'rank_max' => absint($read('hs_rank')),
            'sort' => sanitize_key((string) $read('hs_sort', 'date')),
            'page' => max(1, absint($read('hs_page', 1))),
        );

        if (!isset(self::PERIODS[$filters['period']])) {
            $filters['period'] = 0;
        }
        if (!isset(self::RANKS[$filters['rank_max']])) {
            $filters['rank_max'] = 0;
        }

        // Сортировки по лайкам убраны вместе с голосованием; старые ссылки откатываются на «Сначала новые».
        if (!isset(self::SORTS[$filters['sort']])) {
            $filters['sort'] = 'date';
        }

        return $filters;
    }
}
