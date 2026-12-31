<?php
/**
 * Изображения колод, атрибуты доступности и адаптивные источники.
 */

defined('ABSPATH') || exit;

trait HS_Decks_Card_Images {
    /** Newspaper reads attachment metadata directly, before the_content. */
    public function prepare_deck_image_alt() {
        if (!is_singular('hs_deck')) {
            return;
        }
        $id = get_queried_object_id();
        $image = (int) get_post_thumbnail_id($id);
        if (!$image || trim((string) get_post_meta($image, '_wp_attachment_image_alt', true)) !== '') {
            return;
        }
        $alt = 'Состав колоды «' . wp_strip_all_tags(get_the_title($id)) . '»';
        add_filter('get_post_metadata', static function ($value, $object, $key, $single) use ($image, $alt) {
            if ($value === null && $single && $image === (int) $object && $key === '_wp_attachment_image_alt') {
                return $alt;
            }
            return $value;
        }, 20, 4);
    }

    private function get_attachment_image_render_data($attachment_id, array $preferred_sizes = array('large', 'medium_large', 'full')) {
        $attachment_id = absint($attachment_id);
        if (!$attachment_id) {
            return array();
        }

        $image_data = array();
        $resolved_size = 'full';
        foreach ($preferred_sizes as $preferred_size) {
            $candidate = wp_get_attachment_image_src($attachment_id, $preferred_size);
            if (!empty($candidate[0])) {
                $image_data = $candidate;
                $resolved_size = $preferred_size;
                break;
            }
        }

        if (empty($image_data[0])) {
            $fallback_url = wp_get_attachment_url($attachment_id);
            if ($fallback_url === '') {
                return array();
            }

            return array(
                'src' => $fallback_url,
                'fallback_src' => $fallback_url,
                'width' => 0,
                'height' => 0,
                'srcset' => '',
            );
        }

        $fallback_src = wp_get_attachment_url($attachment_id);
        if (!is_string($fallback_src) || $fallback_src === '') {
            $fallback_src = (string) $image_data[0];
        }

        return array(
            'src' => (string) $image_data[0],
            'fallback_src' => $fallback_src,
            'width' => !empty($image_data[1]) ? absint($image_data[1]) : 0,
            'height' => !empty($image_data[2]) ? absint($image_data[2]) : 0,
            'srcset' => (string) wp_get_attachment_image_srcset($attachment_id, $resolved_size),
        );
    }

    private function build_html_attributes(array $attributes) {
        $parts = array();

        foreach ($attributes as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $escaped_value = in_array($name, array('src', 'data-fallback'), true)
                ? esc_url((string) $value)
                : esc_attr((string) $value);
            $parts[] = sprintf('%s="%s"', esc_attr($name), $escaped_value);
        }

        return empty($parts) ? '' : ' ' . implode(' ', $parts);
    }

    private function bound_mobile_image_srcset($srcset, $compact = false) {
        // The compact grid transient can be populated by either a desktop or a phone.
        if ((!$compact && !wp_is_mobile()) || $srcset === '') {
            return $srcset;
        }

        $bounded_candidates = array();
        $has_adequate_candidate = false;

        foreach (explode(',', $srcset) as $candidate) {
            $candidate = trim($candidate);
            if (!preg_match('/\s+([0-9]+)w$/', $candidate, $matches)) {
                return $srcset;
            }

            $width = absint($matches[1]);
            if ($width > self::MOBILE_IMAGE_MAX_WIDTH) {
                continue;
            }

            $bounded_candidates[] = $candidate;
            if ($width >= self::MOBILE_IMAGE_MIN_WIDTH) {
                $has_adequate_candidate = true;
            }
        }

        if (!$has_adequate_candidate) {
            return $srcset;
        }

        return implode(', ', $bounded_candidates);
    }

    /** Deckview names the upload after the code, before WordPress translates the heading. */
    private function needs_russian_preview($post_id, $title, $code, $url) {
        if (!$post_id || $code === '' || !class_exists('Unified_HS_Archetype_Translations')
            || !Unified_HS_Archetype_Translations::has_cyrillic($title)) {
            return false;
        }
        $file = wp_basename((string) wp_parse_url($url, PHP_URL_PATH));
        $hash = substr(hash('sha256', $code), 0, 12);
        if (!preg_match('/^deck-' . $hash . '(?:-[0-9]+)?\.(?:jpg|png)(?:\.webp)?$/D', $file)) {
            return false;
        }
        $deck = get_post($post_id);
        if (!$deck || $deck->post_type !== 'hs_deck' || $deck->post_status !== 'publish' || $deck->post_password !== '') {
            return false;
        }

        // The heading names the archetype found by the code. The picture still says what the import guessed.
        $shown = (string) apply_filters('hs_decks_card_title', $deck->post_title, $post_id);
        if ($this->normalize_deck_name($shown) !== $this->normalize_deck_name($deck->post_title)) {
            return (bool) Unified_HS_Deck_Visibility::feed_ids(array($post_id));
        }

        // The title can be translated on display or on insert. In the latter case the source is kept separately.
        foreach ($this->get_archetype_lookup_names($post_id, $deck->post_title, array()) as $original) {
            if (Unified_HS_Archetype_Translations::looks_english($original)) {
                return (bool) Unified_HS_Deck_Visibility::feed_ids(array($post_id));
            }
        }
        return false;
    }

    private function render_deck_image_markup($thumbnail_id, $title, $priority_image = false, $wide_image = false, $post_id = 0, $deck_code = '', $feed_card = false) {
        $image = $this->get_attachment_image_render_data($thumbnail_id);
        if (empty($image['src'])) {
            return '';
        }
        $image['srcset'] = $this->bound_mobile_image_srcset((string) $image['srcset'], !$wide_image);

        $default_sizes = $wide_image
            ? '(max-width: 767px) calc(100vw - 28px), 560px'
            : '(max-width: 767px) calc(100vw - 28px), (max-width: 1080px) calc(50vw - 32px), 320px';
        $responsive_sizes = (string) apply_filters(
            'hs_decks_image_sizes',
            $default_sizes,
            (bool) $wide_image,
            (bool) $priority_image
        );

        $attributes = array(
            'src' => $image['src'],
            'alt' => $title,
            'class' => 'deck-img-clickable',
            'role' => 'button',
            'tabindex' => '0',
            'aria-label' => sprintf('Открыть изображение колоды «%s»', $title),
            'loading' => $priority_image ? 'eager' : 'lazy',
            'decoding' => 'async',
            'sizes' => $responsive_sizes,
        );

        if ($feed_card && $this->needs_russian_preview($post_id, $title, $deck_code, $image['fallback_src'])) {
            $attributes['data-deckview-ru'] = '1';
        }
        if ($image['fallback_src'] !== '' && $image['fallback_src'] !== $image['src']) {
            $attributes['data-fallback'] = $image['fallback_src'];
        }
        if (!empty($image['srcset'])) {
            $attributes['srcset'] = $image['srcset'];
        }
        if (!empty($image['width'])) {
            $attributes['width'] = (string) absint($image['width']);
        }
        if (!empty($image['height'])) {
            $attributes['height'] = (string) absint($image['height']);
        }
        if ($priority_image) {
            $attributes['fetchpriority'] = 'high';
        }
        if ($this->embedding) {
            // Embedded in another section: the image opens in the site lightbox, like the card tiles there,
            // not in the feed's own modal.
            unset($attributes['class'], $attributes['role'], $attributes['tabindex'], $attributes['aria-label']);
            $full = wp_get_attachment_image_url($thumbnail_id, 'full');
            return '<a class="deck-image-link" href="' . esc_url($full ? $full : $image['src']) . '" data-hs-lightbox data-caption="' . esc_attr($title) . '" aria-label="' . esc_attr(sprintf('Открыть изображение колоды «%s»', $title)) . '">'
                . '<img' . $this->build_html_attributes($attributes) . '></a>';
        }

        return '<img' . $this->build_html_attributes($attributes) . '>';
    }
}
