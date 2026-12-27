<?php
/**
 * Окно страниц ленты и ссылки с фильтрами для переходов без JavaScript.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Pagination {
    /**
     * Builds a clean root-relative pagination URL preserving active filters and stripping tracking params.
     */
    private function build_feed_page_href($target_page, array $filters = array(), array $shortcode_atts = array()) {
        $target_page = max(1, absint($target_page));
        $base_path = '/hearthstone-top-decks/';

        if (!empty($shortcode_atts['_pagination_base'])) {
            $parsed = wp_parse_url((string) $shortcode_atts['_pagination_base'], PHP_URL_PATH);
            if (is_string($parsed) && $parsed !== '') {
                $base_path = trailingslashit($parsed);
            }
        } else {
            $class_slug = isset($filters['class']) ? sanitize_title((string) $filters['class']) : '';
            if ($class_slug !== '') {
                $class_url = $this->get_decks_feed_url(array('hs_class' => $class_slug));
                $parsed = wp_parse_url($class_url, PHP_URL_PATH);
                if (is_string($parsed) && $parsed !== '') {
                    $base_path = trailingslashit($parsed);
                }
            }
        }

        $query = array();
        $is_arch_base = !empty($shortcode_atts['_pagination_base']);
        $copy_keys = array(
            'search' => 'hs_search',
            'period' => 'hs_period',
            'mode' => 'hs_mode',
            'streamer' => 'hs_streamer',
            'source' => 'hs_source',
            'dust_max' => 'hs_dust_max',
            'games_min' => 'hs_games_min',
            'winrate_min' => 'hs_winrate_min',
        );
        // The archive path already identifies the archetype, the class path identifies the class.
        $copy_keys += $is_arch_base ? array('class' => 'hs_class') : array('archetype' => 'hs_archetype');
        foreach ($copy_keys as $filter_key => $param_name) {
            if (!isset($filters[$filter_key])) {
                continue;
            }
            $val = $filters[$filter_key];
            if (is_int($val) || is_float($val)) {
                if ((float) $val > 0) {
                    $query[$param_name] = (string) $val;
                }
            } elseif (is_string($val) && trim($val) !== '') {
                $query[$param_name] = trim($val);
            }
        }
        if (!empty($filters['tags']) && is_array($filters['tags'])) {
            $query['hs_tags'] = implode(',', array_map('sanitize_title', $filters['tags']));
            if (isset($filters['tags_mode']) && $filters['tags_mode'] === 'all') {
                $query['hs_tags_mode'] = 'all';
            }
        }
        if (isset($filters['sort']) && is_string($filters['sort']) && $filters['sort'] !== '' && $filters['sort'] !== 'date') {
            $query['hs_sort'] = sanitize_key($filters['sort']);
        }
        if ($target_page >= 2) {
            $query['hs_page'] = $target_page;
        }

        return empty($query) ? $base_path : $base_path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function render_decks_feed_pagination($current_page, $total_pages, $total_items, $per_page, array $filters = array(), array $shortcode_atts = array()) {
        $current_page = max(1, absint($current_page));
        $total_pages = max(1, absint($total_pages));
        $total_items = max(0, absint($total_items));
        $per_page = max(1, absint($per_page));

        // A saved archive link can point beyond the last page after the selection shrinks.
        if (!empty($shortcode_atts['_pagination_base']) && $total_items > 0 && $current_page > $total_pages) {
            return sprintf(
                '<nav class="hs-feed-pagination hs-feed-pagination-server" aria-label="Страницы ленты колод">'
                . '<a class="hs-page-btn" data-page="%s" href="%s">Перейти на страницу %s</a></nav>',
                esc_attr((string) $total_pages),
                esc_url($this->build_feed_page_href($total_pages, $filters, $shortcode_atts)),
                esc_html(number_format_i18n($total_pages))
            );
        }

        if ($total_items <= $per_page) {
            return '<div class="hs-load-more-info">' . esc_html('Показано: ' . self::format_deck_count($total_items)) . '</div>';
        }

        $current_page = min($current_page, $total_pages);
        $start = (($current_page - 1) * $per_page) + 1;
        $end = min($total_items, $current_page * $per_page);
        $chevron = '<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16"><path d="%s" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';

        ob_start();
        ?>
        <nav class="hs-feed-pagination hs-feed-pagination-server" aria-label="Страницы ленты колод">
            <?php if ($current_page > 1): ?>
                <a class="hs-page-btn hs-page-step hs-page-prev" data-page="<?php echo esc_attr($current_page - 1); ?>" href="<?php echo esc_url($this->build_feed_page_href($current_page - 1, $filters, $shortcode_atts)); ?>">
                    <?php printf($chevron, 'M10 3 5 8l5 5'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
                    <span class="hs-page-step-label">Назад</span>
                </a>
            <?php else: ?>
                <button type="button" class="hs-page-btn hs-page-step hs-page-prev" data-page="1" disabled>
                    <?php printf($chevron, 'M10 3 5 8l5 5'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
                    <span class="hs-page-step-label">Назад</span>
                </button>
            <?php endif; ?>
            <span class="hs-page-numbers">
                <?php foreach ($this->get_feed_pagination_items($current_page, $total_pages) as $item): ?>
                    <?php if ($item === 'gap'): ?>
                        <span class="hs-page-ellipsis" aria-hidden="true">…</span>
                    <?php elseif ($item === $current_page): ?>
                        <span class="hs-page-btn active" data-page="<?php echo esc_attr($item); ?>" aria-current="page"><?php echo esc_html(number_format_i18n($item)); ?></span>
                    <?php else: ?>
                        <a class="hs-page-btn" data-page="<?php echo esc_attr($item); ?>" href="<?php echo esc_url($this->build_feed_page_href($item, $filters, $shortcode_atts)); ?>"><?php echo esc_html(number_format_i18n($item)); ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </span>
            <?php if ($current_page < $total_pages): ?>
                <a class="hs-page-btn hs-page-step hs-page-next" data-page="<?php echo esc_attr($current_page + 1); ?>" href="<?php echo esc_url($this->build_feed_page_href($current_page + 1, $filters, $shortcode_atts)); ?>">
                    <span class="hs-page-step-label">Вперёд</span>
                    <?php printf($chevron, 'M6 3l5 5-5 5'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
                </a>
            <?php else: ?>
                <button type="button" class="hs-page-btn hs-page-step hs-page-next" data-page="<?php echo esc_attr($total_pages); ?>" disabled>
                    <span class="hs-page-step-label">Вперёд</span>
                    <?php printf($chevron, 'M6 3l5 5-5 5'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
                </button>
            <?php endif; ?>
        </nav>
        <div class="hs-load-more-info">
            <?php
            echo esc_html(sprintf(
                'Страница %1$s из %2$s · колоды %3$s–%4$s из %5$s',
                number_format_i18n($current_page),
                number_format_i18n($total_pages),
                number_format_i18n($start),
                number_format_i18n($end),
                number_format_i18n($total_items)
            ));
            ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Компактное окно пагинации: первая, последняя, текущая ±1 страница.
     * Пропуск в одну страницу показывается номером, многоточие — только для пропуска от двух.
     *
     * @return array<int, int|string> Номера страниц и маркер 'gap'.
     */
    private function get_feed_pagination_items($current_page, $total_pages) {
        $pages = array(1, $total_pages);
        for ($page = $current_page - 1; $page <= $current_page + 1; $page++) {
            if ($page >= 1 && $page <= $total_pages) {
                $pages[] = $page;
            }
        }
        $pages = array_values(array_unique($pages));
        sort($pages);

        $items = array();
        $previous = 0;
        foreach ($pages as $page) {
            $gap = $page - $previous;
            if ($gap === 2) {
                $items[] = $previous + 1;
            } elseif ($gap > 2) {
                $items[] = 'gap';
            }
            $items[] = $page;
            $previous = $page;
        }

        return $items;
    }

    private static function format_deck_count($count) {
        $count = max(0, (int) $count);
        $mod10 = $count % 10;
        $mod100 = $count % 100;
        if ($mod10 === 1 && $mod100 !== 11) {
            $word = 'колода';
        } elseif ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            $word = 'колоды';
        } else {
            $word = 'колод';
        }

        return number_format_i18n($count) . ' ' . $word;
    }
}
