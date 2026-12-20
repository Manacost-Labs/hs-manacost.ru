import subprocess
import unittest
import json
import importlib.util
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class TooltipDictionaryTests(unittest.TestCase):
    def test_shipped_dictionary_contains_all_requested_cards(self):
        dictionary = json.loads((ROOT / "wordpress/plugins/hs-tooltip/hs_dictionary.json").read_text())
        cards = json.loads((ROOT / "tests/fixtures/tooltip-koloda-cards.json").read_text())
        for card in cards:
            entry = dictionary["by_id"][card["card_id"]]
            self.assertEqual(entry["name"], card["name"]["ru"])
            # Once HearthstoneJSON publishes the render, the nightly rebuild prefers it to Koloda's.
            self.assertIn(entry["img"], (
                card["images"]["card"],
                "https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/" + card["card_id"] + ".png",
            ))
            self.assertEqual(dictionary["by_id"][str(card["dbf"])], entry)

    def test_non_collectible_token_rebuild_search_and_shortcode(self):
        self.run_fixture("tokens")
        dictionary = json.loads((ROOT / "wordpress/plugins/hs-tooltip/hs_dictionary.json").read_text())
        self.assertEqual(dictionary["by_id"]["BE_222t"]["name"], "Безднокрыл")
        self.assertEqual(dictionary["by_id"]["130406"], dictionary["by_id"]["BE_222t"])

    def test_offline_builders_keep_non_collectible_tokens(self):
        cards = [
            {"id": "BE_222t", "dbfId": 130406, "name": "Безднокрыл", "type": "MINION", "set": "BE"},
            {"id": "TOKEN_1", "name": "Совпавшее имя", "type": "MINION", "rarity": "LEGENDARY", "set": "BE"},
            {"id": "CARD_1", "name": "Совпавшее имя", "type": "MINION", "rarity": "COMMON", "set": "BE", "collectible": True},
        ]
        for name, builder in [("rebuild_dict", "build_dictionary"), ("build_dictionaries", "build_main")]:
            with self.subTest(builder=name):
                path = ROOT / "wordpress/plugins/hs-tooltip/tools" / (name + ".py")
                spec = importlib.util.spec_from_file_location(name, path)
                module = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(module)
                result = getattr(module, builder)(cards)
                self.assertEqual(result["by_id"]["BE_222t"]["name"], "Безднокрыл")
                self.assertTrue(result["by_name"]["совпавшее имя"]["img"].endswith("/CARD_1.png"))

    def test_koloda_cards_search_and_shortcode(self):
        self.run_fixture("success")

    def test_failed_import_preserves_dictionary(self):
        for scenario in ("timeout", "unauthorized", "rate_limit", "server_error",
                         "malformed", "stale", "partial", "duplicate", "wrong_page",
                         "unsafe_image", "disabled", "empty"):
            with self.subTest(scenario=scenario):
                self.run_fixture(scenario)

    def test_bgs_sha_search_shortcode_and_failure(self):
        dictionary = json.loads((ROOT / "wordpress/plugins/hs-tooltip/hs_bgs_dictionary.json").read_text())
        card = json.loads((ROOT / "tests/fixtures/tooltip-koloda-bgs-cards.json").read_text())[0]
        # HSJSON now carries Sha, so the shipped entry may use its art instead of Koloda's.
        self.assertEqual(dictionary["by_id"][card["card_id"]]["name"], card["name"]["ru"])
        for scenario in ("success", "timeout", "unauthorized", "rate_limit", "server_error",
                         "malformed", "stale", "partial", "duplicate", "wrong_page", "unsafe_image", "disabled", "empty"):
            with self.subTest(scenario=scenario):
                self.run_fixture("bg_" + scenario)
        result = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy", card["images"]["card"]],
                                cwd=ROOT, capture_output=True, timeout=20)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(result.stdout.startswith(b"\x89PNG"))

    def test_bgs_koloda_dbf_cards_and_preserved_entries(self):
        self.run_fixture("bg_dbf")

    def test_shipped_bgs_dictionary_keeps_patch_37_2_cards(self):
        # This file seeds a fresh install, so it must carry 37.2 cards and season 15 (BG37) minions.
        dictionary = json.loads((ROOT / "wordpress/plugins/hs-tooltip/hs_bgs_dictionary.json").read_text())
        self.assertEqual(dictionary["by_id"]["135876"]["name"], "Пустынная дуэлянтка")
        self.assertIn("BG36_MidGameEffect_000", dictionary["by_id"])
        self.assertEqual(dictionary["by_id"]["BG37_034"]["name"], "Геожрица Бездны")
        self.assertIn("BG27_Anomaly_300", dictionary["by_id"])
        self.assertIn("BG27_Anomaly_753", dictionary["by_id"])
        self.assertIn("BGS_Treasures_036", dictionary["by_id"])

    def test_shipped_bgs_heroes_and_catalog_have_working_image_urls(self):
        dictionary = json.loads((ROOT / "wordpress/plugins/hs-tooltip/hs_bgs_dictionary.json").read_text())["by_id"]
        catalog = json.loads((ROOT / "wordpress/plugins/hs-tooltip/assets/hs-tooltip-bgs-catalog.json").read_text())
        # No BG hero may point at /v1/bgs/ (HearthstoneJSON returns 404 for all HERO ids there).
        broken_heroes = [
            cid for cid, entry in dictionary.items()
            if entry.get("type") == "HERO" and "/v1/bgs/" in entry.get("img", "")
        ]
        self.assertEqual(broken_heroes, [])
        for hero_id in ("TB_BaconShop_HERO_29", "BG31_HERO_802", "BG37_HERO_301"):
            self.assertTrue(
                dictionary[hero_id]["img"].startswith("https://d15f34w2p8l1cc.cloudfront.net/hearthstone/"),
                f"{hero_id} should use Blizzard CloudFront portrait",
            )
        # Golden copies inherit their base card's image.
        self.assertEqual(dictionary["BG19_010_G"]["img"], dictionary["BG19_010"]["img"])
        # Editor catalog must not leak [DNT] stubs or broken golden minion duplicates.
        self.assertFalse(any("[DNT]" in item["name"] for item in catalog))
        self.assertFalse(any(item["type"] != "HERO" and str(item["id"]).endswith("_G") for item in catalog))

    def test_cloudfront_octet_stream_proxy_and_non_image_rejection(self):
        cf_url = "https://d15f34w2p8l1cc.cloudfront.net/hearthstone/" + "ab" * 32 + ".png"
        ok = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy", cf_url],
                            cwd=ROOT, capture_output=True, timeout=20)
        self.assertEqual(ok.returncode, 0, ok.stderr)
        self.assertTrue(ok.stdout.startswith(b"\x89PNG"))
        bad = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy_bogus", cf_url],
                             cwd=ROOT, capture_output=True, timeout=20)
        self.assertEqual(bad.returncode, 0, bad.stderr)
        self.assertEqual(bad.stdout, b"")
        for invalid in (
            "http://d15f34w2p8l1cc.cloudfront.net/hearthstone/" + "ab" * 32 + ".png",
            "https://d15f34w2p8l1cc.cloudfront.net:443/hearthstone/" + "ab" * 32 + ".png",
            "https://d15f34w2p8l1cc.cloudfront.net:/hearthstone/" + "ab" * 32 + ".png",
            cf_url + "?v=1",
            "https://d15f34w2p8l1cc.cloudfront.net/hearthstone/" + "AB" * 32 + ".png",
            "https://d15f34w2p8l1cc.cloudfront.net/hearthstone/../" + "ab" * 32 + ".png",
            "https://d15f34w2p8l1cc.cloudfront.net/hearthstone/short.png",
        ):
            with self.subTest(url=invalid):
                rejected = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy_reject", invalid],
                                          cwd=ROOT, capture_output=True, timeout=20)
                self.assertEqual(rejected.returncode, 0, rejected.stderr)
                self.assertEqual(rejected.stdout, b"")
        self.run_fixture("bg_helpers")
        proxy_source = (ROOT / "wordpress/plugins/hs-tooltip/hs-smart-tooltip.php").read_text()
        self.assertGreaterEqual(proxy_source.count("header('X-Content-Type-Options: nosniff');"), 2)

    def test_missing_art_only_uses_known_equivalents_once(self):
        art = "https://art.hearthstonejson.com/v1/"
        hero = "TB_BaconShop_HERO_43_SKIN_H"
        skin = art + "bgs/latest/ruRU/256x/" + hero + ".png"
        square = art + "256x/" + hero + ".webp"
        for url, upstream, fallback, expected in (
            (skin, 404, square, 200),
            (skin, 404, square, 415),
            (skin, 404, square, 404),
            (skin, 503, "", 502),
            (skin, 429, "", 502),
            (skin + "?v=1", 404, "", 404),
            (skin.replace(hero, "BG19_010"), 404, "", 404),
            (art + "256x/CORE_RLK_506.jpg", 404, art + "256x/RLK_506.jpg", 200),
            (art + "256x/LEG_RLK_744.jpg", 404, art + "256x/RLK_744.jpg", 200),
            (art + "256x/LEG_UNKNOWN.jpg", 404, "", 404),
            (art + "render/latest/ruRU/256x/HERO_02bp2.png", 404, art + "256x/HERO_02bp2.webp", 200),
            (art + "render/latest/ruRU/256x/CORE_CS2_171.png", 404, "", 404),
        ):
            with self.subTest(url=url, expected=expected):
                result = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy_missing",
                                         url, str(upstream), fallback, str(expected)],
                                        cwd=ROOT, capture_output=True, timeout=20)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout.startswith(b"RIFF"), expected == 200)

    def test_bg_markers_before_card_names(self):
        result = subprocess.run(["php", "tests/fixtures/tooltip-bg-markers.php"], cwd=ROOT, capture_output=True, text=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual("ok", result.stdout.strip())

    def test_koloda_image_proxy(self):
        image = json.loads((ROOT / "tests/fixtures/tooltip-koloda-cards.json").read_text())[0]["images"]["card"]
        result = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy", image],
                                cwd=ROOT, capture_output=True, timeout=20)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(result.stdout.startswith(b"\x89PNG"))
        history = "https://api.kolodahearthstone.com/uploads/card-history-media/" + "ab" * 32 + ".png?v=2026-11-09%2003%3A29%3A56"
        result = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy", history],
                                cwd=ROOT, capture_output=True, timeout=20)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(result.stdout.startswith(b"\x89PNG"), "revised card art must pass the proxy")
        for url in ("https://api.kolodahearthstone.com/api/v1/cards",
                    "https://api.kolodahearthstone.com/uploads/card-history-media/BE_036.png",
                    "https://api.kolodahearthstone.com/uploads/card-history-media/" + "AB" * 32 + ".png",
                    "https://api.kolodahearthstone.com/uploads/card-history-media/../" + "ab" * 32 + ".png",
                    "https://api.kolodahearthstone.com/uploads/constructed-related/../private.png",
                    "http://api.kolodahearthstone.com/uploads/constructed-related/BE_036.png",
                    "https://api.kolodahearthstone.com:8443/uploads/constructed-related/BE_036.png"):
            with self.subTest(url=url):
                result = subprocess.run(["php", "tests/fixtures/tooltip-dictionary.php", "proxy_reject", url],
                                        cwd=ROOT, capture_output=True, timeout=20)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout, b"")

    def run_fixture(self, scenario):
        result = subprocess.run(
            ["php", "tests/fixtures/tooltip-dictionary.php", scenario],
            cwd=ROOT, capture_output=True, text=True, timeout=20,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("PASS", result.stdout)
