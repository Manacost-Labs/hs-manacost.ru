import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


def is_owned_artifact_worktree(path: Path, root: Path, worktrees: set[Path]) -> bool:
    return (
        path.is_file()
        and path.relative_to(root).parts[0] == ".artifacts"
        and path.parent.resolve() in worktrees
    )


class RepositoryPolicyTests(unittest.TestCase):
    def test_configuration_is_valid_json(self) -> None:
        for relative_path in (
            "config/site.json",
            "config/plugins.json",
            "config/network.json",
            "config/ai-skills.json",
            "config/wordpress-plugins.json",
        ):
            with (ROOT / relative_path).open(encoding="utf-8") as config_file:
                self.assertIsInstance(json.load(config_file), dict)

    def test_required_source_trees_exist(self) -> None:
        required = (
            "wordpress/mu-plugins",
            "wordpress/plugins",
            "wordpress/themes/Newspaper_new",
            "ops/nginx/origin.conf",
            "ops/nginx/mirror.conf",
            "ops/nginx/staging.conf",
            "ops/smoke-check.sh",
            "AGENTS.md",
            ".agents/skills/wordpress-plugin-dev/SKILL.md",
            ".claude/skills/wordpress-plugin-dev/SKILL.md",
        )
        for relative_path in required:
            self.assertTrue((ROOT / relative_path).exists(), relative_path)

    def test_forbidden_runtime_files_are_not_tracked(self) -> None:
        forbidden_names = {"wp-config.php", ".env", ".htpasswd"}
        forbidden_suffixes = {".sql", ".dump", ".pem", ".key", ".p12", ".pfx"}
        public_verification_material = {
            "wordpress/plugins/wordfence/lib/noc1.key",
            "wordpress/plugins/wordfence/vendor/wordfence/wf-waf/src/cacert.pem",
            "wordpress/plugins/wordfence/vendor/wordfence/wf-waf/src/falsepositive.key",
            "wordpress/plugins/wordfence/vendor/wordfence/wf-waf/src/rules.key",
        }
        failures: list[str] = []

        tracked = subprocess.run(
            ["git", "ls-files", "--cached", "--others", "--exclude-standard"],
            cwd=ROOT,
            check=True,
            capture_output=True,
            text=True,
        ).stdout.splitlines()
        for relative in tracked:
            relative_path = Path(relative)
            path = ROOT / relative_path
            if not path.is_file():
                continue
            if path.name in forbidden_names or path.suffix.lower() in forbidden_suffixes:
                if relative not in public_verification_material:
                    failures.append(str(relative_path))
            if "uploads" in relative_path.parts:
                failures.append(str(relative_path))

        self.assertEqual([], sorted(set(failures)))

    def test_no_nested_git_repositories(self) -> None:
        result = subprocess.run(
            ["git", "worktree", "list", "--porcelain"],
            cwd=ROOT, check=True, text=True, capture_output=True,
        )
        worktrees = {Path(line.removeprefix("worktree ")).resolve()
                     for line in result.stdout.splitlines() if line.startswith("worktree ")}
        nested = [
            str(path.relative_to(ROOT))
            for path in ROOT.rglob(".git")
            if path != ROOT / ".git"
            and not is_owned_artifact_worktree(path, ROOT, worktrees)
        ]
        self.assertEqual([], nested)

    def test_only_registered_artifact_worktrees_are_exempt(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            registered = root / ".artifacts" / "registered" / ".git"
            foreign = root / ".artifacts" / "foreign" / ".git"
            source = root / "wordpress" / "nested" / ".git"
            for path in (registered, foreign, source):
                path.parent.mkdir(parents=True)
                path.write_text("gitdir: synthetic-test-pointer\n")
            worktrees = {registered.parent.resolve(), source.parent.resolve()}
            self.assertTrue(is_owned_artifact_worktree(registered, root, worktrees))
            self.assertFalse(is_owned_artifact_worktree(foreign, root, worktrees))
            self.assertFalse(is_owned_artifact_worktree(source, root, worktrees))
            registered.unlink()
            registered.mkdir()
            self.assertFalse(is_owned_artifact_worktree(registered, root, worktrees))

    def test_all_domains_are_owned_by_this_repository(self) -> None:
        site = json.loads((ROOT / "config/site.json").read_text(encoding="utf-8"))
        self.assertEqual("https://hs-manacost.ru", site["site"]["primary_url"])
        self.assertEqual("https://hs-manacost.com", site["site"]["mirror_url"])
        self.assertNotIn("staging_url", site["site"])
        self.assertNotIn("staging", site["paths"])

    def test_pipeline_automatically_releases_main_only_after_quality(self) -> None:
        production = (ROOT / ".github/workflows/promote-production.yml").read_text()
        self.assertIn("workflow_dispatch:", production)
        self.assertIn("workflow_run:", production)
        self.assertIn("workflow_run.event == 'push'", production)
        self.assertIn("head_repository.full_name == github.repository", production)
        self.assertIn("listWorkflowRuns", production)
        self.assertIn("hs-manacost-production", production)
        self.assertIn("smoke-check.sh production", production)
        self.assertIn("skip_novosibirsk", production)
        self.assertIn("MANACOST_SKIP_NOVOSIBIRSK", production)
        self.assertIn("MAINTENANCE_MODE", production)
        self.assertIn("skip-novosibirsk", production)

    def test_smoke_check_allows_only_an_explicit_novosibirsk_maintenance_exception(self) -> None:
        smoke = (ROOT / "ops/smoke-check.sh").read_text(encoding="utf-8")

        self.assertIn('MANACOST_SKIP_NOVOSIBIRSK:-false', smoke)
        self.assertIn("true|false", smoke)
        self.assertIn("ru-novosibirsk", smoke)
        self.assertIn("SKIP: ru-novosibirsk edge is in declared maintenance", smoke)

    def test_retired_wordpress_is_not_a_deployment_target(self):
        for path in ("ops/ci/hs-manacost-ci-deploy", "ops/deploy.sh", "ops/ci/sudoers"):
            self.assertNotIn("test-hs-manacost-wordpress", (ROOT / path).read_text())
            self.assertNotIn("deploy staging", (ROOT / path).read_text())
        for cmd in (["ops/ci/hs-manacost-ci-deploy", "staging", "a" * 40, str(ROOT)], ["ops/deploy.sh", "test"]):
            self.assertEqual(2, subprocess.run(cmd, capture_output=True).returncode)
        nginx = (ROOT / "ops/nginx/staging.conf").read_text()
        self.assertIn("ssl_reject_handshake on;", nginx)
        self.assertIn("return 410;", nginx)
        for directive in ("fastcgi_pass", "proxy_pass", "root /", "ssl_certificate"):
            self.assertNotIn(directive, nginx)

    def test_deploy_keeps_runtime_tooltip_dictionaries(self) -> None:
        # The server rebuilds hs-tooltip dictionaries nightly; a deploy must not roll them back.
        script = (ROOT / "ops/ci/hs-manacost-ci-deploy").read_text(encoding="utf-8")
        runtime_start = script.index("hs_tooltip_runtime_files=(")
        runtime_end = script.index("\n)\n", runtime_start) + 3
        start = script.index("sync_owned_tree() {")
        end = script.index('sync_owned_tree "$workspace_real/wordpress/themes/Newspaper_new"')
        block = (script[runtime_start:runtime_end] + "\n" + script[start:end]).replace(
            ' --chown="$code_owner:koloda"', ""
        ).replace(" -o koloda -g koloda", "")
        block = block.replace('sync_owned_tree "$workspace_real/wordpress/mu-plugins" "$target_root/wp-content/mu-plugins"\n', "")
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "workspace/wordpress/plugins/hs-tooltip"
            (source / "assets").mkdir(parents=True)
            for name in ("hs_dictionary.json", "hs_bgs_dictionary.json", "assets/hs-tooltip-bgs-catalog.json", "hs-smart-tooltip.php"):
                (source / name).write_text("repo", encoding="utf-8")
            (root / "workspace/wordpress/plugins/other").mkdir()
            (root / "workspace/wordpress/plugins/other/plugin.php").write_text("repo", encoding="utf-8")

            def deploy() -> None:
                subprocess.run(
                    ["bash", "-c", "set -euo pipefail\n" + block],
                    env={"PATH": os.environ["PATH"], "code_owner": "koloda", "workspace_real": str(root / "workspace"), "target_root": str(root / "site")},
                    check=True,
                )

            deploy()
            target = root / "site/wp-content/plugins/hs-tooltip"
            for name in ("hs_dictionary.json", "hs_bgs_dictionary.json", "assets/hs-tooltip-bgs-catalog.json"):
                self.assertEqual((target / name).read_text(encoding="utf-8"), "repo", name)

            for name in ("hs_dictionary.json", "hs_bgs_dictionary.json", "assets/hs-tooltip-bgs-catalog.json"):
                (target / name).write_text("nightly", encoding="utf-8")
            (target / "hs_dictionary.bak.json").write_text("backup", encoding="utf-8")
            (target / "hs_dictionary.json.tmp").write_text("rebuilding", encoding="utf-8")
            (target / "assets/hs-tooltip-bgs-catalog.json.tmp-42").write_text("rebuilding", encoding="utf-8")
            (target / "tools").mkdir()
            (target / "tools/hs_dictionary.json").write_text("stale nested", encoding="utf-8")
            (target / "stale.php").write_text("old", encoding="utf-8")
            (root / "site/wp-content/plugins/other/hs_dictionary.json").write_text("old", encoding="utf-8")
            (source / "hs-smart-tooltip.php").write_text("new release", encoding="utf-8")
            deploy()

            for name in ("hs_dictionary.json", "hs_bgs_dictionary.json", "assets/hs-tooltip-bgs-catalog.json"):
                self.assertEqual((target / name).read_text(encoding="utf-8"), "nightly", name)
            self.assertEqual((target / "hs_dictionary.bak.json").read_text(encoding="utf-8"), "backup")
            self.assertTrue((target / "hs_dictionary.json.tmp").exists())
            self.assertTrue((target / "assets/hs-tooltip-bgs-catalog.json.tmp-42").exists())
            # Only the top-level runtime paths are protected; a same-named file elsewhere is not.
            self.assertFalse((target / "tools/hs_dictionary.json").exists())
            self.assertEqual((target / "hs-smart-tooltip.php").read_text(encoding="utf-8"), "new release")
            self.assertFalse((target / "stale.php").exists())
            self.assertFalse((root / "site/wp-content/plugins/other/hs_dictionary.json").exists())

    def test_required_ai_skills_are_pinned(self) -> None:
        registry = json.loads((ROOT / "config/ai-skills.json").read_text(encoding="utf-8"))
        impact = json.loads((ROOT / "config/change-impact-map.json").read_text(encoding="utf-8"))["defaults"]
        required = {"wordpress-change-impact", "wordpress-clean-code"}
        self.assertEqual(required, set(registry["baseline_for_code_changes"]))
        self.assertEqual(required | set(registry["baseline_for_project_tasks"]), set(impact["skills"]))
        guides = {
            "agent-test-driven-development",
            "agent-code-review-and-quality",
            "agent-code-simplification",
            "agent-security-and-hardening",
            "agent-git-workflow-and-versioning",
        }
        self.assertEqual(guides, set(registry["supporting_for_code_changes"]))
        self.assertEqual(guides, set(impact["supporting_skills"]))
        routes = registry["task_routes"]
        self.assertIn("seo-technical", routes["seo"])
        self.assertIn("web-quality-core-web-vitals", routes["performance"])
        self.assertIn("frontend-design", routes["frontend_design"])

        local_skills = {item["name"]: item for item in registry["project_local"]}
        for name in (
            "hs-manacost-project",
            "newspaper-tagdiv",
            "wordpress-admin-ui",
            "wordpress-article-editor",
            "wordpress-runtime-stack",
            "wordpress-router",
            "wp-performance",
            "wp-phpstan",
            "wp-plugin-development",
            "wp-project-triage",
            "wp-rest-api",
            "wp-wpcli-and-ops",
        ):
            self.assertIn(name, local_skills)
            skill_path = ROOT / local_skills[name]["path"]
            self.assertTrue(skill_path.is_file(), str(skill_path))

        self.assertIn("newspaper-tagdiv", routes["newspaper_tagdiv"])
        self.assertIn("wordpress-admin-ui", routes["wordpress_admin_ui"])
        self.assertIn("wordpress-article-editor", routes["wordpress_article_editor"])
        self.assertIn("wordpress-runtime-stack", routes["wordpress_runtime_stack"])
        self.assertIn("hs-manacost-project", registry["baseline_for_project_tasks"])
        self.assertIn("hs-manacost-project", routes["wordpress"])


if __name__ == "__main__":
    unittest.main()
