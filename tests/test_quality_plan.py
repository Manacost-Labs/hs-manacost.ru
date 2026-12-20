import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from ops.ci import quality_plan as plan


class QualityPlanTests(unittest.TestCase):
    def test_only_known_module_owners_narrow_the_matrix(self):
        core = {"behaviour", "visual-1", "visual-2", "reader-shell"}
        self.assertEqual(core, set(plan.select(["docs/guide.md"])))
        self.assertEqual(core, set(plan.select(["AGENTS.md", "config/ai-skills.json",
            ".agents/skills/a/SKILL.md", ".codex/skills/a/SKILL.md", ".claude/skills/a/SKILL.md"])))
        self.assertEqual(plan.SUITES, plan.select([".agents/skills/a/scripts/verify.py"]))
        self.assertEqual(core | {"bg-video", "expansions", "card-library", "assemble"}, set(plan.select([
            "wordpress/mu-plugins/hs-bg-video.php", "tests/expansions/browser.mjs",
        ])))
        for path in ["wordpress/mu-plugins/hs-soft-nav/soft-nav.js",
                     "wordpress/mu-plugins/hs-manacost-site-header/tree.php",
                     "wordpress/mu-plugins/manacost-koloda-api.php",
                     "wordpress/mu-plugins/hs-card-tile.php", "unknown",
                     "ops/integration/start.sh", ".github/workflows/quality.yml",
                     "tests/bg-games/head-plugin.php", "tests/unknown\nfile"]:
            with self.subTest(path=path):
                self.assertEqual(plan.SUITES, plan.select(["docs/a.md", path]))
        self.assertEqual(plan.SUITES, plan.select([]))

    def test_dependent_suites(self):
        for path, suites in [
            ("wordpress/mu-plugins/hs-archetypes.php", {"archetypes", "meta", "matchups", "card-library", "site-header"}),
            ("tests/fixtures/arena-legendaries/dataset.json", {"arena-legendaries", "arena-class-tiers", "card-library"}),
            ("wordpress/mu-plugins/hs-arena-card-tiers/neutral.webp", {"card-library", "site-header"}),
            ("wordpress/mu-plugins/hs-arena-class-tiers.php", {"page-promos", "arena-card-tiers"}),
            ("wordpress/mu-plugins/hs-bg-games/filters.php", {"bg-heroes", "bg-video", "bg-strategies", "ad-slots"}),
            ("wordpress/mu-plugins/hs-bg-heroes.php", {"bg-games", "card-library"}),
            ("wordpress/mu-plugins/hs-bg-timewarp.php", {"bg-games", "bg-strategies", "editor-toolbar"}),
            ("wordpress/mu-plugins/hs-expansions/band/art.webp", {"assemble", "card-library"}),
            ("wordpress/mu-plugins/hs-assemble.php", {"assemble", "archetypes", "card-library", "site-header"}),
            ("wordpress/mu-plugins/hs-card-library/art.php", {"site-header", "arena-legendaries"}),
            ("wordpress/mu-plugins/hs-meta.php", {"site-header", "meta"}),
            ("wordpress/mu-plugins/hs-matchups.php", {"site-header", "matchups"}),
        ]:
            with self.subTest(path=path):
                picked = set(plan.select([path]))
                self.assertTrue(suites <= picked < set(plan.SUITES), picked)
        for owner, suites in plan.OWNERS.items():
            self.assertFalse(set(suites) - set(plan.SUITES), owner)

    def test_diff_includes_removed_side_of_renames(self):
        with tempfile.TemporaryDirectory() as repo:
            def git(*args):
                return subprocess.check_output(["git", "-C", repo, *args], text=True).strip()
            git("init", "-q")
            git("config", "user.name", "CI")
            git("config", "user.email", "ci@example.invalid")
            (Path(repo) / "shared").write_text("shared")
            git("add", ".")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            (Path(repo) / "docs").mkdir()
            git("mv", "shared", "docs/new.md")
            git("commit", "-qm", "rename")
            head = git("rev-parse", "HEAD")
            git("checkout", "-qb", "merged", base)
            git("merge", "-q", "--no-ff", head, "-m", "merge")
            with patch.object(plan, "ROOT", Path(repo)):
                self.assertEqual((base, head, True), plan.parents())
                self.assertEqual({"shared", "docs/new.md"}, set(plan.changes(base)))
                (Path(repo) / "extra").write_text("conflict resolution")
                git("add", ".")
                git("commit", "--amend", "--no-edit", "-q")
                self.assertEqual((base, head, False), plan.parents())

    def test_reuse_requires_the_same_repo_base_head_and_every_green_job(self):
        base, head, repo = "a" * 40, "b" * 40, "owner/repo"
        run = dict(id=45, event="pull_request", path=".github/workflows/quality.yml",
                   head_repository={"full_name": repo}, status="completed", conclusion="success", head_sha=head)
        names = ["check", "code-quality", "reader-package", "quality-ready"] + [f"wordpress-integration ({s})" for s in plan.SUITES]
        jobs = [dict(name=name, conclusion="success") for name in names]
        jobs.append(dict(name=f"plan ({base})", conclusion="success",
                         steps=[dict(name="Confirm exact PR tree", conclusion="success")]))

        def reuse(candidate=run, results=jobs):
            with patch.object(plan, "api", side_effect=[{"workflow_runs": [candidate]}, {"jobs": results}]):
                return plan.reusable(repo, base, head)
        self.assertTrue(reuse())
        for wrong in [dict(head_sha=base), dict(conclusion="failure"), dict(event="push"),
                      dict(path="other.yml"), dict(head_repository={"full_name": "fork/repo"})]:
            self.assertFalse(reuse(dict(run, **wrong)))
        self.assertFalse(reuse(results=jobs[1:]))
        self.assertFalse(reuse(results=jobs[:-2] + jobs[-1:]))
        self.assertFalse(reuse(results=[dict(jobs[0], conclusion="skipped"), *jobs[1:]]))
        self.assertFalse(reuse(results=jobs[:-1] + [dict(jobs[-1], name=f"plan ({head})")]))
        self.assertFalse(reuse(results=jobs[:-1] + [dict(jobs[-1], steps=[])]))

    def test_partial_or_mismatched_merges_cannot_skip_main(self):
        env = dict(GITHUB_EVENT_NAME="push", GITHUB_REF="refs/heads/main", BEFORE="base",
                   GITHUB_REPOSITORY="owner/repo")
        for parents, path, reuse in [
            (("base", "head", True), "file", True),
            (("base", "head", False), "file", False),
            (("other", "head", True), "file", False),
            ((None, None, False), "file", False),
            (("base", "head", True), ".github/workflows/quality.yml", False),
        ]:
            with patch.object(plan, "parents", return_value=parents), \
                 patch.object(plan, "changes", return_value=[path]), \
                 patch.object(plan, "reusable", return_value=True):
                self.assertEqual((() if reuse else plan.SUITES, False, reuse), plan.plan(env))
                self.assertEqual((plan.SUITES, False, False),
                                 plan.plan(dict(env, GITHUB_EVENT_NAME="workflow_dispatch")))

    def test_squash_reuse_requires_a_unique_same_repo_pr_and_identical_tree(self):
        repo = "org/repo"
        pr = dict(merged_at="now", merge_commit_sha="squash", base=dict(ref="main", repo=dict(full_name=repo)),
                  head=dict(sha="head", repo=dict(full_name=repo)))
        for pulls, tree, parent, expected in [
            ([pr], "tree", "base", True), ([pr], "other", "base", False),
            ([pr, pr], "tree", "base", False), ([pr], "tree", "moved", False),
            ([dict(pr, merged_at=None)], "tree", "base", False),
            ([dict(pr, head=dict(repo=None))], "tree", "base", False),
        ]:
            with patch.object(plan, "api", side_effect=[pulls, {"tree": {"sha": tree}}]), \
                 patch.object(plan, "git", side_effect=[parent, "tree"]), \
                 patch.object(plan, "parents", return_value=(None, None, False)), \
                 patch.object(plan, "changes", return_value=["feature"]), \
                 patch.object(plan, "reusable", return_value=True) as reuse:
                result = plan.plan(dict(GITHUB_EVENT_NAME="push", GITHUB_REF="refs/heads/main",
                                        BEFORE="base", GITHUB_SHA="squash", GITHUB_REPOSITORY=repo))
                self.assertEqual(expected, result[2])
                if expected:
                    reuse.assert_called_once_with(repo, "base", "head", plan.SUITES)
                else:
                    reuse.assert_not_called()

    def test_api_errors_and_wrong_checkout_run_everything(self):
        with patch.object(plan, "git", return_value="merge"), \
             patch.object(plan, "plan", side_effect=subprocess.TimeoutExpired("gh", 12)) as check:
            self.assertEqual((plan.SUITES, False, False), plan.safe_plan({"GITHUB_SHA": "other"}))
            check.assert_not_called()
            self.assertEqual((plan.SUITES, False, False), plan.safe_plan({"GITHUB_SHA": "merge"}))
            check.assert_called_once()

    def test_twenty_exact_merges_complete_each_matrix_once(self):
        for i in range(20):
            base, head, repo = f"{i:040x}", f"{i+100:040x}", "org/repo"
            paths = [["docs/guide.md"], ["wordpress/mu-plugins/hs-bg-video.php"],
                     ["wordpress/mu-plugins/hs-meta.php"], ["unknown"]][i % 4]
            selected = plan.select(paths)
            jobs = [dict(name=name, conclusion="success") for name in
                    ["check", "code-quality", "reader-package", "quality-ready",
                     *(f"wordpress-integration ({s})" for s in selected)]]
            jobs.append(dict(name=f"plan ({base})", conclusion="success",
                             steps=[dict(name="Confirm exact PR tree", conclusion="success")]))
            run = dict(id=i+1, event="pull_request", path=".github/workflows/quality.yml",
                       head_repository={"full_name": repo}, status="completed", conclusion="success", head_sha=head)

            def main(results):
                with patch.object(plan, "parents", return_value=(base, head, True)), \
                     patch.object(plan, "changes", return_value=paths), \
                     patch.object(plan, "api", side_effect=[{"workflow_runs": [run]}, {"jobs": results}]):
                    return plan.plan(dict(GITHUB_EVENT_NAME="push", GITHUB_REF="refs/heads/main",
                                          GITHUB_REPOSITORY=repo, BEFORE=base))

            remaining, exact, reuse = main(jobs)
            self.assertTrue(reuse)
            self.assertFalse(exact)
            self.assertCountEqual((*selected, *remaining), plan.SUITES)
            for missing in (0, 1, 2, 3, 4, -1):
                incomplete = jobs.copy()
                incomplete.pop(missing)
                self.assertEqual((plan.SUITES, False, False), main(incomplete))

    def test_merge_group_always_checks_the_combined_tree(self):
        with patch.object(plan, "parents", return_value=("base", "head", True)), \
             patch.object(plan, "reusable", side_effect=AssertionError):
            self.assertEqual((plan.SUITES, False, False), plan.plan({"GITHUB_EVENT_NAME": "merge_group"}))
