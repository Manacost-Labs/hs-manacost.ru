import importlib.util
import json
import pathlib
import unittest
from unittest.mock import patch


REPO_ROOT = pathlib.Path(__file__).resolve().parents[1]
SCRIPT_PATH = REPO_ROOT / "ops" / "seo" / "seo-regression-check.py"
MANIFEST_PATH = REPO_ROOT / "tests" / "seo-recovery" / "urls-manifest.json"


def _load_module():
    spec = importlib.util.spec_from_file_location("seo_regression_check", SCRIPT_PATH)
    assert spec and spec.loader
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class SeoRegressionSuiteTests(unittest.TestCase):
    def test_manifest_has_at_least_100_unique_representative_urls(self):
        manifest = json.loads(MANIFEST_PATH.read_text(encoding="utf-8"))
        urls = manifest["urls"]
        self.assertGreaterEqual(len(urls), 100)
        ids = [entry["id"] for entry in urls]
        self.assertEqual(len(ids), len(set(ids)), "Duplicate manifest IDs")
        groups = {entry["group"] for entry in urls}
        for required_group in (
            "homepage",
            "decks_hub",
            "deck_classes",
            "legacy_redirects",
            "gsc_attachments",
            "editorial_hubs",
            "articles",
            "vip_paywall",
            "decks",
            "archetypes",
            "categories",
            "paginated_archives",
            "tags",
            "technical",
            "missing_media",
            "mirror",
            "crawl_endpoints",
        ):
            self.assertIn(required_group, groups)

    def test_parser_and_evaluator_detect_critical_seo_regressions(self):
        mod = _load_module()
        broken_html = """<!doctype html><html><head>
        <title>Топ колоды Мага — Hearthstone | Манакост</title>
        <meta name="description" content="Лучшие колоды Мага в Hearthstone.">
        <link rel="canonical" href="https://hs-manacost.ru/hearthstone-top-decks/mag/">
        <meta name="robots" content="index, follow">
        <meta property="og:title" content="Топ колоды Hearthstone">
        <meta property="og:description" content="Общая лента колод">
        <script type="application/ld+json">{"@context":"https://schema.org","@graph":[
          {"@type":"WebPage","url":"https://hs-manacost.ru/hearthstone-top-decks/"},
          {"@type":"BreadcrumbList","itemListElement":[
            {"@type":"ListItem","position":1,"name":"Главная","item":"https://hs-manacost.ru/"},
            {"@type":"ListItem","position":2,"name":"Hearthstone","item":"https://hs-manacost.ru/"}
          ]}
        ]}</script>
        </head><body><h1>Топ колоды Мага</h1>""" + ("x" * 2500) + "</body></html>"

        spec = {
            "id": "class-mage",
            "group": "deck_classes",
            "path": "/hearthstone-top-decks/mag/",
            "expect_status": 200,
            "expect_indexable": True,
            "expect_h1_exact": 1,
            "expect_og_match_title": True,
            "expect_schema_self_url": True,
            "expect_no_self_loop_breadcrumb": True,
        }
        fetched = {
            "requested_url": "https://hs-manacost.ru/hearthstone-top-decks/mag/",
            "first_status": 200,
            "first_location": "",
            "redirect_hops": 0,
            "chain": [],
            "final_url": "https://hs-manacost.ru/hearthstone-top-decks/mag/",
            "final_status": 200,
            "x_robots_tag": "",
            "content_type": "text/html; charset=UTF-8",
            "body": broken_html.encode("utf-8"),
        }
        res = mod.evaluate_entry(spec, fetched, "https://hs-manacost.ru")
        codes = {f["code"] for f in res["findings"]}
        self.assertIn("OG_TITLE_MISMATCH", codes)
        self.assertIn("OG_DESCRIPTION_MISMATCH", codes)
        self.assertIn("SCHEMA_WRONG_WEBPAGE_URL", codes)
        self.assertIn("SELF_LOOP_BREADCRUMB", codes)

    def test_expansions_hub_requires_one_permanent_redirect_to_an_indexable_page(self):
        mod = _load_module()
        manifest = json.loads(MANIFEST_PATH.read_text(encoding="utf-8"))
        spec = next(row for row in manifest["urls"] if row["id"] == "hub-expansions")
        host = manifest["primary_host"]
        source = spec.get("host", host) + spec["path"]
        self.assertEqual(source, "https://hs-manacost.ru/dopolneniya-hearthstone/")

        def critical_codes(*responses):
            with patch.object(mod, "fetch_once", side_effect=responses):
                fetched = mod.fetch_with_redirects(source)
            result = mod.evaluate_entry(spec, fetched, host)
            return {f["code"] for f in result["findings"] if f["severity"] == "CRITICAL"}

        location = {"location": ["/expansions/"]}
        redirect = (301, location, b"")
        canonical = b'<link rel="canonical" href="https://hs-manacost.ru/expansions/">'
        heading = b"<h1>Hearthstone expansions</h1>"
        body = b'<title>Expansions</title><meta name="description" content="All expansions">'
        body += canonical + heading + b"x" * 2500
        page = (200, {"content-type": ["text/html"]}, body)

        self.assertEqual(critical_codes(redirect, page), set())
        self.assertIn("STATUS_MISMATCH", critical_codes(page))
        self.assertIn("STATUS_MISMATCH", critical_codes((302, location, b""), page))
        other = (301, {"location": ["/other/"]}, b"")
        self.assertIn("REDIRECT_TARGET_MISMATCH", critical_codes(other, page))
        self.assertIn("REDIRECT_CHAIN", critical_codes(other, redirect, page))
        self.assertIn("REDIRECT_FINAL_NOT_200", critical_codes(redirect, (404, {}, b"")))
        self.assertIn("UNEXPECTED_NOINDEX", critical_codes(redirect, (200, {"x-robots-tag": ["noindex"]}, body)))
        self.assertIn("MISSING_CANONICAL", critical_codes(redirect, (200, {}, body.replace(canonical, b""))))
        self.assertIn("MISSING_H1", critical_codes(redirect, (200, {}, body.replace(heading, b""))))

    def test_term_archive_or_one_indexable_redirect_to_its_own_archetype(self):
        mod = _load_module()
        host = "https://hs-manacost.ru"
        spec = next(row for row in json.loads(MANIFEST_PATH.read_text())["urls"] if row["id"] == "arch-04")
        source = host + spec["path"]
        target = "/archetypes/face-hunter/"

        def issues(status=301, path=target, final=200, hops=1, robots="", canonical="", graph="", mime="text/html", extra=""):
            url = host + path if path else source
            canonical = canonical or url
            graph = graph or canonical
            html = f"""<title>Фейс Охотник</title><link rel="canonical" href="{canonical}">
            <meta property="og:url" content="{canonical}">
            <meta property="og:title" content="Фейс Охотник"><meta name="description" content="Колоды охотника">
            <meta property="og:description" content="Колоды охотника">
            <script type="application/ld+json">{{"@graph":[{{"@type":"CollectionPage","url":"{graph}"}},
            {{"@type":"BreadcrumbList","itemListElement":[{{"item":"{host}/"}},{{"item":"{graph}"}}]}}]}}</script>
            <h1>Фейс Охотник</h1>""" + extra + "x" * 2500
            result = mod.evaluate_entry(spec, {
                "requested_url": source, "first_status": status, "first_location": path, "redirect_hops": hops,
                "chain": [], "final_url": url, "final_status": final, "x_robots_tag": robots,
                "content_type": mime, "body": html.encode(),
            }, host)
            return {f["code"] for f in result["findings"] if f["severity"] == "CRITICAL"}

        self.assertEqual(issues(), set())
        direct = dict(status=200, path="", hops=0, canonical=source + "?hs_mode=standart")
        self.assertEqual(issues(**direct), set())
        conflict = f"""<script type="application/ld+json">{{"@graph":[{{"@type":"WebPage","url":"{source}"}},
            {{"@type":"BreadcrumbList","itemListElement":[{{"item":"{host}/"}},{{"item":"{source}"}}]}}]}}</script>"""
        self.assertIn("BREADCRUMB_WRONG_URL", issues(**direct, extra=conflict))
        self.assertIn("SCHEMA_WRONG_WEBPAGE_URL", issues(**direct, extra=conflict))
        self.assertIn("REDIRECT_TARGET_MISMATCH", issues(path="/archetypes/other/"))
        self.assertIn("REDIRECT_CHAIN", issues(hops=2))
        self.assertIn("STATUS_MISMATCH", issues(status=302))
        self.assertIn("REDIRECT_FINAL_NOT_200", issues(final=404))
        self.assertIn("UNEXPECTED_NOINDEX", issues(robots="noindex"))
        self.assertIn("UNEXPECTED_NOINDEX", issues(**direct, robots="noindex"))
        self.assertIn("CANONICAL_DIFFERS_FROM_URL", issues(canonical=host + "/archetypes/"))
        self.assertIn("ARCHIVE_NOT_HTML", issues(mime="image/png"))
        self.assertIn("SCHEMA_WRONG_WEBPAGE_URL", issues(**direct, graph=source))
        self.assertIn("BREADCRUMB_WRONG_URL", issues(**direct, graph=source))

    def test_compare_snapshots_tracks_resolved_and_introduced_findings(self):
        mod = _load_module()
        before = {
            "summary": {"counts": {"CRITICAL": 2}},
            "results": [
                {
                    "id": "home-root",
                    "findings": [
                        {"severity": "CRITICAL", "code": "OG_TITLE_MISMATCH"},
                        {"severity": "CRITICAL", "code": "SELF_LOOP_BREADCRUMB"},
                    ],
                }
            ],
        }
        after = {
            "summary": {"counts": {"CRITICAL": 0}},
            "results": [{"id": "home-root", "findings": []}],
        }
        diff = mod.compare_snapshots(before, after)
        self.assertEqual(diff["resolved_count"], 2)
        self.assertEqual(diff["introduced_count"], 0)
        self.assertEqual(diff["persistent_count"], 0)

    def test_normalize_url_handles_percent_encoding_case(self):
        mod = _load_module()
        self.assertEqual(
            mod.normalize_url("https://hs-manacost.ru/pirat-voin-%E2%80%94-test/"),
            mod.normalize_url("https://hs-manacost.ru/pirat-voin-%e2%80%94-test/"),
        )


if __name__ == "__main__":
    unittest.main()
