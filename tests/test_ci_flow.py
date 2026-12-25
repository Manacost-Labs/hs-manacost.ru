import io
import os
import runpy
import unittest
from pathlib import Path
from unittest.mock import patch

quick = runpy.run_path(str(Path(__file__).resolve().parents[1] / "ops/ci/quick-check.py"))
checks = quick["checks"]


class QuickCheckTests(unittest.TestCase):
    def test_selects_related_tests_once_and_rejects_unknown_paths(self):
        names = checks(["ops/ci/quality_plan.py", "tests/test_quality_plan.py"])
        self.assertIn("tests.test_quality_plan", names)
        self.assertIn("tests.test_release_pipeline_speed", names)
        self.assertEqual(len(names), len(set(names)))
        self.assertEqual(["tests.test_ci_flow"], checks(["ops/ci/quick-check.py"]))
        self.assertEqual(["tests.test_ci_lanes"], checks(["ops/ci/lanes.sh"]))
        self.assertEqual([], checks(["docs/runbooks/check.md"]))
        self.assertEqual({"tests.test_archetypes", "tests.test_css_charset", "tests.test_tool_ui"},
                         set(checks(["wordpress/mu-plugins/hs-archetypes/archetypes.css"])))
        self.assertIn("tests.test_soft_nav", checks(["wordpress/mu-plugins/hs-bg-heroes/heroes.js"]))
        archive = ["tests/fixtures/seo-recovery.php",
                   "wordpress/mu-plugins/hs-manacost-seo-audit/class-archives.php"]
        self.assertTrue({"tests.test_browser_stability", "tests.test_fixture_browser",
                         "tests.test_seo_audit_fixes"} <= set(checks(archive)))
        card = ["wordpress/mu-plugins/hs-card-tile/tile.css", "tests/archetypes/browser.mjs"]
        self.assertTrue({"tests.test_archetypes", "tests.test_card_library", "tests.test_fixture_browser",
                         "tests.test_arena_card_tiers", "tests.test_tool_ui"} <= set(checks(card)))
        # A long browser test consists of several parts.
        self.assertTrue({"tests.test_archetypes", "tests.test_fixture_browser", "tests.test_suite_parts"}
                        <= set(checks(["tests/archetypes/detail.mjs"])))
        patch = "wordpress/mu-plugins/hs-expansions/patches/"
        earlier = checks([patch + "1.1.0.6024.json"])
        self.assertIn("tests.test_expansions", earlier)
        self.assertNotIn("tests.test_patch_news.PageCandidate", earlier)
        self.assertIn("tests.test_patch_card_text", checks([patch + "36.6.json"]))
        self.assertIn("tests.test_patch_news.PageCandidate", checks([patch + "37.2.2.json"]))
        for paths in (["Makefile", "tests/test_quality_plan.py"], ["tests/test_unknown.py"],
                      ["tests/deleted/file.php"], ["-v"], ["tests/archetypes/deleted.mjs"],
                      ["tests/card-library/perf.mjs"], ["tests/support/run-parts.mjs"]):
            self.assertIsNone(checks(paths))

    def test_preflight_rechecks_the_checkout_and_fails_on_drift(self):
        plan = quick["plan"]
        page = "wordpress/mu-plugins/hs-bg-video/video.js"
        raw = f":100644 100644 1234567 abcdef0 M\0{page}\0"
        env = dict(PR_BASE="base", PR_HEAD="pr", GITHUB_SHA="merge", GITHUB_EVENT_NAME="pull_request")
        cases = [(True, "", "merge", 0), (True, "?? new.php", "merge", 77), (True, "", "new", 1),
                 (False, "", "merge", 0), (False, "", "stale", 77)]
        for hosted, dirty, end, result in cases:
            ancestry = [] if hosted else ["base", "older" if end == "stale" else "base"]
            with patch.dict(os.environ, env if hosted else {}, clear=True), patch.object(plan, "parents", return_value=("base", "pr", True)), \
                    patch.object(plan, "git", side_effect=["merge", *ancestry, page, raw, dirty, "", end, ""]), \
                    patch("subprocess.run") as run:
                self.assertEqual(quick["preflight"](hosted), result)
                commands = [call.args[0] for call in run.call_args_list]
                if result == 77:
                    self.assertFalse(commands)
                else:
                    self.assertEqual(["node", "--check", page], commands[0])
                    self.assertIn("tests.test_bg_video", commands[1])
                    self.assertEqual(["make", "contract-check"], commands[2])

    def test_local_documentation_checks_whitespace_without_running_unrelated_tests(self):
        plan = quick["plan"]
        path = "docs/operations/ci-release.md"
        for change, expected in (("000000 100644 A", 0), ("100644 100644 M", 0),
                                 ("100644 000000 D", 77), ("000000 120000 A", 77)):
            before, after, status = change.split()
            raw = f":{before} {after} 1234567 abcdef0 {status}\0{path}\0"
            with patch.dict(os.environ, {}, clear=True), patch.object(plan, "git", side_effect=[
                    "tip", "base", "base", path, raw, "", "", "tip", ""]) as git, patch("subprocess.run") as run:
                self.assertEqual(expected, quick["preflight"](False))
                if expected == 0:
                    git.assert_any_call("diff", "--check", "base", "tip", "--")
                run.assert_not_called()

    def test_empty_and_unmapped_diffs_never_launch_the_full_gate(self):
        with patch("subprocess.run") as run:
            with patch("subprocess.check_output", side_effect=[b"base\n", b"", b"", b""]):
                with patch("sys.stdout", new_callable=io.StringIO) as output:
                    quick["main"]()
                self.assertIn("No tests run", output.getvalue())
            with patch("subprocess.check_output", side_effect=[b"base\n", b"", b"README.md\0", b"unknown\0"]):
                with self.assertRaisesRegex(SystemExit, "make check"):
                    quick["main"]()
            run.assert_not_called()


class DurationTests(unittest.TestCase):
    def test_orders_event_timestamps_and_leaves_incomplete_release_unmeasured(self):
        from ops.ci.lead_time import durations
        events = {"start": "2026-01-01T10:00:00Z", "commit": "2026-01-01T10:00:15Z",
                  "pr": "2026-01-01T10:00:45Z", "queue": None, "production": None}
        self.assertEqual({"start_commit": 15, "commit_pr": 30}, durations(events))
        events["production"] = "2026-01-01T10:03:00Z"
        self.assertEqual(180, durations(events)["total"])
        events["commit"] = "2026-01-01T09:00:00Z"
        with self.assertRaises(ValueError):
            durations(events)

    def test_successful_environment_job_is_not_a_release_receipt(self):
        from ops.ci import lead_time
        sha = "a"*40
        record = {"id": 1, "ref": "main", "sha": sha, "environment": "production"}
        success = [{"state": "success", "created_at": "2026-01-01T10:00:45Z"}]
        with patch.object(lead_time, "api", side_effect=[[record], success]):
            self.assertIsNone(lead_time.production(sha))
        with patch.object(lead_time, "api", side_effect=[[dict(record, ref=sha)], success]):
            self.assertEqual(success[0]["created_at"], lead_time.production(sha))
