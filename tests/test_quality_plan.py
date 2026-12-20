import re
import subprocess
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest.mock import patch

from ops.ci import quality_plan as plan


class QualityPlanTests(unittest.TestCase):
    def test_only_known_module_owners_narrow_the_matrix(self):
        core = {"behaviour"}
        self.assertEqual((), plan.select(["docs/guide.md"]))
        self.assertEqual((), plan.select(["README.md", "docs/runbooks/check.md"]))
        self.assertEqual(plan.SUITES, plan.select(["docs/guide.md", "ops/ci/tools.py"]))
        self.assertEqual({"behaviour", "bg-video", "visual-1", "visual-2"},
                         set(plan.select(["docs/guide.md", "wordpress/mu-plugins/hs-bg-video/view.css"])))
        self.assertEqual({"behaviour", "bg-video"}, set(plan.select(["tests/bg-video/sample.php"])))
        self.assertEqual(core, set(plan.select(["AGENTS.md", "config/ai-skills.json",
            ".agents/skills/a/SKILL.md", ".codex/skills/a/SKILL.md", ".claude/skills/a/SKILL.md"])))
        self.assertEqual(plan.SUITES, plan.select([".agents/skills/a/scripts/verify.py"]))
        self.assertEqual(core | {"visual-1", "visual-2", "bg-video", "expansions", "card-library", "card-library-perf", "assemble"}, set(plan.select([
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
                for module in ("arena-card-tiers", "card-library"):
                    self.assertEqual(module in picked, module + "-perf" in picked)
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
                   GITHUB_SHA="d" * 40, GITHUB_RUN_ATTEMPT="1",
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
                 patch.object(plan, "api", return_value={"total_count": 0, "workflow_runs": []}), \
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
                                        BEFORE="base", GITHUB_SHA="squash", GITHUB_REPOSITORY=repo,
                                        GITHUB_RUN_ATTEMPT="1"))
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
            paths = [["AGENTS.md"], ["wordpress/mu-plugins/hs-bg-video.php"],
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
                     patch.object(plan, "api", side_effect=[{"total_count": 0, "workflow_runs": []},
                                                          {"workflow_runs": [run]}, {"jobs": results}]):
                    return plan.plan(dict(GITHUB_EVENT_NAME="push", GITHUB_REF="refs/heads/main",
                                          GITHUB_SHA="d" * 40, GITHUB_RUN_ATTEMPT="1",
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


class MergeGroupProofTests(unittest.TestCase):
    full = (plan.SUITES, False, False)

    def setUp(self):
        self.sha, self.base, self.head = "a" * 40, "b" * 40, "c" * 40
        repo = "Manacost-Labs/hs-manacost.ru"
        self.env = {"GITHUB_EVENT_NAME": "push", "GITHUB_REF": "refs/heads/main", "GITHUB_RUN_ATTEMPT": "1",
                    "GITHUB_SHA": self.sha, "GITHUB_REPOSITORY": repo, "BEFORE": self.base}
        now = datetime.now(timezone.utc)
        self.run = {"id": 45, "run_attempt": 1, "name": "Quality", "path": ".github/workflows/quality.yml",
                    "workflow_id": 343715176, "event": "merge_group", "status": "completed", "conclusion": "success",
                    "head_sha": self.sha, "head_branch": f"gh-readonly-queue/main/pr-699-{self.base}",
                    "repository": {"full_name": repo}, "head_repository": {"full_name": repo},
                    "created_at": (now - timedelta(minutes=10)).isoformat(), "updated_at": now.isoformat()}
        # Model the completed steps of run 50676295991 independently of the planner.
        steps = {
            f"plan ({self.sha})": ["Select suites and check prior coverage", "Prepare verified WP-CLI"],
            "check": ["Check repository"],
            "code-quality": ["Check first-party WordPress code quality", "Audit locked PHP dependencies",
                             "Build WordPress change impact report"],
            "reader-package": ["Test and package the locked Reader dependencies"],
            "quality-ready": ["Require every selected check to succeed"],
            "mutation": [],
        }
        workflow = (plan.ROOT / self.run["path"]).read_text()
        for name, condition in re.findall(r"^      - name: (.+)\n        if: (matrix\.suite == .+)$", workflow, re.MULTILINE):
            for suite in re.findall(r"matrix\.suite == '([^']+)'", condition):
                steps.setdefault(f"wordpress-integration ({suite})", []).append(name)
        self.jobs = [
            {"id": i, "run_id": 45, "run_attempt": 1, "head_sha": self.sha, "head_branch": self.run["head_branch"],
             "workflow_name": "Quality", "name": name, "status": "completed",
             "conclusion": "success" if names else "skipped",
             "steps": [{"name": s, "status": "completed", "conclusion": "success"} for s in names]}
            for i, (name, names) in enumerate(steps.items(), 1)
        ]
        self.listing = {"total_count": 1, "workflow_runs": [self.run]}
        self.results = {"total_count": len(self.jobs), "jobs": self.jobs}
        self.latest = self.run.copy()
        self.paths = ["docs/guide.md"]

    def api(self, endpoint):
        root = f"repos/{self.env['GITHUB_REPOSITORY']}/actions"
        if endpoint == f"{root}/workflows/quality.yml/runs?event=merge_group&head_sha={self.sha}&per_page=1":
            return self.listing
        if endpoint == f"{root}/runs/45/attempts/1/jobs?per_page=100":
            return self.results
        if endpoint == f"{root}/runs/45":
            return self.latest
        self.fail(f"unexpected request: {endpoint}")

    def push(self, same_tree=True, **env):
        with patch.object(plan, "git", return_value=self.sha), \
             patch.object(plan, "parents", return_value=(self.base, self.head, same_tree)), \
             patch.object(plan, "changes", return_value=self.paths), \
             patch.object(plan, "api", side_effect=self.api), \
             patch.object(plan, "reusable", return_value=True):
            return plan.safe_plan(dict(self.env, **env))

    def test_exact_merge_group_covers_all_suites_even_when_pr_tree_differs(self):
        self.assertEqual(42, len(self.jobs))
        for same_tree in (True, False):
            self.assertEqual(((), False, True), self.push(same_tree))

    def test_only_absent_group_evidence_allows_normal_pr_reuse(self):
        self.listing = {"total_count": 0, "workflow_runs": []}
        self.paths = ["AGENTS.md"]
        remaining = tuple(s for s in plan.SUITES if s not in plan.CORE)
        self.assertEqual((remaining, False, True), self.push())
        self.assertEqual(self.full, self.push(same_tree=False))

    def test_push_must_be_first_attempt_on_main_with_matching_base_and_unchanged_ci(self):
        for env in [{"GITHUB_REF": "refs/heads/other"}, {"BEFORE": self.head},
                    {"GITHUB_SHA": self.head}, {"GITHUB_RUN_ATTEMPT": "2"}, {"GITHUB_RUN_ATTEMPT": ""}]:
            with self.subTest(env=env):
                self.assertEqual(self.full, self.push(**env))
        for path in [".github/workflows/quality.yml", ".github/actions/action.yml", "ops/ci/quality_plan.py"]:
            self.paths = ["docs/guide.md", path]
            self.assertEqual(self.full, self.push())

    def test_wrong_or_stale_run_cannot_fall_back_to_green_pr(self):
        for wrong in [
            {"name": "Other"}, {"path": ".github/workflows/other.yml"}, {"workflow_id": 42},
            {"event": "pull_request"}, {"head_sha": self.head}, {"head_branch": "main"},
            {"head_branch": f"gh-readonly-queue/main/pr-699-{self.head}"},
            {"head_branch": f"gh-readonly-queue/other/pr-699-{self.base}"},
            {"repository": {"full_name": "other/repo"}}, {"head_repository": {"full_name": "fork/repo"}},
            {"status": "in_progress"}, {"conclusion": "failure"}, {"run_attempt": 2}, {"run_attempt": True},
            {"created_at": "2024-01-01T00:00:00Z", "updated_at": "2024-01-01T00:10:00Z"},
            {"updated_at": "not a date"}, {"updated_at": "2099-12-31T23:59:59Z"},
        ]:
            with self.subTest(wrong=wrong), patch.dict(self.run, wrong), patch.dict(self.latest, wrong):
                self.assertEqual(self.full, self.push())

    def test_incomplete_ambiguous_or_changing_evidence_runs_everything(self):
        for payload, wrong in [
            (self.listing, {"total_count": 2}), (self.listing, {"workflow_runs": []}),
            (self.results, {"total_count": 100}), (self.results, {"jobs": self.jobs[:-1], "total_count": len(self.jobs) - 1}),
            (self.results, {"jobs": [*self.jobs, self.jobs[0]], "total_count": len(self.jobs) + 1}),
            (self.results, {"total_count": float(len(self.jobs))}), (self.latest, {"run_attempt": True}),
            (self.latest, {"id": 46}), (self.latest, {"run_attempt": 2}),
            (self.latest, {"status": "queued"}), (self.latest, {"head_sha": self.head}),
        ]:
            with self.subTest(keys=wrong.keys()), patch.dict(payload, wrong):
                self.assertEqual(self.full, self.push())
        for payload in [self.listing, self.run, self.latest, self.results, self.jobs[0]]:
            with patch.dict(payload, clear=True):
                self.assertEqual(self.full, self.push())
        with patch.object(self, "api", side_effect=subprocess.TimeoutExpired("gh", 12)):
            self.assertEqual(self.full, self.push())

    def test_each_job_belongs_to_the_same_attempt_and_ran_its_check(self):
        job = self.jobs[-1]
        for wrong in [{"run_id": 46}, {"run_id": 45.0}, {"run_attempt": 2}, {"head_sha": self.head}, {"head_branch": "main"},
                      {"workflow_name": "Other"}, {"id": self.jobs[0]["id"]}, {"status": "queued"},
                      {"name": self.jobs[-2]["name"]}, {"steps": self.jobs[-2]["steps"]}]:
            with self.subTest(wrong=wrong), patch.dict(job, wrong):
                self.assertEqual(self.full, self.push())
        for job in self.jobs:
            if job["name"] == "mutation":
                continue
            for wrong in [{"name": "unknown"}, {"conclusion": "skipped"}, {"steps": []},
                          {"steps": [dict(s, conclusion="skipped") for s in job["steps"]]}]:
                with self.subTest(job=job["name"], keys=wrong.keys()), patch.dict(job, wrong):
                    self.assertEqual(self.full, self.push())

    def test_skipped_or_duplicated_required_step_cannot_hide_behind_successful_job(self):
        for job in self.jobs:
            for step in job["steps"]:
                if step["name"].startswith("Install "):
                    continue
                with self.subTest(job=job["name"], step=step["name"]):
                    with patch.dict(step, status="in_progress"):
                        self.assertEqual(self.full, self.push())
                    with patch.dict(job, steps=[*job["steps"], step]):
                        self.assertEqual(self.full, self.push())
