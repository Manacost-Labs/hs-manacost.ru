"""Contracts for Newspaper queries on articles."""
import json
from pathlib import Path
import subprocess
import unittest


class PageFeeds(unittest.TestCase):
    def test_exclude_rendered_articles_only(self):
        fixture = Path(__file__).parent / 'fixtures/page-feeds.php'
        result = json.loads(subprocess.check_output(['php', str(fixture)]))
        self.assertCountEqual(result[0]['post__not_in'], [9, 12, 17])
        self.assertEqual(result[1]['post__in'], [0])
        self.assertEqual(result[2]['post__in'], [18, 5])
        self.assertEqual(result[3], {'post_type': 'hs_deck'})
        self.assertEqual(result[4], [[12, 17, 3, 4]] * 4)
        self.assertEqual(result[5], [[21, 22], [23, 24], [25]])
        # Offset grids continue an earlier block; excluding its articles would skip later ones.
        self.assertEqual(result[6], {'offset': 2, 'posts_per_page': 3})
        self.assertEqual(result[7], {'offset': 5, 'post__in': [17, 30]})

    def test_home_next_prev(self):
        fixture = Path(__file__).parent / 'fixtures/page-feeds.php'
        result = json.loads(subprocess.check_output(['php', str(fixture), 'home']))
        bg, guides, curated = map(json.loads, result[:3])
        self.assertEqual(curated['post_ids'], '1,2')
        self.assertEqual(guides['td_ajax_filter_type'], 'td_category_ids_filter')
        self.assertEqual(guides['custom_title'], 'Класс:')

        # Use module positions as IDs. Later candidates are synthetic.
        def pages(attrs, candidates):
            excluded = {-int(i) for i in attrs['post_ids'].split(',')}
            remaining = [i for i in candidates if i not in excluded]
            size = int(attrs['limit'])
            return remaining[:size], remaining[size:2 * size]

        first, second = pages(bg, [1, 30, 29, 42, 43])
        self.assertEqual(second, [42, 43])
        classes, more = pages(guides, [2, 4, 36, 37, 31, 34, 35, 38, 44, 45, 46, 47, 48])
        self.assertEqual(more, [44, 45, 46, 47, 48])
        home = list(range(1, 29)) + first + [31, 32, 33] + classes + [39, 40, 41]
        self.assertEqual(len(home), 41)
        self.assertEqual(len(set(home)), 41)

    def test_vip_grid_skips_all_lead_stories_without_skipping_unseen_stories(self):
        fixture = Path(__file__).parent / 'fixtures/page-feeds.php'
        result = json.loads(subprocess.check_output(['php', str(fixture), 'home']))
        vip, continuation, other, curated, paged, custom_type = result[3]
        self.assertEqual(vip['post_status'], 'publish')
        self.assertEqual(vip['meta_query'], [{'key': 'visibility', 'compare': 'NOT EXISTS'}])
        available = [post for post in (2, 3, 6, 101, 15, 16, 17, 18)
                     if post not in vip['post__not_in']]
        start = vip.get('offset', 0)
        self.assertEqual(available[start:start + vip['posts_per_page']], [15, 16, 17])
        for grid, offset in ((continuation, 5), (other, 1), (curated, 1), (paged, 1), (custom_type, 1)):
            self.assertEqual(grid['post__not_in'], [101])
            self.assertEqual(grid['offset'], offset)
