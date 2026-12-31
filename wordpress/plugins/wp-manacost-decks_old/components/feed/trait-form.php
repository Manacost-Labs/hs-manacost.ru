<?php
/**
 * Поля ленты колод, которые используют одни и те же списки тегов и терминов.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Feed_Form {
    private function feed_filter_options(array $filters) {
        $archetypes = HS_Decks_Feed_Filters::terms('deck_archetype');
        $streamers = HS_Decks_Feed_Filters::terms('deck_streamer');
        $sources = HS_Decks_Feed_Filters::terms('deck_source');
        $tags = HS_Decks_Feed_Filters::tag_terms(HS_Decks_Feed_Filters::terms('deck_custom_tag'), $streamers, $filters['tags']);
        $active_labels = array(
            'archetype' => HS_Decks_Feed_Filters::term_name_by_slug($archetypes, $filters['archetype']),
            'streamer' => HS_Decks_Feed_Filters::term_name_by_slug($streamers, $filters['streamer']),
            'source' => HS_Decks_Feed_Filters::source_label(HS_Decks_Feed_Filters::term_name_by_slug($sources, $filters['source'])),
        );
        list($style_tags, $tags) = HS_Decks_Feed_Filters::split_style_tags($tags);
        $tag_labels = array();
        foreach ($tags as $tag) {
            $tag_labels[$tag->slug] = 'Тег: ' . $tag->name;
        }
        foreach ($style_tags as $style) {
            $tag_labels[$style['term']->slug] = 'Стиль: ' . $style['label'];
        }
        return compact('archetypes', 'streamers', 'sources', 'tags', 'style_tags', 'active_labels', 'tag_labels');
    }

    /** Список вариантов; его первая строка — без отбора. */
    private function render_filter_select($id, $name, $label, array $options, $current) {
        ?>
                        <label class="hs-filter-field">
                            <span class="screen-reader-text"><?php echo esc_html($label); ?></span>
                            <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>">
                                <?php foreach ($options as $value => $text): ?>
                                <option value="<?php echo esc_attr($value === 0 ? '' : $value); ?>"<?php selected($current, $value); ?>><?php echo esc_html($text); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
        <?php
    }

    private function render_style_filters(array $filters, array $style_tags, int $budget_dust) {
        $budget_active = $filters['dust_max'] > 0 && $filters['dust_max'] <= $budget_dust;
        ?>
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
        <?php
    }

    /** Панель открывает кнопка: выбранное в ней видно под фильтрами и без этого. */
    private function render_advanced_filters(array $filters, array $options, int $budget_dust) {
        $active_labels = $options['active_labels'];
        $archetypes = $options['archetypes'];
        $streamers = $options['streamers'];
        $sources = $options['sources'];
        $tags = $options['tags'];
        ?>
                <div class="hs-advanced-filters" id="hs-advanced-filters" hidden>
                    <?php $this->render_style_filters($filters, $options['style_tags'], $budget_dust); ?>
                    <label class="hs-filter-field">
                        <span>Период</span>
                        <select id="filter-period" name="hs_period">
                            <?php foreach (HS_Decks_Feed_Filters::PERIODS as $days => $period): ?>
                                <option value="<?php echo esc_attr($days ?: ''); ?>"<?php selected($filters['period'], $days); ?>><?php echo esc_html($period); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="hs-filter-field">
                        <span>Игр от</span>
                        <input type="number" id="filter-games" name="hs_games_min" value="<?php echo esc_attr($filters['games_min'] ?: ''); ?>" placeholder="20" min="0" step="1" inputmode="numeric">
                    </label>
                    <label class="hs-filter-field">
                        <span>Винрейт от, %</span>
                        <input type="number" id="filter-winrate" name="hs_winrate_min" value="<?php echo esc_attr($filters['winrate_min'] ?: ''); ?>" placeholder="55" min="0" max="100" step="0.1" inputmode="decimal">
                    </label>
                    <label class="hs-filter-field">
                        <span>Пыль до</span>
                        <input type="number" id="filter-dust" name="hs_dust_max" value="<?php echo esc_attr($filters['dust_max'] ?: ''); ?>" placeholder="4000" min="0" step="100" inputmode="numeric">
                    </label>

                    <label class="hs-filter-field">
                        <span>Архетип</span>
                        <input type="search" id="filter-archetype" name="hs_archetype" list="hs-archetype-options" value="<?php echo esc_attr($active_labels['archetype'] !== '' ? $active_labels['archetype'] : $filters['archetype']); ?>" placeholder="Начните вводить название" autocomplete="off" spellcheck="false" enterkeyhint="search">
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
        <?php
    }
}
