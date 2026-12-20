"""Small offline jobs only. No production service or Docker required."""
import fcntl
import importlib.util
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "ops/code-quality/local-queue.py"


spec = importlib.util.spec_from_file_location("local_queue", SCRIPT)
queue = importlib.util.module_from_spec(spec)
spec.loader.exec_module(queue)


class LocalQueueTests(unittest.TestCase):
    def test_quality_reserves_memory_in_parent_slice_without_penalizing_other_jobs(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            scope = root / 'slice' / 'agent'
            scope.mkdir(parents=True)
            group = scope.parent
            gib = 1024 ** 3
            (scope / 'memory.high').write_text('max')
            (group / 'memory.high').write_text(str(16 * gib))
            (group / 'memory.current').write_text(str(8 * gib))
            self.assertTrue(queue.short_on_memory(scope, root, 'code-quality'))
            self.assertFalse(queue.short_on_memory(scope, root, 'check'))
            (group / 'memory.current').write_text(str(6 * gib))
            self.assertFalse(queue.short_on_memory(scope, root, 'code-quality'))
            (group / 'memory.max').write_text(str(14 * gib))
            self.assertTrue(queue.short_on_memory(scope, root, 'code-quality'))

    def test_stale_fpm_cannot_skip_slice_or_host_pressure(self):
        for error in (ValueError("stale"), FileNotFoundError("unavailable")):
            with mock.patch.object(queue, "fpm_status", side_effect=error), \
                    mock.patch.object(queue, "short_on_memory", return_value=True) as check, \
                    mock.patch.object(queue, "psi", return_value=0):
                self.assertTrue(queue.saturated("code-quality"))
                check.assert_called_once()
                check.return_value = False
                with mock.patch.object(queue, "psi", return_value=25):
                    self.assertTrue(queue.saturated("check"))

    def test_shared_lock_held_for_entire_command_and_released_after_failure(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            subprocess.run(["git", "init", "-q"], cwd=root, check=True)
            lock = root / ".git/hs-local-checks.lock"
            probe = """import fcntl, sys
with open(sys.argv[1]) as f:
    try:
        fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        sys.exit(17)
"""
            # Run the real locking path, with no dependency on the host's health.
            runner = "import runpy,sys; q=runpy.run_path(sys.argv[1]); q['main'].__globals__['SERVER']=q['Path']('absent'); q['main'](sys.argv[2:])"
            result = subprocess.run([sys.executable, "-c", runner, SCRIPT, sys.executable, "-c", probe, lock],
                                    cwd=root, timeout=5)
            self.assertEqual(result.returncode, 17)
            with lock.open() as handle:
                fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_queue_is_local_and_leaves_the_test_recipes_intact(self):
        for ci in ("", "true"):
            run = subprocess.run(["make", "-n", "visual"], cwd=ROOT, check=True,
                                 env={"PATH": os.environ["PATH"], "GITHUB_ACTIONS": ci},
                                 text=True, capture_output=True)
            if ci:
                self.assertIn("RUN_VISUAL=1", run.stdout)
            self.assertEqual("local-queue.py" in run.stdout, not ci)

    def test_pressure_decision_uses_load_instead_of_swap_occupancy(self):
        self.assertFalse(queue.busy(30, 0.1, 10, 0, 6))
        for sample in [(30, 0, 1, 1, 6), (30, 0, 1, 0, 75), (30, 2, 1, 0, 3),
                       (30, 0, 20, 0, 3), (12, 0, 1, 0, 3)]:
            self.assertTrue(queue.busy(*sample))

    def test_only_local_check_parallelizes_inside_one_pressure_guard(self):
        def dry(*args, **env):
            return subprocess.check_output(["make", "-n", *args], cwd=ROOT, text=True,
                                           env={"PATH": os.environ["PATH"], **env})

        for goals in ([], ["check"]):
            line = dry(*goals)
            self.assertEqual(1, line.count("local-queue.py"))
            self.assertIn("make --jobs=3 --output-sync=target", line)
            self.assertTrue(line.strip().endswith('"$HS_LOCAL_GOAL"'))
        self.assertNotIn("--jobs=3", dry("code-quality"))
        self.assertIn("xargs -0 -n 1 -P 4 php -l", dry("php-lint", HS_LOCAL_SLOT="1", HS_LOCAL_GOAL="check"))
        self.assertIn("getconf", dry("php-lint", GITHUB_ACTIONS="true"))
