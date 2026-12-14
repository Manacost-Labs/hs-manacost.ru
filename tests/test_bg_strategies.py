"""Public strategy snapshot and virtual page boundaries."""
import json
import re
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / 'wordpress/mu-plugins/hs-bg-strategies'


class StrategiesTest(unittest.TestCase):
    def test_snapshot(self):
        data = json.loads((PLUGIN / 'catalog.json').read_text())
        rows = data['rows']
        self.assertEqual(len(rows), 22)
        self.assertEqual(sum(len(row['boards']) for row in rows.values()), 93)
        self.assertEqual([sum(key in row['sources'] for row in rows.values()) for key in ('hs', 'fs')], [19, 16])
        self.assertEqual(rows['murloc-hand']['title'], 'АПМ Мурлоки')
        self.assertEqual(len({data['cards'][r['portrait']]['art'] for r in rows.values()}), len(rows))
        for slug, row in rows.items():
            self.assertTrue(any(row['portrait'] in src['ids'] for src in row['sources'].values()), slug)
            self.assertRegex(slug, '^[a-z0-9-]+$')
            for key, source in row['sources'].items():
                self.assertIn(source['tier'], ['S', 'A', 'B', 'C'])
                self.assertRegex(source['link'], r'^https://(hsreplay\.net|www\.firestoneapp\.com)/')
                for card in source['ids'] + source['extra']:
                    self.assertTrue(data['cards'][card]['full'])
                if key == 'fs':
                    for period in ('patch', '3', '7'):
                        for mmr in ('100', '50', '25', '10', '1'):
                            self.assertEqual(len(source['stats'][period][mmr]), 2)
            for board in row['boards']:
                self.assertTrue(1 <= len(board['members']) <= 7)
                for member in board['members']:
                    self.assertIn(member['k'], data['cards'])
        referenced = set(re.findall(r'assets/([a-z0-9]+\.\w+)', json.dumps(data)))
        self.assertEqual(referenced, {path.name for path in (PLUGIN / 'assets').iterdir()})

    def test_automation(self):
        subprocess.run(["php", "tests/bg-strategies/automation.php"], cwd=ROOT, check=True)

    def test_hourly_sync(self):
        subprocess.run(['php', 'tests/bg-strategies/sync.php'], cwd=ROOT, check=True)

    def test_routes(self):
        subprocess.run(['php', 'tests/bg-strategies/routes.php'], cwd=ROOT, check=True)

    def test_script(self):
        subprocess.run(['node', '--check', PLUGIN / 'strategies.js'], check=True)
