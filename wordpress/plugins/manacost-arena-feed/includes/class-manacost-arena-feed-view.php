<?php
/**
 * Markup for the arena feed shortcode: header, filter panel and deck cards.
 *
 * The view only formats data prepared by Manacost_Arena_Feed; it never reads
 * the request, options or database.
 *
 * @package Manacost_Arena_Feed
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Manacost_Arena_Feed_View {
    const RECORD_TIERS = array(0 => 'gold', 1 => 'silver', 2 => 'bronze');

    private static $panel_index = 0;

    /**
     * Page heading with a freshness line built from the cached feed stats.
     *
     * @param string $title Heading text; empty hides the header.
     * @param array  $stats latest (unix time), week (deck count), stale (bool).
     */
    public static function render_header($title, array $stats) {
        $title = trim((string) $title);
        if ($title === '') {
            return '';
        }

        $latest = isset($stats['latest']) ? (int) $stats['latest'] : 0;
        $week = isset($stats['week']) ? (int) $stats['week'] : 0;

        ob_start();
        ?>
        <header class="maf-head">
            <h1 class="maf-title"><?php echo esc_html($title); ?></h1>
            <p class="maf-lead">Свежие драфты игроков, которые дошли до 12 побед. Нажмите на колоду, чтобы открыть её целиком.</p>
            <?php if ($latest > 0): ?>
                <p class="maf-freshness<?php echo !empty($stats['stale']) ? ' is-stale' : ''; ?>">
                    <span class="maf-freshness-item">Последняя колода: <time datetime="<?php echo esc_attr(gmdate('c', $latest)); ?>"><?php echo esc_html(wp_date('j F, H:i', $latest)); ?></time></span>
                    <span class="maf-freshness-item"><?php echo esc_html(number_format_i18n($week) . ' ' . self::plural($week, 'колода', 'колоды', 'колод') . ' за 7 дней'); ?></span>
                </p>
                <?php if (!empty($stats['stale'])): ?>
                    <p class="maf-stale">Новые колоды временно не поступают — показываем последние доступные.</p>
                <?php endif; ?>
            <?php endif; ?>
        </header>
        <?php
        return ob_get_clean();
    }

    /**
     * Filter panel. Works as a plain GET form; arena-feed.js applies it on change.
     *
     * @param array $filters  Current filter state.
     * @param array $defaults Filter state the reset button returns to.
     * @param int   $per_page Cards per page.
     * @param array $options  classes, hero_classes, periods, records, icon_base.
     */
    public static function render_filters(array $filters, array $defaults, $per_page, array $options) {
        self::$panel_index++;
        $panel_id = 'maf-filters-panel-' . self::$panel_index;
        $active = self::active_filter_count($filters, $defaults);
        $icon_base = isset($options['icon_base']) ? (string) $options['icon_base'] : '';

        ob_start();
        ?>
        <form class="maf-filters" data-maf-filters method="get" aria-label="Фильтры колод"
            data-default-class="<?php echo esc_attr($defaults['class']); ?>"
            data-default-hero-class="<?php echo esc_attr($defaults['hero_class']); ?>"
            data-default-period="<?php echo esc_attr($defaults['period']); ?>"
            data-default-record="<?php echo esc_attr($defaults['record']); ?>"
            data-default-sort="<?php echo esc_attr($defaults['sort']); ?>">
            <input type="hidden" name="arena_page" value="<?php echo esc_attr($filters['page']); ?>" data-maf-page>
            <input type="hidden" name="per_page" value="<?php echo esc_attr($per_page); ?>">

            <button type="button" class="maf-filters-toggle" data-maf-toggle aria-expanded="false" aria-controls="<?php echo esc_attr($panel_id); ?>">
                <span>Фильтры</span>
                <span class="maf-filters-badge" data-maf-active-count<?php echo $active > 0 ? '' : ' hidden'; ?>><?php echo esc_html($active); ?></span>
            </button>

            <div class="maf-filters-panel" id="<?php echo esc_attr($panel_id); ?>">
                <?php
                echo self::render_chip_group('Класс', 'arena_class', $filters['class'], self::class_choices($options, $icon_base), 'maf-group-class');
                ?>
                <div class="maf-filters-row">
                    <?php
                    echo self::render_chip_group('Период', 'arena_period', $filters['period'], self::period_choices($options), 'maf-group-period');
                    echo self::render_chip_group('Результат', 'arena_record', $filters['record'], self::record_choices($options), 'maf-group-record');
                    ?>
                </div>
                <div class="maf-filters-row maf-filters-row-secondary">
                    <label class="maf-field maf-field-search">
                        <span>Поиск</span>
                        <input type="search" name="arena_search" value="<?php echo esc_attr($filters['search']); ?>" placeholder="Игрок или класс" autocomplete="off">
                    </label>
                    <?php if (!empty($options['hero_classes'])): ?>
                        <label class="maf-field maf-field-hero">
                            <span>Сила героя</span>
                            <select name="arena_hero_class">
                                <option value="">Любая</option>
                                <?php foreach ($options['hero_classes'] as $class): ?>
                                    <option value="<?php echo esc_attr($class['slug']); ?>"<?php selected($filters['hero_class'], $class['slug']); ?>><?php echo esc_html($class['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endif; ?>
                    <label class="maf-field maf-field-sort">
                        <span>Сортировка</span>
                        <select name="arena_sort">
                            <option value="date"<?php selected($filters['sort'], 'date'); ?>>Сначала новые</option>
                            <option value="rating"<?php selected($filters['sort'], 'rating'); ?>>Лучшие оценки</option>
                            <option value="votes"<?php selected($filters['sort'], 'votes'); ?>>Больше голосов</option>
                        </select>
                    </label>
                    <div class="maf-actions">
                        <button type="submit" class="maf-apply">Показать</button>
                        <button type="button" class="maf-reset" data-maf-reset<?php echo $active > 0 ? '' : ' hidden'; ?>>Сбросить</button>
                    </div>
                </div>
            </div>
        </form>
        <noscript><style>.maf-arena-feed .maf-filters-panel{display:grid!important}.maf-arena-feed .maf-filters-toggle{display:none!important}.maf-arena-feed .maf-apply{display:inline-flex!important}</style></noscript>
        <?php
        return ob_get_clean();
    }

    /**
     * One deck card.
     *
     * @param object $row     Row of the images table.
     * @param array  $context user_rating, index, main_label, hero_label, class_slug, icon_url, rating_text.
     */
    public static function render_card($row, array $context) {
        $hash = (string) $row->hash;
        $avg = (float) $row->rating_avg;
        $count = (int) $row->rating_count;
        $user_rating = (int) $context['user_rating'];
        $filled = $user_rating > 0 ? $user_rating : (int) round($avg);
        $record = self::record_parts((string) $row->record_label);
        $created_at = (int) $row->created_at;
        $fallback_image = $row->image_url ?: $row->file_url;
        $webp_image = $row->webp_url ?: $row->webp_file_url;
        $thumb_image = !empty($row->thumb_webp_url) ? $row->thumb_webp_url : $webp_image;
        $preview_image = $thumb_image ?: $fallback_image;
        $lightbox_image = $webp_image ?: $fallback_image;
        $is_priority_image = (int) $context['index'] < 3;
        $alt = self::card_alt($context['main_label'], $record, (string) $row->player);

        ob_start();
        ?>
        <article class="maf-card" data-maf-card data-class="<?php echo esc_attr($context['class_slug']); ?>" data-hash="<?php echo esc_attr($hash); ?>" data-rating="<?php echo esc_attr($avg); ?>" data-rating-count="<?php echo esc_attr($count); ?>" data-user-rating="<?php echo esc_attr($user_rating); ?>">
            <a class="maf-image-link" href="<?php echo esc_url($fallback_image); ?>" target="_blank" rel="noopener" data-maf-lightbox data-maf-full="<?php echo esc_url($lightbox_image); ?>" data-title="<?php echo esc_attr($alt); ?>">
                <picture>
                    <?php if ($thumb_image): ?>
                        <source srcset="<?php echo esc_url($thumb_image); ?>" type="image/webp">
                    <?php endif; ?>
                    <img src="<?php echo esc_url($preview_image); ?>" alt="<?php echo esc_attr($alt); ?>" loading="<?php echo $is_priority_image ? 'eager' : 'lazy'; ?>"<?php echo $is_priority_image ? ' fetchpriority="high"' : ''; ?> decoding="async" width="720" height="450">
                </picture>
            </a>
            <div class="maf-card-body">
                <div class="maf-card-head">
                    <?php if ($context['icon_url'] !== ''): ?>
                        <img class="maf-class-icon" src="<?php echo esc_url($context['icon_url']); ?>" alt="" width="28" height="28" loading="lazy" decoding="async">
                    <?php endif; ?>
                    <div class="maf-card-title">
                        <h3><?php echo esc_html($context['main_label'] !== '' ? $context['main_label'] : $row->title); ?></h3>
                        <?php if ($context['hero_label'] !== ''): ?>
                            <span class="maf-card-sub"><?php echo esc_html('Сила героя: ' . $context['hero_label']); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($record): ?>
                        <span class="maf-record maf-record-<?php echo esc_attr($record['tier']); ?>"><span class="maf-sr">Результат: </span><?php echo esc_html($record['label']); ?></span>
                    <?php endif; ?>
                </div>

                <div class="maf-card-foot">
                    <p class="maf-card-meta">
                        <?php if ($row->player): ?><span class="maf-player"><?php echo esc_html($row->player); ?></span><?php endif; ?>
                        <?php if ($created_at > 0): ?>
                            <time datetime="<?php echo esc_attr(gmdate('c', $created_at)); ?>" title="<?php echo esc_attr(wp_date('j F Y, H:i', $created_at)); ?>" data-maf-time><?php echo esc_html(wp_date('d.m.Y', $created_at)); ?></time>
                        <?php endif; ?>
                    </p>
                    <div class="maf-rating<?php echo $count > 0 ? ' has-votes' : ''; ?>" data-maf-rating>
                        <div class="maf-stars" role="radiogroup" aria-label="Оценка колоды">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <button type="button" class="maf-star<?php echo $i <= $filled ? ' is-filled' : ''; ?><?php echo $user_rating === $i ? ' is-user' : ''; ?>" data-rating="<?php echo esc_attr($i); ?>" role="radio" aria-checked="<?php echo $user_rating === $i ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr(sprintf('Оценить на %d из 5', $i)); ?>">★</button>
                            <?php endfor; ?>
                        </div>
                        <span class="maf-rating-text" data-maf-rating-text><?php echo esc_html($context['rating_text']); ?></span>
                    </div>
                </div>
            </div>
        </article>
        <?php
        return ob_get_clean();
    }

    /**
     * Russian plural form for a count.
     */
    public static function plural($count, $one, $few, $many) {
        $count = absint($count);
        $mod10 = $count % 10;
        $mod100 = $count % 100;

        if ($mod10 === 1 && $mod100 !== 11) {
            return $one;
        }
        if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 10 || $mod100 >= 20)) {
            return $few;
        }
        return $many;
    }

    /**
     * Splits a stored record such as "12 - 1" into a display label and medal tier.
     *
     * @return array|null label, wins, losses, tier.
     */
    public static function record_parts($record) {
        if (!preg_match('/^\s*(\d{1,2})\s*-\s*(\d{1,2})\s*$/', (string) $record, $matches)) {
            return null;
        }

        $wins = (int) $matches[1];
        $losses = (int) $matches[2];
        $tier = $wins === 12 && isset(self::RECORD_TIERS[$losses]) ? self::RECORD_TIERS[$losses] : 'plain';

        return array(
            'label' => $wins . '–' . $losses,
            'wins' => $wins,
            'losses' => $losses,
            'tier' => $tier,
        );
    }

    /**
     * Number of filters that differ from the defaults (shown on the mobile toggle).
     */
    public static function active_filter_count(array $filters, array $defaults) {
        $active = 0;
        foreach (array('class', 'hero_class', 'period', 'record', 'search', 'sort') as $key) {
            $value = isset($filters[$key]) ? (string) $filters[$key] : '';
            $default = isset($defaults[$key]) ? (string) $defaults[$key] : '';
            if ($value !== $default) {
                $active++;
            }
        }
        return $active;
    }

    private static function render_chip_group($label, $name, $current, array $choices, $class) {
        $label_id = 'maf-' . str_replace('_', '-', $name) . '-label-' . self::$panel_index;

        ob_start();
        ?>
        <div class="maf-group <?php echo esc_attr($class); ?>">
            <span class="maf-group-label" id="<?php echo esc_attr($label_id); ?>"><?php echo esc_html($label); ?></span>
            <div class="maf-chips" role="radiogroup" aria-labelledby="<?php echo esc_attr($label_id); ?>">
                <?php foreach ($choices as $choice): ?>
                    <?php $is_checked = (string) $current === (string) $choice['value']; ?>
                    <label class="maf-chip<?php echo isset($choice['class']) ? ' ' . esc_attr($choice['class']) : ''; ?><?php echo $is_checked ? ' is-checked' : ''; ?>"<?php echo !empty($choice['slug']) ? ' data-class="' . esc_attr($choice['slug']) . '"' : ''; ?>>
                        <input type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($choice['value']); ?>"<?php checked((string) $current, (string) $choice['value']); ?>>
                        <?php if (!empty($choice['icon'])): ?>
                            <img src="<?php echo esc_url($choice['icon']); ?>" alt="" width="20" height="20" loading="lazy" decoding="async">
                        <?php endif; ?>
                        <span class="maf-chip-label"><?php echo esc_html($choice['label']); ?></span>
                        <?php if (isset($choice['count'])): ?>
                            <span class="maf-chip-count" data-maf-count="<?php echo esc_attr($choice['value']); ?>"><?php echo esc_html(number_format_i18n((int) $choice['count'])); ?></span>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private static function class_choices(array $options, $icon_base) {
        $choices = array(array('value' => '', 'label' => 'Все'));
        foreach (isset($options['classes']) ? $options['classes'] : array() as $class) {
            $choices[] = array(
                'value' => $class['slug'],
                'slug' => $class['slug'],
                'label' => $class['label'],
                'count' => (int) $class['count'],
                'icon' => $icon_base !== '' ? $icon_base . $class['slug'] . '.webp' : '',
                'class' => 'maf-chip-class' . ((int) $class['count'] === 0 ? ' is-empty' : ''),
            );
        }
        return $choices;
    }

    private static function period_choices(array $options) {
        $choices = array();
        foreach (isset($options['periods']) ? $options['periods'] : array() as $period) {
            $choices[] = array('value' => (string) $period['value'], 'label' => $period['label']);
        }
        return $choices;
    }

    private static function record_choices(array $options) {
        $choices = array(array('value' => '', 'label' => 'Любой'));
        foreach (isset($options['records']) ? $options['records'] : array() as $record) {
            $parts = self::record_parts($record);
            $choices[] = array(
                'value' => $record,
                'label' => $parts ? $parts['label'] : $record,
                'class' => $parts ? 'maf-chip-record maf-chip-record-' . $parts['tier'] : '',
            );
        }
        return $choices;
    }

    private static function card_alt($class_label, $record, $player) {
        $parts = array('Колода Арены');
        if ($class_label !== '') {
            $parts[] = $class_label;
        }
        if ($record) {
            $parts[] = $record['label'];
        }
        if ($player !== '') {
            $parts[] = 'игрок ' . $player;
        }
        return implode(', ', $parts);
    }
}
