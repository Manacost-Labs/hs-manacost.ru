"""The Reader browser scripts run side by side in CI without losing one or hiding a failure."""
import os
from pathlib import Path
import re
import shlex
import subprocess
import tempfile
import textwrap
import unittest

ROOT = Path(__file__).resolve().parents[1]
FOLDERS = ("cover-intent", "lightbox", "prerender-guards", "reader-ui")


WORKFLOW = (ROOT / ".github/workflows/quality.yml").read_text()


def hosted_command():
    command, = re.findall(r"run: ops/ci/prepare-tools\.sh run (make reader-browser-test .*)", WORKFLOW)
    return shlex.split(command)


def step(name):
    return WORKFLOW.split(f"      - name: {name}\n", 1)[1].split("\n      - ", 1)[0]


class ReaderBrowserSuiteTests(unittest.TestCase):
    def test_every_script_that_opens_a_browser_belongs_to_the_suite(self):
        scripts = [str(path.relative_to(ROOT)) for folder in FOLDERS for path in (ROOT / "tests" / folder).glob("*.mjs")
                   if "launchFixtureBrowser(" in path.read_text()]
        scripts += ["tests/support/first-paint-check.mjs", "tests/support/fixture-network.mjs"]
        plan = subprocess.check_output(["make", "-n", "reader-browser-test"], cwd=ROOT, text=True,
                                       env={"PATH": os.environ["PATH"], "GITHUB_ACTIONS": "true"})
        self.assertCountEqual([f"node {script}" for script in scripts], plan.splitlines())

    def test_hosted_run_finishes_every_script_and_reports_the_failed_one(self):
        command = hosted_command()
        self.assertIn("--jobs=4", command)
        own = subprocess.check_output(["nice"], text=True).strip()
        with tempfile.TemporaryDirectory() as temporary:
            node = Path(temporary) / "node"
            node.write_text('#!/bin/sh\necho "ran $1 at $(nice)"\n[ "$1" != "$FAILING" ]\n')
            node.chmod(0o755)
            env = {"PATH": f"{temporary}:{os.environ['PATH']}", "GITHUB_ACTIONS": "true"}
            for failing in ("", "tests/reader-ui/browser.mjs", "tests/reader-ui/header-session-browser.mjs"):
                with self.subTest(failing=failing):
                    result = subprocess.run(command, cwd=ROOT, env={**env, "FAILING": failing},
                                            capture_output=True, text=True, timeout=30)
                    self.assertEqual(bool(failing), bool(result.returncode), result.stderr)
                    priority = dict(re.findall(r"^ran (\S+) at (\d+)$", result.stdout, re.M))
                    self.assertEqual(12, len(priority), "one failure must not hide the others")
                    if own != "19":  # The lowest priority: nothing can yield to it.
                        self.assertEqual(["tests/lightbox/browser.mjs"], [script for script in priority if priority[script] == own],
                                         "frames are judged only in the script that the others yield to")
                    self.assertIn(failing, result.stderr)

    def test_the_analytics_check_beside_the_scripts_hands_over_its_log_and_result(self):
        start, finish = (step(name) for name in ("Start the analytics check",
                                                 "Check analytics with intercepted pageviews in Chromium"))
        # A failed script must not hide this check.
        self.assertIn("&& !cancelled() && steps.analytics.outcome == 'success'\n", finish)
        self.assertIn("        id: analytics\n", start)
        with tempfile.TemporaryDirectory() as temporary:
            tool = Path(temporary) / "ops/ci/prepare-tools.sh"
            tool.parent.mkdir(parents=True)
            tool.write_text('#!/bin/sh\necho "asked to $*"\nsleep 1\necho "the reason" >&2\nexit "$RESULT"\n')
            tool.chmod(0o755)
            env = {"PATH": os.environ["PATH"], "RUNNER_TEMP": temporary}
            for expected in (0, 7):
                with self.subTest(result=expected):
                    codes, output = [], ""
                    for script in (start, finish):
                        # This is how GitHub runs a step.
                        result = subprocess.run(["bash", "-e", "-c", textwrap.dedent(script.split("run: |\n", 1)[1])],
                                                cwd=temporary, env={**env, "RESULT": str(expected)},
                                                capture_output=True, text=True, timeout=30)
                        codes.append(result.returncode)
                        output += result.stdout + result.stderr
                    self.assertEqual([0, expected], codes, output)
                    self.assertEqual("asked to run ./ops/smoke-check.sh ci\nthe reason\n", output)

    def test_the_analytics_check_yields_with_and_without_the_prepared_image(self):
        with tempfile.TemporaryDirectory() as temporary:
            docker = Path(temporary) / "docker"
            docker.write_text('#!/bin/sh\necho "docker $*"\n')
            docker.chmod(0o755)
            env = {"PATH": f"{temporary}:{os.environ['PATH']}"}

            def run(*command, **more):
                return subprocess.check_output(["bash", str(ROOT / "ops/ci/prepare-tools.sh"), "run", *command],
                                               cwd=temporary, env={**env, **more}, text=True)

            check = Path(temporary) / "ops/smoke-check.sh"
            check.parent.mkdir()
            check.write_text('#!/bin/sh\necho "$1 at $(nice)"\n')
            check.chmod(0o755)
            self.assertEqual("ci at 19\n", run("./ops/smoke-check.sh", "ci"))
            self.assertIn(" --cpu-shares=2 ", run("./ops/smoke-check.sh", "ci", READER_IMAGE="image"))
            own = subprocess.check_output(["nice"], text=True)
            self.assertEqual(own, run("nice"))
            self.assertIn(" --network none ", run("nice", READER_IMAGE="image"))


if __name__ == "__main__":
    unittest.main()
