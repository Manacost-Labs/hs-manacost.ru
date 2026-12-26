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
    def test_ad_assets_follow_bytes_on_public_and_admin_screens(self):
        plugin = ROOT / "wordpress/mu-plugins/hs-manacost-ad-slots"
        probe = """
        define('ABSPATH', __DIR__);
        function wp_enqueue_style($id,$file,$deps,$ver){$GLOBALS['versions'][$file]=$ver;}
        function wp_enqueue_script($id,$file,$deps,$ver){$GLOBALS['versions'][$file]=$ver;}
        function wp_localize_script(...$args){}
        function wp_enqueue_media(){}
        function admin_url($path){return $path;}
        function plugins_url($path){return $path;}
        function add_submenu_page($parent,$title,$label,$cap,$slug){return $slug;}
        function current_user_can($cap){return true;}
        function get_current_screen(){return (object)['post_type'=>'post'];}
        class HS_Ad_Slots_Preview {static function active(){return true;}}
        class HS_Ad_Slots_Stats {const ACTION='hit', MAX_IDS=10;}
        class HS_Ad_Slots_Model {const CAP='manage_options'; static function attention(){return [];}}
        class HS_Ad_Slots_Catalog {static function all(){return [];}}
        require 'render.php';
        require 'editor.php';
        require 'admin.php';
        HS_Ad_Slots_Render::styles();
        HS_Ad_Slots_Admin::menu();
        HS_Ad_Slots_Admin::assets(HS_Ad_Slots_Admin::SLUG);
        HS_Ad_Slots_Editor::assets('post.php');
        echo json_encode($versions);
        """
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp) / plugin.name
            directory.mkdir()
            for name in ("render.php", "editor.php", "admin.php"):
                shutil.copy(plugin / name, directory)
            shared = plugin.parent / "hs-static-assets"
            shutil.copytree(shared, directory.parent / shared.name)
            assets = ["public.css", "public.js", "showcase.css", "admin.css", "admin.js", "editor.css", "editor.js"]
            for name in assets:
                (directory / name).write_text(name)
            for stamp, change in [(100, False), (200, False), (200, True)]:
                if change:
                    (directory / "public.js").write_text("new script")
                for name in assets:
                    os.utime(directory / name, (stamp, stamp))
                versions = json.loads(subprocess.check_output(["php", "-r", probe], cwd=directory))
                expected = {name: hashlib.sha256((directory / name).read_bytes()).hexdigest()[:16] for name in assets}
                self.assertEqual(expected, versions)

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
