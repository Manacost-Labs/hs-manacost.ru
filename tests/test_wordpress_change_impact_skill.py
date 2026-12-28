import importlib.util
import json
import os
import subprocess
import shutil
import tempfile
import unittest
from pathlib import Path
from typing import cast
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[1]
SKILL = ROOT / ".agents/skills/wordpress-change-impact"
ANALYZER = SKILL / "scripts/analyze_change_impact.py"


def analyze(*paths: str, output_format: str = "json") -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        [str(ANALYZER), "--format", output_format, "--paths", *paths],
        cwd=ROOT,
        check=False,
        capture_output=True,
        text=True,
    )


class WordPressChangeImpactSkillTests(unittest.TestCase):
    def test_skill_is_registered_routed_and_synchronized(self) -> None:
        for relative_path in (
            "SKILL.md",
            "agents/openai.yaml",
            "references/impact-model.md",
            "references/release-usage.md",
            "scripts/analyze_change_impact.py",
        ):
            content = (SKILL / relative_path).read_text(encoding="utf-8")
            self.assertTrue(content.strip(), relative_path)
            self.assertNotIn("TODO", content, relative_path)

        registry = cast(
            dict[str, object],
            json.loads((ROOT / "config/ai-skills.json").read_text(encoding="utf-8")),
        )
        registered = {
            cast(str, item["name"])
            for item in cast(list[dict[str, object]], registry["project_local"])
        }
        routes = cast(dict[str, list[str]], registry["task_routes"])
        self.assertIn("wordpress-change-impact", registered)
        self.assertIn("wordpress-change-impact", routes["change_impact"])

        canonical = {
            path.relative_to(SKILL): path.read_bytes()
            for path in SKILL.rglob("*")
            if path.is_file() and "__pycache__" not in path.parts
        }
        synchronized = ROOT / ".claude/skills/wordpress-change-impact"
        copy = {
            path.relative_to(synchronized): path.read_bytes()
            for path in synchronized.rglob("*")
            if path.is_file() and "__pycache__" not in path.parts
        }
        self.assertEqual(canonical, copy)

    @patch.dict(os.environ, {"PATH": os.defpath, "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull}, clear=True)
    def test_git_impact_includes_deletions_and_keeps_revision_pairs_isolated(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            repo = Path(directory)
            script = repo / ANALYZER.relative_to(ROOT)
            script.parent.mkdir(parents=True)
            shutil.copy(ANALYZER, script)
            (repo / "config").mkdir()
            for name in ("change-impact-map.json", "wordpress-contracts.json"):
                shutil.copy(ROOT / "config" / name, repo / "config")
            owner = "wordpress/mu-plugins/hs-admin-performance-probe.php"
            (repo / owner).parent.mkdir(parents=True)
            (repo / owner).write_text("<?php\n")

            def git(*args: str) -> str:
                return subprocess.check_output(
                    ["git", "-c", "user.name=Test", "-c", "user.email=t@example.invalid", *args],
                    cwd=repo, text=True,
                ).strip()

            git("init", "-q")
            git("add", ".")
            git("commit", "-qm", "base")
            git("rm", owner)
            git("commit", "-qm", "remove probe")
            unknown = "wordpress/mu-plugins/новое.php"
            (repo / unknown).parent.mkdir(parents=True, exist_ok=True)
            (repo / unknown).write_text("<?php\n")
            cmd = [str(script), "--base", "HEAD~1"]
            pair = subprocess.run([*cmd, "--head", git("rev-parse", "HEAD")], capture_output=True, text=True)
            self.assertEqual(0, pair.returncode, pair.stdout)
            self.assertIn("make admin-performance", json.loads(pair.stdout)["checks"])
            working = subprocess.run(cmd, capture_output=True, text=True)
            self.assertEqual(1, working.returncode, working.stdout)
            self.assertEqual([unknown], json.loads(working.stdout)["unclassified_first_party"])

    def test_analyzer_maps_admin_change_to_required_checks_and_contracts(self) -> None:
        result = analyze("wordpress/mu-plugins/hs-admin-performance-probe.php")
        self.assertEqual(0, result.returncode, result.stderr)
        report = cast(dict[str, object], json.loads(result.stdout))
        self.assertIn(report["risk"], {"medium", "high"})
        self.assertIn("wp-admin", cast(list[str], report["surfaces"]))
        self.assertIn("wordpress-admin-performance", cast(list[str], report["skills"]))
        self.assertIn("make admin-performance", cast(list[str], report["checks"]))
        self.assertIn("isolated-ci", cast(list[str], report["domains"]))
        self.assertFalse(report["manual_review_required"])

    def test_existing_mu_sources_including_retired_export_keep_their_release_checks(self) -> None:
        paths = {
            "manacost-guide-pdf.php": "make integration",
            "hs-editor-cloudflare-deferred-purge.php": "make admin-performance",
            "hs-editor-cloudflare-deferred-purge/class-cf-deleted-url-purger.php": "make integration",
            "hs-manacost-s3-rest-restore.php": "make integration",
            "manacost-social-links.php": "make visual",
            "common-card-data/renders.php": "bash ops/integration/card-library.sh",
            "common-card-data/image.php": "bash ops/integration/bg-games.sh",
            "common-virtual-page/query.php": "make visual",
            "common-static-assets/version.php": "make visual",
        }
        for path, check in paths.items():
            with self.subTest(path=path):
                result = analyze("wordpress/mu-plugins/" + path)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertIn(check, json.loads(result.stdout)["checks"])

    def test_deck_and_indexpilot_implementations_require_a_joint_seo_check(self) -> None:
        for path in ("wp-manacost-decks_old/components/seo/trait-archetype-meta.php", "indexpilot/src/Plugin.php"):
            with self.subTest(path=path):
                result = analyze("wordpress/plugins/" + path)
                self.assertEqual(0, result.returncode, result.stderr)
                checks = json.loads(result.stdout)["checks"]
                self.assertIn("python3 -B -m unittest tests.test_deck_seo", checks)
                self.assertIn("make code-quality", checks)
                self.assertIn("make seo-regression-test", checks)

    def test_all_mu_php_sources_have_an_explicit_owner(self) -> None:
        paths = sorted(str(path.relative_to(ROOT)) for path in (ROOT / "wordpress/mu-plugins").rglob("*.php"))
        result = analyze(*paths)
        self.assertEqual([], json.loads(result.stdout)["unclassified_first_party"])

    def test_contract_and_recovery_tools_trigger_their_safety_checks(self) -> None:
        for path, check in [
            ("ops/contracts/scan-wordpress-contracts.py", "make contract-check"),
            ("ops/backup/restore-drill.sh", "python3 -B -m unittest tests.test_operational_safety_system"),
        ]:
            with self.subTest(path=path):
                report = json.loads(analyze(path).stdout)
                self.assertIn(check, report["checks"])
                self.assertNotEqual("low", report["risk"])

    def test_analyzer_escalates_new_unclassified_first_party_php(self) -> None:
        result = analyze("wordpress/mu-plugins/unclassified-feature.php")
        self.assertEqual(1, result.returncode, result.stderr)
        report = cast(dict[str, object], json.loads(result.stdout))
        self.assertEqual("high", report["risk"])
        self.assertTrue(report["manual_review_required"])
        self.assertIn(
            "wordpress/mu-plugins/unclassified-feature.php",
            cast(list[str], report["unclassified_first_party"]),
        )

    def test_reports_the_owning_skills_as_required_and_keeps_the_rest_visible(self) -> None:
        impact = json.loads((ROOT / "config/change-impact-map.json").read_text(encoding="utf-8"))
        base = set(impact["defaults"]["skills"])
        rules = {rule["owner"]: rule for rule in impact["rules"]}
        meta, shared = rules["public-meta-statistics"]["skills"], rules["first-party-generic"]["skills"]
        report = json.loads(analyze("wordpress/mu-plugins/hs-meta/assets/meta.css").stdout)
        self.assertEqual(base | {*meta[:2], *shared[:2]}, set(report["skills"]))
        self.assertEqual({*impact["defaults"]["supporting_skills"], *meta, *shared} - set(report["skills"]),
                         set(report["supporting_skills"]))
        # Another changed surface can turn a supporting skill into a required one.
        wider = json.loads(analyze("wordpress/mu-plugins/hs-meta/assets/meta.css",
                                   "config/responsive-experience-contract.json").stdout)
        self.assertIn("playwright", report["supporting_skills"])
        self.assertIn("playwright", wider["skills"])
        self.assertNotIn("playwright", wider["supporting_skills"])
        markdown = analyze("wordpress/mu-plugins/hs-meta/assets/meta.css", output_format="markdown").stdout
        required, supporting = markdown.split("## Supporting skills", 1)
        self.assertIn("- `newspaper-tagdiv`\n", required)
        self.assertRegex(supporting, r"- `playwright`: \w+")
        self.assertRegex(supporting, r"- `agent-security-and-hardening`: when the edit adds input")

    def test_supporting_skill_hint_reads_the_description(self) -> None:
        spec = importlib.util.spec_from_file_location("impact_analyzer", ANALYZER)
        analyzer = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(analyzer)
        with tempfile.TemporaryDirectory() as directory, patch.object(analyzer, "ROOT", Path(directory)):
            skill = Path(directory) / ".agents/skills/example/SKILL.md"
            skill.parent.mkdir(parents=True)
            for written, expected in (('"Quoted: text."', "Quoted: text."), ("Plain text.", "Plain text.")):
                skill.write_text(f"---\nname: example\ndescription: {written}\n---\n", encoding="utf-8")
                self.assertEqual(expected, analyzer.when_to_read("example", {}))
            self.assertEqual("", analyzer.when_to_read("not-installed", {}))
            self.assertEqual("when needed", analyzer.when_to_read("example", {"skill_hints": {"example": "needed"}}))

    def test_every_supporting_skill_says_when_to_open_it(self) -> None:
        impact = json.loads((ROOT / "config/change-impact-map.json").read_text(encoding="utf-8"))
        supporting = set(impact["defaults"]["supporting_skills"])
        for rule in impact["rules"]:
            supporting.update(rule.get("skills", [])[2:])
        silent = {name for name in supporting
                  if name not in impact["skill_hints"] and not (ROOT / ".agents/skills" / name / "SKILL.md").is_file()}
        self.assertEqual(set(), silent)
        self.assertTrue(all(impact["skill_hints"].values()))

    def test_personal_data_and_editor_surfaces_lead_with_their_owner(self) -> None:
        for path, expected in {
            "wordpress/mu-plugins/hs-manacost-jobs.php": {"wordpress-privacy-consent"},
            "wordpress/mu-plugins/hs-manacost-feedback.php": {"wordpress-privacy-consent", "agent-security-and-hardening"},
            "wordpress/mu-plugins/hs-editor-workspace.php": {"wordpress-article-editor"},
            "wordpress/mu-plugins/hs-manacost-s3-offload.php": {"wordpress-media-integrity", "wordpress-runtime-stack"},
            "wordpress/mu-plugins/hs-page-feeds.php": {"newspaper-tagdiv"},
            "ops/articles-mcp/nginx.conf": {"agent-security-and-hardening"},
        }.items():
            with self.subTest(path=path):
                self.assertLessEqual(expected, set(json.loads(analyze(path).stdout)["skills"]))

    def test_security_guide_is_required_wherever_a_rule_names_it(self) -> None:
        impact = json.loads((ROOT / "config/change-impact-map.json").read_text(encoding="utf-8"))
        named = [rule for rule in impact["rules"] if "agent-security-and-hardening" in rule.get("skills", [])]
        self.assertTrue(named)
        for rule in named:
            self.assertIn("agent-security-and-hardening", rule["skills"][:2], rule["owner"])

    def test_public_catalogues_have_integration_owners(self) -> None:
        for name in ("fun-decks", "cosmetics", "leaderboards", "streamers", "new-home"):
            report = json.loads(analyze(f"wordpress/mu-plugins/hs-{name}.php").stdout)
            self.assertFalse(report["manual_review_required"], name)
            self.assertIn(f"bash ops/integration/{name}.sh", report["checks"])

    def test_dashboard_deck_widget_has_explicit_admin_owner(self) -> None:
        result = analyze("wordpress/mu-plugins/hs-dashboard-latest-decks.php")
        self.assertEqual(0, result.returncode, result.stderr)
        report = cast(dict[str, object], json.loads(result.stdout))
        self.assertFalse(report["manual_review_required"])
        self.assertIn("wordpress-admin-performance", cast(list[str], report["skills"]))
        self.assertIn("make admin-performance", cast(list[str], report["checks"]))

    def test_analyzer_maps_newspaper_and_infrastructure_changes(self) -> None:
        result = analyze(
            "wordpress/themes/Newspaper_new/style.css",
            "ops/nginx/staging.conf",
            output_format="markdown",
        )
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("Risk: high", result.stdout)
        self.assertIn("newspaper-tagdiv", result.stdout)
        self.assertIn("nginx -t", result.stdout)
        self.assertIn("make visual", result.stdout)


if __name__ == "__main__":
    _ = unittest.main()
