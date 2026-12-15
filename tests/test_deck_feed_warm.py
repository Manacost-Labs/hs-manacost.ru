"""WP-CLI only, one anonymous first page per canonical deck class."""
from pathlib import Path
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[1]
RUNNER = """
define('WP_CLI', true);
define('ABSPATH', '/');
class WP_CLI {
    public static function error($message) { fwrite(STDERR, $message); exit(1); }
    public static function success($message) { echo $message; }
}
function home_url() { return 'https://' . $GLOBALS['argv'][1]; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function is_user_logged_in() { return 'user' === $GLOBALS['argv'][3]; }
class HS_Manacost_SEO_Decks_Routes { const CLASSES = ['mag'=>[], 'voin'=>[]]; }
class HS_Decks_Manager {
    public function warm_public_feed($slug) {
        echo '[' . $slug . ']';
        return $slug !== $GLOBALS['argv'][3];
    }
}
$hs_decks_manager = new HS_Decks_Manager();
$args = [$argv[2]];
require 'ops/performance/warm-deck-feed.php';
"""


class WarmDeckFeedTest(unittest.TestCase):
    def run_cli(self, host, target, flag='ok'):
        return subprocess.run(['php', '-r', RUNNER, host, target, flag], cwd=ROOT,
                              capture_output=True, text=True, timeout=4)

    def test_only_canonical_classes_in_order(self):
        for host in ('hs-manacost.ru', 'test.hs-manacost.ru'):
            result = self.run_cli(host, host)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertTrue(result.stdout.startswith('[][mag][voin]'))

    def test_wrong_site_or_authenticated_context_does_no_work(self):
        for case in [('test.hs-manacost.ru', 'hs-manacost.ru'), ('other', 'other'),
                     ('hs-manacost.ru', 'hs-manacost.ru', 'user')]:
            result = self.run_cli(*case)
            self.assertEqual(result.returncode, 1)
            self.assertEqual(result.stdout, '')

    def test_fail_fast_when_cache_did_not_persist(self):
        result = self.run_cli('hs-manacost.ru', 'hs-manacost.ru', 'mag')
        self.assertEqual(result.returncode, 1)
        self.assertEqual(result.stdout, '[][mag]')
