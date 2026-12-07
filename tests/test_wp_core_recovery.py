"""Interruption tests for file/database recovery ordering; SQL has its own integration tests."""
import importlib.util
import json
import os
from pathlib import Path
import sys
import tempfile
import types
import unittest
from unittest.mock import Mock, patch

OPS = Path(__file__).resolve().parents[1] / "ops/ci"
sys.path.insert(0, str(OPS))
import wp_core_files as files


class RecoveryOrderingTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.db = types.ModuleType("wp_core_database")
        for method in ("database_state", "recover_database", "maintenance_database", "recovery_status",
                       "verify_recovery_fence", "quiesce_interrupted_migration"):
            setattr(self.db, method, Mock())
        self.enter(patch.dict(sys.modules, {"wp_core_database": self.db}))
        spec = importlib.util.spec_from_file_location("core_release_under_test", OPS / "wp_core_release.py")
        self.r = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.r)
        self.site = self.root / "test-hs-manacost-wordpress"
        self.site.mkdir()
        self.fd = os.open(self.site, files.NOFOLLOW_DIR)
        self.addCleanup(os.close, self.fd)
        self.rev = "a" * 40
        self.key = self.rev + "-" + "b" * 32
        self.enter(patch.object(self.r, "STATE", self.root))
        self.enter(patch.object(self.r, "HOST_ROOT", self.root))
        self.enter(patch.object(self.r, "BACKUPS", self.root))
        self.backup, self.work = self.r.location("staging", self.key)
        self.backup.mkdir(parents=True)
        self.state = self.root / "staging.json"
        self.stage("switching")
        self.r.mark(self.fd, self.key)
        self.cache=self.enter(patch.object(self.r,'object_cache'))
        self.enter(patch.object(self.r, "caches_settle"))
        self.enter(patch.object(self.r, "owner_for", return_value=lambda _: (0, 0)))
        self.enter(patch.object(self.r, "official_package", side_effect=lambda v: self.root / v))
        self.verify = self.enter(patch.object(self.r, "verify"))
        self.restore = self.enter(patch.object(self.r, "restore"))

    def enter(self, patcher):
        result = patcher.start()
        self.addCleanup(patcher.stop)
        return result

    def stage(self, phase):
        self.state.write_text(json.dumps({"revision": self.rev, "release": self.key, "phase": phase}))

    def test_interrupted_file_switch_restores_files_before_releasing_fence(self):
        self.db.recovery_status.return_value = "locked"
        self.db.database_state.return_value = self.r.PREVIOUS_DB
        events = []
        self.db.verify_recovery_fence.side_effect = lambda *_: events.append("verified fence")
        self.restore.side_effect = lambda *_: events.append("old files")
        def restore_db(*_):
            self.assertTrue((self.site / ".maintenance").exists())
            events.append("old database")
        self.db.recover_database.side_effect = restore_db
        self.r.recover("staging", self.fd, self.state)
        self.assertEqual(events, ["verified fence", "old files", "old database"])
        self.assertFalse(self.state.exists())
        self.assertFalse((self.site / ".maintenance").exists())

    def test_unexpected_old_schema_retains_the_fence(self):
        self.db.recovery_status.return_value = "locked"
        self.db.database_state.return_value = self.r.TARGET_DB
        with self.assertRaisesRegex(RuntimeError, "schema"):
            self.r.recover("staging", self.fd, self.state)
        self.db.recover_database.assert_not_called()
        self.assertTrue(self.state.exists())
        self.assertTrue((self.site / ".maintenance").exists())

    def test_partial_live_migration_never_restores_or_unlocks(self):
        for state in ("migrating", "restoring"):
            with self.subTest(state=state):
                self.db.recovery_status.return_value = state
                with self.assertRaisesRegex(RuntimeError, "separately authorized"):
                    self.r.recover("staging", self.fd, self.state)
                self.db.quiesce_interrupted_migration.assert_called_once_with('staging', self.backup)
                self.db.quiesce_interrupted_migration.reset_mock()
                self.db.recover_database.assert_not_called()
                self.restore.assert_not_called()
                self.assertTrue((self.site / ".maintenance").exists())
                self.assertTrue(self.state.exists())

    def test_fence_loss_stops_before_file_and_database_rollback(self):
        self.db.recovery_status.return_value = "locked"
        self.db.verify_recovery_fence.side_effect = RuntimeError("foreign fence")
        with self.assertRaisesRegex(RuntimeError, "foreign fence"):
            self.r.recover("staging", self.fd, self.state)
        self.restore.assert_not_called()
        self.db.recover_database.assert_not_called()
        self.assertTrue(self.state.exists())

    def test_committed_recovery_retries_cache_before_removing_marker(self):
        self.db.recovery_status.return_value = "committed"
        self.db.database_state.return_value = self.r.TARGET_DB
        with patch.object(self.r, "object_cache", create=True) as cache:
            cache.side_effect = RuntimeError("cache unavailable")
            with self.assertRaisesRegex(RuntimeError, "cache unavailable"):
                self.r.recover("staging", self.fd, self.state)
            self.assertTrue((self.site / ".maintenance").exists())
            self.assertEqual(json.loads(self.state.read_text())["phase"], "cache_pending")
            cache.reset_mock()
            cache.side_effect = None
            self.r.recover("staging", self.fd, self.state)
            self.assertEqual(
                [call.args for call in cache.call_args_list], [("staging", "purge"), ("staging", "verify")]
            )
            self.assertFalse((self.site / ".maintenance").exists())

    def test_already_target_without_receipt_retains_marker_then_verifies_future_releases(self):
        self.state.unlink()
        (self.site / ".maintenance").unlink()
        self.db.recovery_status.return_value = "unstarted"
        self.db.database_state.return_value = self.r.TARGET_DB
        with (
            patch.object(self.r, "version_at", return_value=self.r.TARGET),
            patch.object(self.r, "trusted_dir"),
        ):
            self.cache.side_effect = [None, RuntimeError("cache unavailable")]
            with self.assertRaisesRegex(RuntimeError, "cache unavailable"):
                self.r.apply("staging", self.rev, self.fd, self.state)
            self.assertTrue((self.site / ".maintenance").exists())
            self.assertEqual(json.loads(self.state.read_text())["scope"], "object-cache")
            self.cache.reset_mock()
            self.cache.side_effect = None
            self.r.recover("staging", self.fd, self.state)
            self.assertEqual(
                [x.args for x in self.cache.call_args_list], [("staging", "purge"), ("staging", "verify")]
            )
            self.assertFalse((self.site / ".maintenance").exists())
            self.cache.reset_mock()
            self.r.apply("staging", self.rev, self.fd, self.state)
            self.cache.assert_called_once_with("staging", "verify")
            self.cache.reset_mock()
            self.cache.side_effect = [self.r.StaleCacheVersion("stale"), None, None]
            self.r.apply("staging", self.rev, self.fd, self.state)
            self.assertEqual(
                [x.args for x in self.cache.call_args_list],
                [("staging", "verify"), ("staging", "purge"), ("staging", "verify")],
            )
            self.assertFalse((self.site / ".maintenance").exists())
            self.db.maintenance_database.assert_not_called()
            self.db.recover_database.assert_not_called()

    def test_resume_rechecks_live_cache_even_with_matching_receipt(self):
        self.stage("releasing")
        self.db.recovery_status.return_value = "committed"
        self.db.database_state.return_value = self.r.TARGET_DB
        with patch.object(self.r, "cache_receipt", return_value=self.key):
            self.cache.side_effect = [None, RuntimeError("unverified")]
            with self.assertRaisesRegex(RuntimeError, "unverified"):
                self.r.recover("staging", self.fd, self.state)
            self.assertTrue((self.site / ".maintenance").exists())
            self.assertTrue(self.state.exists())
            self.assertEqual(self.cache.call_args.args, ("staging", "verify"))

    def test_inconclusive_routine_verification_leaves_site_online(self):
        self.state.unlink()
        (self.site / ".maintenance").unlink()
        self.db.database_state.return_value = self.r.TARGET_DB
        with patch.object(self.r, "version_at", return_value=self.r.TARGET), patch.object(
            self.r, "cache_receipt", return_value=self.key
        ):
            self.cache.side_effect = RuntimeError("redis unavailable")
            with self.assertRaisesRegex(RuntimeError, "redis unavailable"):
                self.r.apply("staging", self.rev, self.fd, self.state)
            self.cache.assert_called_once_with("staging", "verify")
            self.assertFalse((self.site / ".maintenance").exists())
            self.assertFalse(self.state.exists())

    def test_committed_database_is_not_rolled_back(self):
        self.db.recovery_status.return_value = "committed"
        self.db.database_state.return_value = self.r.TARGET_DB
        self.r.recover("staging", self.fd, self.state)
        self.restore.assert_not_called()
        self.assertEqual(json.loads((self.backup / "result.json").read_text())["result"], "committed")
        self.assertFalse(self.state.exists())

    def test_recover_after_marker_removal_finishes_without_rewriting(self):
        self.stage("releasing")
        (self.site / ".maintenance").unlink()
        self.db.recovery_status.return_value = "committed"
        self.db.database_state.return_value = self.r.TARGET_DB
        self.r.recover("staging", self.fd, self.state)
        self.restore.assert_not_called()
        self.assertFalse(self.state.exists())

    def test_enforces_maintenance_marker_ownership(self):
        self.db.recovery_status.return_value = "locked"
        (self.site / ".maintenance").write_text("other operator")
        with self.assertRaisesRegex(RuntimeError, "Foreign"):
            self.r.recover("staging", self.fd, self.state)
        self.restore.assert_not_called()
        self.assertTrue(self.state.exists())

    def test_unknown_durable_fence_state_holds_recovery(self):
        self.db.recovery_status.return_value = "locking"
        with self.assertRaisesRegex(RuntimeError, "reconciliation"):
            self.r.recover("staging", self.fd, self.state)
        self.restore.assert_not_called()
        self.assertTrue((self.site / ".maintenance").exists())
