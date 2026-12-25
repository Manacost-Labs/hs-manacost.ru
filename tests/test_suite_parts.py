"""Browser parts of one suite: how they run together, their limits, and that none is forgotten."""
import json
import os
import re
import subprocess
import tempfile
import time
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class RunPartsTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.directory = Path(tmp.name)

    def run_parts(self, jobs=None, **parts):
        for name, body in parts.items():
            (self.directory / f"{name}.mjs").write_text("import { existsSync, appendFileSync } from 'node:fs';\n" + body)
        env = {key: value for key, value in os.environ.items() if key != "HS_BROWSER_JOBS"}
        if jobs is not None:
            env["HS_BROWSER_JOBS"] = jobs
        return subprocess.run(["node", str(ROOT / "tests/support/run-parts.mjs"), *(f"{name}.mjs" for name in parts)],
                              cwd=self.directory, env=env, capture_output=True, text=True, timeout=60)

    def test_parts_run_together_and_the_log_keeps_their_order(self):
        # The first part can only end after the second one, so they must run at the same time.
        result = self.run_parts(
            "2",
            first="console.log('first starts');\n"
                  "for (let i = 0; i < 200 && !existsSync('second-done'); i++) await new Promise(r => setTimeout(r, 50));\n"
                  "if (!existsSync('second-done')) process.exit(3);\nconsole.log('first ends');",
            second="console.log('second');\nappendFileSync('second-done', '');",
        )
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        said = [line for line in result.stdout.splitlines() if not line.startswith(("==", "2 parts"))]
        self.assertEqual(["first starts", "first ends", "second"], said)
        self.assertRegex(result.stdout, r"== second\.mjs passed in \d+\.\d s\n2 parts, 2 at once")

    def test_one_part_at_a_time_without_the_setting(self):
        body = ("appendFileSync('order', 'start ');\nawait new Promise(r => setTimeout(r, 100));\n"
                "appendFileSync('order', 'end ');")
        self.assertEqual(0, self.run_parts(one=body, two=body, three=body).returncode)
        self.assertEqual("start end " * 3, (self.directory / "order").read_text())

    def test_a_failed_part_fails_the_suite_and_the_others_still_run(self):
        for jobs in ("1", "3"):
            with self.subTest(jobs=jobs):
                result = self.run_parts(jobs, wrong="console.error('the reason');\nprocess.exit(3);",
                                        killed="process.kill(process.pid, 'SIGKILL');", good="console.log('good ran');")
                self.assertEqual(1, result.returncode)
                self.assertIn("the reason", result.stdout)
                self.assertIn("== wrong.mjs failed with code 3 in", result.stdout)
                self.assertIn("== killed.mjs failed with SIGKILL in", result.stdout)
                self.assertIn("good ran", result.stdout)
                self.assertEqual("Failed: wrong.mjs, killed.mjs\n", result.stderr)

    def test_a_wrong_setting_or_an_empty_list_is_an_error(self):
        for jobs in ("0", "9", "two", "1 2"):
            self.assertNotEqual(0, self.run_parts(jobs, part="").returncode, jobs)
        self.assertNotEqual(0, self.run_parts("1").returncode)


class BrowserLimitsTests(unittest.TestCase):
    def limits(self, cpus=4, usual="1 1", **env):
        script = f"nproc() {{ echo {cpus}; }}" + """
            source "$1"
            compose() { [[ "$*" == 'ps -q wordpress database' ]] && printf 'wordpress-id\\ndatabase-id\\n'; }
            docker() { echo "docker $*" >&2; }
            compose=(compose) docker_command=(docker)
            integration_browsers $2
            echo "${browser_limits[@]}"
        """
        clean = {key: value for key, value in os.environ.items() if key not in ("HS_BROWSER_JOBS", "HS_TIME_BUDGETS")}
        return subprocess.run(["bash", "-euo", "pipefail", "-c", script, "-", str(ROOT / "ops/integration/scope.sh"), usual],
                              env=clean | env, capture_output=True, text=True)

    def test_one_part_keeps_the_limits_and_the_stand(self):
        result = self.limits()
        self.assertEqual("--cpus=1 --memory=1g --pids-limit=256 -e HS_BROWSER_JOBS=1\n", result.stdout)
        self.assertEqual("", result.stderr)
        # Some suites always had more, and keep it.
        self.assertEqual("--cpus=2 --memory=3g --pids-limit=512 -e HS_BROWSER_JOBS=1\n", self.limits(usual="2 3").stdout)

    def test_parts_at_once_get_their_share_and_so_does_the_stand(self):
        result = self.limits(HS_BROWSER_JOBS="4", HS_TIME_BUDGETS="report")
        self.assertEqual("--cpus=4 --memory=4g --pids-limit=1024 -e HS_BROWSER_JOBS=4\n", result.stdout)
        self.assertEqual("docker update --cpus 4 --memory 2g --memory-swap 2g wordpress-id database-id\n", result.stderr)

    def test_no_more_parts_than_processors(self):
        # Private repositories get two. Docker refuses a larger quota.
        result = self.limits(cpus=2, HS_BROWSER_JOBS="4", HS_TIME_BUDGETS="report")
        self.assertEqual("--cpus=2 --memory=2g --pids-limit=512 -e HS_BROWSER_JOBS=2\n", result.stdout)
        self.assertIn("--cpus 2 ", result.stderr)

    def test_parts_never_run_together_where_time_is_judged(self):
        for budgets in ({}, {"HS_TIME_BUDGETS": "enforce"}, {"HS_TIME_BUDGETS": ""}):
            result = self.limits(HS_BROWSER_JOBS="4", **budgets)
            self.assertEqual((2, ""), (result.returncode, result.stdout), budgets)
            self.assertIn("HS_TIME_BUDGETS=report", result.stderr)
        self.assertEqual(2, self.limits(HS_BROWSER_JOBS="0", HS_TIME_BUDGETS="report").returncode)

    def test_every_sample_is_taken_where_time_is_judged(self):
        for script in ("ops/integration/api-gallery.sh", "tests/editor-ai/run.sh"):
            choice = re.search(r"^(?:pause=\d+ )?samples=\d+\nif .+; fi$", (ROOT / script).read_text(), re.M)[0]
            for budgets, samples in (({}, "5"), ({"HS_TIME_BUDGETS": "enforce"}, "5"), ({"HS_TIME_BUDGETS": "report"}, "2")):
                with self.subTest(script=script, **budgets):
                    result = subprocess.run(["bash", "-euc", choice + "\necho $samples"], env=budgets, capture_output=True, text=True)
                    self.assertEqual(f"{samples}\n", result.stdout, result.stderr)

    def test_every_browser_of_a_ci_suite_shares_the_processors_of_its_job(self):
        """A container with one CPU doubled the time of a suite while three others were idle."""
        suites = set(re.findall(r"ops/integration/([\w-]+)\.sh", (ROOT / ".github/workflows/quality.yml").read_text()))
        self.assertGreater(len(suites), 20)
        for path in (*(ROOT / f"ops/integration/{suite}.sh" for suite in sorted(suites)), ROOT / "tests/editor-ai/run.sh"):
            for line in re.sub(r"\\\n\s*", " ", path.read_text()).splitlines():
                if "--ipc=host" in line:
                    with self.subTest(suite=path.stem, script=line.split()[-1]):
                        # Scripts that measure time keep the processors of the old measurements.
                        self.assertRegex(line, r'"\$\{(browser_limits|budgets)\[@\]\}"|-e HS_TIME_BUDGETS |-e HS_EDITOR_AI_PERF_PHASE=')

    def test_reports_of_the_parts_become_one(self):
        with tempfile.TemporaryDirectory() as directory:
            for name, report in (("first", {"checks": ["a"], "widths": {"390": 1}, "slowest": 5}),
                                 ("second", {"checks": ["b", "c"], "widths": {"1440": 2}, "errors": []})):
                (Path(directory) / f"report-{name}.json").write_text(json.dumps(report))
            subprocess.run(["bash", "-euo", "pipefail", "-c", 'source "$1"; integration_join_reports "$2"', "-",
                            str(ROOT / "ops/integration/scope.sh"), directory], check=True)
            self.assertEqual({"checks": ["a", "b", "c"], "widths": {"390": 1, "1440": 2}, "slowest": 5, "errors": []},
                             json.loads((Path(directory) / "report.json").read_text()))

    def test_the_workflow_asks_for_parts_at_once_only_where_time_is_recorded(self):
        job = (ROOT / ".github/workflows/quality.yml").read_text().split("\n  wordpress-integration:\n", 1)[1]
        settings = dict(re.findall(r"^      (HS_\w+): \$\{\{ (.+) \}\}$", job.split("    steps:", 1)[0], re.M))
        judged = "(github.event_name == 'schedule' || github.event_name == 'workflow_dispatch')"
        self.assertEqual(f"{judged} && 'enforce' || 'report'", settings["HS_TIME_BUDGETS"])
        self.assertEqual(f"{judged} && '1' || '4'", settings["HS_BROWSER_JOBS"])


class AsideTests(unittest.TestCase):
    def script(self, jobs, end="say(await phone());", part="say('part'); return 'done';"):
        body = f"""
            import {{ aside }} from '{ROOT / "ops/performance/side-by-side.mjs"}';
            const said = [];
            const say = text => said.push(text);
            process.on('exit', () => console.log(said.join(' ')));
            const phone = aside(async () => {{ {part} }});
            say('main');
            await new Promise(done => setTimeout(done, 20));
            say('later');
            {end}
        """
        return subprocess.run(["node", "--input-type=module"], input=body, env=os.environ | {"HS_BROWSER_JOBS": jobs},
                              capture_output=True, text=True, timeout=20)

    def test_a_part_starts_at_once_only_next_to_free_processors(self):
        self.assertEqual("part main later done\n", self.script("4").stdout)
        for jobs in ("1", ""):
            self.assertEqual("main later part done\n", self.script(jobs).stdout, jobs)

    def test_a_failed_part_fails_the_script(self):
        for jobs in ("1", "4"):
            result = self.script(jobs, part="throw new Error('wrong card');")
            self.assertEqual(1, result.returncode, jobs)
            self.assertIn("Error: wrong card", result.stderr)
            self.assertNotIn("done", result.stdout)

    def test_every_part_is_awaited(self):
        """Without its end a part would never run where parts take turns, and could be cut off elsewhere."""
        found = 0
        for path in sorted((ROOT / "tests").rglob("*.mjs")):
            text = path.read_text()
            for name in re.findall(r"^\s*(?:const (\w+) = )?aside\(", text, re.M):
                with self.subTest(script=path.name, part=name):
                    self.assertEqual(1, len(re.findall(rf"\bawait {name or '-'}\(\)", text)))
                    found += 1
        self.assertGreater(found, 5)


class OneLoginTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.directory = Path(tmp.name)

    def start(self, body):
        script = f"""
            import {{ appendFileSync }} from 'node:fs';
            import {{ setTimeout as delay }} from 'node:timers/promises';
            import {{ oneLoginAtATime }} from '{ROOT / "tests/support/one-login.mjs"}';
            const say = text => appendFileSync('{self.directory / "log"}', text);
            {body}
        """
        return subprocess.Popen(["node", "--input-type=module", "-e", script],
                                env=os.environ | {"TMPDIR": str(self.directory)}, stderr=subprocess.PIPE, text=True)

    def test_scripts_log_in_one_after_another(self):
        logins = [self.start("for (let i = 0; i < 3; i++) await oneLoginAtATime("
                             "async () => { say('in '); await delay(40); say('out '); });") for _ in range(4)]
        for login in logins:
            self.assertEqual("", login.communicate(timeout=60)[1])
        self.assertEqual("in out " * 12, (self.directory / "log").read_text())

    def test_a_failed_login_frees_the_turn_and_a_dead_one_does_not_hold_it(self):
        failed = self.start("await oneLoginAtATime(async () => { throw new Error('wrong password'); }).catch(error => say(error.message));\n"
                            "await oneLoginAtATime(async () => say(', next'));")
        self.assertEqual("", failed.communicate(timeout=60)[1])
        self.assertEqual("wrong password, next", (self.directory / "log").read_text())
        # Left by a script that was killed a minute ago.
        turn = self.directory / "hs-wordpress-login"
        turn.mkdir()
        os.utime(turn, (time.time() - 60,) * 2)
        self.assertEqual("", self.start("await oneLoginAtATime(async () => say('.'));").communicate(timeout=20)[1])
        self.assertEqual("wrong password, next.", (self.directory / "log").read_text())

    def test_visual_specs_share_one_login_that_skips_the_dashboard(self):
        """Every worker signs in as the same user, and leaving a dashboard that still loads crashes WebKit."""
        specs = {path.name: path.read_text() for path in (ROOT / "tests/visual").glob("*.ts")}
        self.assertEqual(["login.ts"], [name for name, text in specs.items() if "wp-login.php" in text])
        self.assertIn("oneLoginAtATime(", specs["login.ts"])
        self.assertIn("'/wp-admin/admin-ajax.php?action=logged-in'", specs["login.ts"])


def split_suites():
    """Every suite that runs in parts: its shell script, the scripts it starts and all scripts next to them."""
    for path in (*sorted((ROOT / "ops/integration").glob("*.sh")), ROOT / "tests/editor-ai/run.sh"):
        source = "\n".join(line.split("# ")[0] for line in path.read_text().splitlines())
        if "tests/support/run-parts.mjs" not in source:
            continue
        # The shell opens tests/<suite>/{a,b}.mjs, the way a suite lists its parts.
        words = re.findall(r"tests/[\w./{},-]+\.mjs", source)
        started = set(subprocess.run(["bash", "-c", "printf '%s\\n' " + " ".join(words)], check=True,
                                     capture_output=True, text=True).stdout.split())
        for folder in {Path(script).parent for script in started} - {Path("tests/support")}:
            yield path.stem, started, {file: file.read_text() for file in (ROOT / folder).glob("*.mjs")}


class SplitSuiteTests(unittest.TestCase):
    def test_no_script_of_a_split_suite_is_forgotten(self):
        suites = list(split_suites())
        for suite, started, scripts in suites:
            imported = {(file.parent / name).resolve() for file, text in scripts.items()
                        for name in re.findall(r"""(?:from|import)\s*\(?['"](\.[^'"]+)['"]""", text)}
            for file in scripts:
                with self.subTest(suite=suite, script=file.name):
                    self.assertTrue(str(file.relative_to(ROOT)) in started or file in imported)
        self.assertGreater(len(suites), 0)

    def test_two_machines_run_every_part_of_the_library_once(self):
        source = (ROOT / "ops/integration/card-library.sh").read_text()
        choice = re.search(r"^mode=.+?^esac$.+?^shard=.+?^esac$", source, re.M | re.S)[0]

        def parts(shard, mode="--functional"):
            result = subprocess.run(["bash", "-euc", choice + '\nprintf "%s\\n" "${parts[@]}"', "-", mode],
                                    env=os.environ | {"LIBRARY_SHARD": shard}, capture_output=True, text=True)
            self.assertIn(result.returncode, (0, 2), result.stderr)
            return result.stdout.split()

        whole = parts("")
        self.assertEqual(whole, parts("", "--all"))
        self.assertCountEqual(whole, parts("1/2") + parts("2/2"))
        # The audit runs in the first half and reads what its parts have saved.
        audited = re.search(r"^for name in (.+); do$", source, re.M)[1].split()
        saved = re.findall(r"await save\(\w+, '([\w-]+)'\)", "".join((ROOT / part).read_text() for part in parts("1/2")))
        self.assertCountEqual(audited, saved)
        for shard, mode in (("1/2", "--all"), ("2/2", "--perf"), ("1/3", "--functional"), ("2", "--functional")):
            self.assertEqual([], parts(shard, mode), (shard, mode))

    def test_two_machines_run_every_part_of_the_shortcode_gallery_once(self):
        source = (ROOT / "ops/integration/shortcodes-gallery.sh").read_text()
        choice = re.search(r"^case .+?^esac$", source, re.M | re.S)[0]

        def parts(shard):
            result = subprocess.run(["bash", "-euc", choice + '\nprintf "%s\\n" "${parts[@]}"'],
                                    env=os.environ | {"GALLERY_SHARD": shard}, capture_output=True, text=True)
            self.assertIn(result.returncode, (0, 2), result.stderr)
            return result.stdout.split()

        self.assertEqual(2, len(parts("")))
        self.assertCountEqual(parts(""), parts("1/2") + parts("2/2"))
        self.assertEqual([[], []], [parts("1/3"), parts("2")])
        # Alone on its stand the sweep takes the tab of the other part too.
        self.assertIn(" -e GALLERY_SHARD ", source)

    def test_logins_wait_until_wordpress_moves_the_focus(self):
        """It goes to the name 200 ms after the page opens. On a busy machine the password was typed there."""
        for suite, _, scripts in split_suites():
            for file, text in scripts.items():
                for form in re.finditer(r"#user_login'\)\.fill\(", text):
                    with self.subTest(suite=suite, script=file.name):
                        self.assertRegex(text[:form.start()], r"activeElement\?\.id\s*===\s*'user_login'")

    def test_buttons_over_a_selection_are_pressed_with_the_guard(self):
        """Next to other parts the page moves late, and WordPress then keeps that toolbar hidden for good."""
        for path in sorted((ROOT / "tests/editor-toolbar").glob("*.mjs")):
            with self.subTest(script=path.name):
                self.assertNotRegex(path.read_text(), r"\bbar\b.*\.click\(")


if __name__ == "__main__":
    unittest.main()
