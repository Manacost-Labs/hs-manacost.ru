import copy
import itertools
import json
import os
import subprocess
import tempfile
import time
import unittest
import unittest.mock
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
MAIN, UPDATED, OTHER = "a" * 40, "9" * 40, "7" * 40
MAIN_RUN = dict(id=303, workflow_id=343715176, event="push", head_branch="main", head_sha=MAIN, status="completed",
                conclusion="success", run_attempt=1, updated_at="2026-01-01T10:00:00Z")
RELEASE = dict(status="completed", conclusion="success", head_sha=MAIN, updated_at="2026-01-01T10:05:00Z")
RECORD = dict(id=7, ref=MAIN, sha=MAIN, created_at="2026-01-01T10:03:00Z")
ENVIRONMENT = dict(id=8, ref="main", sha=MAIN, created_at="2026-01-01T10:02:00Z")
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
        self.main, self.committed = MAIN, "2026-01-01T09:50:00Z"
        self.main_run = dict(MAIN_RUN)
        self.records = [ENVIRONMENT, RECORD]
        self.statuses = ["inactive", "success", "in_progress"]
        self.releases = [dict(RELEASE)]
        self.compared = {"behind_by": 0, "merge_base_commit": {"sha": MAIN}}
        self.diffs = dict.fromkeys((SHA, UPDATED, OTHER), "reviewed")
        self.changes = patch.object(queue, "changes", side_effect=lambda main, sha: self.diffs[sha]).start()
        self.heads = {"feat": SHA, "other": OTHER}
        self.updated = None
        self.request = patch.object(queue, "request", side_effect=self.update).start()

    def update(self, *args):
        branch = args[4].removeprefix("base=")
        self.assertEqual(("-X", "POST", f"repos/{queue.REPO}/merges", "-f", "base=" + branch, "-f", "head=" + self.main), args)
        if isinstance(self.updated, Exception):
            raise self.updated
        return self.updated or {"sha": UPDATED, "parents": [{"sha": self.heads[branch]}, {"sha": self.main}]}

    def fall_behind(self):
        self.compared = {"behind_by": 1, "merge_base_commit": {"sha": "d" * 40}}

    def approval(self, number=123):
        path = self.root / f"{number}.json"
        return json.loads(path.read_text()) if path.exists() else None

    def response(self, path):
        if "variables" in path:
            return {"variables": [], "total_count": 0}
        if "jobs" in path:
            return {"jobs": [self.job, self.plan], "total_count": 2}
        if path == "commits/main":
            return {"sha": self.main, "commit": {"committer": {"date": self.committed}}}
        if path.startswith("deployments?"):
            return self.records
        if path == "deployments/7/statuses?per_page=100":
            return [{"state": state} for state in self.statuses]
        if path.startswith("compare/"):
            self.assertEqual(f"compare/{self.main}...{SHA}?per_page=1", path)
            return self.compared
        if "promote-production.yml" in path:
            return {"workflow_runs": self.releases}
        if "event=push" in path:
            return {"workflow_runs": [self.main_run] if self.main_run else []}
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
        recent = datetime.fromtimestamp(time.time() - 300, timezone.utc).isoformat()
        for run, releases in ((dict(status="in_progress", conclusion=None), [RELEASE]),
                              (dict(head_sha="d" * 40), [RELEASE]),
                              (dict(conclusion="failure", run_attempt=2, updated_at=recent), [RELEASE]),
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

    def test_recorded_release_ends_the_wait_for_its_promotion(self):
        def ago(seconds):
            return datetime.fromtimestamp(time.time() - seconds, timezone.utc).isoformat()
        # The checks of main ended a minute ago and its promotion a few seconds ago.
        quality = dict(updated_at=ago(60))
        release, record = dict(RELEASE, updated_at=ago(5)), dict(RECORD, created_at=ago(50))
        other = dict(record, sha="d" * 40, ref="d" * 40)
        for name, run, releases, records, statuses in (
                ("promotion is not created yet", quality, [], [other], ["success"]),
                ("promotion is not listed yet", quality, [], [record], ["success"]),
                ("promotion was skipped", quality, [dict(release, conclusion="skipped")], [record], ["success"]),
                ("another revision was released since", quality, [release], [other, record], ["success"]),
                ("promotion runs", quality, [dict(release, status="in_progress", conclusion=None)], [record], ["success"]),
                ("release has no result", quality, [release], [record], ["in_progress"]),
                ("release failed", quality, [dict(release, conclusion="failure")], [record], ["failure"]),
                # Green checks which somebody ran again start one more promotion.
                ("promotion precedes these checks", dict(quality, run_attempt=2), [dict(release, updated_at=ago(70))],
                 [dict(record, created_at=ago(80))], ["success"]),
                ("checks failed since", dict(quality, conclusion="failure"), [release], [record], ["success"])):
            with self.subTest(name):
                self.main_run, self.releases, self.records, self.statuses = dict(MAIN_RUN, **run), releases, records, statuses
                self.assertIsNone(queue.settled_main())
        self.records, self.statuses = [record], ["success"]
        # After two minutes no further promotion will come, so an older one is enough.
        self.main_run = dict(MAIN_RUN, updated_at=ago(130), run_attempt=2)
        self.releases = [dict(release, updated_at=ago(200))]
        self.assertEqual((MAIN, 0), queue.settled_main())
        self.main_run, self.releases = dict(MAIN_RUN, **quality), [release]
        self.assertEqual((MAIN, 0), queue.settled_main())
        queue.drain()
        self.submit.assert_called_once_with(123, SHA)

    def test_failed_or_rolled_back_release_admits_only_a_pr_approved_afterwards(self):
        def ago(seconds):
            return datetime.fromtimestamp(time.time() - seconds, timezone.utc).isoformat()
        failed, older = dict(RELEASE, conclusion="failure", updated_at=ago(300)), dict(RECORD, sha="d"*40, ref="d"*40)
        # A successful manual run may have deployed another revision.
        rollback = dict(RELEASE, updated_at=ago(300))
        cases = dict(
            quality=(dict(conclusion="failure", run_attempt=3, updated_at=ago(300)), [], [older], ["success"]),
            quality_after_release=(dict(conclusion="failure", run_attempt=3, updated_at=ago(300)), [RELEASE], [RECORD], ["success"]),
            retry_never_started=(dict(conclusion="failure", updated_at=ago(3700)), [], [older], ["success"]),
            promotion=({}, [failed], [RECORD], ["failure"]),
            no_promotion=(dict(updated_at=ago(300)), [], [older], ["success"]),
            unfinished_record=({}, [failed], [RECORD], ["in_progress"]),
            rollback=({}, [rollback, RELEASE], [older, RECORD], ["success"]),
            failed_rollback=({}, [failed, RELEASE], [older, RECORD], ["failure"]),
            no_records=(dict(updated_at=ago(300)), [], [ENVIRONMENT], ["success"]))
        for name, (run, releases, records, statuses) in cases.items():
            with self.subTest(name):
                self.submit.reset_mock()
                self.main_run, self.releases = dict(MAIN_RUN, **run), releases
                self.records, self.statuses = records, statuses
                earlier = time.time() - (3800 if name == "retry_never_started" else 600)
                with patch.object(queue.time, "time", return_value=earlier):
                    ticket = queue.save(123, SHA, "P2")
                queue.drain()
                self.submit.assert_not_called()
                self.assertTrue(ticket.exists())
                queue.save(123, SHA, "P2")
                queue.drain()
                self.submit.assert_called_once_with(123, SHA)

    def test_approval_given_before_the_outcome_is_known_does_not_survive_a_failure(self):
        now = time.time()
        def ago(seconds):
            return datetime.fromtimestamp(now - seconds, timezone.utc).isoformat()
        for run, saved, releases in ((dict(conclusion="failure", run_attempt=3, updated_at=ago(200)), 140, []),
                                     (dict(conclusion="failure", updated_at=ago(3700)), 3100, []),
                                     (dict(updated_at=ago(200)), 110,
                                      [dict(RELEASE, conclusion="failure", updated_at=ago(130))])):
            with self.subTest(run=run):
                self.main_run = dict(MAIN_RUN, **run)
                self.releases, self.statuses = releases, ["failure"]
                with patch.object(queue.time, "time", return_value=now - saved):
                    ticket = queue.save(123, SHA, "P2")
                queue.drain()
                self.submit.assert_not_called()
                self.assertTrue(ticket.exists())

    def test_skipped_nightly_promotion_does_not_undo_a_release(self):
        self.releases = [dict(RELEASE, conclusion="skipped", updated_at="2999-01-01T00:00:00Z"), RELEASE]
        self.assertEqual((MAIN, 0), queue.settled_main())
        # Neither it nor another revision's run postpones a failure either.
        self.statuses = ["failure"]
        self.releases = [dict(RELEASE, conclusion=result, head_sha=sha, updated_at=at) for result, sha, at in (
            ("skipped", MAIN, "2999-01-01T00:00:00Z"), ("success", "d" * 40, "2999-01-01T00:00:00Z"),
            ("failure", MAIN, "2026-01-01T10:09:00Z"))]
        self.assertEqual((MAIN, queue.timestamp("2026-01-01T10:09:00Z")), queue.settled_main())

    def test_main_without_checks_waits_an_hour_and_then_needs_a_new_approval(self):
        self.main_run, self.releases, self.records = None, [], []
        for minutes, state in ((59, None), (61, (MAIN, unittest.mock.ANY))):
            self.committed = datetime.fromtimestamp(time.time() - minutes * 60, timezone.utc).isoformat()
            self.assertEqual(state, queue.settled_main())
        self.assertGreater(queue.settled_main()[1], time.time() - 120)
        self.releases = [dict(RELEASE, status="in_progress", conclusion=None)]
        self.assertIsNone(queue.settled_main())

    def test_pause_or_a_new_blocker_during_the_checks_stops_the_merge(self):
        with patch.object(queue, "paused", side_effect=[False, True]):
            queue.drain()
        self.read.side_effect = itertools.chain([PR], itertools.repeat(dict(PR, mergeStateStatus="BLOCKED")))
        queue.drain()
        self.submit.assert_not_called()
        self.assertTrue(self.ticket.exists())

    def test_rerun_started_during_the_checks_voids_them(self):
        first = copy.deepcopy(self.run)
        self.run = dict(self.run, status="in_progress", conclusion=None)
        reply = self.response
        self.api.side_effect = lambda path: {"workflow_runs": [first]} if "event=pull_request" in path else reply(path)
        self.assertFalse(queue.quality(PR, MAIN))

    def test_one_merge_per_drain_and_the_next_branch_follows_it(self):
        self.read.side_effect = lambda n: dict(PR, number=n)
        queue.save(124, SHA, "P0")
        def merge(number, sha):
            # GitHub may show the old main for a moment, so the branch gets the merge which it just returned.
            self.api.side_effect = lambda path: {"sha": MAIN} if path == "commits/main" else self.response(path)
            self.main = "b" * 40
            return self.main
        self.submit.side_effect = merge
        with patch.object(queue, "quality", return_value=True):
            queue.drain()
        self.submit.assert_called_once_with(124, SHA)
        self.assertEqual(UPDATED, self.approval()["sha"])

    def test_approval_follows_an_unchanged_diff_onto_the_new_main(self):
        created = self.approval()["created"]
        for compared in ({"behind_by": 1, "merge_base_commit": {"sha": "d" * 40}},
                         {"behind_by": 0, "merge_base_commit": {"sha": "d" * 40}}):
            with self.subTest(compared=compared):
                self.compared = compared
                queue.save(123, SHA, "P1", created)
                queue.drain()
                self.assertEqual(dict(number=123, sha=UPDATED, priority="P1", created=created, previous=SHA), self.approval())
        self.submit.assert_not_called()
        # The new head still needs its own green checks against this main.
        self.read.return_value = dict(PR, headRefOid=UPDATED)
        self.compared = {"behind_by": 0, "merge_base_commit": {"sha": MAIN}}
        with patch.object(queue, "behind", return_value=False), patch.object(queue, "quality", return_value=False) as quality:
            queue.drain()
            self.submit.assert_not_called()
            quality.return_value = True
            queue.drain()
        self.submit.assert_called_once_with(123, UPDATED)

    def test_approval_does_not_follow_a_conflict_a_changed_diff_or_a_foreign_commit(self):
        self.fall_behind()
        conflict = subprocess.CalledProcessError(1, "gh", output=b'{"message":"Merge conflict","status":"409"}')
        foreign = {"sha": UPDATED, "parents": [{"sha": "c" * 40}, {"sha": MAIN}]}
        for updated, diff in ((conflict, "reviewed"), (None, "changed"), (foreign, "reviewed")):
            with self.subTest(updated=updated, diff=diff):
                self.updated, self.diffs[UPDATED] = updated, diff
                queue.save(123, SHA, "P2")
                queue.drain()
                self.assertIsNone(self.approval())
        self.submit.assert_not_called()

    def test_unavailable_github_keeps_the_approval_for_the_next_attempt(self):
        self.fall_behind()
        for error in (TimeoutError(), subprocess.CalledProcessError(1, "gh", output=b""),
                      subprocess.CalledProcessError(1, "gh", output=b'{"status":"502"}')):
            with self.subTest(error=error):
                self.updated = error
                with self.assertRaises(type(error)):
                    queue.drain()
                self.assertEqual(SHA, self.approval()["sha"])

    def test_next_branch_is_updated_while_the_previous_release_runs(self):
        self.fall_behind()
        self.main_run = dict(MAIN_RUN, status="in_progress", conclusion=None)
        queue.drain()
        self.assertEqual(UPDATED, self.approval()["sha"])
        self.submit.assert_not_called()

    def two_approvals(self, first=None, behind=(SHA,)):
        """Approve #124 ahead of #123 and drain while main is being released."""
        self.main_run = dict(MAIN_RUN, status="in_progress", conclusion=None)
        queue.save(123, SHA, "P2")
        queue.save(124, OTHER, "P0")
        self.read.side_effect = lambda n: dict(PR, number=n) if n == 123 else dict(
            PR, number=n, headRefOid=OTHER, headRefName="other", **(first or {}))
        with patch.object(queue, "behind", side_effect=lambda main, sha: sha in behind):
            queue.drain()

    def test_pr_whose_turn_it_is_holds_the_others(self):
        def rollup(state):
            return dict(commits={"nodes": [{"commit": {"statusCheckRollup": state and {"state": state}}}]})
        threads = dict(reviewThreads={"nodes": [{"isResolved": False}], "pageInfo": {"hasNextPage": False}})
        for first, confirmed, waits in ((rollup("PENDING"), False, True), (rollup("EXPECTED"), False, True),
                                        (rollup(None), False, True), ({}, True, True), ({}, False, False),
                                        (dict(mergeStateStatus="UNKNOWN"), False, True),
                                        (rollup("FAILURE"), True, False), (rollup("ERROR"), True, False), (threads, True, False),
                                        (dict(mergeStateStatus="BLOCKED"), True, False)):
            with self.subTest(first=first, confirmed=confirmed), patch.object(queue, "quality", return_value=confirmed):
                self.two_approvals(first)
                self.assertEqual(SHA if waits else UPDATED, self.approval()["sha"])
                self.assertEqual(OTHER, self.approval(124)["sha"])

    def test_one_branch_is_updated_at_a_time(self):
        self.two_approvals(behind=(SHA, OTHER))
        self.request.assert_called_once()
        self.assertEqual(SHA, self.approval()["sha"])

    def test_conflict_red_checks_or_objections_of_one_pr_do_not_stop_the_next(self):
        reply = self.update
        def conflict_once(*args):
            if self.request.call_count == 1:
                raise subprocess.CalledProcessError(1, "gh", output=b'{"status":"409"}')
            return reply(*args)
        self.request.side_effect = conflict_once
        self.two_approvals(behind=(SHA, OTHER))
        self.assertIsNone(self.approval(124))
        self.assertEqual(UPDATED, self.approval()["sha"])
        self.request.side_effect = reply
        for first in (dict(commits={"nodes": [{"commit": {"statusCheckRollup": {"state": "FAILURE"}}}]}),
                      dict(reviewDecision="CHANGES_REQUESTED")):
            with self.subTest(first=first):
                self.request.reset_mock()
                self.two_approvals(first, behind=(SHA, OTHER))
                # Another merge commit and CI run would not repair it.
                self.assertEqual(OTHER, self.approval(124)["sha"])
                self.request.assert_called_once()
                self.assertEqual(UPDATED, self.approval()["sha"])

    def test_pause_a_failed_main_and_expiry_stop_branch_updates(self):
        self.fall_behind()
        with patch.object(queue, "paused", side_effect=[False, True]):
            queue.drain()
        with patch.object(queue, "settled_main", return_value=(MAIN, time.time() + 60)):
            queue.drain()
        self.assertEqual(SHA, self.approval()["sha"])
        queue.save(123, SHA, "P2", time.time() - 90000)
        self.main_run = dict(MAIN_RUN, status="in_progress", conclusion=None)
        queue.drain()
        self.assertIsNone(self.approval())
        self.request.assert_not_called()

    def test_approval_older_than_a_failure_does_not_outlive_the_repair(self):
        self.fall_behind()
        with patch.object(queue, "settled_main", return_value=(MAIN, time.time() + 60)):
            queue.drain()
        failed = self.approval()
        # The same main was released after all, and another PR ships right away.
        self.main = "d" * 40
        with patch.object(queue, "settled_main", return_value=(MAIN, 0)), \
                patch.object(queue, "merge_next", return_value=self.main):
            queue.drain()
        self.assertEqual(UPDATED, self.approval()["sha"])
        # The repair failed too and was then released by a second run.
        queue.save(**failed)
        self.main_run = dict(MAIN_RUN, head_sha=self.main)
        with patch.object(queue, "settled_main", side_effect=[(self.main, time.time() + 60), (self.main, 0)]):
            queue.drain()
            self.assertEqual(MAIN, self.approval()["failed"])
            queue.drain()
        self.assertIsNone(self.approval())
        queue.save(**failed)
        with patch("sys.argv", ["release_queue.py", "update", "123", SHA]):
            queue.main()
        self.assertIsNone(self.approval())
        queue.save(**failed)
        self.main_run = dict(MAIN_RUN, head_sha=self.main, status="in_progress", conclusion=None)
        self.request.reset_mock()
        queue.drain()
        self.assertIsNone(self.approval())
        self.request.assert_not_called()

    def test_delayed_head_of_an_own_update_keeps_the_approval(self):
        self.fall_behind()
        queue.drain()
        # GitHub still shows the head from before the update, and the next PR keeps waiting.
        queue.save(124, OTHER, "P3")
        self.read.side_effect = lambda n: PR if n == 123 else dict(PR, number=n, headRefOid=OTHER, headRefName="other")
        with patch.object(queue, "behind", return_value=True):
            queue.drain()
        self.assertEqual([UPDATED, OTHER], [self.approval(n)["sha"] for n in (123, 124)])
        self.read.side_effect = None
        (self.root / "124.json").unlink()
        self.request.assert_called_once()
        self.read.return_value = dict(PR, headRefOid="f" * 40)
        queue.drain()
        self.assertIsNone(self.approval())
        self.submit.assert_not_called()

    def test_main_moving_during_the_checks_stops_the_merge(self):
        def read(number):
            if self.read.call_count == 2:
                self.main = "d" * 40
            return PR
        self.read.side_effect = read
        queue.drain()
        self.submit.assert_not_called()
        self.assertEqual(UPDATED, self.approval()["sha"])

    def test_approval_of_an_outdated_branch_updates_it_but_a_conflict_is_refused(self):
        self.ticket.unlink()
        argv = ["release_queue.py", "approve", "123", SHA, "--reviewed"]
        self.fall_behind()
        self.read.return_value = dict(PR, mergeStateStatus="DIRTY")
        with patch("sys.argv", argv), patch("sys.stderr"), self.assertRaises(SystemExit):
            queue.main()
        self.assertIsNone(self.approval())
        self.read.return_value = dict(PR, mergeStateStatus="BEHIND")
        with patch("sys.argv", argv):
            queue.main()
        self.assertEqual(UPDATED, self.approval()["sha"])
        self.submit.assert_not_called()

    def test_manual_update_keeps_an_approval_but_never_grants_one(self):
        self.fall_behind()
        argv = ["release_queue.py", "update", "123", SHA]
        with patch("sys.argv", argv):
            queue.main()
        self.assertEqual(UPDATED, self.approval()["sha"])
        for ticket in (None, "f" * 40):
            with self.subTest(ticket=ticket):
                self.ticket.unlink(missing_ok=True)
                if ticket:
                    queue.save(123, ticket, "P2")
                with patch("sys.argv", argv):
                    queue.main()
                self.assertIsNone(self.approval())
        self.diffs[UPDATED] = "changed"
        with patch("sys.argv", argv), self.assertRaises(SystemExit) as result:
            queue.main()
        self.assertEqual(1, result.exception.code)
        self.request.reset_mock()
        up_to_date = {"behind_by": 0, "merge_base_commit": {"sha": MAIN}}
        for compared, pr in ((up_to_date, PR), (self.compared, dict(PR, isCrossRepository=True))):
            self.compared, self.read.return_value = compared, pr
            with patch("sys.argv", argv), patch("sys.stderr"), self.assertRaises(SystemExit):
                queue.main()
        self.request.assert_not_called()

    def test_approval_needs_the_label(self):
        self.ticket.unlink()
        self.read.return_value = dict(PR, labels={"nodes": []})
        with patch("sys.argv", ["release_queue.py", "approve", "123", SHA, "--reviewed"]), patch("sys.stderr"), \
                patch.object(queue, "save") as save, self.assertRaises(SystemExit):
            queue.main()
        save.assert_not_called()

    def test_failed_or_rolled_back_main_needs_an_explicit_inspection(self):
        self.ticket.unlink()
        argv = ["release_queue.py", "approve", "123", SHA, "--reviewed"]
        self.statuses = ["failure"]
        with patch("sys.argv", argv), patch("sys.stderr"), self.assertRaises(SystemExit):
            queue.main()
        self.assertFalse(self.ticket.exists())
        self.submit.assert_not_called()
        with patch("sys.argv", argv + ["--main-inspected"]):
            queue.main()
        self.submit.assert_called_once_with(123, SHA)

    def test_unknown_state_of_main_leaves_no_approval_behind(self):
        self.ticket.unlink()
        reply = self.response
        def fail(path):
            if path.startswith("deployments"):
                raise TimeoutError
            return reply(path)
        self.api.side_effect = fail
        with patch("sys.argv", ["release_queue.py", "approve", "123", SHA, "--reviewed"]), self.assertRaises(TimeoutError):
            queue.main()
        self.assertFalse(self.ticket.exists())
        self.submit.assert_not_called()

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
        clock = [86499]
        def read(number):
            # The deadline passes with the last look at the PR before the merge.
            clock[0] += self.read.call_count
            return PR
        self.read.side_effect = read
        with patch.object(queue.time, "time", side_effect=lambda: clock[0]):
            queue.drain()
        self.submit.assert_not_called()
        self.assertFalse(self.ticket.exists())


class ChangesTests(unittest.TestCase):
    """The comparison runs on real merges, with git standing in for the GitHub diff."""

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.repo = Path(tmp.name)
        self.git("init", "-q", "-b", "main")
        self.commit({"code.php": "".join(f"line {n}\n" for n in range(60)), "art.bin": b"\0old", "run.sh": "a\n"})
        self.git("switch", "-q", "-c", "feat")
        self.commit({"code.php": self.text().replace("line 40\n", "reviewed\n"), "art.bin": b"\0new"})
        self.reviewed = self.git("rev-parse", "HEAD")
        run = subprocess.run
        def github(command, **options):
            if command[0] == "git":
                return run(command, **options)
            main, sha = command[2].split("/compare/")[1].split("...")
            self.assertEqual(["-H", "Accept: application/vnd.github.diff"], command[3:])
            return run(["git", "-C", self.repo, "diff", f"{main}...{sha}"], **options)
        patcher = patch.object(queue.subprocess, "run", side_effect=github)
        self.addCleanup(patcher.stop)
        self.start = patcher.start

    def git(self, *args):
        identity = {f"GIT_{role}_{key}": "test@example.invalid" for role in ("AUTHOR", "COMMITTER") for key in ("NAME", "EMAIL")}
        return subprocess.check_output(["git", "-C", self.repo, *args], text=True, env={**os.environ, **identity}).strip()

    def text(self):
        return (self.repo / "code.php").read_text()

    def commit(self, files):
        for name, content in files.items():
            (self.repo / name).write_bytes(content if isinstance(content, bytes) else content.encode())
        self.git("add", "-A")
        self.git("commit", "-q", "-m", "change")

    def updated(self, main, amend=None):
        """Return whether the changes stay the same after merging this main, optionally with an edit in the merge."""
        self.git("switch", "-q", "main")
        self.commit(main)
        base = self.git("rev-parse", "HEAD")
        self.git("switch", "-q", "feat")
        self.git("merge", "-q", "--no-edit", "main")
        if amend:
            for name, content in amend.items():
                (self.repo / name).write_bytes(content)
            self.git("commit", "-q", "-a", "--amend", "--no-edit")
        self.start()
        return queue.changes(base, self.reviewed) == queue.changes(base, self.git("rev-parse", "HEAD"))

    def original(self):
        return self.git("show", "main:code.php") + "\n"

    def test_moved_lines_and_other_files_keep_the_changes(self):
        self.assertTrue(self.updated({"code.php": "new\n" * 7 + self.original(), "other.php": "x\n"}))

    def test_edits_next_to_the_reviewed_lines_change_them(self):
        self.assertFalse(self.updated({"code.php": self.original().replace("line 38\n", "edited\n")}))

    def test_text_added_in_the_merge_changes_them(self):
        self.assertFalse(self.updated({"other.php": "x\n"}, amend={"run.sh": b"a\nb\n"}))

    def test_binary_replaced_in_the_merge_changes_them(self):
        self.assertFalse(self.updated({"other.php": "x\n"}, amend={"art.bin": b"\0bad"}))

    def test_blob_name_without_any_text_counts(self):
        def digest(name):
            diff = b"diff --git a/x b/x\nnew file mode 100644\nindex 000000000.." + name + b"\n"
            with patch.object(queue.subprocess, "run", side_effect=lambda command, stdout, **_: stdout.write(diff)):
                return queue.changes("a", "b")
        self.assertNotEqual(digest(b"e69de29bb"), digest(b"123456789"))
