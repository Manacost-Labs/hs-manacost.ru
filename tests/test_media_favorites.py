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


if __name__ == "__main__":
    unittest.main()
