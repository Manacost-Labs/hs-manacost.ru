"""The Reader browser scripts run side by side in CI without losing one or hiding a failure."""
import os
from pathlib import Path
import re
import shlex
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
FOLDERS = ("cover-intent", "lightbox", "prerender-guards", "reader-ui")


def hosted_command():
    workflow = (ROOT / ".github/workflows/quality.yml").read_text()
    command, = re.findall(r"run: ops/ci/prepare-tools\.sh run (make reader-browser-test .*)", workflow)
    return shlex.split(command)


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


if __name__ == "__main__":
    unittest.main()
