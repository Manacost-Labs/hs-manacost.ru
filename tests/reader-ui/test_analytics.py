"""Private reader analytics, through the WordPress handler with synthetic data."""
import json
import subprocess
import unittest
from pathlib import Path


def lookup(case, *args):
    return subprocess.check_output(['php', str(Path(__file__).with_name('analytics-fixture.php')), case, *args], text=True)


class ReaderAnalytics(unittest.TestCase):
    def test_denies_non_admins_invalid_nonce_method_and_bad_id_before_transport(self):
        for case, expected in [('editor', 'denied:403'), ('custom', 'denied:403'),
                               ('csrf', 'nonce'), ('get', 'error:405'), ('bad', 'error:400')]:
            with self.subTest(case=case):
                self.assertEqual(lookup(case), expected)

    def test_lookup_and_recommendations(self):
        for name in ['<Clan>42', 'id42', '#42', '@Wolf', '42', '😀' * 40]:
            self.assertEqual(json.loads(lookup('literal', name)), {'matches': [51]})
        self.assertEqual(json.loads(lookup('nickname')), {'matches': [42, 43]})
        data = json.loads(lookup('report'))['report']
        self.assertEqual(data['number'], 42)
        self.assertNotIn('readIds', data)
        self.assertEqual(data['activity'][0]['longReads'], 1)
        self.assertEqual([x['title'] for x in data['recommendations']], ['Статья 12'])

    def test_no_report_and_service_error_are_distinct(self):
        self.assertEqual(json.loads(lookup('empty')), {'report': None})
        self.assertEqual(lookup('invalid'), 'error:503')
