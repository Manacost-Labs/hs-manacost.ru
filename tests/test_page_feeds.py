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
