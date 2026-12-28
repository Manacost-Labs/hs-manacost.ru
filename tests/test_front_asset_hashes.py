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
FILES = ["assets/css/hs-decks-front.css", "assets/js/hs-deck-picture.js", "assets/js/hs-decks-front.js", "library.css", "library.js", "versions.js"]
PROBE = """
define('ABSPATH', __DIR__);
define('UNIFIED_HS_PLUGINS_DIR', getcwd().'/');
define('UNIFIED_HS_PLUGINS_URL', '/decks/');
function wp_register_style($id,$url,$deps,$ver){$GLOBALS['versions'][]=$ver;}
function wp_register_script($id,$url,$deps,$ver){$GLOBALS['versions'][]=$ver;}
function wp_localize_script(...$args){}
function wp_create_nonce($key){return '';}
function admin_url($path){return $path;}
function plugins_url($path,$file){return '/decks/'.$path;}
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
    def copy_page_helpers(self, root):
        for name in ("common-virtual-page", "common-static-assets"):
            shutil.copytree(PAGE.parent.parent / name, Path(root) / name)

    def test_virtual_pages_get_only_the_masthead_and_archives_also_get_a_fresh_pager(self):
        probe = """
        define('ABSPATH', __DIR__);
        class WP_Term {}
        function get_queried_object(){return new WP_Term();}
        function is_category(){return true;}
        function is_feed(){return false;}
        function plugin_dir_url($file){return basename(dirname($file)).'/';}
        function wp_enqueue_style($id,$file,$deps,$ver){$GLOBALS['versions'][]=[$id,$file,$ver];}
        function wp_enqueue_script($id,$file,$deps,$ver){$GLOBALS['versions'][]=[$id,$file,$ver];}
        require 'archive.php';
        HS_Section_Masthead::enqueue_style();
        HS_Category_Archive::enqueue();
        echo json_encode($versions);
        """
        with tempfile.TemporaryDirectory() as tmp:
            self.copy_page_helpers(tmp)
            archive = Path(tmp) / "hs-manacost-category-archive"
            archive.mkdir()
            shutil.copy(PAGE.parent.parent / archive.name / "archive.php", archive)
            css, js = (archive / ("category-archive." + extension) for extension in ("css", "js"))
            css.write_text("shared")
            for script in ("initial", "replacement"):
                js.write_text(script)
                os.utime(js, (100, 100))
                versions = json.loads(subprocess.check_output(["php", "-r", probe], cwd=archive))
                self.assertEqual(versions, [
                    ["hs-category-archive", f"{archive.name}/{p.name}", hashlib.sha256(p.read_bytes()).hexdigest()[:16]]
                    for p in (css, css, js)
                ])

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
        class HS_Ad_Slots_Catalog {const GROUPS=[]; static function all(){return [];}}
        class HS_Ad_Slots_Route {static function trial_url(){return '/trial/';}}
        function get_site_icon_url(){return '';}
        function esc_url($value){return htmlspecialchars($value);}
        function esc_html($value){return htmlspecialchars($value);}
        function esc_attr($value){return htmlspecialchars($value);}
        function home_url($path=''){return $path;}
        if ($argv[1] === 'cached') {
            class HS_Ad_Slots_Render {const VERSION='1.4.0';}
        } else {
            require 'render.php';
            HS_Ad_Slots_Render::styles();
        }
        require 'editor.php';
        require 'admin.php';
        require 'showcase.php';
        require 'report.php';
        HS_Ad_Slots_Admin::menu();
        HS_Ad_Slots_Admin::assets(HS_Ad_Slots_Admin::SLUG);
        HS_Ad_Slots_Editor::assets('post.php');
        echo json_encode([$versions, HS_Ad_Slots_Showcase::document(), HS_Ad_Slots_Report::document(null)]);
        """
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp) / plugin.name
            directory.mkdir()
            for name in ("render.php", "editor.php", "admin.php", "showcase.php", "report.php"):
                shutil.copy(plugin / name, directory)
            shared = plugin.parent / "common-static-assets"
            shutil.copytree(shared, directory.parent / shared.name)
            assets = ["public.css", "public.js", "showcase.css", "admin.css", "admin.js", "editor.css", "editor.js"]
            for name in assets:
                (directory / name).write_text(name)
            for stamp, change in [(100, False), (200, False), (200, True)]:
                if change:
                    (directory / "public.js").write_text("new script")
                for name in assets:
                    os.utime(directory / name, (stamp, stamp))
                for renderer in ("live", "cached"):
                    with self.subTest(renderer=renderer, stamp=stamp, change=change):
                        output = subprocess.run(["php", "-r", probe, renderer], cwd=directory, capture_output=True, text=True)
                        self.assertEqual(0, output.returncode, output.stderr)
                        versions, showcase, report = json.loads(output.stdout)
                        files = assets if renderer == "live" else assets[2:]
                        expected = {name: hashlib.sha256((directory / name).read_bytes()).hexdigest()[:16] for name in files}
                        self.assertEqual(expected, versions)
                        for html in (showcase, report):
                            self.assertIn("showcase.css?ver=" + expected["showcase.css"], html)

    def test_asset_versions(self):
        with tempfile.TemporaryDirectory() as tmp:
            self.copy_page_helpers(tmp)
            directory = Path(tmp) / PAGE.parent.name
            directory.mkdir()
            shutil.copy(PAGE, directory)
            paths = [directory / name for name in FILES]
            for path in paths:
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(path.name.encode())
            for stamp, change in [(100, False), (200, False), (200, True)]:
                for path in paths:
                    if change:
                        path.write_bytes(path.read_bytes().upper())
                    os.utime(path, (stamp, stamp))
                actual = subprocess.check_output(["php", "-r", PROBE, str(DECK)], cwd=directory)
                self.assertEqual(json.loads(actual), [hashlib.sha256(p.read_bytes()).hexdigest()[:16] for p in paths])
