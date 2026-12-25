"""The `check` job of quality.yml: what it does side by side must still all happen."""
import json
import os
from pathlib import Path
import re
import runpy
import shutil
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

    def step(self, name, job=None):
        job = job or self.job
        return re.split(r"\n      (?=\S)", job.split(f"      - name: {name}\n", 1)[1], maxsplit=1)[0] + "\n"

    def script(self, name, job=None):
        return textwrap.dedent(self.step(name, job).split("run: |\n", 1)[1])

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

    def test_a_pull_request_repeats_the_checks_of_a_separate_service_only_when_it_touches_it(self):
        script = self.script("Select the separate services to check")
        self.assertIn("          SKIP: ${{ steps.services.outputs.skip }}\n", self.step("Check repository"))
        both = "web-v2-check articles-mcp-test"
        for changed, expected in (
            ("wordpress/plugin.php", both), ("services/web-v2/src/lib/a.ts", "articles-mcp-test"),
            ("services/articles-mcp/store.js", "web-v2-check"), ("services/reader/core.js", "web-v2-check"),
            ("Makefile", ""), (".github/workflows/quality.yml", ""), ("ops/ci/npm-audit.py", ""),
        ):
            with self.subTest(changed=changed), tempfile.TemporaryDirectory(dir=self.temp) as folder:
                def git(*args):
                    subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@t", *args], cwd=folder, check=True,
                                   capture_output=True, env=ENV)

                def skipped(event="pull_request", base="main"):
                    output = Path(folder) / ".git/output"
                    output.write_text("")
                    subprocess.run(["bash", "-e", "-c", script], cwd=folder, check=True, capture_output=True, env={
                        **ENV, "GITHUB_EVENT_NAME": event, "GITHUB_BASE_REF": base, "GITHUB_OUTPUT": str(output)})
                    return output.read_text()

                git("init", "-q")
                git("commit", "-q", "--allow-empty", "-m", "first")
                # A clone that lacks the compared commit cannot tell, so nothing is left out.
                self.assertEqual("skip=\n", skipped())
                (Path(folder) / changed).parent.mkdir(parents=True, exist_ok=True)
                (Path(folder) / changed).write_text("change")
                git("add", ".")
                git("commit", "-q", "-m", "change")
                self.assertEqual(f"skip={expected}\n", skipped())
                for event, base in (("push", ""), ("schedule", ""), ("merge_group", "main"), ("pull_request", "feature")):
                    self.assertEqual("skip=\n", skipped(event, base), event)

    def test_the_checks_of_a_separate_service_read_nothing_that_the_selection_ignores(self):
        script = self.script("Select the separate services to check")
        makefile = (ROOT / "Makefile").read_text(encoding="utf-8")
        shared = re.search(r'-- (.+) "\$@"; \}\n', script)[1].split()
        for target, service in (("web-v2-check", "services/web-v2"), ("articles-mcp-test", "services/articles-mcp")):
            compared = re.search(rf"if same (.+); then skip\+=\({target}\)", script)[1].split()
            self.assertIn(service, compared)
            recipe = re.search(rf"^{target}:\n((?:\t.*\n)+)", makefile, re.M)[1]
            self.assertEqual({service}, set(re.findall(r"services/[a-z0-9-]+", recipe)))
            self.assertLessEqual(set(re.findall(r"\b(?:ops|tests|config|wordpress)/\S*", recipe)), set(shared))
            # The tests of a service import its neighbours. The tests of those neighbours do not run here.
            listed = [f"{service}/*", *(f"{folder}/*" for folder in compared if folder != service)]
            files = subprocess.check_output(["git", "ls-files", *listed], cwd=ROOT, text=True, env=ENV).splitlines()
            files = [ROOT / name for name in files if name.endswith((".css", ".js", ".json", ".mjs", ".ts", ".tsx"))
                     and (name.startswith(f"{service}/") or "/test/" not in name)]
            self.assertTrue({folder for folder in compared if folder.startswith("services/")}
                            <= {"/".join(path.relative_to(ROOT).parts[:2]) for path in files})
            for path in files:
                text = path.read_text(encoding="utf-8")
                # join(folder, "..", "..", "x") names a path too.
                for source in (text, re.sub(r"""['"`]\s*,\s*['"`]""", "/", text)):
                    for name in re.findall(r"""['"`](\.\.?(?:/[^'"`\s]*)?)['"`]""", source):
                        target_path = Path(os.path.normpath(path.parent / name)).relative_to(ROOT).as_posix()
                        self.assertTrue(any(f"{target_path}/".startswith(f"{folder}/") for folder in compared), f"{path}: {name}")

    def test_a_skipped_service_still_learns_of_new_advisories(self):
        step = self.step("Check the advisories of the services that are not repeated")
        self.assertIn("        if: steps.services.outputs.skip != ''\n", step)
        self.assertIn("        run: python3 -B ops/ci/npm-audit.py services/web-v2 services/articles-mcp\n", step)
        self.assertNotIn("continue-on-error", step)
        names = re.findall(r"      - name: (.+)\n", self.job)
        self.assertLess(names.index("Select the separate services to check"), names.index("Check the advisories of the services that are not repeated"))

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

    def test_the_release_recheck_of_main_works_on_the_checkout_of_the_plan_job(self):
        """The plan job has a few folders. A test that reads one more passes in this job and stops every release."""
        plan = (ROOT / ".github/workflows/quality.yml").read_text(encoding="utf-8").split("\n  plan:\n", 1)[1]
        plan = re.split(r"\n  (?=\S)", plan, maxsplit=1)[0] + "\n"
        folders = json.loads(re.search(r"sparse-checkout: .*fromJSON\('(.+)'\)", plan)[1]).split("\n")
        self.assertIn("tests", folders)
        work = self.temp / "work"

        def git(*args, cwd=work):
            return subprocess.run(["git", *args], cwd=cwd, check=True, capture_output=True, text=True, env=ENV).stdout

        git("clone", "--shared", "--no-checkout", str(ROOT), str(work), cwd=ROOT)
        git("sparse-checkout", "set", *folders)
        git("checkout", "HEAD")
        self.assertFalse((work / "wordpress").exists())
        # Judge the files of this checkout, not only its last commit.
        changed = git("diff", "--name-only", "--no-renames", "-z", "HEAD", cwd=ROOT)
        changed += git("ls-files", "-z", "--others", "--exclude-standard", cwd=ROOT)
        for path in changed.split("\0")[:-1]:
            if path.split("/")[0] in {*folders, "Makefile"}:
                (work / path).unlink(missing_ok=True)
                if (ROOT / path).is_file():
                    (work / path).parent.mkdir(parents=True, exist_ok=True)
                    shutil.copy(ROOT / path, work / path)
        step = self.step("Recheck release controls", plan)
        self.assertIn("        if: steps.plan.outputs.reuse == 'true'\n", step)
        self.assertNotIn("continue-on-error", step)
        recheck = self.script("Recheck release controls", plan)
        self.assertEqual("python3 ops/ci/run-tests.py test_quality_plan.py test_release_pipeline_speed.py test_release_queue.py",
                         recheck.rstrip().splitlines()[-1])
        # GitHub sometimes stops sending the files. Here the download that gives up after 20 seconds always fails.
        tried, shim = self.temp / "tried", self.temp / "bin/git"
        shim.parent.mkdir()
        shim.write_text(f'''#!/bin/sh
case "$*" in *" http.lowSpeedLimit=5000000 -c http.lowSpeedTime=20 sparse-checkout add "*) touch {tried}; exit 128 ;; esac
exec {shutil.which("git")} "$@"
''')
        shim.chmod(0o755)
        result = subprocess.run(["bash", "-e", "-c", recheck], cwd=work, capture_output=True, text=True,
                                env=ENV | {"PATH": f"{shim.parent}:{ENV['PATH']}"})
        self.assertTrue(tried.exists())
        self.assertEqual(0, result.returncode, result.stdout[-6000:] + result.stderr[-2000:])
        self.assertRegex(result.stdout, r"\nRan \d{2,} tests in 3 modules, ")

    def test_longest_modules_start_first_and_none_is_lost(self):
        runner = runpy.run_path(str(ROOT / "ops/ci/run-tests.py"))
        names = {path.name for path in (ROOT / "tests").glob("test_*.py")}
        order = runner["order"](names)
        self.assertEqual(list(runner["FIRST"]), order[:len(runner["FIRST"])], "a listed module is missing")
        self.assertEqual(sorted(names), sorted(order))


if __name__ == "__main__":
    unittest.main()
