"""The `check` job of quality.yml: what it does side by side must still all happen."""
import os
from pathlib import Path
import re
import runpy
import subprocess
import tempfile
import textwrap
import unittest

ROOT = Path(__file__).resolve().parents[1]
CARDS = "wordpress/mu-plugins/hs-expansions/patches/cards"
# Git settings of the surrounding job must not reach the test repositories.
ENV = {name: value for name, value in os.environ.items() if not name.startswith("GIT_")}


class CheckJobTests(unittest.TestCase):
    def setUp(self):
        quality = (ROOT / ".github/workflows/quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  check:\n", 1)[1]
        self.job = re.split(r"\n  (?=\S)", job, maxsplit=1)[0] + "\n"
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.temp = Path(temporary.name)

    def step(self, name):
        return re.split(r"\n      (?=\S)", self.job.split(f"      - name: {name}\n", 1)[1], maxsplit=1)[0] + "\n"

    def script(self, name):
        return textwrap.dedent(self.step(name).split("run: |\n", 1)[1])

    def test_everything_started_in_the_background_is_called_again_before_the_checks(self):
        started = re.findall(r"        run: (.+) >/dev/null 2>&1 &\n", self.job)
        self.assertEqual(2, len(started))
        names = re.findall(r"      - name: (.+)\n", self.job)
        finish = names[names.index("Check repository") - 2:names.index("Check repository")]
        self.assertEqual(sorted(started), sorted(re.search(r"        run: (.+)\n", self.step(name))[1] for name in finish))
        for command in started:
            # -o: a helper that Git leaves behind must not keep the lock.
            self.assertRegex(command, r'^flock -o "\$RUNNER_TEMP/[a-z-]+\.lock" ')
        for name in names:
            if name.startswith(("Start ", "Finish ")):
                self.assertIn("        if: needs.plan.outputs.focused != 'true'\n", self.step(name))

    def test_only_the_picture_download_sees_the_token(self):
        """Composer runs scripts that a pull request can change."""
        steps = [part for part in re.split(r"\n      (?=- )", self.job) if "github.token" in part]
        self.assertEqual(2, len(steps))
        for step in steps:
            self.assertRegex(step, r"\n        run: flock -o \S+ git .* sparse-checkout disable( >/dev/null 2>&1 &)?$")

    def test_patch_cards_arrive_although_the_first_fetch_fails(self):
        # The first checkout leaves out the patch cards and nothing else.
        patterns = re.findall(r" {12}\$\{\{ needs\.plan\.outputs\.focused != 'true' && '(.+)' \|\| '' \}\}\n", self.job)
        self.assertEqual(["/*", f"!/{CARDS}/"], patterns)
        origin, moved, work = self.temp / "origin", self.temp / "moved", self.temp / "work"

        def git(cwd, *args):
            return subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@t", *args], cwd=cwd, check=True,
                                  capture_output=True, text=True, env=ENV).stdout

        (origin / CARDS).mkdir(parents=True)
        for number in range(30):
            (origin / CARDS / f"{number}.webp").write_text(f"card {number}")
        (origin / "code.php").write_text("code")
        for command in (["init", "-q"], ["add", "."], ["commit", "-qm", "all"], ["config", "uploadpack.allowFilter", "true"]):
            git(origin, *command)
        git(self.temp, "clone", "-q", "--filter=blob:none", "--no-checkout", origin.as_uri(), "work")
        git(work, "sparse-checkout", "set", "--no-cone", *patterns)
        git(work, "checkout", "-q")
        self.assertEqual((True, False), ((work / "code.php").exists(), (work / CARDS).exists()))

        def fetch():
            command = re.search(r"        run: (.+)\n", self.step("Finish fetching the patch cards"))[1]
            return subprocess.Popen(["bash", "-c", command], cwd=work, stderr=subprocess.DEVNULL,
                                    env={**ENV, "RUNNER_TEMP": str(self.temp)})

        origin.rename(moved)
        self.assertNotEqual(0, fetch().wait(60))
        moved.rename(origin)
        self.assertEqual([0, 0], [call.wait(60) for call in (fetch(), fetch())])
        self.assertEqual(30, len(list((work / CARDS).iterdir())))
        self.assertEqual("", git(work, "status", "--porcelain"))

    def test_checks_never_start_without_nginx(self):
        nginx, calls = self.temp / "nginx", self.temp / "calls"
        script = self.script("Install isolated media routing test dependency").replace("/usr/sbin/nginx", str(nginx))
        sudo = self.temp / "sudo"
        sudo.write_text('#!/bin/sh\necho "$*" >>"$CALLS"\n[ -z "$REPAIRED" ] || ln -sf /bin/true "$NGINX"\n')
        sudo.chmod(0o755)
        for present, repaired, apt_calls, passes in ((True, "", 0, True), (False, "1", 2, True), (False, "", 2, False)):
            with self.subTest(present=present, repaired=repaired):
                calls.write_text("")
                nginx.unlink(missing_ok=True)
                if present:
                    nginx.symlink_to("/bin/true")
                result = subprocess.run(["bash", "-e", "-c", script], capture_output=True, text=True, env={
                    "PATH": f"{self.temp}:{os.environ['PATH']}", "CALLS": str(calls), "REPAIRED": repaired, "NGINX": str(nginx)})
                self.assertEqual(passes, result.returncode == 0, result.stderr)
                apt = [line for line in calls.read_text().splitlines() if line.startswith("apt-get ")]
                self.assertEqual(apt_calls, len(apt))

    def test_tools_match_what_later_steps_look_for(self):
        prefetched = set(re.findall(r"\d+\.\d+\.\d+", self.step("Prefetch the pinned Node.js")))
        self.assertEqual({re.search(r"node-version: '(.+)'\n", self.job)[1]}, prefetched)
        self.assertIn("          coverage: none\n", self.job)

    def test_node_is_unpacked_for_the_processor_of_the_machine(self):
        script = self.script("Prefetch the pinned Node.js") + "\nwait\n"
        sums = {}
        for machine, name in (("ARM64", "arm64"), ("X64", "x64")):
            with self.subTest(machine=machine), tempfile.TemporaryDirectory(dir=self.temp) as folder:
                cache, tools = Path(folder) / "cache", Path(folder) / "bin"
                for path in (cache, tools, Path(folder) / "node/bin"):
                    path.mkdir(parents=True)
                (Path(folder) / "node/bin/node").touch()
                subprocess.run(["tar", "czf", f"{folder}/node.tar.gz", "-C", folder, "node"], check=True)
                for tool, body in (("curl", f'cp {folder}/node.tar.gz node.tar.gz; echo "$*" >{folder}/url'),
                                   ("sha256sum", f"cat >{folder}/sum")):
                    (tools / tool).write_text(f"#!/bin/sh\n{body}\n")
                    (tools / tool).chmod(0o755)
                subprocess.run(["bash", "-e", "-c", script], check=True, timeout=30, env={
                    **ENV, "PATH": f"{tools}:{os.environ['PATH']}", "RUNNER_ARCH": machine, "RUNNER_TOOL_CACHE": str(cache)})
                # setup-node looks for this folder and this mark.
                self.assertTrue((cache / f"node/22.22.2/{name}/bin/node").is_file())
                self.assertTrue((cache / f"node/22.22.2/{name}.complete").is_file())
                self.assertIn(f"/node-v22.22.2-linux-{name}.tar.gz", (Path(folder) / "url").read_text())
                sums[name] = (Path(folder) / "sum").read_text().split()[0]
        self.assertEqual(2, len(set(sums.values())))

    def test_longest_modules_start_first_and_none_is_lost(self):
        runner = runpy.run_path(str(ROOT / "ops/ci/run-tests.py"))
        names = {path.name for path in (ROOT / "tests").glob("test_*.py")}
        order = runner["order"](names)
        self.assertEqual(list(runner["FIRST"]), order[:len(runner["FIRST"])], "a listed module is missing")
        self.assertEqual(sorted(names), sorted(order))


if __name__ == "__main__":
    unittest.main()
