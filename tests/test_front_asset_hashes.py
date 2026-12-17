"""Public immutable asset versions follow bytes, independently of deploy timestamps."""
import hashlib
import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DECK = ROOT / "wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php"
PAGE = ROOT / "wordpress/mu-plugins/hs-card-library/page.php"
FILES = ["assets/css/hs-decks-front.css", "assets/js/hs-decks-front.js", "library.css", "library.js", "versions.js"]
PROBE = """
define('ABSPATH', __DIR__);
define('UNIFIED_HS_PLUGINS_DIR', getcwd().'/');
define('UNIFIED_HS_PLUGINS_URL', '/decks/');
function wp_register_style($id,$url,$deps,$ver){$GLOBALS['versions'][]=$ver;}
function wp_register_script($id,$url,$deps,$ver){$GLOBALS['versions'][]=$ver;}
function wp_localize_script(...$args){}
function wp_create_nonce($key){return '';}
function admin_url($path){return $path;}
require $argv[1];
require 'page.php';
(new ReflectionClass('HS_Decks_Manager'))->newInstanceWithoutConstructor()->enqueue_scripts();
$version = new ReflectionMethod('HS_Card_Library_Page', 'version');
foreach (['library.css','library.js','versions.js'] as $name) {
    $versions[]=$version->invoke(null,$name);
}
echo json_encode($versions);
"""


class AssetHashTest(unittest.TestCase):
    def test_asset_versions(self):
        with tempfile.TemporaryDirectory() as tmp:
            shutil.copy(PAGE, tmp)
            paths = [Path(tmp) / name for name in FILES]
            for path in paths:
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(path.name.encode())
            for stamp, change in [(100, False), (200, False), (200, True)]:
                for path in paths:
                    if change:
                        path.write_bytes(path.read_bytes().upper())
                    os.utime(path, (stamp, stamp))
                actual = subprocess.check_output(["php", "-r", PROBE, str(DECK)], cwd=tmp)
                self.assertEqual(json.loads(actual), [hashlib.sha256(p.read_bytes()).hexdigest()[:16] for p in paths])
