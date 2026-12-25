"""Suites side by side: every lane reports its own result and nothing passes without running."""
import os
import re
import shutil
import signal
import subprocess
import tempfile
import time
import unittest
from pathlib import Path

from ops.ci.quality_plan import GROUPS, SUITES, batches

ROOT = Path(__file__).resolve().parents[1]
SHARED = [suite for batch in batches(SUITES).values() if len(batch) > 1 for suite in batch]

# Record calls. The fake overlay is a plain copy of the checkout.
SUDO = r"""#!/usr/bin/env bash
echo "sudo $*" >>"$CALLS"
case $1 in
    mount) lower=${6#lowerdir=}; cp -a "${lower%%,*}/." "$7/" ;;
    cp) "$@" ;;
esac
"""
DOCKER = r"""#!/usr/bin/env bash
echo "docker $*" >>"$CALLS"
"""


class LaneTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        base = Path(temporary.name)
        self.checkout, self.lanes, self.calls = base / "checkout", base / "hs-lanes", base / "calls"
        for name in ("ops/ci/lanes.sh", "ops/integration/scope.sh", "ops/integration/stop.sh"):
            (self.checkout / name).parent.mkdir(parents=True, exist_ok=True)
            shutil.copy(ROOT / name, self.checkout / name)
        self.env = {"PATH": f"{base / 'bin'}:{os.environ['PATH']}", "TMPDIR": str(base), "CALLS": str(self.calls),
                    "RUNNER_ENVIRONMENT": "github-hosted", "MEET": str(base)}
        (base / "bin").mkdir()
        for name, source in (("sudo", SUDO), ("docker", DOCKER)):
            tool = base / "bin" / name
            tool.write_text(source)
            tool.chmod(0o755)
            # The real sudo would switch off IPv6 on the machine that runs this test.
            self.assertEqual(str(tool), shutil.which(name, path=self.env["PATH"]))

    def suite(self, name, body):
        (self.checkout / f"ops/integration/{name}.sh").write_text(f"set -eu\n{body}\n")

    def meeting(self, name, other, before="", after=""):
        # Each of the two waits for the other one, so a queue would never finish.
        self.suite(name, f"""{before}
            touch "$MEET/{name}"
            for _ in $(seq 200); do [ -e "$MEET/{other}" ] && break; sleep 0.05; done
            [ -e "$MEET/{other}" ]
            {after}""")

    def lane(self, *args, **env):
        return subprocess.run([self.checkout / "ops/ci/lanes.sh", *args], env={**self.env, **env}, timeout=60,
                              stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)

    def run_suite(self, name, *mode, **env):
        return self.lane("run", "bash", f"ops/integration/{name}.sh", *mode, **env)

    def test_lanes_work_at_the_same_time_on_separate_copies(self):
        for name, other in (("alpha", "beta"), ("beta", "alpha")):
            self.meeting(name, other, after=f'echo {name} >mine; echo "{name} on $WP_TEST_PORT keeps $HS_KEEP_STAND"')
        env = {"HS_LANES": "alpha beta"}
        self.assertEqual(0, self.lane("start", **env).returncode)
        for name, port in (("beta", 8902), ("alpha", 8901)):
            result = self.run_suite(name, **env)
            self.assertEqual(0, result.returncode, result.stdout)
            self.assertIn(f"{name} on {port} keeps 1\n{name}: exit status 0 after ", result.stdout)
            self.assertEqual(name, (self.lanes / name / "checkout/mine").read_text().strip())
        self.assertFalse((self.checkout / "mine").exists())
        # No address of the host changes once a browser may run: IPv6 is off and both networks exist.
        calls = [line for line in self.calls.read_text().splitlines() if not line.startswith("sudo mount")]
        self.assertIn("disable_ipv6=1", calls[0])
        self.assertEqual(3, len(calls))
        names = {re.fullmatch(r"docker network create --label com\.docker\.compose\.project=(hs-manacost-integration-\w{12}) "
                              r"--label com\.docker\.compose\.network=default \1_default", call)[1] for call in calls[1:]}
        self.assertEqual(2, len(names))

    def test_a_failed_suite_does_not_hide_its_neighbours(self):
        self.suite("alpha", "echo alpha broke; exit 7")
        self.suite("beta", "mkdir -p .artifacts/beta .artifacts/integration; echo report >.artifacts/beta/report.json\n"
                           "echo secret >.artifacts/integration/runtime.env; sleep 0.5; echo beta works")
        self.suite("gamma", "echo gamma broke; exit 3")
        env = {"HS_LANES": "alpha beta gamma"}
        self.lane("start", **env)
        result = self.run_suite("alpha", **env)
        self.assertEqual(7, result.returncode)
        self.assertIn("alpha broke\nalpha: exit status 7", result.stdout)
        # GitHub skips the steps of beta and gamma now. The report shows both and fails for gamma.
        report = self.lane("report", **env)
        self.assertEqual(1, report.returncode)
        self.assertNotIn("alpha", report.stdout)
        self.assertRegex(report.stdout, r"(?s)::group::beta\nbeta works\n.*beta passed\..*gamma broke\n.*::error::Suite gamma failed too\.")
        # Diagnostics come back for the artifact, the site and its passwords never do.
        self.assertEqual("report\n", (self.checkout / ".artifacts/beta/report.json").read_text())
        self.assertFalse((self.checkout / ".artifacts/integration").exists())

    def test_report_passes_when_only_the_shown_suite_failed(self):
        self.suite("alpha", "exit 1")
        self.suite("beta", "exit 0")
        env = {"HS_LANES": "alpha beta"}
        self.lane("start", **env)
        self.assertEqual(1, self.run_suite("alpha", **env).returncode)
        report = self.lane("report", **env)
        self.assertEqual((0, True), (report.returncode, "beta passed." in report.stdout), report.stdout)

    def test_a_lane_that_never_started_or_was_killed_fails(self):
        self.suite("alpha", 'echo $$ >"$MEET/child"; echo working; exec sleep 60')
        self.suite("beta", "exit 0")
        self.lane("start", HS_LANES="alpha")
        # The group has beta, but nobody started it: never fall back to a run without a lane.
        missing = self.run_suite("beta", HS_LANES="alpha beta")
        self.assertEqual((1, "::error::Suite beta never started.\n"), (missing.returncode, missing.stdout))
        other = self.run_suite("alpha", "--functional", HS_LANES="alpha")
        self.assertEqual((1, True), (other.returncode, "not 'bash ops/integration/alpha.sh --functional'" in other.stdout))
        for _ in range(200):
            if "working" in (self.lanes / "alpha/log").read_text():
                break
            time.sleep(0.05)
        for pid in (self.lanes / "alpha/pid", self.checkout.parent / "child"):
            os.kill(int(pid.read_text()), signal.SIGKILL)
        killed = self.run_suite("alpha", HS_LANES="alpha")
        self.assertEqual((1, True), (killed.returncode, "::error::Suite alpha was killed." in killed.stdout))

    def test_two_cores_carry_two_stands_at_a_time(self):
        for name, other in (("alpha", "beta"), ("beta", "alpha"), ("gamma", "delta"), ("delta", "gamma")):
            self.meeting(name, other, 'echo + >>"$MEET/order"', 'echo - >>"$MEET/order"')
        (self.checkout.parent / "bin/nproc").write_text("#!/bin/sh\necho 2\n")
        (self.checkout.parent / "bin/nproc").chmod(0o755)
        env = {"HS_LANES": "alpha beta gamma delta"}
        self.lane("start", **env)
        for name in ("alpha", "beta", "gamma", "delta"):
            self.assertEqual(0, self.run_suite(name, **env).returncode)
        running = most = 0
        for line in (self.checkout.parent / "order").read_text().splitlines():
            running += 1 if line == "+" else -1
            most = max(most, running)
        self.assertEqual(2, most)

    def test_other_machines_run_the_same_steps_one_after_another(self):
        # Every site gets a new directory: files of the previous one belong to the web server.
        body = "[ ! -e .artifacts/integration ]; mkdir -p .artifacts/integration; echo ${HS_KEEP_STAND:-none}; exit "
        self.suite("alpha", body + "0")
        self.suite("beta", body + "5")
        env = {"HS_LANES": "alpha beta", "RUNNER_ENVIRONMENT": "self-hosted"}
        self.assertEqual(0, self.lane("start", **env).returncode)
        for name, status in (("alpha", 0), ("beta", 5)):
            result = self.run_suite(name, **env)
            self.assertEqual((status, "none\n"), (result.returncode, result.stdout))
        self.assertEqual((0, ""), (self.lane("report", **env).returncode, self.lane("report", **env).stdout))
        # A suite alone needs no lane on any machine.
        self.suite("gamma", body + "0")
        self.assertEqual((0, "none\n"), (lambda r: (r.returncode, r.stdout))(self.run_suite("gamma")))
        # Neither the network of the machine nor a mount was touched.
        self.assertFalse(self.calls.exists())
        self.assertFalse(self.lanes.exists())

    def test_every_shared_suite_waits_for_the_command_its_lane_runs(self):
        workflow = (ROOT / ".github/workflows/quality.yml").read_text()
        commands = dict(re.findall(r"run: ops/ci/lanes\.sh run (bash ops/integration/([\w-]+)\.sh.*)", workflow))
        commands = {suite: command for command, suite in commands.items()}
        self.assertCountEqual(SHARED, commands)
        for suite in SHARED:
            self.suite(suite, f'echo "{suite} $*"')
        env = {"HS_LANES": " ".join(SHARED)}
        self.lane("start", **env)
        for suite, command in commands.items():
            result = self.lane("run", *command.split(), **env)
            self.assertEqual(0, result.returncode, result.stdout)
            self.assertIn(" ".join((suite, *command.split()[2:])), result.stdout)

    def test_workflow_starts_lanes_first_and_reports_before_the_upload(self):
        job = (ROOT / ".github/workflows/quality.yml").read_text().split("\n  wordpress-integration:\n", 1)[1]
        self.assertIn("HS_LANES: ${{ join(fromJSON(needs.plan.outputs.groups)[matrix.suite], ' ') }}", job)
        self.assertIn("- name: Start WordPress stands side by side\n"
                      "        if: fromJSON(needs.plan.outputs.groups)[matrix.suite]\n"
                      "        run: ops/ci/lanes.sh start\n", job)
        self.assertIn("        if: failure() && fromJSON(needs.plan.outputs.groups)[matrix.suite]\n"
                      "        run: ops/ci/lanes.sh report\n", job)
        self.assertLess(job.index("stand-kit.sh use\n"), job.index("lanes.sh start"))
        self.assertLess(job.index("lanes.sh start"), job.index("lanes.sh run"))
        self.assertLess(job.rindex("lanes.sh run"), job.index("lanes.sh report"))
        self.assertLess(job.index("lanes.sh report"), job.index("- name: Upload browser diagnostics"))
        # The archive browser decodes patch cards, whichever suite gives the runner its name.
        self.assertIn("matrix.suite != 'expansions' && !contains(fromJSON(needs.plan.outputs.groups)[matrix.suite], "
                      "'expansions') && '!/wordpress/mu-plugins/hs-expansions/patches/cards/*.webp'", job)
        self.assertFalse(set(GROUPS) & {c for companions in GROUPS.values() for c in companions})

    def test_a_stand_is_kept_only_beside_others_on_a_disposable_runner(self):
        (self.checkout / ".artifacts/integration").mkdir(parents=True)
        (self.checkout / ".artifacts/integration/runtime.env").touch()
        for keep, runner, removed in (("1", "github-hosted", 0), ("1", "self-hosted", 1), ("1", "", 1), ("", "github-hosted", 1)):
            self.calls.write_text("")
            subprocess.run(["bash", self.checkout / "ops/integration/stop.sh"], check=True,
                           env={**self.env, "HS_KEEP_STAND": keep, "RUNNER_ENVIRONMENT": runner})
            self.assertEqual(removed, self.calls.read_text().count("down --volumes --remove-orphans"), (keep, runner))


if __name__ == "__main__":
    unittest.main()
