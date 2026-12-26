"""Public strategy snapshot and virtual page boundaries."""
import json
import re
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / 'wordpress/mu-plugins/hs-bg-strategies'


class StrategiesTest(unittest.TestCase):
    def test_strategy_cover_is_local_and_independent_of_the_archive(self):
        result = subprocess.run(['php', '-r', """
            define('ABSPATH', __DIR__);
            function add_shortcode(...$args) {}
            function add_action(...$args) {}
            function add_filter($tag, $callback) { $GLOBALS['filters'][$tag] = $callback; }
            function wp_json_file_decode(...$args) { return ['rows' => $GLOBALS['rows']]; }
            function plugin_dir_url($path) { return '/mu/' . basename(dirname($path)) . '/'; }
            require 'hs-bg-strategies.php';
            $cover = $filters['hs_bg_strategy_cover'];
            $rows = [['cover'=>'https://example.test/x.webp'], ['cover'=>'assets/../x.webp'], false];
            $empty = $cover('');
            $rows[] = ['cover'=>'assets/abc123.webp'];
            echo json_encode([$empty, $cover('')]);
        """], cwd=PLUGIN.parent, text=True, capture_output=True, timeout=10)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(['', '/mu/hs-bg-strategies/assets/abc123.webp'], json.loads(result.stdout))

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
