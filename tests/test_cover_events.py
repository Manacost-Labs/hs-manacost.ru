"""Public listing events must not use a remote service in tests."""
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class CoverEventTest(unittest.TestCase):
    @unittest.skipUnless(shutil.which("node"), "node needed")
    def test_browser_contract(self):
        subprocess.run(["node", "--test", "tests/cover-events/events.cjs"], cwd=ROOT, check=True)

    def test_newspaper_mapping(self):
        script = """
        define('ABSPATH','/');
        function get_post_thumbnail_id($p){return 884;}
        function get_permalink($p){return 'https://hs-manacost.ru/example/';}
        function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
        class WP_Post { public $ID=25,$post_type='post',$post_status='draft',$post_password=''; }
        require 'wordpress/mu-plugins/plausible-analytics/covers.php';
        $p=new WP_Post();
        Manacost_Cover_Events::remember(null,$p);
        Manacost_Cover_Events::metadata();
        $p->post_status='publish';
        Manacost_Cover_Events::remember(null,$p);
        Manacost_Cover_Events::metadata();
        """
        result = subprocess.run(["php", "-r", script], cwd=ROOT, capture_output=True, text=True, check=True)
        self.assertIn('>[]</script>', result.stdout)
        self.assertIn('{"https://hs-manacost.ru/example/":[25,884]}', result.stdout)
