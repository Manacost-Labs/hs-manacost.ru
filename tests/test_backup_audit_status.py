"""Offline status audit. Systemd, root ownership and absolute host paths are fixtures."""
import json
import os
import subprocess
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class BackupAuditStatusTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        base = Path(self.temp.name)
        self.state = base / "server-backup"
        self.status = self.state / "status"
        self.state.mkdir(mode=0o700)
        self.status.mkdir(mode=0o700)
        self.marker = self.status / "check.last_success"
        settings = base / "backup.env"
        settings.touch()
        self.script = base / "audit.sh"
        source = (ROOT / "ops/backup/audit-status.sh").read_text()
        self.script.write_text(source.replace("/var/lib/server-backup/status", str(self.status))
                               .replace("/etc/hs-manacost/backup.env", str(settings)))
        self.now = datetime.now(timezone.utc).replace(microsecond=0)
        self.stamp = self.now - timedelta(days=1)
        self.write_success(self.stamp)
        bin_dir = base / "bin"
        bin_dir.mkdir()
        self.env = {**os.environ, "PATH": f"{bin_dir}:{os.environ['PATH']}",
                    "AUDIT_TEST_NOW": str(int(self.now.timestamp()))}
        self.finished = {
            "LoadState": "loaded", "ActiveState": "inactive", "SubState": "dead", "Job": "",
            "Result": "success", "ExecMainCode": "1", "ExecMainStatus": "0",
            "ExecMainStartTimestamp": self.stamp.isoformat(),
            "ExecMainExitTimestamp": (self.stamp + timedelta(minutes=5)).isoformat(),
        }
        commands = {
            "date": """#!/bin/bash
if [[ $# == 1 && $1 == +%s ]]; then echo "$AUDIT_TEST_NOW"; else exec /usr/bin/date "$@"; fi
""",
            "systemctl": """#!/usr/bin/env python3
import json
import os
import sys
action, unit, *args = sys.argv[1:]
if action in ("is-enabled", "is-active"):
    sys.exit(0)
if action != "show":
    sys.exit(1)
props = json.loads(os.environ["AUDIT_TEST_UNITS"])[unit]
keys = args[args.index("-p") + 1].split(",")
for key in keys:
    if key in props:
        print(props[key] if "--value" in args else f"{key}={props[key]}")
""",
            # Real mode and file type come from the disposable filesystem.
            # Only UID 0 is simulated so tests also run on unprivileged runners.
            "stat": '''#!/bin/bash
if [[ $1 == -c && $2 == %u:%a ]]; then
    owner=0
    [[ ${!#} != "${WRONG_OWNER_PATH-}" ]] || owner=1000
    printf '%s:' "$owner"
    /usr/bin/stat -c %a -- "${!#}"
else
    exec /usr/bin/stat "$@"
fi
'''}
        for name, code in commands.items():
            dest = bin_dir / name
            dest.write_text(code)
            dest.chmod(0o755)

    @staticmethod
    def timer_string(stamp):
        return stamp.strftime("%a %Y-%m-%d %H:%M:%S UTC")

    def write_success(self, stamp):
        self.marker.write_text(f"{stamp.isoformat()} snapshot=restore-test-ok\n")
        self.marker.chmod(0o600)

    def audit(self, *, change_service="server-backup-core.service", state=None, **env):
        services = ("server-backup-core.service", "server-backup-check.service",
                    "hs-manacost-s3-backup.service", "hs-manacost-restore-drill.service")
        units = {service: self.finished.copy() for service in services}
        check = units["server-backup-check.service"]
        check["ExecMainStartTimestamp"] = env.pop("CHECK_START", "")
        if check["ExecMainStartTimestamp"] in ("", "n/a"):
            check.update(ExecMainExitTimestamp="", ExecMainCode="0")
        check["Result"] = env.pop("RESULT", "success")
        check["LoadState"] = env.pop("LOAD_STATE", "loaded")
        if "MISSING_OTHER" in env:
            units[env.pop("MISSING_OTHER")].update(ExecMainStartTimestamp="")
        units[change_service].update(state or {})
        units["server-backup-check.timer"] = {
            "LastTriggerUSec": env.pop("TRIGGER", self.timer_string(self.stamp - timedelta(minutes=5)))
        }
        return subprocess.run(["bash", str(self.script)],
                              env={**self.env, **env, "AUDIT_TEST_UNITS": json.dumps(units)},
                              capture_output=True, text=True, timeout=10)

    def test_running_queued_unsuccessful_or_incomplete_oneshots_block_audit(self):
        for state in ({"ActiveState": "activating", "SubState": "start", "Job": "2302",
                       "ExecMainCode": "0", "ExecMainExitTimestamp": ""},
                      {"ActiveState": "active", "SubState": "running"}, {"Job": "2302"},
                      {"Result": "exit-code"}, {"ExecMainCode": "2"}, {"ExecMainStatus": "1"},
                      {"ExecMainExitTimestamp": ""}):
            with self.subTest(state=state):
                self.assertNotEqual(0, self.audit(state=state).returncode)
        for service in ("hs-manacost-s3-backup.service", "hs-manacost-restore-drill.service"):
            with self.subTest(service=service):
                self.assertNotEqual(0, self.audit(change_service=service, state={"Job": "2302"}).returncode)

    def test_monthly_success_marker_cannot_supersede_incomplete_current_invocation(self):
        for state in ({"ActiveState": "activating", "SubState": "start"}, {"Job": "123"},
                      {"ExecMainStatus": "2"}, {"ExecMainCode": "2"},
                      {"ExecMainExitTimestamp": self.stamp.isoformat()}):
            with self.subTest(state=state):
                self.assertNotEqual(0, self.audit(change_service="server-backup-check.service",
                                                  state=state).returncode)

    def test_start_and_exit_are_ordered_and_fresh_to_the_second(self):
        now = self.now
        at_limit = {"ExecMainStartTimestamp": (now - timedelta(hours=36)).isoformat(),
                    "ExecMainExitTimestamp": now.isoformat()}
        result = self.audit(state=at_limit)
        self.assertEqual(0, result.returncode, result.stderr)
        for state in ({"ExecMainStartTimestamp": (now - timedelta(hours=36, seconds=1)).isoformat()},
                      {"ExecMainExitTimestamp": (now + timedelta(seconds=1)).isoformat()},
                      {"ExecMainStartTimestamp": (now + timedelta(minutes=2)).isoformat()},
                      {"ExecMainExitTimestamp": (self.stamp - timedelta(seconds=1)).isoformat()}):
            with self.subTest(state=state):
                self.assertNotEqual(0, self.audit(state=state).returncode)

    def test_persistent_success_can_prove_monthly_check_after_systemd_gc(self):
        for start in ("", "n/a"):
            with self.subTest(start=start):
                result = self.audit(CHECK_START=start)
                self.assertEqual(0, result.returncode, result.stderr)
                self.assertIn("server-backup-check.service: successful", result.stdout)

    def test_explicit_failure_and_newer_timer_run_take_precedence(self):
        for overrides in ({"RESULT": "exit-code"},
                          {"TRIGGER": self.timer_string(self.stamp + timedelta(seconds=1))},
                          {"TRIGGER": "n/a"}, {"TRIGGER": ""}, {"TRIGGER": "yesterday"},
                          {"LOAD_STATE": "not-found"}):
            with self.subTest(overrides=overrides):
                self.assertNotEqual(0, self.audit(**overrides).returncode)

    def test_record_must_be_recent_and_not_in_future(self):
        trigger = self.timer_string(self.now - timedelta(days=40))
        for stamp in (self.now - timedelta(hours=840, seconds=2),
                      self.now + timedelta(hours=1)):
            with self.subTest(stamp=stamp):
                self.write_success(stamp)
                self.assertNotEqual(0, self.audit(TRIGGER=trigger).returncode)

    def test_requires_exact_single_line_and_valid_iso_date(self):
        for content in ("", f"{self.stamp.isoformat()} snapshot=failed\n",
                        "yesterday snapshot=restore-test-ok\n",
                        "2026-99-99T01:02:03+00:00 snapshot=restore-test-ok\n",
                        self.marker.read_text() + "untrusted\n",
                        self.marker.read_text().replace("snapshot=", "snapshot=\x00")):
            with self.subTest(content=content):
                self.marker.write_text(content)
                self.assertNotEqual(0, self.audit().returncode)

    def test_untrusted_or_missing_record_is_rejected(self):
        for path in (self.state, self.status, self.marker):
            with self.subTest(path=path):
                self.assertNotEqual(0, self.audit(WRONG_OWNER_PATH=str(path)).returncode)
        self.status.chmod(0o777)
        self.assertNotEqual(0, self.audit().returncode)
        self.status.chmod(0o700)
        self.marker.chmod(0o644)
        self.assertNotEqual(0, self.audit().returncode)
        self.marker.chmod(0o600)
        other = self.marker.with_suffix(".other")
        self.marker.rename(other)
        self.assertNotEqual(0, self.audit().returncode)
        self.marker.symlink_to(other)
        self.assertNotEqual(0, self.audit().returncode)

    def test_only_monthly_check_may_fall_back(self):
        for other in ("server-backup-core.service", "hs-manacost-s3-backup.service",
                      "hs-manacost-restore-drill.service"):
            with self.subTest(other=other):
                self.assertNotEqual(0, self.audit(MISSING_OTHER=other).returncode)

    def test_known_service_start_works_without_record(self):
        self.marker.unlink()
        self.assertEqual(0, self.audit(CHECK_START=self.stamp.isoformat()).returncode)


if __name__ == "__main__":
    unittest.main()
