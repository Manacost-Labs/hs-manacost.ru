import json
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from ops.seo import monitor

ROOT = Path(__file__).resolve().parents[1]
SITE = "https://hs-manacost.ru"
ROBOTS = "User-agent: *\nDisallow: /private/\nSitemap: " + SITE + "/sitemap.xml"
INDEX = f'<sitemapindex><sitemap><loc>{SITE}/post-sitemap.xml</loc></sitemap></sitemapindex>'
MAP = f"""<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<url><loc>{SITE}/one/</loc></url><url><loc>{SITE}/two/</loc></url></urlset>"""
FEED = f"<rss><channel><item><link>{SITE}/one/</link></item></channel></rss>"


def page(path):
    return f"""<head><title>Статья</title><meta name="description" content="Текст">
<link rel="canonical" href="{SITE}{path}"></head><body>
<a href="/broken/#fragment">link</a><a href="/private/a/">skip</a>
<script>fetch('/javascript/')</script></body>"""


class MonitorTests(unittest.TestCase):
    def setUp(self):
        self.state = {}
        self.calls = []
        self.site = {"/robots.txt": ROBOTS, "/sitemap.xml": INDEX, "/feed/": FEED,
                     "/post-sitemap.xml": MAP, "/one/": page("/one/"), "/two/": page("/two/"),
                     "/broken/": (404, {}, "")}

    def fetch(self, path):
        self.calls.append(path)
        value = self.site[path]
        return value if isinstance(value, tuple) else (200, {}, value)

    def scan(self, mode="weekly", limit=20):
        with patch.object(monitor, "fetch", self.fetch), patch.object(monitor.time, "sleep"):
            return monitor.scan(mode, self.state, limit)

    def test_daily_latest_feed_and_index(self):
        self.site["/one/"] = (200, {"x-robots-tag": "noindex"}, "<title>Article</title>")
        rows = self.scan("daily")
        self.assertCountEqual(self.calls, ["/robots.txt", "/sitemap.xml", "/feed/", "/one/"])
        row = next(r for r in rows if r["url"] == SITE + "/one/")
        self.assertIn("noindex", row["issues"])
        self.assertIn("canonical", row["issues"])

    def test_daily_checks_new_articles_against_post_maps(self):
        path = "/sitemap-pt-post-1.xml"
        self.site["/sitemap.xml"] = INDEX.replace("/post-sitemap.xml", path)
        self.site[path] = MAP.replace("/one/", "/other/")
        rows = self.scan("daily")
        self.assertIn("missing_from_sitemap", next(r for r in rows if r["kind"] == "page")["issues"])
        self.site[path] = MAP
        self.assertFalse(any(row["issues"] for row in self.scan("daily")))

    def test_daily_accepts_encoded_numero_in_article_permalink(self):
        path = "/sitemap-pt-post-8.xml"
        self.site["/sitemap.xml"] = INDEX.replace("/post-sitemap.xml", path)
        self.site[path] = MAP.replace("/two/", "/meta-otchet-po-volnomu-formatu-%e2%84%961/")
        self.assertFalse(any(row["issues"] for row in self.scan("daily")))

    def test_missing_post_maps_and_public_variants(self):
        self.assertIn("missing_post_maps", self.scan("daily")[1]["issues"])
        for path in ("/battleground/games/?hero=TB_BaconShop_HERO_75", "/battleground/games/?type=dragon",
                     "/deck-archetype/abc/?hs_mode=standart", "/foo-%e2%80%94-bar/",
                     "/patches/37.2/", "/patches/34.2.2.233025/"):
            self.assertEqual(monitor.internal(SITE + path), path)
        for path in ("/abc/?hero=X", "/battleground/games/?hero=X&logout=1", "/deck-archetype/a/?hs_mode=other",
                     "/patches/../wp-admin/", "/patches/37.2.php", "/other/37.2/"):
            self.assertIsNone(monitor.internal(SITE + path))

    def test_resume_across_runs_keeps_duplicates_and_link_source(self):
        self.scan(limit=4)
        self.assertEqual(len(self.calls), 4)
        self.state = json.loads(json.dumps(self.state))
        rows = self.scan()
        self.assertEqual(self.calls.count("/one/"), 1)
        duplicate = next(r for r in rows if r["url"] == SITE + "/two/")
        self.assertEqual(duplicate["duplicates"], {"title": SITE + "/one/", "description": SITE + "/one/"})
        broken = next(r for r in rows if r["status"] == 404)
        self.assertEqual(broken["source"], SITE + "/one/")
        self.assertEqual(broken["url"], SITE + "/broken/")
        self.assertTrue(broken["issues"])

    def test_rate_limit_stops_both_modes_and_retries_same_path(self):
        self.site["/one/"] = (429, {"retry-after": "120"}, "")
        with patch.object(monitor.time, "time", return_value=100):
            self.assertEqual(self.scan()[-1]["status"], 429)
            self.assertEqual(self.calls[-1], "/one/")
            self.assertEqual(self.state["resume_at"], 220)
            self.scan("daily")
            self.assertEqual(self.calls[-1], "/one/")
        self.site["/one/"] = page("/one/")
        self.scan()
        self.assertEqual(self.calls.count("/one/"), 2)

    def test_untrusted_addresses_and_redirects(self):
        self.site["/one/"] = (302, {"location": "https://example.org/"}, "")
        self.site["/two/"] = page("/two/") + "".join(f'<a href="{url}">bad</a>' for url in [
            "//example.org/", "https://hs-manacost.ru@other.org/", "/wp-admin/", "/wp-json/posts/",
            "/wp-login.php", "/%77p-admin/", "/logout/", "/go/?key=secret", "/wp-cron.php",
            "https://test.hs-manacost.ru/a/", "http://127.0.0.1/", "https://[invalid",
        ])
        rows = self.scan()
        self.assertTrue(next(r for r in rows if r["status"] == 302)["issues"])
        self.assertNotIn("secret", json.dumps([rows, self.state]))

    def test_invalid_sitemap_and_blanket_block_are_visible(self):
        self.site["/robots.txt"] = "User-agent: *\nDisallow: /"
        self.site["/sitemap.xml"] = "<html>error</html>"
        rows = self.scan("daily")
        self.assertTrue(rows[0]["issues"])
        self.assertNotIn("/one/", self.calls)

    def test_bad_xml_and_foreign_map_do_not_expand_scope(self):
        self.site["/sitemap.xml"] = "<html>error</html>"
        self.assertIn("invalid_map", self.scan("daily")[1]["issues"])
        self.site["/sitemap.xml"] = INDEX.replace(SITE, "https://example.org")
        self.assertIn("invalid_location", self.scan()[1]["issues"])

    def test_link_checks_start_before_all_sitemap_pages_are_done(self):
        self.site["/post-sitemap.xml"] = MAP.replace("</urlset>", "".join(
            f"<url><loc>{SITE}/later-{i}/</loc></url>" for i in range(50)) + "</urlset>")
        for i in range(50):
            self.site[f"/later-{i}/"] = page(f"/later-{i}/")
        self.scan(limit=10)
        self.assertIn("/broken/", self.calls)

    def test_marked_ad_links_are_not_followed(self):
        self.site["/robots.txt"] = ROBOTS + "\nDisallow: /ad-go/"
        self.site["/two/"] = page("/two/") + '<a href="/ad-go/1/" rel="sponsored noopener">ad</a>'
        self.assertNotIn(SITE + "/ad-go/1/", [row["url"] for row in self.scan()])

    def test_monitor_starts_from_the_files_of_its_workflow(self):
        workflow = (ROOT / ".github/workflows/seo-monitor.yml").read_text(encoding="utf-8")
        paths = re.search(r"sparse-checkout: \|\n((?: {12}\S+\n)+)", workflow)[1].split()
        with tempfile.TemporaryDirectory() as directory:
            for path in paths:
                shutil.copytree(ROOT / path, Path(directory) / path, dirs_exist_ok=True)
            result = subprocess.run([sys.executable, "-B", "ops/seo/monitor.py", "--help"],
                                    cwd=directory, capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_no_unbounded_crawl_delay(self):
        self.site["/robots.txt"] = ROBOTS.replace("Disallow:", "Crawl-delay: 99999\nDisallow:")
        self.scan()
        self.assertEqual(self.calls, ["/robots.txt"])

    def test_cli_writes_checkpoint_and_report_before_failure_exit(self):
        self.site["/one/"] = (429, {}, "")
        with tempfile.TemporaryDirectory() as directory:
            checkpoint = Path(directory) / "state.json"
            report = Path(directory) / "report.json"
            argv = ["monitor.py", "weekly", "--state", str(checkpoint), "--report", str(report)]
            with patch("sys.argv", argv), patch.object(monitor, "fetch", self.fetch), patch("time.sleep"):
                self.assertEqual(monitor.main(), 1)
                self.assertEqual(json.loads(report.read_text())["results"][-1]["status"], 429)
                self.assertIn("/one/", json.loads(checkpoint.read_text())["weekly"]["pending"])
                self.assertEqual(monitor.main(), 1)
                self.assertEqual(json.loads(report.read_text())["results"][0]["issues"], ["backoff"])
