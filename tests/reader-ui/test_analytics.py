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
        data = json.loads(lookup('report'))['report']
        self.assertEqual(data['number'], 42)
        self.assertNotIn('readIds', data)
        self.assertEqual(data['activeSeconds'], 3725)
        self.assertEqual(sum(row['seconds'] for row in data['activeDays']), 3725)
        self.assertEqual(data['activity'][0]['longReads'], 1)
        self.assertEqual([x['title'] for x in data['recommendations']], ['Статья 12'])

        self.assertEqual(data['reading'], [
            {'title': 'Статья 10', 'path': '/guide-10/', 'date': '2027-01-01', 'seconds': 60, 'saved': True},
            {'title': '', 'path': '', 'date': '2027-01-01', 'seconds': 15, 'saved': False}])

    def test_directory_filters_and_private_fields(self):
        # The search reaches the service exactly as typed.
        for name in ['', '<Clan>42', 'id42', '#42', '@Wolf', '42', '😀' * 40]:
            with self.subTest(search=name):
                self.assertEqual(json.loads(lookup('directory', name)), {
                    'readers': [{'number': 42, 'nickname': 'Игрок', 'avatarVersion': None, 'favoriteClass': 'mage',
                                 'articles': 2, 'activeSeconds': 3725, 'days': 1, 'saved': 1, 'lastDate': '2027-01-01'}],
                    'total': 21, 'sums': {'articles': 2, 'saved': 1, 'activeSeconds': 3725}})
        for bad in [{'page': '0'}, {'page': ''}, {'page': ['1']}, {'hero': 'unknown'}, {'days': '90'}, {'days': '07'},
                    {'sort': 'unknown'}, {'search': 'a\nb'}, {'search': 'я' * 81}, {'number': '-1'}, {'number': '1.5'}]:
            with self.subTest(bad=bad):
                self.assertEqual(lookup('directory', '', json.dumps(bad)), 'error:400')

    def test_no_report_and_service_error_are_distinct(self):
        self.assertEqual(json.loads(lookup('empty')), {'report': None})
        self.assertEqual(lookup('invalid'), 'error:503')
