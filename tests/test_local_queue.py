"""Small offline jobs only. No production service or Docker required."""
import fcntl
import importlib.util
import os
from pathlib import Path
import shutil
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
    def test_busy_cpu_defers_even_if_other_metrics_are_healthy(self):
        # Linux includes guest times in user/nice. Do not double count them.
        low = "cpu 100 0 0 200 0 0 0 0 0 0"
        for cpu, expected in [("cpu 179 0 0 221 0 0 0 0 79 0", False),
                              ("cpu 180 0 0 220 0 0 0 0 0 0", True),
                              ("cpu 135 0 0 215 5 0 0 45 0 0", True)]:
            with mock.patch.object(queue, "cpu_line", side_effect=[low, cpu]), mock.patch.object(queue.time, "sleep"):
                self.assertEqual(expected, queue.cpu_busy())
        with mock.patch.object(queue, "cpu_busy", return_value=True), \
                mock.patch.object(queue, "fpm_status", return_value=(0, 0)), \
                mock.patch.object(queue, "psi", return_value=0):
            self.assertTrue(queue.saturated("check"))

    def test_affinity_never_widens_existing_limits(self):
        for allowed in ({2}, {2, 5}, set(range(16)), set(range(20, 45))):
            selected = queue.local_cpus(allowed)
            self.assertTrue(selected <= allowed)
            self.assertEqual(min(6, max(1, len(allowed) // 2)), len(selected))
        with mock.patch.object(queue, "cpu_line", side_effect=OSError):
            self.assertFalse(queue.cpu_busy())

    def test_quality_reserves_memory_in_parent_slice_without_penalizing_other_jobs(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            scope = root / 'slice' / 'agent'
            scope.mkdir(parents=True)
            group = scope.parent
            gib = 1024 ** 3
            (scope / 'memory.high').write_text('max')
            (group / 'memory.high').write_text(str(16 * gib))
            (group / 'memory.current').write_text(str(11 * gib))
            for goal in ('quality-phpstan', 'code-quality', 'quality-changed', 'check'):
                self.assertFalse(queue.short_on_memory(scope, root, goal))
            (group / 'memory.current').write_text(str(12 * gib))
            for goal in ('quality-phpstan', 'code-quality', 'quality-changed', 'check'):
                self.assertTrue(queue.short_on_memory(scope, root, goal))
            self.assertFalse(queue.short_on_memory(scope, root, 'focused'))
            (group / 'memory.current').write_text(str(6 * gib))
            self.assertFalse(queue.short_on_memory(scope, root, 'code-quality'))
            (group / 'memory.max').write_text(str(10 * gib))
            self.assertTrue(queue.short_on_memory(scope, root, 'code-quality'))

    def test_stale_fpm_cannot_skip_slice_or_host_pressure(self):
        for error in (ValueError("stale"), FileNotFoundError("unavailable")):
            with mock.patch.object(queue, "cpu_busy", return_value=False), \
                    mock.patch.object(queue, "fpm_status", side_effect=error), \
                    mock.patch.object(queue, "short_on_memory", return_value=True) as check, \
                    mock.patch.object(queue, "psi", return_value=0):
                self.assertTrue(queue.saturated("code-quality"))
                check.assert_called_once()
                check.return_value = False
                with mock.patch.object(queue, "psi", return_value=25):
                    self.assertTrue(queue.saturated("check"))

    def test_checks_can_overlap_docker_but_never_share_a_lane_or_worktree(self):
        # Inspect actual inherited locks from the child, using a linked checkout.
        probe = """
import fcntl, sys
for path in sys.argv[1:5]:
    with open(path, 'a') as f:
        try:
            fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
            print('free')
        except BlockingIOError:
            print('busy')
# A modern peer can share the legacy lock. An old exclusive peer cannot.
with open(sys.argv[4], 'a') as f:
    fcntl.flock(f, fcntl.LOCK_SH | fcntl.LOCK_NB)
sys.exit(17)
"""
        runner = ("import runpy,sys; q=runpy.run_path(sys.argv[1]); "
                  "q['main'].__globals__['SERVER']=q['Path']('absent'); q['main'](sys.argv[2:])")
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            # Never inherit a hook's Git directory, index, config or signing setup.
            env = {"PATH": os.environ["PATH"], "HOME": tmp, "GIT_CONFIG_NOSYSTEM": "1"}
            subprocess.run(["git", "init", "-q"], cwd=root, env=env, check=True)
            subprocess.run(["git", "-c", "user.name=CI", "-c", "user.email=ci@example.invalid",
                            "commit", "-qm", "base", "--allow-empty"], cwd=root, env=env, check=True)
            linked = root / "linked"
            subprocess.run(["git", "worktree", "add", "-q", "--detach", linked], cwd=root, env=env, check=True)
            common = root / ".git"
            private = Path(subprocess.check_output(["git", "rev-parse", "--absolute-git-dir"],
                                                   cwd=linked, env=env, text=True).strip())
            locks = [common / "hs-local-suites.lock", common / "hs-local-preflight.lock",
                     private / "hs-worktree.lock", common / "hs-local-checks.lock"]
            preflight = ("check", "code-quality", "quality-phpstan", "quality-changed")
            for goal in (*preflight, "visual", "ops/integration/run.sh"):
                with self.subTest(goal=goal):
                    result = subprocess.run([sys.executable, "-c", runner, SCRIPT, sys.executable,
                                             "-c", probe, *locks, goal], cwd=linked, env=env, timeout=5,
                                            text=True, capture_output=True)
                    self.assertEqual(result.returncode, 17, result.stderr)
                    lanes = ["free", "busy"] if goal in preflight else ["busy", "free"]
                    self.assertEqual(result.stdout.splitlines(), lanes + ["busy", "busy"])
                    for lock in locks:
                        with lock.open() as handle:
                            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_combined_preflight_keeps_its_turn_and_stops_on_failure(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            env = {"PATH": os.environ["PATH"], "HOME": tmp, "GIT_CONFIG_NOSYSTEM": "1"}
            subprocess.run(["git", "init", "-q"], cwd=root, env=env, check=True)
            (root / "Makefile").write_bytes((ROOT / "Makefile").read_bytes())
            script = root / "ops/code-quality/local-queue.py"
            script.parent.mkdir(parents=True)
            # Record actual health checks and the queue process holding the turn.
            script.write_text(f"""
import os, runpy, sys
main = runpy.run_path({str(SCRIPT)!r})['main']
def healthy(goal):
    with open('guards', 'a') as log:
        print(os.getpid(), goal, file=log)
    return False
main.__globals__.update(SERVER=main.__globals__['Path']('.'), saturated=healthy)
main(sys.argv[1:])
""")
            stub = root / "gate"
            stub.write_text("#!/bin/sh\nfor goal do :; done\necho $goal >> calls\ntest \"$goal\" != \"$FAIL\"\n")
            stub.chmod(0o700)
            for failure in ("", "check", "code-quality"):
                result = subprocess.run(["make", "check", "code-quality", "MAKE_COMMAND=./gate"],
                                        cwd=root, env=dict(env, FAIL=failure), text=True, capture_output=True, timeout=5)
                self.assertEqual(result.returncode == 0, not failure, result.stderr)
                calls = root / "calls"
                expected = ["check"] if failure == "check" else ["check", "code-quality"]
                self.assertEqual(calls.read_text().splitlines(), expected)
                calls.unlink()
                guards = root / "guards"
                pids, goals = zip(*(line.split() for line in guards.read_text().splitlines()))
                self.assertEqual(list(goals), expected)
                self.assertEqual(len(set(pids)), 1)
                guards.unlink()

    def test_focused_check_uses_its_own_slot_and_only_77_requests_full_check(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            env = {"PATH": os.environ["PATH"], "HOME": tmp, "GIT_CONFIG_NOSYSTEM": "1"}
            subprocess.run(["git", "init", "-q"], cwd=root, env=env, check=True)
            (root / "Makefile").write_bytes((ROOT / "Makefile").read_bytes())
            script = root / "ops/code-quality/local-queue.py"
            script.parent.mkdir(parents=True)
            script.write_text(f"""
import runpy, sys
main = runpy.run_path({str(SCRIPT)!r})['main']
def healthy(goal):
    print('guard', goal, flush=True)
    return False
main.__globals__.update(SERVER=main.__globals__['Path']('.'), saturated=healthy)
main(sys.argv[1:])
""")
            # Inspect real locks from both the focused runner and the fallback.
            probe = """
import fcntl, os, shutil, sys
def locked(name):
    with open('.git/hs-' + name + '.lock', 'a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return True
        return False
assert locked('worktree') and locked('local-checks')
focused = sys.argv[1:] == ['--preflight']
assert locked('local-focused') == focused
assert locked('local-preflight') != focused
if focused:
    assert sys.dont_write_bytecode
    if hasattr(os, "sched_getaffinity") and shutil.which("taskset"):
        assert len(os.sched_getaffinity(0)) == 1
    print('focused')
    sys.exit(int(os.environ['STATUS']))
print(sys.argv[-1])
"""
            quick = root / "ops/ci/quick-check.py"
            quick.parent.mkdir()
            quick.write_text(probe)
            (root / "gate.py").write_text(probe)

            def run(status, *goals, **extra):
                result = subprocess.run(["make", "-s", *goals, "MAKE_COMMAND=python3 gate.py"],
                                        cwd=root, env=dict(env, STATUS=str(status), **extra),
                                        timeout=5, capture_output=True, text=True)
                self.assertEqual(result.returncode == 0, status in (0, 77), result.stderr)
                return result.stdout.splitlines()

            focused = ["guard focused", "focused"]
            full = ["guard check", "check"]
            quality = ["guard code-quality", "code-quality"]
            self.assertEqual(run(0), focused)
            self.assertEqual(run(0, "check", "code-quality"), focused + quality)
            self.assertEqual(run(77, "check", "code-quality"), focused + full + quality)
            self.assertEqual(run(23, "check", "code-quality"), focused)
            self.assertEqual(run(0, "code-quality"), quality)
            self.assertEqual(run(0, "check", CI="true"), full)
            quick.write_text("print('old quick ignores arguments')\n")
            self.assertEqual(run(0, "check"), full)
            quick.unlink()
            quick.symlink_to(root / "gate.py")
            self.assertEqual(run(0, "check"), full)

    def test_installed_analyzers_run_only_in_the_memory_checked_queue(self):
        # Exercise discovery with a fake Composer installation in an isolated checkout.
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            env = {"PATH": os.environ["PATH"], "HOME": tmp, "GIT_CONFIG_NOSYSTEM": "1"}
            subprocess.run(["git", "init", "-q"], cwd=root, env=env, check=True)
            for name in ("Makefile", "ops/ci/run-tests.py", "tests/test_project_architecture.py", "phpcs-strict.xml.dist"):
                (root / name).parent.mkdir(parents=True, exist_ok=True)
                shutil.copy(ROOT / name, root / name)
            for name in ("ops/code-quality", "ops/contracts"):
                shutil.copytree(ROOT / name, root / name)
            (root / "ops/code-quality/local-queue.py").write_text(f"""
import runpy, sys
main = runpy.run_path({str(SCRIPT)!r})['main']
main.__globals__.update(SERVER=main.__globals__['Path']('no-host-services'))
main(sys.argv[1:])
""")
            (root / "ops/code-quality/run.sh").write_text("#!/bin/sh\nexit 0\n")
            probe = root / "vendor/bin/phpstan"
            probe.parent.mkdir(parents=True)
            probe.write_text('#!/bin/sh\necho "$HS_LOCAL_GOAL" >> "$HOME/calls"\nexit 2\n')
            probe.chmod(0o700)

            def run(target):
                return subprocess.run(["make", "-s", target], cwd=root, env=env, timeout=90,
                                      capture_output=True, text=True)

            ordinary = run("test")
            calls = root / "calls"
            self.assertFalse(calls.exists(), "make test started Composer's PHPStan without a memory reservation")
            self.assertEqual(0, ordinary.returncode, ordinary.stdout + ordinary.stderr)
            checked = run("quality-changed")
            self.assertNotEqual(0, checked.returncode, "an analyzer failure must stop the quality gate")
            self.assertEqual(["quality-changed"], calls.read_text().splitlines())

    def test_queue_is_local_and_leaves_the_test_recipes_intact(self):
        for ci in ("", "true"):
            run = subprocess.run(["make", "-n", "visual"], cwd=ROOT, check=True,
                                 env={"PATH": os.environ["PATH"], "GITHUB_ACTIONS": ci},
                                 text=True, capture_output=True)
            if ci:
                self.assertIn("RUN_VISUAL=1", run.stdout)
                check = subprocess.check_output(["make", "-n", "check"], cwd=ROOT, text=True,
                                                env={"PATH": os.environ["PATH"], "GITHUB_ACTIONS": ci})
                self.assertIn("ops/ci/run-tests.py", check)
                self.assertNotIn("local-queue.py", check)
                self.assertNotIn("quick-check.py", check)
            self.assertEqual("local-queue.py" in run.stdout, not ci)

    def test_integration_yields_the_slot_between_suites_and_stops_on_failure(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "ops/code-quality").mkdir(parents=True)
            (root / "Makefile").write_bytes((ROOT / "Makefile").read_bytes())
            # Record each admission without Docker or any access to a site.
            (root / "ops/code-quality/local-queue.py").write_text(
                "import sys\nwith open('admissions','a') as f: print(sys.argv[-1],file=f)\n"
                "sys.exit(1 if 'api-gallery.sh' in sys.argv[-1] else 0)\n")
            run = subprocess.run(["make", "integration"], cwd=temp, env={"PATH": os.environ["PATH"]},
                                 capture_output=True, timeout=5)
            self.assertNotEqual(run.returncode, 0)
            self.assertEqual(["ops/integration/run.sh", "ops/integration/api-gallery.sh"],
                             (root / "admissions").read_text().splitlines())

    def test_pressure_decision_uses_load_instead_of_swap_occupancy(self):
        self.assertFalse(queue.busy(30, 0.1, 10, 0, 6))
        for sample in [(30, 0, 1, 1, 6), (30, 0, 1, 0, 75), (30, 2, 1, 0, 3),
                       (30, 0, 20, 0, 3), (11, 0, 1, 0, 3)]:
            self.assertTrue(queue.busy(*sample))

    def test_memory_admission_separates_short_checks_serial_phpstan_and_other_jobs(self):
        for goal, available, blocked in (("focused", 11, False), ("check", 11, True),
                                         ("check", 13, False), ("code-quality", 12, False),
                                         ("quality-changed", 11, True), ("quality-phpstan", 12, False),
                                         ("quality-phpstan", 11, True), ("quality-changed", 12, False),
                                         ("code-quality", 11, True), ("visual", 13, True),
                                         ("focused", 7, True)):
            with self.subTest(goal=goal, available=available):
                self.assertEqual(bool(queue.busy(available, 0.4, 8, 0, 6, goal)), blocked)
        for sample in [(11, 0, 1, 1, 6), (11, 0, 1, 0, 75), (11, 2, 1, 0, 3), (11, 0, 20, 0, 3)]:
            self.assertTrue(queue.busy(*sample, "focused"))

    def test_only_a_recovered_disk_with_idle_site_services_can_release_a_short_check(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for service in ("php-fpm84", "mariadb", "nginx"):
                directory = root / (service + ".service")
                directory.mkdir()
                (directory / "io.pressure").write_text("some avg10=1.2 avg60=2.3 avg300=6.9 total=725\n")
            (root / "meminfo").write_text("MemAvailable: 20971520 kB\n")
            (root / "pressure").mkdir()
            (root / "pressure/memory").write_text("full avg10=0.1 avg60=0.2")
            io = root / "pressure/io"
            io.write_text("full avg10=11.4 avg60=24.2")
            with mock.patch.object(queue, "SYSTEM_SLICE", root), mock.patch.object(queue, "PROC", root), \
                    mock.patch.object(queue, "cpu_busy", return_value=False), \
                    mock.patch.object(queue, "short_on_memory", return_value=False), \
                    mock.patch.object(queue, "fpm_status", return_value=(0, 3)) as fpm:
                self.assertFalse(queue.saturated("focused"))
                for goal in ("check", "code-quality", "visual"):
                    self.assertTrue(queue.saturated(goal))
                fpm.side_effect = ValueError("stale")
                self.assertTrue(queue.saturated("focused"))
                fpm.side_effect = None
                for stats in ("full avg10=21 avg60=24.2", "full avg10=1 avg60=33"):
                    io.write_text(stats)
                    self.assertTrue(queue.saturated("focused"))
                io.write_text("full avg10=11.4 avg60=24.2")
                nginx = root / "nginx.service/io.pressure"
                nginx.write_text("some avg10=6 avg60=2")
                self.assertTrue(queue.saturated("focused"))
                nginx.unlink()
                self.assertTrue(queue.saturated("focused"))

    def test_pressure_yields_every_lock_and_rechecks_after_a_short_pause(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            paths = [root / name for name in ("checkout", "slot", "legacy")]
            locks = [queue.lock_file(path) for path in paths]
            pauses = []

            def on_pause(seconds):
                pauses.append(seconds)
                for path in paths:
                    with path.open() as stream:
                        fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)

            try:
                with mock.patch.object(queue, "SERVER", root), \
                        mock.patch.object(queue, "saturated", side_effect=["busy", False]), \
                        mock.patch.object(queue.time, "sleep", on_pause):
                    self.assertTrue(queue.admit("focused", *locks))
                self.assertEqual(len(pauses), 1)
                self.assertTrue(0 < pauses[0] <= 5)
                for path in paths:
                    with path.open() as stream, self.assertRaises(BlockingIOError):
                        fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
            finally:
                for lock in locks:
                    os.close(lock)

    def test_only_local_check_parallelizes_inside_one_pressure_guard(self):
        def dry(*args, **env):
            return subprocess.check_output(["make", "-n", *args], cwd=ROOT, text=True,
                                           env={"PATH": os.environ["PATH"], **env})

        for goals in ([], ["check"]):
            line = dry(*goals)
            self.assertEqual(1, line.count("local-queue.py"))
            self.assertIn("make --jobs=3 --output-sync=target", line)
            self.assertTrue(line.strip().endswith('"$HS_LOCAL_GOAL"'))
        for target in ("test", "reader-test", "articles-mcp-test", "code-quality", "quality-phpstan"):
            self.assertIn("local-queue.py", dry(target))
            self.assertNotIn("--jobs=3", dry(target))
        for environment in ({"GITHUB_ACTIONS": "true"}, {"HS_LOCAL_SLOT": "1"}):
            article_tests = dry("articles-mcp-test", **environment)
            self.assertNotIn("local-queue.py", article_tests)
            self.assertIn("npm test --prefix services/articles-mcp", article_tests)
        self.assertIn("php-lint.py --jobs 4", dry("php-lint", HS_LOCAL_SLOT="1", HS_LOCAL_GOAL="check"))
        self.assertIn("getconf", dry("php-lint", GITHUB_ACTIONS="true"))
