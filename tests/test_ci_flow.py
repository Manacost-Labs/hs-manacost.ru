import unittest

import runpy
from pathlib import Path

checks = runpy.run_path(str(Path(__file__).resolve().parents[1] / "ops/ci/quick-check.py"))["checks"]


class QuickCheckTests(unittest.TestCase):
    def test_selects_related_tests_once_and_falls_back_to_full_for_unknown(self):
        names = checks(["ops/ci/quality_plan.py", "tests/test_quality_plan.py"])
        self.assertIn("tests.test_quality_plan", names)
        self.assertIn("tests.test_release_pipeline_speed", names)
        self.assertEqual(len(names), len(set(names)))
        self.assertEqual([], checks(["docs/runbooks/check.md"]))
        self.assertEqual(["tests.test_bg_video"], checks(["wordpress/mu-plugins/hs-bg-video/video.css",
                                                          "wordpress/mu-plugins/hs-bg-video/video.js"]))
        self.assertIsNone(checks(["wordpress/mu-plugins/hs-card-tile/tile.css"]))
        for paths in (["Makefile", "tests/test_quality_plan.py"], [], ["tests/test_unknown.py"],
                      ["tests/deleted/file.php"], ["-v"]):
            self.assertIsNone(checks(paths))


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
        from unittest.mock import patch
        from ops.ci import lead_time
        sha = "a"*40
        record = {"id": 1, "ref": "main", "sha": sha, "environment": "production"}
        success = [{"state": "success", "created_at": "2026-01-01T10:00:45Z"}]
        with patch.object(lead_time, "api", side_effect=[[record], success]):
            self.assertIsNone(lead_time.production(sha))
        with patch.object(lead_time, "api", side_effect=[[dict(record, ref=sha)], success]):
            self.assertEqual(success[0]["created_at"], lead_time.production(sha))
