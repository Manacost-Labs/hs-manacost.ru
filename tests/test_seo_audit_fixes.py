import json
import pathlib
import re
import sys
import tempfile
import subprocess
import unittest
import xml.etree.ElementTree as ET


REPO_ROOT = pathlib.Path(__file__).resolve().parents[1]


class SeoAuditFixesTests(unittest.TestCase):
    def test_archive_exceptions_only_use_restored_variants(self):
        manifest = REPO_ROOT / "tests/fixtures/restored-media.json"
        restored = {item["path"] for item in json.loads(manifest.read_text())}
        rules = subprocess.check_output([
            "php", "-r", "define('ABSPATH', '/'); echo json_encode(require $argv[1]);",
            "wordpress/mu-plugins/hs-manacost-seo-audit/archive-files.php",
        ], cwd=REPO_ROOT, text=True)
        paths = json.loads(rules)
        self.assertIn("1449", paths)
        self.assertIs(paths["6569"]["2015/03/AlAkir.jpg"], False)
        self.assertNotIn("2015/02/Hearthstone-Mage-Jaina-1.png", paths["1449"])
        for post, missing in paths.items():
            self.assertTrue(post.isdigit())
            for path, target in missing.items():
                self.assertNotIn(path, restored)
                self.assertRegex(path, r"^201[5-9]/[01]\d/[^/%?#\\]+\.(?:png|jpe?g)$")
                if target:
                    self.assertIn(target, restored)
                    self.assertEqual(re.sub(r"-\d+x\d+(?=\.[^.]+$)", "", path),
                                     re.sub(r"-\d+x\d+(?=\.[^.]+$)", "", target))

    def test_seo_audit_fixture_passes(self):
        result = subprocess.run(
            ["php", str(REPO_ROOT / "tests" / "fixtures" / "seo-audit.php")],
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("PASS", result.stdout)

    def test_virtual_class_sitemap_only_on_public_primary(self):
        path = "/sitemap-deck-classes.xml"
        site = "https://hs-manacost.ru"
        directive = f"Sitemap: {site}{path}"
        for host, public, environment, uri, advertised, served in (
            (site, "1", "production", path + "?v=1", True, True),
            (site, "1", "production", path + ".bak", True, False),
            (site, "0", "production", path, False, False),
            (site, "1", "staging", path, False, False),
            ("https://test.hs-manacost.ru", "1", "production", path, False, False),
            ("https://hs-manacost.com", "1", "production", path, False, False),
        ):
            with self.subTest(host=host, public=public, environment=environment, uri=uri):
                result = subprocess.run(
                    ["php", "tests/fixtures/seo-audit.php", "sitemap", host, public, environment, uri],
                    cwd=REPO_ROOT, capture_output=True, text=True, timeout=10,
                )
                self.assertEqual(result.returncode, 0, result.stderr + result.stdout)
                self.assertIn(f"Sitemap: {site}/sitemap.xml", result.stderr)
                self.assertEqual(result.stderr.splitlines().count(directive), int(advertised))
                if not served:
                    self.assertEqual(result.stdout, "")
                    continue
                root = ET.fromstring(result.stdout)
                ns = "{http://www.sitemaps.org/schemas/sitemap/0.9}"
                self.assertEqual(root.tag, ns + "urlset")
                classes = ("death-knight oxotnik-na-demonov druid oxotnik mag paladin "
                           "zhrec razbojnik shaman chernoknizhnik voin").split()
                self.assertCountEqual(
                    [entry.findtext(ns + "loc") for entry in root.findall(ns + "url")],
                    [f"{site}/hearthstone-top-decks/{slug}/" for slug in classes],
                )

    def test_dynamic_feed_sitemap(self):
        result = subprocess.run(
            ["php", "tests/fixtures/feed-sitemap.php"], cwd=REPO_ROOT,
            capture_output=True, text=True, timeout=10,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")
        self.assertEqual(result.stderr, "")

    def test_public_feed_and_archive_markup(self):
        for case in ["feed", "newspaper", "composer", "composer-class", "composer-title", "archives", "attachments", "pagination", "library", "modes", "forms"]:
            with self.subTest(case=case):
                result = subprocess.run(
                    ["php", "tests/fixtures/seo-recovery.php", case], cwd=REPO_ROOT,
                    capture_output=True, text=True, timeout=10,
                )
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(result.stderr, "")
                self.assertEqual(result.stdout.strip(), "PASS")

    def test_offline_search_report(self):
        with tempfile.TemporaryDirectory() as tmp:
            before, after = [pathlib.Path(tmp, n) for n in ("before.csv", "after.csv")]
            fields = "query,device,country,clicks,impressions,position\n"
            before.write_text(fields + "private,mobile,rus,1,10,5\nprivate,mobile,rus,3,10,1\nold,desktop,rus,2,20,3\n")
            after.write_text(fields + "private,mobile,rus,9,30,4\nnew,desktop,rus,1,5,7\n")
            result = subprocess.run(
                [sys.executable, "ops/seo-recovery.py", "search", before, after],
                cwd=REPO_ROOT, capture_output=True, text=True, timeout=10, check=True,
            )
            data = json.loads(result.stdout)
            self.assertNotIn("private", result.stdout)
            self.assertEqual(data["all"]["before"]["position"], 3)
            self.assertEqual(data["all"]["before"]["ctr"], 0.15)
            self.assertEqual(data["all"]["matched"], 1)
            self.assertEqual(data["all"]["ctr_effect"], 2.5)
            self.assertEqual(data["all"]["impression_effect"], 2.5)
            self.assertEqual(data["all"]["lost_clicks"], 2)
            self.assertEqual(data["all"]["new_clicks"], 1)
            self.assertEqual(data["all"]["delta"], 4)

    def test_offline_status_report(self):
        rows = ("day,path,status,layer\n2026-12-09,/0-1/?token=PRIVATE,403,edge\n"
                "2026-12-09,/0-1/,403,edge\n2026-12-09,/profile/PRIVATE/,403,origin\n"
                "2026-12-09,/hearthstone-top-decks/mag/,200,origin\n")
        result = subprocess.run(
            [sys.executable, "ops/seo-recovery.py", "status", "-"], cwd=REPO_ROOT, input=rows,
            capture_output=True, text=True, timeout=10, check=True,
        )
        self.assertNotIn("PRIVATE", result.stdout)
        self.assertEqual([row["count"] for row in json.loads(result.stdout)], [2, 1])

    def test_category_month_heading_uses_div_not_h2(self):
        view_src = (
            REPO_ROOT
            / "wordpress"
            / "mu-plugins"
            / "hs-manacost-category-archive"
            / "view.php"
        ).read_text(encoding="utf-8")
        self.assertIn('<div class="hs-cat-month"', view_src)
        self.assertNotIn('<h2 class="hs-cat-month"', view_src)

    def test_partner_banner_omits_fetchpriority_high_on_singular(self):
        src = (
            REPO_ROOT / "wordpress" / "mu-plugins" / "manacost-partner-placements.php"
        ).read_text(encoding="utf-8")
        self.assertIn("is_singular()", src)

    def test_archetype_seo_avoids_midword_truncation_and_internal_aliases(self):
        plugin_path = (
            REPO_ROOT
            / "wordpress"
            / "plugins"
            / "wp-manacost-decks_old"
            / "hs-deck-manager"
            / "hs-decks-manager.php"
        )
        src = plugin_path.read_text(encoding="utf-8")
        self.assertIn("function pick_display_english_alias(", src)
        self.assertIn("mb_strrpos($cut, ' ', 0, 'UTF-8')", src)
        self.assertNotIn("English aliases:", src)
        self.assertNotIn('rtrim($cut, " \\t\\n\\r\\0\\x0B.,;:–—-")', src)

        # Regression test: UTF-8 multibyte Cyrillic letters ending in bytes 0x80/0x93/0x94 (р, Г, Д)
        # must NEVER be corrupted into invalid UTF-8 sequences when trimming punctuation/dashes.
        php_probe = r"""
$src = file_get_contents($argv[1]);
if (!preg_match('/private function trim_seo_text\b.*?\n    \}/s', $src, $m)) {
    fwrite(STDERR, "trim_seo_text not found\n");
    exit(1);
}
function wp_strip_all_tags($s) { return strip_tags((string) $s); }
function absint($v) { return abs((int) $v); }
$body = preg_replace('/^private function trim_seo_text/', 'public static function trim_seo_text', $m[0]);
eval("final class HS_Trim_Harness { {$body} }");
$cases = [
    ['Топ колоды Мастер Турнир Лидер Hearthstone стандарт', 25],
    ['Лучшие сборки МАГ Hearthstone дополнение зима', 20],
    ['Новые колоды ДРУИД Hearthstone стандарт 2026', 20],
    ['Зверь — тир — контроль колоды Hearthstone', 20],
];
foreach ($cases as [$input, $limit]) {
    $out = HS_Trim_Harness::trim_seo_text($input, $limit);
    if (!mb_check_encoding($out, 'UTF-8') || false === json_encode($out)) {
        fwrite(STDERR, "Invalid UTF-8 output for: {$input}\n");
        exit(2);
    }
    if (mb_strlen($out, 'UTF-8') > $limit) {
        fwrite(STDERR, "Exceeded limit {$limit}: {$out}\n");
        exit(3);
    }
}
echo "UTF8_OK\n";
"""
        result = subprocess.run(
            ["php", "-r", php_probe, str(plugin_path)],
            cwd=REPO_ROOT,
            capture_output=True,
            text=True,
            timeout=10,
            check=False,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("UTF8_OK", result.stdout)


if __name__ == "__main__":
    unittest.main()
