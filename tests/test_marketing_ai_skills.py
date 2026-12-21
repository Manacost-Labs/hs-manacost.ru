import argparse
import contextlib
import importlib.util
import io
import json
import sys
import unittest
from pathlib import Path
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[1]
SKILLS = ROOT / ".agents/skills"
sys.dont_write_bytecode = True


def load_script(name: str, path: Path):
    spec = importlib.util.spec_from_file_location(name, path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"Cannot load {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def skill_files(path: Path) -> dict[Path, bytes]:
    return {
        item.relative_to(path): item.read_bytes()
        for item in path.rglob("*")
        if item.is_file()
        and "__pycache__" not in item.parts
        and item.suffix != ".pyc"
    }


class MarketingAISkillTests(unittest.TestCase):
    CUSTOM_SKILLS = {
        "wordpress-seo-editorial": (
            "agents/openai.yaml",
            "references/host-policy.md",
            "references/editorial-checklist.md",
            "scripts/audit_seo_hosts.py",
        ),
        "wordpress-ads-analytics": (
            "agents/openai.yaml",
            "references/measurement-contracts.md",
            "references/delivery-matrix.md",
            "scripts/audit_ads_analytics.py",
        ),
    }

    EXTERNAL_SKILLS = {
        "cloudflare": ("cloudflare/skills", "f96bff754e428838818017f75817f0f9428acd48"),
        "web-perf": ("cloudflare/skills", "f96bff754e428838818017f75817f0f9428acd48"),
        "workers-best-practices": ("cloudflare/skills", "f96bff754e428838818017f75817f0f9428acd48"),
        "wrangler": ("cloudflare/skills", "f96bff754e428838818017f75817f0f9428acd48"),
        "turnstile-spin": ("cloudflare/skills", "f96bff754e428838818017f75817f0f9428acd48"),
        "playwright": ("magnus919/agent-skills", "531ff6753784823c878c92b988c6e55266ce09a9"),
        "update-to-wordpress-6-9": ("gaambo/wp-upgrade-skills", "21146338c82e626af31abbcc3b49d339c58df90d"),
        "wordpress-audit-handoff": ("courtneyr-dev/wp-release-audit-method", "3d9a3cee8ae244ee5ac00543359a3bc585f34bf3"),
    }

    def test_custom_skills_are_complete(self) -> None:
        for name, resources in self.CUSTOM_SKILLS.items():
            for relative_path in ("SKILL.md", *resources):
                content = (SKILLS / name / relative_path).read_text(encoding="utf-8")
                self.assertTrue(content.strip(), f"{name}/{relative_path}")
                self.assertNotIn("TODO", content, f"{name}/{relative_path}")

    def test_seo_skill_preserves_host_contract(self) -> None:
        content = "\n".join(
            path.read_text(encoding="utf-8")
            for path in (SKILLS / "wordpress-seo-editorial").rglob("*.md")
        ).lower()
        for marker in (
            "hs-manacost.ru",
            "hs-manacost.com",
            "test.hs-manacost.ru",
            "noindex, follow",
            "canonical",
            "schema",
            "sitemap",
            "internal links",
            "image",
        ):
            self.assertIn(marker, content)

    def test_ads_skill_models_banner_analytics_and_views(self) -> None:
        content = "\n".join(
            path.read_text(encoding="utf-8")
            for path in (SKILLS / "wordpress-ads-analytics").rglob("*.md")
        ).lower()
        for marker in (
            "playerok",
            "plausible",
            "post_views_count",
            "one tracker",
            "isolated ci",
            "moscow",
            "novosibirsk",
            "heartstone_sajt.png.webp",
            "manacost-partner-placements.php",
            "/site-media/primary-mark/",
            "https://bit.ly/hsmanacostru1811",
        ):
            self.assertIn(marker, content)

    def test_passive_auditors_enforce_core_contracts(self) -> None:
        seo = load_script(
            "audit_seo_hosts",
            SKILLS / "wordpress-seo-editorial/scripts/audit_seo_hosts.py",
        )
        seo_html = """
            <html><head><title>Article</title>
            <link rel="canonical" href="https://hs-manacost.ru/article/">
            <meta property="og:title" content="Article">
            <meta property="og:url" content="https://hs-manacost.ru/article/">
            <meta property="og:image" content="https://hs-manacost.com/cover.jpg">
            <script type="application/ld+json">{"@type":"Article"}</script>
            </head><body><img src="cover.jpg" alt="Cover"></body></html>
        """
        with patch.object(
            seo,
            "fetch",
            return_value=(
                200,
                "https://hs-manacost.com/article/",
                {"X-Robots-Tag": "noindex, follow", "X-Manacost-Mirror": "active"},
                seo_html,
            ),
        ):
            self.assertEqual([], seo.audit("mirror", "https://hs-manacost.com/article/", 1)["errors"])

        broken_html = (
            seo_html.replace("<title>Article</title>", "<title> - Манакост Hearthstone</title>")
            .replace("https://hs-manacost.ru/article/\">\n            <meta property=\"og:image\"", "https://hs-manacost.com/article/\">\n            <meta property=\"og:image\"")
        )
        with patch.object(
            seo,
            "fetch",
            return_value=(200, "https://hs-manacost.ru/article/", {}, broken_html),
        ):
            errors = seo.audit("primary", "https://hs-manacost.ru/article/", 1)["errors"]
        self.assertIn("title has no page name before the site name", errors)
        self.assertIn("og:url must use hs-manacost.ru", errors)
        with patch.object(
            seo,
            "fetch",
            return_value=(200, "https://hs-manacost.ru/article/", {}, seo_html.replace('property="og:image"', 'property="og:unused"')),
        ):
            self.assertEqual(
                ["missing social preview tags: og:image"],
                seo.audit("primary", "https://hs-manacost.ru/article/", 1)["errors"],
            )

    def test_mirror_audit_checks_page_identity_and_http_policy(self):
        seo = load_script("seo", SKILLS / "wordpress-seo-editorial/scripts/audit_seo_hosts.py")
        url = "https://hs-manacost.com/article/"
        canonical = "https://hs-manacost.ru/article/"
        html = (
            '<title>Статья</title><link rel="canonical" href="{}">'
            '<meta name="robots" content="noindex, follow"><meta property="og:title" content="Статья">'
            '<meta property="og:image" content="/cover.jpg"><meta property="og:url" content="' + canonical + '">'
        )
        primary = html.format(canonical).replace("noindex, follow", "index, follow")
        with patch.object(seo, "fetch", return_value=(200, canonical, {"X-Robots-Tag": "googlebot:noindex"}, primary)):
            self.assertIn("primary unexpectedly contains noindex", seo.audit("primary", canonical, 1)["errors"])
        for final, href, policy, valid in (
            (url, canonical, "noindex, follow", True),
            (url, canonical.replace("https:", "http:"), "noindex", False),
            (url, "https://hs-manacost.ru/", "noindex", False),
            (canonical, canonical, "noindex", False),
            (url, canonical, "noindex, nofollow", False),
            (url, canonical, "x-noindex", False),
            (url, canonical, "googlebot: noindex", False),
            (url, canonical, "noindex, follow\ngooglebot:nofollow", False),
            (url, canonical.replace("article/", "article%2F"), "noindex", False),
            (url, canonical, "", False),
        ):
            headers = {"X-Robots-Tag": policy, "X-Manacost-Mirror": "active"}
            if valid:
                headers = {key.lower(): value for key, value in headers.items()}
            with self.subTest(final=final, href=href, policy=policy), patch.object(
                seo, "fetch", return_value=(200, final, headers, html.format(href))
            ):
                self.assertEqual(valid, not seo.audit("mirror", url, 1)["errors"])

    def test_passive_targets_are_bound_to_their_roles(self):
        for skill, script in (("seo-editorial", "seo_hosts"), ("ads-analytics", "ads_analytics")):
            module = load_script(script, SKILLS / f"wordpress-{skill}/scripts/audit_{script}.py")
            local = "http://127.0.0.1:8888/article/"
            self.assertEqual(("ci", local), module.parse_target("ci=" + local))
            for invalid in ("ci=https://hs-manacost.ru/", "primary=https://hs-manacost.com/",
                            "mirror=https://hs-manacost.com@localhost/", "ci=https://test.hs-manacost.ru/",
                            "primary=https://hs-manacost.ru/reklama-otchet/" + "0" * 24 + "/",
                            "ci=http://localhost:bad/", "ci=http://127.0.0.1:8888/ad-go/1000000001/"):
                with self.subTest(script=script, invalid=invalid), self.assertRaises(argparse.ArgumentTypeError):
                    module.parse_target(invalid)

    def test_passive_html_refuses_redirects_and_truncated_bodies(self):
        transport = load_script("transport", SKILLS / "hs-manacost-project/scripts/hs_passive_html.py")
        url = "https://hs-manacost.ru/"
        handler = transport.NoRedirect()
        self.assertIsNone(handler.redirect_request(None, None, 302, "", {}, url + "ad-go/1/"))
        with patch.object(transport, "build_opener") as build, patch.object(transport, "MAX_HTML_BYTES", 4):
            response = build.return_value.open.return_value.__enter__.return_value
            response.read.return_value = b"abcde"
            with self.assertRaisesRegex(ValueError, "too large"):
                transport.fetch(url, 1)
            build.assert_called_once_with(transport.NoRedirect)
            response.read.assert_called_once_with(5)

    def test_ci_requires_global_http_protection(self):
        seo = load_script("seo_ci", SKILLS / "wordpress-seo-editorial/scripts/audit_seo_hosts.py")
        url = "http://127.0.0.1:8888/"
        html = '<title>CI</title><meta name="robots" content="noindex, nofollow, noarchive">'
        for policy, valid in (("noindex", False), ("noindex, nofollow, noarchive", True),
                              ("googlebot: noindex, nofollow, noarchive", False)):
            with self.subTest(policy=policy), patch.object(
                seo, "fetch", return_value=(200, url, {"X-Robots-Tag": policy}, html)
            ):
                self.assertEqual(valid, not seo.audit("ci", url, 1)["errors"])

    def test_ads_rejects_umami_in_ci_and_on_mirror(self):
        markup = ('<a href="/ad-go/1000000001/"><img src="/site-media/primary-mark/"></a>'
                  '<script src="https://hs-manacost.ru/mcv/script.js" data-auto-track="false"></script>')
        for role, host, trackers in (("ci", "localhost", 0), ("mirror", "hs-manacost.com", 1)):
            with self.subTest(role=role):
                self.assertTrue(self.run_ads(markup, role=role, host=host, trackers=trackers)["errors"])
        self.assertEqual([], self.run_ads(markup)["errors"])

    def run_ads(self, markup, *options, role="primary", host="hs-manacost.ru", trackers=1):
        ads = load_script(
            "audit_ads_analytics",
            SKILLS / "wordpress-ads-analytics/scripts/audit_ads_analytics.py",
        )
        url = f"https://{host}/"
        body = '<script src="/mca/script.js" data-domain="hs-manacost.ru"></script>' * trackers + markup
        output = io.StringIO()
        with patch.object(ads, "fetch", return_value=(200, url, {}, body)), patch.object(
            sys, "argv", ["audit", "--target", f"{role}={url}", *options]
        ), contextlib.redirect_stdout(output):
            status = ads.main()
        report = json.loads(output.getvalue())
        result = report["results"][0]
        self.assertEqual(not result["errors"], report["ok"])
        self.assertEqual(0 if report["ok"] else 1, status)
        return result

    def test_ads_audit_accepts_the_rendered_partner_header_on_both_hosts(self):
        partner = load_script("partner", ROOT / "tests/test_partner_placements.py")
        for role, host in (("primary", "hs-manacost.ru"), ("mirror", "hs-manacost.com")):
            with self.subTest(role=role):
                markup = partner.PartnerPlacementsTest().run_plugin(host=host)["markup"]
                result = self.run_ads(markup, role=role, host=host)
                self.assertEqual([], result["errors"])
                self.assertEqual([], result["warnings"])
                self.assertEqual(["https://bit.ly/hsmanacostru1811"], result["playerok_links"])
                self.assertEqual(1, result["tracker_count"])

    def test_ads_audit_checks_the_image_link_even_with_a_valid_text_link(self):
        for href in (
            "https://plrk.co/p/hsmanacostru1708",
            "https://bit.ly/hsmanacostru2110",
            "https://bit.ly/hsmanacostru1811-extra",
            "https://bit.ly.evil.example/hsmanacostru1811",
            "https://bit.ly@evil.example/hsmanacostru1811",
            "https://evil.example/playerok?next=https://bit.ly/hsmanacostru1811",
            "http://bit.ly/hsmanacostru1811",
            "/ad-go/1000000002/",
            "",
        ):
            with self.subTest(href=href):
                result = self.run_ads(
                    '<a href="https://bit.ly/hsmanacostru1811">Playerok</a>'
                    f'<a href="{href}"><img src="/site-media/primary-mark/"></a>'
                )
                self.assertTrue(result["errors"])
                self.assertEqual([], result["playerok_links"])

    def test_ads_audit_rejects_detached_links_and_duplicate_attributes(self):
        target = 'href="https://bit.ly/hsmanacostru1811"'
        image = '<img src="/site-media/primary-mark/">'
        for markup in (
            f'<a {target}>Playerok</a>{image}',
            f'<a href="https://evil.example/" {target}>{image}</a>',
        ):
            with self.subTest(markup=markup):
                self.assertTrue(self.run_ads(markup)["errors"])

    def test_ads_audit_rejects_misleading_images_and_obsolete_creatives(self):
        for src in (
            "/wp-content/uploads/2026/07/728x90.jpg",
            "/other?next=/site-media/primary-mark/",
            "/site-media/primary-mark/other",
            "https://evil.example/site-media/primary-mark/",
            "//evil.example/site-media/primary-mark/",
        ):
            with self.subTest(src=src):
                result = self.run_ads(f'<a href="https://bit.ly/hsmanacostru1811"><img src="{src}"></a>')
                self.assertTrue(result["errors"])
        banner = '<a href="/ad-go/1000000001/"><img src="https://hs-manacost.ru/site-media/primary-mark/"></a>'
        self.assertEqual([], self.run_ads(banner)["errors"])
        self.assertTrue(self.run_ads(banner * 2)["errors"])
        obsolete = '<img src="/wp-content/uploads/2026/03/heartstone_sajt.png.webp?v=2">'
        self.assertTrue(self.run_ads(banner + obsolete)["errors"])
        mirror_copy = obsolete.replace("/wp-content", "https://hs-manacost.com/wp-content")
        self.assertTrue(self.run_ads(banner + mirror_copy)["errors"])

    def test_ads_audit_requires_explicit_matching_admin_overrides(self):
        partner = load_script("partner", ROOT / "tests/test_partner_placements.py")
        markup = partner.PartnerPlacementsTest().run_plugin(overrides=(
            "if ($hook === 'manacost_partner_item' && $args[0] === 'primary') {"
            " return array_merge($value, ['href' => '/ad-go/7/', 'src' => '/site-media/mark/7/?v=1',"
            " 'webp' => '/site-media/mark/7/webp/?v=2', 'id' => 7]); }"
        ))["markup"]
        self.assertTrue(self.run_ads(markup)["errors"])
        options = ("--expected-banner", "/site-media/mark/7/?v=1", "--expected-target", "/ad-go/7/")
        result = self.run_ads(markup, *options)
        self.assertEqual([], result["errors"])
        self.assertEqual(["/ad-go/7/"], result["playerok_links"])
        self.assertTrue(self.run_ads(markup.replace("?v=1", "?v=3"), *options)["errors"])
        self.assertTrue(self.run_ads(markup.replace("/ad-go/7/", "//evil.example/ad-go/7/"), *options)["errors"])

    def test_ads_audit_allows_only_the_configured_override_target(self):
        target = "https://partner.example/campaign?banner=7&slot=1"
        options = ("--expected-target", target)
        markup = '<a href="{}"><img src="/site-media/primary-mark/"></a>'
        result = self.run_ads(markup.format(target.replace("&", "&amp;")), *options)
        self.assertEqual([], result["errors"])
        self.assertEqual([target], result["playerok_links"])
        for href in ("/ad-go/1000000001/", "https://bit.ly/hsmanacostru1811", target + "0"):
            with self.subTest(href=href):
                self.assertTrue(self.run_ads(markup.format(href), *options)["errors"])

    def test_ads_audit_rejects_unsafe_overrides_before_fetch(self):
        ads = load_script("ads", SKILLS / "wordpress-ads-analytics/scripts/audit_ads_analytics.py")
        for value in ("", "javascript:void(0)", "//evil.example/x", "https://partner.example@evil.example/x",
                      "/\\evil.example/x", "https://partner.example:/x", "/bad path"):
            with self.subTest(value=value), patch.object(ads, "fetch") as fetch:
                with self.assertRaises(ValueError):
                    ads.audit("primary", "https://hs-manacost.ru/", expected_target=value)
                fetch.assert_not_called()

    def test_ads_audit_keeps_isolated_ci_free_of_trackers(self):
        markup = '<a href="https://bit.ly/hsmanacostru1811"><img src="/site-media/primary-mark/"></a>'
        self.assertEqual([], self.run_ads(markup, role="ci", host="localhost", trackers=0)["errors"])
        self.assertTrue(self.run_ads(markup, role="ci", host="localhost")["errors"])
        self.assertTrue(self.run_ads(markup, trackers=2)["errors"])

    def test_external_skills_are_safely_adapted_for_this_project(self) -> None:
        playwright = "\n".join(
            path.read_text(encoding="utf-8")
            for path in (SKILLS / "playwright").rglob("*")
            if path.is_file() and path.suffix in {".md", ".json"}
        ).lower()
        self.assertNotIn("flaresolverr", playwright)
        self.assertIn("do not bypass", playwright)

        handoff = (SKILLS / "wordpress-audit-handoff/SKILL.md").read_text(
            encoding="utf-8"
        )
        self.assertNotIn("../", handoff)
        self.assertIn("test.hs-manacost.ru", handoff)
        self.assertIn("READY WITH CONDITIONS", handoff)

    def test_skills_are_registered_pinned_routed_and_synchronized(self) -> None:
        registry = json.loads((ROOT / "config/ai-skills.json").read_text(encoding="utf-8"))
        registered = {item["name"]: item for item in registry["project_local"]}

        for name in self.CUSTOM_SKILLS:
            self.assertEqual("project", registered[name]["source"])
        for name, (source, commit) in self.EXTERNAL_SKILLS.items():
            self.assertEqual(source, registered[name]["source"])
            self.assertEqual(commit, registered[name]["source_commit"])
        self.assertIn("adaptation", registered["playwright"])
        self.assertIn("adaptation", registered["wordpress-audit-handoff"])

        self.assertIn("wordpress-seo-editorial", registry["task_routes"]["seo"])
        self.assertIn("wordpress-ads-analytics", registry["task_routes"]["ads_analytics"])
        self.assertIn("cloudflare", registry["task_routes"]["cloudflare"])
        self.assertIn("playwright", registry["task_routes"]["ads_analytics"])

        for name in (*self.CUSTOM_SKILLS, *self.EXTERNAL_SKILLS):
            canonical = skill_files(SKILLS / name)
            for agent_directory in (".codex", ".claude"):
                synchronized = ROOT / agent_directory / "skills" / name
                copy = skill_files(synchronized)
                self.assertEqual(canonical, copy)


if __name__ == "__main__":
    unittest.main()
