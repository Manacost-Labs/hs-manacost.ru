import copy
import tempfile
import unittest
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
        self.submit = patch.object(queue, "enqueue").start()
        self.api = patch.object(queue, "api", side_effect=self.response).start()
        self.run = copy.deepcopy(RUN)
        self.job = copy.deepcopy(JOB)

    def response(self, path):
        if "variables" in path:
            return {"variables": [], "total_count": 0}
        if "jobs" in path:
            return {"jobs": [self.job], "total_count": 1}
        if "workflows" in path:
            return {"workflow_runs": [self.run]}
        return self.run

    def test_exact_approval_is_consumed_before_network_write_even_on_timeout(self):
        def timeout(node, sha):
            self.assertFalse(self.ticket.exists())
            raise TimeoutError
        self.submit.side_effect = timeout
        with self.assertRaises(TimeoutError):
            queue.drain()
        queue.drain()
        self.submit.assert_called_once_with("PR_node", SHA)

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
        for delta in (dict(pull_requests=[{"number": 123, "base": {"ref": "drill"}}]), dict(run_attempt=2)):
            with self.subTest(delta=delta):
                self.run = dict(RUN, **delta)
                self.assertFalse(queue.quality(PR))

    def test_expiry_during_api_calls_cancels_the_approval(self):
        with patch.object(queue.time, "time", return_value=100):
            queue.save(123, SHA, "P1")
        with patch.object(queue.time, "time", side_effect=[86499, 86501, 86502]):
            queue.drain()
        self.submit.assert_not_called()
        self.assertFalse(self.ticket.exists())
