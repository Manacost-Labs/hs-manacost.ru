<?php
/** Public archetype archives, their pagination, visibility, metadata and caches. */

// IndexPilot removes the deck plugin's competing head callback. Exercise that
// hook and the real list builder together, using only this fixture's callbacks.
(static function ($manager) {
    $load = static function ($class) {
        $file = __DIR__ . '/indexpilot-src/' . str_replace('\\', '/', substr($class, strlen('IndexPilot\\'))) . '.php';
        if (str_starts_with($class, 'IndexPilot\\') && is_readable($file)) {
            require_once $file;
        }
    };
    spl_autoload_register($load);
    $prior = $GLOBALS['wp_query'];
    $main = $GLOBALS['wp_the_query'];
    $get = $_GET;
    $head = $GLOBALS['wp_filter']['wp_head'];
    $GLOBALS['wp_filter']['wp_head'] = new WP_Hook();
    // Keep IndexPilot's actual game module, including current-version selection,
    // without booting its unrelated admin, cron, network and database setup hooks.
    $singleton = new ReflectionProperty(IndexPilot\Plugin::class, 'instance');
    $original = $singleton->getValue();
    $plugin = new IndexPilot\Plugin();
    $singleton->setValue(null, $plugin);
    $module = $plugin->game();
    add_action('indexpilot_schema_graph', array($module, 'schema'), 10, 2);
    $prior_versions = get_option('indexpilot_deck_versions', null);
    $fixtures = array();
    $failures = array();
    $visitor = get_current_user_id();
    $method = $_SERVER['REQUEST_METHOD'] ?? null;
    $parsed = $GLOBALS['wp_actions']['parse_request'] ?? null;
    $slug = 'public-format-fixture';
    $empty = wp_insert_term('Пустой архив', 'deck_archetype', array('slug' => 'empty-format-fixture'));
    hs_integration_assert(!is_wp_error($empty), 'Missing empty archetype fixture');
    try {
        $inserted = wp_insert_term('Пример режима', 'deck_archetype', array('slug' => $slug));
        $term = get_term($inserted['term_id'], 'deck_archetype');
        foreach (array(
            'previous' => 'standart', 'wild' => 'volnyj', 'standard' => 'standart',
            'few-games' => 'tavern', 'archived' => 'volnyj', 'hidden' => 'volnyj', 'password' => 'volnyj',
        ) as $label => $mode) {
            $id = wp_insert_post(array(
                'post_type' => 'hs_deck', 'post_status' => 'publish',
                'post_title' => 'Режим ' . $label,
                'post_date' => '2025-12-01 10:0' . count($fixtures) . ':00',
                'post_password' => 'password' === $label ? wp_generate_password(12) : '',
            ));
            $fixtures[$label] = $id;
            wp_set_object_terms($id, array((int) $term->term_id), 'deck_archetype');
            wp_set_object_terms($id, $mode, 'deck_mode');
            update_post_meta($id, '_hide_from_feed', 'hidden' === $label ? '1' : '0');
        }
        update_post_meta($fixtures['archived'], '_hs_deck_archived', '1');
        update_post_meta($fixtures['few-games'], '_deck_games', '8');
        update_post_meta($fixtures['standard'], '_deck_games', '10');
        update_option('indexpilot_deck_versions', array('map' => array($fixtures['previous'] => $fixtures['standard'])));
        $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query(array('deck_archetype' => $slug, 'post_type' => 'hs_deck'));
        hs_integration_assert(is_tax('deck_archetype') && class_exists('IndexPilot\Plugin'), 'Missing term or IndexPilot fixture');
        $base = get_term_link($term);
        $context = new IndexPilot\Resolver\Context('term', (int) $term->term_id, 'deck_archetype');
        $crumbs = array(array('name' => 'Главная', 'url' => home_url('/')), array('name' => $term->name, 'url' => $base));
        // Exercise the three public-host filters only in this CLI call. The disposable
        // site's settings, HTTP responses and indexing policy stay unchanged.
        $robots = static function (bool $visible) use ($manager, $context, &$failures) {
            $public = static fn() => '1';
            add_filter('pre_option_blog_public', $public, PHP_INT_MAX);
            try {
                $ip = $manager->filter_indexpilot_robots(array('index', 'nofollow'), $context);
                $wp = $manager->filter_wp_robots(array('index' => true, 'nofollow' => true));
                $aio = $manager->filter_aioseo_robots_meta(array('index' => 'index', 'nofollow' => 'nofollow'));
                $want = $visible ? 'index' : 'noindex';
                if (!in_array($want, $ip, true) || !in_array('nofollow', $ip, true) || empty($wp[$want])
                    || empty($wp['nofollow']) || empty($aio[$want]) || empty($aio['nofollow'])) {
                    $failures[] = 'unexpected robots for ' . ($_GET['hs_mode'] ?? 'default') . ' ' . json_encode(array($ip, $wp, $aio));
                }
            } finally {
                remove_filter('pre_option_blog_public', $public, PHP_INT_MAX);
            }
        };
        $_GET = array();
        $default = apply_filters('indexpilot_canonical', $base, $context);
        // The same shortcode supplies the archive title and a subordinate heading in articles.
        $archive = $GLOBALS['wp_query'];
        wp_set_current_user(0);
        try {
            foreach (array(2 => array('h1', 'h2'), 3 => array('h2', 'h1')) as $size => $headings) {
                foreach ($headings as $heading) {
                    $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = 'h1' === $heading ? $archive : new WP_Query();
                    $html = do_shortcode('[hs_deck_archetype slug="' . $slug . '" per_page="' . $size . '"]');
                    if (!str_contains($html, "<$heading>$term->name</$heading>")) {
                        $failures[] = "incorrect $heading after warming " . $headings[0] . ' as a guest';
                    }
                }
            }
        } finally {
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = $archive;
            wp_set_current_user($visitor);
        }
        $sitemap = static function () use ($base) {
            return array_values(array_filter(HS_Manacost_SEO_Sections_Sitemap::archetype_urls(), static fn($u) => str_starts_with($u, $base)));
        };
        $standard = add_query_arg('hs_mode', 'standart', $base);
        $wild = add_query_arg('hs_mode', 'volnyj', $base);
        if ($default !== $standard || $sitemap() !== array($standard)) {
            $failures[] = 'initial sitemap does not use public mode ' . json_encode($sitemap());
        }
        add_action('wp_head', array($manager, 'render_archetype_seo_meta'), 2);
        (new IndexPilot\Compat\ForeignHead())->register();
        ob_start();
        do_action('wp_head');
        $extra = trim(ob_get_clean());
        hs_integration_assert($extra === '', 'The deck manager must leave this head to IndexPilot');
        foreach (array('standart' => 'standard', 'volnyj' => 'wild', 'tavern' => '') as $mode => $label) {
            $_GET = array('hs_mode' => $mode);
            $url = apply_filters('indexpilot_canonical', $base, $context);
            $graph = (new IndexPilot\Schema\GraphBuilder())->build(array(
                'site' => array('url' => home_url('/')),
                'page' => array('type' => 'CollectionPage', 'url' => apply_filters('indexpilot_own_url', $base, $context)),
                'breadcrumbs' => apply_filters('indexpilot_breadcrumbs', $crumbs, $context),
            ));
            do_action('indexpilot_schema_graph', $graph, $context);
            $types = array_count_values(array_column($graph->nodes(), '@type'));
            $trail = $graph->first('BreadcrumbList')['itemListElement'];
            hs_integration_assert(($types['BreadcrumbList'] ?? 0) === 1 && ($types['CollectionPage'] ?? 0) === 1
                && count($trail) === 3 && $trail[2]['item'] === $url && $url === add_query_arg('hs_mode', $mode, $base)
                && !$graph->dangling(), 'One mode-specific page and trail ' . json_encode($types));
            $list = $graph->node($url . '#decks');
            $items = $list['itemListElement'] ?? array();
            $expected = $label ? array(get_permalink($fixtures[$label])) : array();
            if (array_column($items, 'url') !== $expected || ($list['numberOfItems'] ?? 0) !== count($expected)
                || ($label && (1 !== ($types['ItemList'] ?? 0) || $graph->first('CollectionPage')['mainEntity']['@id'] !== $url . '#decks'))) {
                $failures[] = 'public ' . $mode . ' ItemList ' . json_encode(array_column($items, 'url'));
            }
            $robots('' !== $label);
            $feed = $manager->archetype_shortcode(array('slug' => $slug));
            foreach (array('standard', 'wild', 'few-games', 'archived', 'hidden', 'password') as $key) {
                if (str_contains($feed, 'data-deck-id="' . $fixtures[$key] . '"') !== ($key === $label)) {
                    $failures[] = 'visible ' . $mode . ' ' . $key;
                }
            }
        }
        // A warmed XML list must also stop advertising a newly hidden last deck.
        wp_update_post(array('ID' => $fixtures['standard'], 'post_password' => wp_generate_password(12)));
        update_post_meta($fixtures['previous'], '_hs_deck_archived', '1');
        if ($sitemap() !== array($wild)) {
            $failures[] = 'the remaining wild deck must own the archive';
        }
        update_post_meta($fixtures['wild'], '_hide_from_feed', '1');
        $_GET = array();
        $robots(false);
        if ($sitemap()) {
            $failures[] = 'an archive without public decks cannot be listed';
        }
        update_post_meta($fixtures['few-games'], '_deck_games', '10');
        if ($sitemap() !== array(add_query_arg('hs_mode', 'tavern', $base))) {
            $failures[] = 'a deck at the game threshold must restore the archive';
        }
        update_post_meta($fixtures['few-games'], '_deck_games', '9');
        if ($sitemap()) {
            $failures[] = 'falling below the game threshold must unlist the archive';
        }
        update_post_meta($fixtures['few-games'], '_deck_games', '0');
        if ($sitemap() !== array(add_query_arg('hs_mode', 'tavern', $base))) {
            $failures[] = 'decks without statistics must remain eligible';
        }
        wp_set_object_terms($fixtures['few-games'], 'volnyj', 'deck_mode');
        if ($sitemap() !== array($wild) || apply_filters('indexpilot_canonical', $base, $context) !== $wild) {
            $failures[] = 'changing the only public mode must refresh the archive and sitemap together';
        }

        // Distinct builds and distinct archives can share a title.
        // A numeric slug in a public URL still denotes a slug, never a term ID.
        $peer_slug = '987453211';
        $peer = wp_insert_term($term->name, 'deck_archetype', array('slug' => $peer_slug));
        hs_integration_assert(!is_wp_error($peer), 'Missing second archive with the same name');
        $page_size = static fn() => 3;
        $builds = $codes = $extra = array();
        $seen = $titles = array();
        $limited = static fn($html) => preg_match_all('/data-deck-id="(\d+)"/', $html, $match) ? array_map('intval', $match[1]) : array();
        add_filter('pre_option_hs_decks_per_page', $page_size);
        try {
            update_post_meta($fixtures['few-games'], '_hide_from_feed', '1');
            for ($n = 0; $n < 10; $n++) {
                $id = wp_insert_post(array(
                    'post_type' => 'hs_deck', 'post_status' => 'publish', 'post_title' => 'Общий заголовок',
                    'post_date' => sprintf('2025-11-%02d 12:00:00', 10 - $n),
                ));
                $extra[] = $id;
                $codes[$id] = base64_encode("\x00\x01\x01\x01\xfd\x04\x01" . chr(30 + $n) . "\x00\x00");
                update_post_meta($id, '_deck_code', $codes[$id]);
                update_post_meta($id, '_hide_from_feed', '0');
                update_post_meta($id, '_deck_games', 20 + $n);
                wp_set_object_terms($id, array((int) ($n < 8 ? $term->term_id : $peer['term_id'])), 'deck_archetype');
                wp_set_object_terms($id, 'volnyj', 'deck_mode');
                wp_set_object_terms($id, 'voin', 'deck_class');
                if ($n < 8) {
                    $builds[] = $id;
                }
            }
            // Some old imports created two posts at exactly the same permalink.
            $same_slug = static fn() => get_post_field('post_name', $builds[4]);
            add_filter('pre_wp_unique_post_slug', $same_slug);
            try {
                $older = wp_insert_post(array(
                    'post_type' => 'hs_deck', 'post_status' => 'publish',
                    'post_title' => 'Импорт', 'post_date' => '2025-10-25 12:00:00',
                ));
            } finally {
                remove_filter('pre_wp_unique_post_slug', $same_slug);
            }
            $extra[] = $older;
            update_post_meta($older, '_deck_code', $codes[$builds[4]]);
            update_post_meta($older, '_hide_from_feed', '0');
            wp_set_object_terms($older, array((int) $term->term_id), 'deck_archetype');
            wp_set_object_terms($older, 'volnyj', 'deck_mode');
            hs_integration_assert(get_permalink($older) === get_permalink($builds[4]), 'Missing repeated deck permalink');
            wp_set_current_user(0);
            foreach (array(1, 2, 3) as $page) {
                $_GET = array('hs_mode' => 'volnyj', 'hs_page' => $page);
                $expected = array_slice($builds, 3 * ($page - 1), 3);
                $url = $page === 1 ? $wild : add_query_arg('hs_page', $page, $wild);
                $html = $manager->archetype_shortcode(array('slug' => $slug));
                $seen = array_merge($seen, $limited($html));
                $items = apply_filters('hs_decks_archetype_schema_items', null, (int) $term->term_id);
                $titles[] = apply_filters('indexpilot_title', '', $context);
                $description = apply_filters('indexpilot_description', '', $context);
                if ($limited($html) !== $expected || array_column($items, 'id') !== $expected
                    || !str_contains($description, '8 колод') || !str_contains($description, '10.11.2025')
                    || apply_filters('indexpilot_canonical', $base, $context) !== $url
                    || apply_filters('indexpilot_own_url', $base, $context) !== $url) {
                    $failures[] = "builds, graph or canonical differ on archive page $page";
                }
                foreach ($expected as $id) {
                    if (!str_contains($html, 'data-code="' . $codes[$id] . '"')) {
                        $failures[] = "missing distinct code on page $page";
                    }
                }
                if ($page < 3 && !str_contains(html_entity_decode($html), '/deck-archetype/' . $slug . '/?hs_mode=volnyj&hs_page=' . ($page + 1))) {
                    $failures[] = 'missing next archive link without JavaScript';
                }
                $robots(true);
            }
            if ($seen !== $builds || count(array_unique($titles)) !== 3) {
                $failures[] = 'eight different codes with one title need three identifiable pages';
            }
            hs_integration_ad_rotation($manager, $slug, $builds, $limited, $failures);
            // Force two SQL pages after the scan. The repeated URL first appears on the second page.
            add_filter('hs_decks_feed_filter_scan_limit', '__return_zero');
            try {
                $_GET = array('hs_archetype' => $slug, 'hs_page' => 2);
                if ($limited(do_shortcode('[hs_decks deck="8"]'))) {
                    $failures[] = 'Archive SQL pagination repeated a link beyond the scan limit';
                }
                foreach (array('', 'volnyj') as $mode) {
                    $_GET['hs_mode'] = $mode;
                    foreach (array(2, 3) as $page) {
                        $_GET['hs_page'] = $page;
                        $html = do_shortcode('[hs_decks deck="3"]');
                        if ($limited($html) !== array_slice($builds, 3 * ($page - 1), 3) || !str_contains($html, 'из 8')) {
                            $failures[] = "Duplicate archive link or wrong total on SQL page $page for mode $mode";
                        }
                    }
                }
            } finally {
                remove_filter('hs_decks_feed_filter_scan_limit', '__return_zero');
            }
            foreach (array('Общий', 'заголовок', '') as $search) {
                $_GET = array('hs_mode' => 'volnyj', 'hs_search' => $search, 'hs_class' => 'voin', 'hs_games_min' => '10');
                $markup = $manager->archetype_shortcode(array('slug' => $slug, 'per_page' => 4));
                preg_match('#href="([^"]*hs_page=2[^"]*)"#', html_entity_decode($markup), $link);
                parse_str(wp_parse_url($link[1] ?? '', PHP_URL_QUERY) ?? '', $next);
                if (($next['hs_class'] ?? '') !== 'voin' || ($next['hs_games_min'] ?? '') !== '10') {
                    $failures[] = 'archive pagination lost the class or games filter';
                }
                if (($next['hs_search'] ?? '') !== $search) {
                    $failures[] = 'archive pagination reused a search term';
                }
            }
            $_GET = array('hs_mode' => 'volnyj', 'hs_page' => 4);
            $robots(false);
            // A bookmark can outlive the last page. Offer a way back without claiming to show its decks.
            $_GET['hs_class'] = 'voin';
            foreach (array(3 => 3, 10 => 1) as $size => $last) {
                $html = $manager->archetype_shortcode(array('slug' => $slug, 'per_page' => $size));
                $tags = new WP_HTML_Tag_Processor($html);
                $found = $tags->next_tag(array('tag_name' => 'A', 'class_name' => 'hs-page-btn'));
                $href = $found ? (string) $tags->get_attribute('href') : '';
                parse_str(wp_parse_url($href, PHP_URL_QUERY) ?? '', $back);
                if ($limited($html) || preg_match('/Показано:\s*\d|колоды\s+\d+–\d+/u', wp_strip_all_tags($html))
                    || !$found || (int) $tags->get_attribute('data-page') !== $last || $tags->get_attribute('aria-current')
                    || wp_parse_url($href, PHP_URL_PATH) !== '/deck-archetype/' . $slug . '/'
                    || ($back['hs_mode'] ?? '') !== 'volnyj' || ($back['hs_class'] ?? '') !== 'voin'
                    || ($back['hs_page'] ?? null) !== ($last > 1 ? (string) $last : null)) {
                    $failures[] = "Empty page must link back to archive page $last with its filters and no invented range";
                }
            }
            $_GET = array('hs_archetype' => $peer_slug);
            if ($limited(do_shortcode('[hs_decks deck="5"]')) !== array_slice($extra, 8, 2)) {
                $failures[] = 'numeric archive slug was treated as a term ID';
            }
            $_GET = array('hs_mode' => 'volnyj');
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query(array('deck_archetype' => $peer_slug, 'post_type' => 'hs_deck'));
            if (get_queried_object_id() !== (int) $peer['term_id'] || $titles[0] === $manager->filter_aioseo_archetype_title('')
                || !str_contains($manager->filter_aioseo_archetype_description(''), '2 колоды')) {
                $failures[] = 'archives with the same name must describe their own selection';
            }
        } finally {
            wp_set_current_user($visitor);
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = $archive;
            remove_filter('pre_option_hs_decks_per_page', $page_size);
            foreach ($extra as $id) {
                wp_delete_post($id, true);
            }
            wp_delete_term($peer['term_id'], 'deck_archetype');
            update_post_meta($fixtures['few-games'], '_hide_from_feed', '0');
            $_GET = array();
        }

        // Recreate a legacy collision that normal WordPress inserts now prevent.
        $duplicate = static function ($data, $id) use ($empty, $term) {
            if ((int) $id === (int) $empty['term_id']) {
                $data['slug'] = $term->slug;
                $data['name'] = $term->name;
            }
            return $data;
        };
        add_filter('wp_update_term_data', $duplicate, 10, 2);
        try {
            $changed = wp_update_term($empty['term_id'], 'deck_archetype', array('name' => 'Старый архив'));
        } finally {
            remove_filter('wp_update_term_data', $duplicate, 10);
        }
        $empty_term = get_term($empty['term_id'], 'deck_archetype');
        hs_integration_assert(!is_wp_error($changed) && $empty_term->slug === $slug && !$empty_term->count, 'Missing legacy slug collision');

        // Without ORDER BY the native lookup may return either row.
        $lookup = static fn() => get_term_by('slug', $slug, 'deck_archetype')->term_id;
        $hooks = $GLOBALS['wp_filter']['get_terms_args'] ?? null;
        unset($GLOBALS['wp_filter']['get_terms_args']);
        try {
            $native = $lookup();
        } finally {
            if ($hooks) {
                $GLOBALS['wp_filter']['get_terms_args'] = $hooks;
            }
        }
        $_SERVER['REQUEST_METHOD'] = 'GET';
        unset($GLOBALS['wp_actions']['parse_request']);
        if ($lookup() !== $native) {
            $failures[] = 'command-line lookup changed';
        }
        $GLOBALS['wp_actions']['parse_request'] = 1;
        foreach (array('wp_doing_cron', 'wp_is_rest_endpoint', 'wp_doing_ajax') as $background) {
            add_filter($background, '__return_true');
            try {
                $saved = wp_update_term($native, 'deck_archetype', array('slug' => $slug, 'description' => $background));
                if ($lookup() !== $native || is_wp_error($saved) || get_term($native, 'deck_archetype')->description !== $background) {
                    $failures[] = 'native term edit changed in ' . $background;
                }
            } finally {
                remove_filter($background, '__return_true');
            }
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        if ($lookup() !== $native) {
            $failures[] = 'term selection changed on POST';
        }
        // A database can return the populated term first even without our filter.
        // Force an empty-first native order, preserving explicit public ordering.
        $empty_first = static function ($args, $taxonomies) use ($slug) {
            if ($taxonomies === array('deck_archetype') && (array) $args['slug'] === array($slug) && $args['orderby'] === 'none') {
                $args['orderby'] = 'count';
                $args['order'] = 'ASC';
            }
            return $args;
        };
        add_filter('get_terms_args', $empty_first, 99, 2);
        wp_set_current_user(0);
        $_GET = array('hs_archetype' => $slug);
        try {
            foreach (array('POST', 'GET', 'HEAD', 'POST') as $method_name) {
                $_SERVER['REQUEST_METHOD'] = $method_name;
                $expected = $method_name === 'POST' ? array() : array($fixtures['few-games']);
                if ($limited(do_shortcode('[hs_decks deck="21"]')) !== $expected) {
                    $failures[] = "cached public archive changed in $method_name";
                }
            }
            hs_integration_related_deck_cache($manager, $fixtures, $failures);
        } finally {
            remove_filter('get_terms_args', $empty_first, 99);
            $_GET = array();
        }
        foreach (array('wp_ajax_nopriv_hs_decks_filter', 'wp_ajax_hs_decks_filter') as $hook) {
            // Only dispatch the read under test. Avoid terminating this WP-CLI process via wp_send_json().
            $registered = $GLOBALS['wp_filter'][$hook];
            $GLOBALS['wp_filter'][$hook] = new WP_Hook();
            $selected = null;
            add_action($hook, static function () use ($lookup, &$selected) {
                $selected = $lookup();
            });
            add_filter('wp_doing_ajax', '__return_true');
            try {
                do_action($hook);
            } finally {
                remove_filter('wp_doing_ajax', '__return_true');
                $GLOBALS['wp_filter'][$hook] = $registered;
            }
            if ($selected !== $term->term_id) {
                $failures[] = 'empty archive selected by ' . $hook;
            }
        }
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        hs_integration_assert($lookup() === $term->term_id, 'HEAD should open the populated term');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $explicit = get_terms(array(
            'taxonomy' => 'deck_archetype', 'slug' => $slug, 'get' => 'all',
            'number' => 1, 'orderby' => 'count', 'order' => 'ASC',
        ));
        hs_integration_assert(($explicit[0]->term_id ?? 0) === $empty_term->term_id, 'Explicit ordering should still find the empty term');
        foreach (array(array(), array('hs_mode' => 'volnyj')) as $request) {
            $_GET = $request;
            $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query(array('deck_archetype' => $slug, 'post_type' => 'hs_deck'));
            if (get_queried_object_id() !== $term->term_id
                || !in_array($fixtures['few-games'], wp_list_pluck($GLOBALS['wp_query']->posts, 'ID'), true)) {
                $failures[] = 'duplicate slug hides the populated term from the archive query';
            }
            $feed = $manager->archetype_shortcode(array('slug' => $slug));
            $items = apply_filters('hs_decks_archetype_schema_items', null, (int) $term->term_id);
            if (!str_contains($feed, 'data-deck-id="' . $fixtures['few-games'] . '"')
                || str_contains($feed, 'data-deck-id="' . $fixtures['password'] . '"')
                || !is_array($items) || array_column($items, 'id') !== array($fixtures['few-games'])
                || apply_filters('indexpilot_canonical', $base, $context) !== $wild || $sitemap() !== array($wild)) {
                $failures[] = 'duplicate slug breaks agreement between feed, schema, canonical and XML';
            }
            $robots(true);
        }
        update_post_meta($fixtures['few-games'], '_hide_from_feed', '1');
        $robots(false);
        hs_integration_assert(!$sitemap(), 'A populated duplicate without public decks must stay out of XML');
        hs_integration_assert((int) get_term($empty['term_id'], 'deck_archetype')->count === 0, 'Resolving the archive must not reassign any decks');

        // RSS and Atom print the main query, even when no decks are visible.
        foreach (array('rss2', 'atom') as $format) {
            $_GET = array('feed' => $format);
            $query = $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query();
            $query->query(array('deck_archetype' => $slug, 'post_type' => 'hs_deck', 'feed' => $format));
            hs_integration_assert(is_feed($format), 'The native syndication query was not exercised');
            if ($native !== get_queried_object_id() || ($native === $empty_term->term_id && $query->posts)) {
                $failures[] = 'native term selection changed in ' . $format;
            }
        }
    } finally {
        if (null === $method) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $method;
        }
        if (null === $parsed) {
            unset($GLOBALS['wp_actions']['parse_request']);
        } else {
            $GLOBALS['wp_actions']['parse_request'] = $parsed;
        }
        wp_set_current_user($visitor);
        remove_action('indexpilot_schema_graph', array($module, 'schema'), 10);
        $singleton->setValue(null, $original);
        if ($prior_versions === null) {
            delete_option('indexpilot_deck_versions');
        } else {
            update_option('indexpilot_deck_versions', $prior_versions);
        }
        foreach ($fixtures as $id) {
            wp_delete_post($id, true);
        }
        wp_delete_term($term->term_id, 'deck_archetype');
        wp_delete_term($empty['term_id'], 'deck_archetype');
        $GLOBALS['wp_filter']['wp_head'] = $head;
        $GLOBALS['wp_query'] = $prior;
        $GLOBALS['wp_the_query'] = $main;
        $_GET = $get;
        spl_autoload_unregister($load);
    }
    hs_integration_assert(!$failures, implode(' | ', $failures));
})($card_manager);
