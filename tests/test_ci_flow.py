import io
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
        self.assertEqual([], checks(["docs/runbooks/check.md"]))
        self.assertEqual(["tests.test_bg_video"], checks(["wordpress/mu-plugins/hs-bg-video/video.css",
                                                          "wordpress/mu-plugins/hs-bg-video/video.js"]))
        card = ["wordpress/mu-plugins/hs-card-tile/tile.css", "tests/archetypes/browser.mjs"]
        self.assertTrue({"tests.test_archetypes", "tests.test_card_library",
                         "tests.test_arena_card_tiers", "tests.test_tool_ui"} <= set(checks(card)))
        self.assertIn("tests.test_expansions", checks([
            "wordpress/mu-plugins/hs-expansions/patches/1.1.0.6024.json"]))
        for paths in (["Makefile", "tests/test_quality_plan.py"], ["tests/test_unknown.py"],
                      ["tests/deleted/file.php"], ["-v"]):
            self.assertIsNone(checks(paths))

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
