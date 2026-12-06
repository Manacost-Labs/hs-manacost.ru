"""Shared media favourites: attachment flag, favourites-only query, and the toggle endpoint."""
from __future__ import annotations

import json
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress/mu-plugins/hs-media-favorites.php"
SCRIPT = ROOT / "wordpress/mu-plugins/hs-media-favorites/favorites.js"
PHP_BINARY = shutil.which("php") or "/usr/bin/php"


class MediaFavoritesTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        completed = subprocess.run(
            [PHP_BINARY, "tests/fixtures/media-favorites.php"], cwd=ROOT,
            capture_output=True, text=True, timeout=30, check=False,
        )
        assert completed.returncode == 0, completed.stdout + completed.stderr
        cls.result = json.loads(completed.stdout)

    def test_media_views_receive_the_shared_flag(self) -> None:
        favorite, plain, untouched = self.result["prepare"]
        self.assertEqual({"id": 11, "hsFavorite": True}, favorite)
        self.assertEqual({"id": 12, "hsFavorite": False}, plain)
        self.assertIs(False, untouched)

    def test_only_the_favourites_tab_narrows_the_query(self) -> None:
        self.assertEqual({"post_type": "attachment"}, self.result["query_plain"])
        self.assertEqual({"post_type": "attachment"}, self.result["query_false"])
        self.assertEqual(
            [{"key": "other"}, {"key": "_hs_media_favorite", "compare": "EXISTS"}],
            self.result["query_favorite"]["meta_query"],
        )

    def test_toggle_is_shared_and_needs_upload_rights_and_a_nonce(self) -> None:
        self.assertEqual({"ok": True, "data": {"id": 12, "favorite": True}, "status": None}, self.result["add"])
        self.assertEqual({"_hs_media_favorite": "1"}, self.result["meta_12"])
        self.assertEqual({"ok": True, "data": {"id": 11, "favorite": False}, "status": None}, self.result["remove"])
        self.assertEqual([], self.result["meta_11"])
        for case in ("not_media", "missing"):
            self.assertEqual((False, 404), (self.result[case]["ok"], self.result[case]["status"]), case)
        self.assertEqual((False, 403), (self.result["no_cap"]["ok"], self.result["no_cap"]["status"]))
        # A refused request changes nothing.
        self.assertEqual({"_hs_media_favorite": "1"}, self.result["meta_12b"])
        self.assertEqual((False, 403), (self.result["bad_nonce"]["ok"], self.result["bad_nonce"]["status"]))

    def test_assets_load_with_the_media_modal_for_uploaders_only(self) -> None:
        self.assertEqual([], self.result["enqueue_no_cap"])
        self.assertEqual(
            [
                ["style", "hs-media-favorites", ["media-views"]],
                ["script", "hs-media-favorites", ["media-views", "wp-a11y"], True],
                ["data", "hsMediaFavorites", ["action", "nonce", "labels"], "Избранное"],
            ],
            self.result["enqueue"],
        )
        source = PLUGIN.read_text(encoding="utf-8")
        self.assertIn("add_action( 'wp_enqueue_media'", source)
        script = SCRIPT.read_text(encoding="utf-8")
        # The tab lives in the library router; the star never selects the tile.
        self.assertIn("routerView.set(TAB, { text: labels.tab, priority: 60 })", script)
        self.assertIn("'click .hs-media-fav': 'hsToggleFavorite'", script)

    def test_submenu_page_registers_and_builds_bounded_queries(self) -> None:
        self.assertEqual(
            [["Избранные медиафайлы", "Избранное", "upload_files", "hs-media-favorites"]],
            self.result["menu"],
        )
        self.assertEqual([], self.result["enqueue_page_other"])
        self.assertEqual([], self.result["enqueue_page_no_cap"])
        self.assertEqual(
            [
                ["style", "hs-media-favorites-page", []],
                ["script", "hs-media-favorites-page", ["wp-util", "wp-a11y"], True],
                ["data", "hsMediaFavoritesPage", ["action", "nonce", "labels"], "Скопировано"],
            ],
            self.result["enqueue_page"],
        )
        default_q = self.result["page_query_default"]
        self.assertEqual(24, default_q["posts_per_page"])
        self.assertEqual(1, default_q["paged"])
        self.assertNotIn("post_mime_type", default_q)
        self.assertEqual(
            [{"key": "_hs_media_favorite", "compare": "EXISTS"}],
            default_q["meta_query"],
        )
        image_q = self.result["page_query_image"]
        self.assertEqual("cover", image_q["s"])
        self.assertEqual("image", image_q["post_mime_type"])
        self.assertEqual(2, image_q["paged"])
        other_q = self.result["page_query_other"]
        self.assertIn("application", other_q["post_mime_type"])
        self.assertNotIn("post_mime_type", self.result["page_query_bad"])

    def test_scripts_parse(self) -> None:
        for name in ("favorites.js", "page.js"):
            completed = subprocess.run(
                ["node", "--check", str(ROOT / "wordpress/mu-plugins/hs-media-favorites" / name)],
                capture_output=True, text=True, timeout=15, check=False,
            )
            self.assertEqual(completed.returncode, 0, name + completed.stderr)


if __name__ == "__main__":
    unittest.main()
