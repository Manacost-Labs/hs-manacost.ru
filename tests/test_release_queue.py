import copy
import json
import tempfile
import time
import unittest
from datetime import datetime, timezone
from pathlib import Path
from unittest.mock import patch

from ops.ci import release_queue as queue


SHA = "e" * 40
PR = dict(number=123, id="PR_node", state="OPEN", isDraft=False, isCrossRepository=False,
          headRefOid=SHA, headRepository={"nameWithOwner": "Manacost-Labs/hs-manacost.ru"},
          baseRefName="main", headRefName="feat", mergeQueueEntry=None, mergeStateStatus="CLEAN",
          labels={"nodes": [{"name": "ready-for-production"}]}, reviewDecision=None,
          reviewThreads={"nodes": [], "pageInfo": {"hasNextPage": False}},
          commits={"nodes": [{"commit": {"statusCheckRollup": {"state": "SUCCESS"}}}]})
RUN = dict(id=202, workflow_id=343715176, event="pull_request", head_sha=SHA,
           head_repository={"full_name": "Manacost-Labs/hs-manacost.ru"},
           path=".github/workflows/quality.yml", head_branch="feat", status="completed",
           conclusion="success", run_attempt=1, pull_requests=[{"number": 123, "base": {"ref": "main"}}])
MAIN = "a" * 40
MAIN_RUN = dict(id=303, workflow_id=343715176, event="push", head_branch="main", head_sha=MAIN, status="completed",
                conclusion="success", run_attempt=1, updated_at="2026-01-01T10:00:00Z")
RELEASE = dict(status="completed", conclusion="success", head_sha=MAIN, updated_at="2026-01-01T10:05:00Z")
PLAN = dict(run_id=202, run_attempt=1, head_sha=SHA, name=f"plan ({MAIN})", status="completed", conclusion="success")
JOB = dict(run_id=202, run_attempt=1, head_sha=SHA, name="quality-ready", status="completed", conclusion="success")


class QueueTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        patcher = patch.object(queue, "ROOT", self.root)
        patcher.start()
        self.addCleanup(patcher.stop)
        self.ticket = queue.save(123, SHA, "P2")
        self.addCleanup(patch.stopall)
        self.read = patch.object(queue, "read_pr", return_value=copy.deepcopy(PR)).start()
        self.submit = patch.object(queue, "merge", return_value="b" * 40).start()
        self.api = patch.object(queue, "api", side_effect=self.response).start()
        self.run = copy.deepcopy(RUN)
        self.job = copy.deepcopy(JOB)
        self.plan = copy.deepcopy(PLAN)
        self.main = MAIN
        self.main_run = dict(MAIN_RUN)
        self.releases = [dict(RELEASE)]
        self.compared = {"behind_by": 0, "merge_base_commit": {"sha": MAIN}}

    def response(self, path):
        if "variables" in path:
            return {"variables": [], "total_count": 0}
        if "jobs" in path:
            return {"jobs": [self.job, self.plan], "total_count": 2}
        if path == "commits/main":
            return {"sha": self.main}
        if path.startswith("compare/"):
            self.assertEqual(f"compare/{self.main}...{SHA}?per_page=1", path)
            return self.compared
        if "promote-production.yml" in path:
            return {"workflow_runs": self.releases}
        if "event=push" in path:
            return {"workflow_runs": [self.main_run]}
        if "workflows" in path:
            return {"workflow_runs": [self.run]}
        return self.run

    def test_exact_approval_is_consumed_before_network_write_even_on_timeout(self):
        def timeout(number, sha):
            self.assertFalse(self.ticket.exists())
            raise TimeoutError
        self.submit.side_effect = timeout
        with self.assertRaises(TimeoutError):
            queue.drain()
        queue.drain()
        self.submit.assert_called_once_with(123, SHA)

    def test_rejects_replaced_or_unapproved_head_and_missing_evidence(self):
        for delta in (dict(headRefOid="f"*40), dict(isDraft=True), dict(isCrossRepository=True),
                      dict(baseRefName="other"), dict(labels={"nodes": []}), dict(mergeQueueEntry={"id": 1}),
                      dict(reviewDecision="CHANGES_REQUESTED"), dict(mergeStateStatus="DIRTY"),
                      dict(reviewThreads={"nodes": [{"isResolved": False}], "pageInfo": {"hasNextPage": False}})):
            self.read.return_value = dict(PR, **delta)
            queue.save(123, SHA, "P2")
            queue.drain()
            self.submit.assert_not_called()
        self.read.return_value = PR
        queue.save(123, SHA, "P2")
        for delta in (dict(workflow_id=1), dict(head_sha="d"*40), dict(event="push"),
                      dict(conclusion="failure"), dict(pull_requests=[])):
            self.run = dict(RUN, **delta)
            queue.drain()
            self.submit.assert_not_called()
        self.run = RUN
        self.job["conclusion"] = "skipped"
        queue.drain()
        self.submit.assert_not_called()
        self.assertTrue(self.ticket.exists())

    def test_push_between_reads_and_expired_tickets_cannot_enqueue(self):
        self.read.side_effect = [PR, dict(PR, headRefOid="c"*40)]
        queue.drain()
        self.assertFalse(self.ticket.exists())
        with patch.object(queue.time, "time", return_value=100):
            queue.save(123, SHA, "P0")
        queue.drain()
        self.submit.assert_not_called()
        self.assertFalse(self.ticket.exists())

    def test_priorities_and_external_pause(self):
        queue.save(124, SHA, "P0")
        self.api.side_effect = None
        self.api.return_value = {"total_count": 1, "variables": [{"name": "MANACOST_AUTO_PROMOTE", "value": "false"}]}
        queue.drain()
        self.read.assert_not_called()
        self.api.side_effect = self.response
        self.read.side_effect = lambda n: dict(PR, number=n, isDraft=True)
        queue.drain()
        self.assertEqual([124, 123], [call.args[0] for call in self.read.call_args_list])

    def test_retargeted_and_superseded_runs_do_not_prove_the_head(self):
        self.assertTrue(queue.quality(PR, MAIN))
        for delta in (dict(pull_requests=[{"number": 123, "base": {"ref": "drill"}}]), dict(run_attempt=2)):
            with self.subTest(delta=delta):
                self.run = dict(RUN, **delta)
                self.assertFalse(queue.quality(PR, MAIN))
        self.run = RUN
        for delta in (dict(name="plan (" + "d" * 40 + ")"), dict(conclusion="failure"), dict(head_sha="d" * 40)):
            with self.subTest(plan=delta):
                self.plan = dict(PLAN, **delta)
                self.assertFalse(queue.quality(PR, MAIN))

    def test_checks_against_an_older_main_do_not_merge(self):
        self.plan["name"] = "plan (" + "d" * 40 + ")"
        queue.drain()
        self.submit.assert_not_called()
        self.assertTrue(self.ticket.exists())

    def test_waits_while_main_is_checked_or_released(self):
        now = datetime.now(timezone.utc).isoformat()
        for run, releases in ((dict(status="in_progress", conclusion=None), [RELEASE]),
                              (dict(head_sha="d" * 40), [RELEASE]),
                              (dict(conclusion="failure", run_attempt=2), [RELEASE]),
                              (dict(updated_at=now), []),
                              ({}, [dict(RELEASE, status="in_progress", conclusion=None)]),
                              ({}, [RELEASE, dict(RELEASE, status="queued", conclusion=None, head_sha="d" * 40)])):
            with self.subTest(run=run, releases=releases):
                self.main_run, self.releases = dict(MAIN_RUN, **run), releases
                queue.drain()
                self.submit.assert_not_called()
                self.assertTrue(self.ticket.exists())
        self.main_run, self.releases = MAIN_RUN, [RELEASE]
        queue.drain()
        self.submit.assert_called_once_with(123, SHA)

    def test_failed_release_admits_only_a_pr_approved_afterwards(self):
        failed_at = datetime.fromtimestamp(time.time() - 300, timezone.utc).isoformat()
        failures = ((dict(conclusion="failure", run_attempt=3, updated_at=failed_at), []),
                    ({}, [dict(RELEASE, conclusion="failure", updated_at=failed_at), RELEASE]),
                    (dict(updated_at=failed_at), []))
        for run, releases in failures:
            with self.subTest(run=run, releases=releases):
                self.submit.reset_mock()
                self.main_run, self.releases = dict(MAIN_RUN, **run), releases
                with patch.object(queue.time, "time", return_value=time.time() - 600):
                    ticket = queue.save(123, SHA, "P2")
                queue.drain()
                self.submit.assert_not_called()
                self.assertTrue(ticket.exists())
                queue.save(123, SHA, "P2")
                queue.drain()
                self.submit.assert_called_once_with(123, SHA)

    def test_one_merge_per_drain_and_an_outdated_branch_loses_its_approval(self):
        self.read.side_effect = lambda n: dict(PR, number=n)
        self.run["pull_requests"] = [{"number": 124, "base": {"ref": "main"}}]
        queue.save(124, SHA, "P0")
        queue.drain()
        self.submit.assert_called_once_with(124, SHA)
        self.assertTrue(self.ticket.exists())
        for compared in ({"behind_by": 1, "merge_base_commit": {"sha": "d" * 40}},
                         {"behind_by": 0, "merge_base_commit": {"sha": "d" * 40}}):
            with self.subTest(compared=compared):
                self.compared = compared
                ticket = queue.save(123, SHA, "P2")
                queue.drain()
                self.assertFalse(ticket.exists())
        self.submit.assert_called_once()

    def test_main_moving_during_the_checks_stops_the_merge(self):
        def read(number):
            if self.read.call_count == 2:
                self.main = "d" * 40
            return PR
        self.read.side_effect = read
        queue.drain()
        self.submit.assert_not_called()
        self.assertTrue(self.ticket.exists())

    def test_approval_of_an_outdated_branch_is_refused(self):
        self.ticket.unlink()
        argv = ["release_queue.py", "approve", "123", SHA, "--reviewed"]
        self.compared = {"behind_by": 1, "merge_base_commit": {"sha": "d" * 40}}
        with patch("sys.argv", argv), patch("sys.stderr"), self.assertRaises(SystemExit):
            queue.main()
        self.assertFalse(self.ticket.exists())
        self.compared = {"behind_by": 0, "merge_base_commit": {"sha": MAIN}}
        with patch("sys.argv", argv):
            queue.main()
        self.submit.assert_called_once_with(123, SHA)

    def test_merge_pins_the_head_and_requires_confirmation(self):
        patch.stopall()
        for response, ok in (({"merged": True, "sha": "b" * 40}, True), ({"merged": False}, False), ({}, False)):
            with patch.object(queue.subprocess, "check_output", return_value=json.dumps(response)) as call:
                if ok:
                    self.assertEqual("b" * 40, queue.merge(123, SHA))
                    self.assertEqual(["-X", "PUT", f"repos/{queue.REPO}/pulls/123/merge"], call.call_args.args[0][2:5])
                    self.assertIn("sha=" + SHA, call.call_args.args[0])
                    self.assertIn("merge_method=merge", call.call_args.args[0])
                else:
                    with self.assertRaises(RuntimeError):
                        queue.merge(123, SHA)

    def test_expiry_during_api_calls_cancels_the_approval(self):
        with patch.object(queue.time, "time", return_value=100):
            queue.save(123, SHA, "P1")
        self.main_run["updated_at"] = "1970-01-01T00:00:00Z"
        # Both looks at main and the first expiry check precede the deadline.
        with patch.object(queue.time, "time", side_effect=[86499, 86499, 86499, 86501]):
            queue.drain()
        self.submit.assert_not_called()
        self.assertFalse(self.ticket.exists())
