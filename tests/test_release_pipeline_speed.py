import json
import os
import re
import runpy
import shutil
import subprocess
import sys
import tempfile
import textwrap
import unittest
from pathlib import Path

from ops.ci.quality_plan import GALLERY, LIBRARY, SUITES, SUITE_STEPS, batches


ROOT = Path(__file__).resolve().parents[1]
WORKFLOWS = ROOT / ".github/workflows"
SHA = "a" * 40
NEWER = "b" * 40
OLDER = "c" * 40

# Runs an inline `actions/github-script` body against a recorded GitHub API.
HARNESS = r"""
const scenario = JSON.parse(process.argv[1]);
const calls = { compare: [], notice: [], failed: [], outputs: {} };
const list = ({ environment, ref }) => (scenario.deployments[environment] || [])
  .filter((deployment) => ref === undefined || deployment.ref === ref);
const listDeployments = async (params) => ({ data: list(params) });
const github = { rest: {
  repos: {
    getCommit: async () => ({ data: {sha: scenario.env.MAIN_SHA} }),
    listDeployments,
    compareCommitsWithBasehead: async ({ basehead }) => {
      calls.compare.push(basehead);
      const [base, head] = basehead.split('...');
      const fallback = base === head ? 'identical' : 'diverged';
      return { data: { status: scenario.compare[basehead] || fallback } };
    },
    listDeploymentStatuses: async ({ deployment_id }) => ({
      data: (scenario.statuses[deployment_id] || []).map((state) => ({ state })),
    }),
  },
  actions: {
    listWorkflowRuns: async () => ({ data: { workflow_runs: scenario.workflowRuns } }),
    listWorkflowRunArtifacts: async () => {
      const mode = scenario.env.PACKAGE;
      const name = 'reader-' + scenario.env.REQUESTED_SHA + '-' + 'd'.repeat(mode === 'invalid' ? 63 : 64);
      const artifact = { name, expired: mode === 'expired' };
      return {data: {artifacts: mode === 'missing' ? [] : mode === 'duplicate' ? [artifact, artifact] : [artifact]}};
    },
  },
} };
github.paginate = async (method, params) => (await method(params)).data;
github.paginate.iterator = async function* (method, params) {
  const all = (await method(params)).data;
  for (let start = 0; start < all.length; start += params.per_page) {
    yield { data: all.slice(start, start + params.per_page) };
  }
};
const context = { repo: { owner: 'Manacost-Labs', repo: 'hs-manacost.ru' } };
const core = {
  notice: (message) => calls.notice.push(message),
  setFailed: (message) => calls.failed.push(message),
  setOutput: (name, value) => { calls.outputs[name] = value; },
};
Object.assign(process.env, scenario.env);
const body = require('fs').readFileSync(0, 'utf8');
const AsyncFunction = Object.getPrototypeOf(async () => {}).constructor;
new AsyncFunction('github', 'context', 'core', body)(github, context, core)
  .catch((error) => { calls.failed.push(String(error.message || error)); })
  .then(() => process.stdout.write(JSON.stringify(calls)));
"""


def workflow_step(workflow: str, name: str) -> str:
    return workflow.split(f"      - name: {name}\n", 1)[1].split("\n      - ", 1)[0]


def step_script(filename: str, name: str) -> str:
    workflow = (WORKFLOWS / filename).read_text(encoding="utf-8")
    step = workflow_step(workflow, name)
    block = []
    for line in step.split("          script: |\n", 1)[1].splitlines():
        if line.strip() and not line.startswith(" " * 12):
            break  # The literal block ends at the first less-indented line.
        block.append(line)
    return textwrap.dedent("\n".join(block))


def run_script(script: str, env: dict, deployments=None, compare=None, statuses=None, workflow_runs=None):
    scenario = {
        "env": env,
        "deployments": deployments or {},
        "compare": compare or {},
        "statuses": statuses or {},
        "workflowRuns": workflow_runs or [],
    }
    result = subprocess.run(
        ["node", "-e", HARNESS, json.dumps(scenario)],
        input=script,
        capture_output=True,
        text=True,
        check=True,
        cwd=ROOT,
    )
    return json.loads(result.stdout)


def record(identifier, sha, created_at, ref=None, automatic=None):
    deployment = {"id": identifier, "ref": ref or sha, "sha": sha, "created_at": created_at}
    if automatic is not None:
        deployment["payload"] = {"automatic": automatic}
    return deployment


def promote(
    production,
    compare=None,
    automatic=True,
    started_at="2026-12-01T10:00:00Z",
    statuses=None,
    auto_promote="", quality=None, main=SHA, package="valid", downloaded=None,
):
    run = dict(id=45, run_attempt=1, head_sha=SHA, event="push", head_branch="main",
               head_repository={"full_name": "Manacost-Labs/hs-manacost.ru"},
               status="completed", conclusion="success", created_at=started_at,
               path=".github/workflows/quality.yml")
    run.update(quality or {})
    all_statuses = {}
    all_statuses.update({str(item["id"]): ["success"] for item in production})
    all_statuses.update(statuses or {})
    return run_script(
        step_script("promote-production.yml", "Require successful main Quality for the exact commit"),
        {
            "REQUESTED_SHA": SHA, "MAIN_SHA": main, "QUALITY_RUN": "45", "QUALITY_ATTEMPT": "1",
            "PACKAGE": package, "AUTOMATIC": "true" if automatic else "false",
            "AUTO_PROMOTE": auto_promote, **(downloaded or {}),
        },
        deployments={"production": production}, workflow_runs=[run],
        compare=compare,
        statuses=all_statuses,
    )


class AutomaticPromotionGateTests(unittest.TestCase):
    def test_only_successful_quality_for_exact_main_push_is_eligible(self):
        for wrong in [dict(head_sha=OLDER), dict(conclusion="failure"), dict(event="pull_request"),
                      dict(status="in_progress"), dict(head_branch="dev"), dict(id=46),
                      dict(path="other.yml"), dict(run_attempt=2), dict(head_repository={"full_name": "fork/repo"})]:
            with self.subTest(wrong=wrong):
                calls = promote([], quality=wrong)
                self.assertTrue(calls["failed"], calls)
                self.assertNotIn("deploy", calls["outputs"])
        self.assertEqual("false", promote([], main=NEWER)["outputs"]["deploy"])

    def test_missing_expired_or_ambiguous_package_cannot_release(self):
        for state in ("missing", "expired", "duplicate", "invalid"):
            calls = promote([], package=state)
            self.assertTrue(calls["failed"], state)
            self.assertNotIn("deploy", calls["outputs"])

    def test_recheck_after_environment_wait_or_deploy_only_retry(self):
        first = promote([])
        self.assertEqual("true", first["outputs"]["deploy"])
        downloaded = dict(DOWNLOADED_RUN=first["outputs"]["run_id"],
                          DOWNLOADED_DIGEST=first["outputs"]["reader_digest"])
        self.assertEqual("true", promote([], downloaded=downloaded)["outputs"]["deploy"])
        rollback = record(9, OLDER, "2026-12-01T11:00:00Z", automatic=False)
        for calls in (promote([], downloaded=downloaded, main=NEWER),
                      promote([rollback], downloaded=downloaded),
                      promote([], downloaded=downloaded, auto_promote="false"),
                      promote([record(8, SHA, "2026-12-01T10:01:00Z", automatic=True)], downloaded=downloaded)):
            self.assertEqual("false", calls["outputs"]["deploy"], calls)
        for change in (dict(DOWNLOADED_RUN="44"), dict(DOWNLOADED_DIGEST="f" * 64)):
            calls = promote([], downloaded={**downloaded, **change})
            self.assertTrue(calls["failed"], calls)
            self.assertNotIn("deploy", calls["outputs"])

    def test_manual_rollback_requires_quality_but_can_target_an_older_revision(self):
        self.assertTrue(promote([], automatic=False, quality=dict(conclusion="failure"))["failed"])
        calls = promote([record(9, NEWER, "2026-12-01T11:00:00Z", automatic=False)], automatic=False, main=NEWER)
        self.assertEqual("true", calls["outputs"]["deploy"])
        self.assertEqual([], calls["compare"])

    def test_first_automatic_promotion_without_production_records_deploys(self) -> None:
        calls = promote([])

        self.assertEqual("true", calls["outputs"]["deploy"])

    def test_automatic_promotion_moves_production_forward(self) -> None:
        # A later automatic promotion of an ancestor must not block this one.
        production = [record(9, OLDER, "2026-12-01T10:05:00Z", automatic=True)]
        calls = promote(production, compare={f"{OLDER}...{SHA}": "ahead"})

        self.assertEqual("true", calls["outputs"]["deploy"])

    def test_production_is_never_sent_back_to_an_older_revision(self) -> None:
        production = [record(9, NEWER, "2026-12-01T10:05:00Z", automatic=True)]
        calls = promote(production, compare={f"{NEWER}...{SHA}": "behind"})

        self.assertEqual("false", calls["outputs"]["deploy"])
        self.assertIn(NEWER, calls["notice"][0])

    def test_revision_already_in_production_is_not_redeployed(self) -> None:
        production = [record(9, SHA, "2026-12-01T10:05:00Z", automatic=True)]
        calls = promote(production)

        self.assertEqual("false", calls["outputs"]["deploy"])

    def test_queued_automatic_promotion_cannot_undo_a_later_manual_rollback(self) -> None:
        # Dispatched at 10:00, switch disabled, rollback to OLDER at 10:30, then it executes.
        production = [record(9, OLDER, "2026-12-01T10:30:00Z", automatic=False)]
        calls = promote(production, compare={f"{OLDER}...{SHA}": "ahead"})

        self.assertEqual("false", calls["outputs"]["deploy"])
        self.assertIn("manual promotion", calls["notice"][0])

    def test_failed_manual_rollback_still_blocks_queued_automatic_promotions(self) -> None:
        # The rollback changed production, then its smoke-check failed.
        production = [
            record(10, OLDER, "2026-12-01T10:30:00Z", automatic=False),
            record(9, OLDER, "2026-12-01T09:00:00Z", automatic=True),
        ]
        calls = promote(
            production,
            compare={f"{OLDER}...{SHA}": "ahead"},
            statuses={"10": ["in_progress", "failure"]},
        )

        self.assertEqual("false", calls["outputs"]["deploy"])

    def test_kill_switch_is_enforced_when_a_queued_automatic_promotion_runs(self) -> None:
        calls = promote([], auto_promote="false")

        self.assertEqual("false", calls["outputs"]["deploy"])
        self.assertIn("MANACOST_AUTO_PROMOTE", calls["notice"][0])
        self.assertEqual("true", promote([], automatic=False, auto_promote="false")["outputs"]["deploy"])

    def test_truncated_history_without_a_known_production_revision_fails_closed(self) -> None:
        job_records = [
            record(100 + index, OLDER, "2026-12-01T09:00:00Z", ref="main")
            for index in range(500)
        ]
        production = job_records + [record(9, NEWER, "2026-12-01T10:05:00Z", automatic=True)]
        calls = promote(production, compare={f"{NEWER}...{SHA}": "behind"})

        self.assertEqual("false", calls["outputs"]["deploy"])
        self.assertEqual([], calls["compare"])

    def test_rollback_is_found_behind_later_automatic_records(self) -> None:
        production = [
            record(10, NEWER, "2026-12-01T10:40:00Z", automatic=True),
            record(9, OLDER, "2026-12-01T10:30:00Z", automatic=False),
        ]
        calls = promote(
            production,
            compare={f"{NEWER}...{SHA}": "ahead"},
            statuses={"10": ["success"]},
        )

        self.assertEqual("false", calls["outputs"]["deploy"])

    def test_production_records_without_success_are_ignored(self) -> None:
        production = [
            record(10, NEWER, "2026-12-01T10:40:00Z", automatic=True),
            record(9, OLDER, "2026-12-01T10:05:00Z", automatic=True),
        ]
        calls = promote(
            production,
            compare={f"{OLDER}...{SHA}": "ahead"},
            statuses={"10": ["failure"]},
        )

        self.assertEqual("true", calls["outputs"]["deploy"])

    def test_branch_ref_job_records_are_ignored_across_pages(self) -> None:
        # `environment: production` jobs create records with ref `main`; the real
        # production SHA can sit beyond the first page of history.
        # Read as deployments, the job records would wrongly allow this promotion.
        job_records = [
            record(100 + index, OLDER, "2026-12-01T09:00:00Z", ref="main")
            for index in range(120)
        ]
        production = job_records + [record(9, NEWER, "2026-12-01T10:05:00Z", automatic=True)]
        calls = promote(
            production,
            compare={f"{NEWER}...{SHA}": "behind", f"{OLDER}...{SHA}": "ahead"},
        )

        self.assertEqual("false", calls["outputs"]["deploy"])
        self.assertEqual([f"{NEWER}...{SHA}"], calls["compare"])

    def test_deploy_job_runs_only_when_the_gate_allows_and_records_the_exact_sha(self) -> None:
        production = (WORKFLOWS / "promote-production.yml").read_text(encoding="utf-8")
        deploy_job = production.split("\n  deploy:\n", 1)[1]
        self.assertIn("    if: needs.verify-quality.outputs.deploy == 'true'\n", deploy_job)
        self.assertIn("cancel-in-progress: false", production)
        start = deploy_job.index("      - name: Record production deployment start")
        runtime_change = deploy_job.index("      - name: Deploy the verified revision")
        smoke = deploy_job.index("run: ./ops/smoke-check.sh production")
        outcome = deploy_job.index("      - name: Record production deployment outcome")
        final = deploy_job.index("      - name: Revalidate release after approval and download")
        self.assertLess(deploy_job.index("actions/download-artifact"), final)
        self.assertLess(final, start)
        self.assertIn("env: *quality-env", deploy_job[final:start])
        self.assertIn("with: *quality-gate", deploy_job[final:start])
        for name in ("Record production deployment start", "Deploy the verified revision",
                     "Verify primary, mirror, origin and available RU proxies"):
            self.assertIn("if: steps.revalidate.outputs.deploy == 'true'", workflow_step(production, name))
        self.assertLess(start, runtime_change)
        self.assertLess(smoke, outcome)
        step = workflow_step(production, "Record production deployment start")
        self.assertIn("ref: process.env.DEPLOY_SHA", step)
        self.assertIn("payload: { automatic }", step)
        self.assertIn("state: 'in_progress'", step)
        outcome_step = workflow_step(production, "Record production deployment outcome")
        self.assertIn("if: always() && steps.record.outputs.id", outcome_step)
        self.assertIn("JOB_STATUS: ${{ job.status }}", outcome_step)
        self.assertIn(
            "AUTO_PROMOTE: ${{ vars.MANACOST_AUTO_PROMOTE }}",
            workflow_step(production, "Require successful main Quality for the exact commit"),
        )


class PipelineCapacityTests(unittest.TestCase):
    def test_only_main_quality_or_manual_release_enters_production_queue(self):
        flow = (WORKFLOWS / "promote-production.yml").read_text()
        self.assertIn("workflows: [Quality]", flow)
        for condition in ["github.event.workflow_run.event == 'push'", "github.event.workflow_run.conclusion == 'success'",
                          "github.event.workflow_run.head_branch == 'main'", "github.event.workflow_run.head_repository.full_name == github.repository"]:
            self.assertIn(condition, flow.split("jobs:")[0])
            self.assertIn(condition, flow.split("jobs:")[1])
        self.assertIn("|| github.run_id", flow)
        for workflow in WORKFLOWS.glob("*.yml"):
            source = workflow.read_text()
            for old in ("test.hs-manacost.ru", "Deploy staging", "secrets.STAGING_", "environment: staging"):
                self.assertNotIn(old, source, workflow.name)

    def test_workflow_and_planner_have_identical_suite_names(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        conditions = set(re.findall(r"matrix\.suite\s*==\s*'([^']+)'", quality))
        self.assertCountEqual(SUITE_STEPS, conditions)

    def test_dependency_audit_runs_even_when_reusing_pr_quality(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  code-quality:\n", 1)[1].split("\n  check:\n", 1)[0]
        # Main reuses the analysis of the pull request. Its audit is in npm-advisories, see below.
        self.assertEqual(["if: needs.plan.outputs.docs != 'true' && "
                          "(github.event_name != 'push' || needs.plan.outputs.reuse != 'true')"],
                         [line.strip() for line in job.split("    steps:", 1)[0].splitlines() if "if:" in line])
        audit = workflow_step(job, "Audit locked PHP dependencies")
        self.assertIn("run: make quality-audit", audit)
        self.assertNotIn("if:", audit)
        # Only the first try of the checkout may fail.
        self.assertNotIn("continue-on-error", job.split("with: *php-files\n", 1)[1])
        for name in ("Install locked PHP quality tools", "Check first-party WordPress code quality",
                     "Build WordPress change impact report"):
            self.assertIn("if: needs.plan.outputs.reuse != 'true'", workflow_step(job, name))

    def test_main_refreshes_all_advisories_even_on_reuse(self):
        quality = (WORKFLOWS / "quality.yml").read_text()
        job = quality.split("\n  npm-advisories:\n", 1)[1].split("\n  code-quality:\n", 1)[0]
        self.assertNotIn("needs:", job)
        header, steps = job.split("    steps:")
        self.assertEqual(["if: github.event_name == 'push'"], [line.strip() for line in header.splitlines() if "if:" in line])
        self.assertNotRegex(steps.split("with: *audit-files\n", 1)[1], "if:|continue-on-error")
        commands = re.findall(r"        run: (\S.+)\n", job)
        self.assertEqual(2, len(commands))
        with tempfile.TemporaryDirectory() as directory:
            # Only the files this job checks out, and tools that fail on request.
            root = Path(directory)
            for pattern in re.search(r"sparse-checkout: \|\n((?: {12}/\S+\n)+)", job)[1].split():
                files = list(ROOT.glob(pattern[1:]))
                self.assertTrue(files, pattern)
                for file in files:
                    target = root / file.relative_to(ROOT)
                    target.parent.mkdir(parents=True, exist_ok=True)
                    shutil.copy(file, target)
            tools = root / "tools"
            tools.mkdir()
            (tools / "npm").write_text('#!/bin/sh\n[ "$3" != "services/$FAIL" ]\n')
            (tools / "composer").write_text('#!/bin/sh\n[ "$*" = "audit --locked" ] && [ "$FAIL" != composer ]\n')
            for tool in tools.iterdir():
                tool.chmod(0o755)
            for failure in ("none", "web-v2", "articles-mcp", "composer"):
                # Nothing listens there: without the registry npm has the last word.
                env = {"PATH": f"{tools}:{os.environ['PATH']}", "FAIL": failure, "GITHUB_ACTIONS": "true",
                       "https_proxy": "http://127.0.0.1:1"}
                results = [subprocess.run(["bash", "-ec", command], cwd=root, env=env, capture_output=True,
                                          text=True, timeout=30) for command in commands]
                self.assertEqual([failure not in ("web-v2", "articles-mcp"), failure != "composer"],
                                 [result.returncode == 0 for result in results], results)

    def test_local_gates_use_the_same_npm_audit(self):
        makefile = (ROOT / "Makefile").read_text()
        for service in ("web-v2", "articles-mcp"):
            self.assertIn(f"\t@python3 -B ops/ci/npm-audit.py services/{service}\n", makefile)
        self.assertNotIn("npm audit", makefile)

    def test_every_integration_suite_has_a_dedicated_step(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  wordpress-integration:\n", 1)[1]
        self.assertIn("suite: ${{ fromJSON(needs.plan.outputs.suites) }}", job)
        suites = tuple(SUITE_STEPS)
        full = batches(SUITES)
        self.assertLess(len(full), len(SUITES))
        self.assertCountEqual([name for batch in full.values() for name in batch], SUITES)
        for batch in full.values():
            for suite in batch[1:]:
                self.assertEqual({suite: (suite,)}, batches((suite,)))
        self.assertIn("fail-fast: false", job)
        commands = {
            "behaviour": "Run isolated WordPress behaviour tests",
            "admin-perf": "Measure admin screens and SQL",
            "editor-media": "Check editor saves and media uploads",
            "frontend-perf": "Measure mobile frontend and layout",
            "visual-1": "Run isolated WordPress visual regression tests",
            "visual-2": "Run isolated WordPress visual regression tests",
            "reader-shell": "make reader-browser-test",
            "api-gallery": "ops/integration/api-gallery.sh",
            "article-cards": "ops/integration/article-cards.sh",
            "card-changes": "ops/integration/card-changes.sh",
            "bg-games": "ops/integration/bg-games.sh",
            "bg-video": "ops/integration/bg-video.sh",
            "leaderboards": "ops/integration/leaderboards.sh",
            "new-home": "ops/integration/new-home.sh",
            "streamers": "ops/integration/streamers.sh",
            "cosmetics": "ops/integration/cosmetics.sh",
            "fun-decks": "ops/integration/fun-decks.sh",
            "assemble": "ops/integration/assemble.sh",
            "bg-strategies": "ops/integration/bg-strategies.sh",
            "ad-slots": "ops/integration/ad-slots.sh",
            "editor-toolbar": "ops/integration/editor-toolbar.sh",
            "bg-timewarp": "ops/integration/bg-timewarp.sh",
            "bg-heroes": "ops/integration/bg-heroes.sh",
            "card-library": "ops/integration/card-library.sh --functional",
            "card-library-2": "ops/integration/card-library.sh --functional",
            "card-library-perf": "ops/integration/card-library.sh --perf",
            "archetypes": "ops/integration/archetypes.sh",
            "meta": "ops/integration/meta.sh",
            "matchups": "ops/integration/matchups.sh",
            "arena-legendaries": "ops/integration/arena-legendaries.sh",
            "arena-class-tiers": "ops/integration/arena-class-tiers.sh",
            "arena-card-tiers": "ops/integration/arena-card-tiers.sh --functional",
            "arena-card-tiers-perf": "ops/integration/arena-card-tiers.sh --perf",
            "expansions": "ops/integration/expansions.sh",
            "nav-menu": "ops/integration/nav-menu.sh",
            "site-header": "ops/integration/site-header.sh",
            "page-promos": "ops/integration/page-promos.sh",
            "article-images": "ops/integration/article-images.sh",
            "shortcodes-gallery": "ops/integration/shortcodes-gallery.sh",
            "shortcodes-gallery-2": "ops/integration/shortcodes-gallery.sh",
            "hs-roles": "ops/integration/hs-roles.sh",
            "hearthpulse-users": "ops/integration/hearthpulse-users.sh",
            "image-frame": "ops/integration/image-frame.sh",
        }
        self.assertEqual(sorted(commands), sorted(suites))
        steps = job.split("\n      - ")
        for suite, command in commands.items():
            owners = [step for step in steps if command in step]
            self.assertEqual(1, len(owners), command)
            # Two halves of one suite share its step, which hands each of them its own part.
            halves = next((pair for pair in (("visual-1", "visual-2"), LIBRARY, GALLERY) if suite in pair), (suite,))
            self.assertIn("if: " + " || ".join(f"matrix.suite == '{half}'" for half in halves), owners[0])
            if len(halves) == 2:
                self.assertIn(f"_SHARD: ${{{{ matrix.suite == '{halves[0]}' && '1/2' || '2/2' }}}}\n", owners[0])
        self.assertIn("name: playwright-report-${{ matrix.suite }}", job)

    def test_split_suites_isolate_performance_without_losing_checks(self):
        for suite in ("arena-card-tiers", "card-library"):
            source = (ROOT / f"ops/integration/{suite}.sh").read_text()
            start = source.index('if [[ "$mode" != --perf ]]')
            alone = source.index('if [[ "$mode" != --functional ]]')
            end = source.index('if [[ "$mode" == --perf')
            parts, = re.findall(r"^shard=.+?; fi$", source, re.M | re.S) or [""]
            self.assertIn(f"{suite}-setup.php", source[:start])
            self.assertIn(f"tests/{suite}/perf.mjs", source[alone:end])
            # Its page checks aren't about time. Run the browser part with a stub Docker in every mode.
            stub = ("docker_command=(echo) compose=(echo) ROOT_DIR=/r; integration_perf_cpus() { echo cpus; }\n"
                    "integration_browsers() { browser_limits=(limits); }; integration_join_reports() { echo joined; }\n")
            def run(mode, shard=""):
                result = subprocess.run(["bash", "-euc", f"mode={mode}\n{stub}{parts}\n{source[start:end]}{finish}\necho end"],
                                        env={**os.environ, "LIBRARY_SHARD": shard}, capture_output=True, text=True)
                self.assertEqual(0, result.returncode, result.stderr)
                return result

            finish = ""
            for mode, browser, budgets in (("--functional", 1, "-e HS_TIME_BUDGETS=report -v"),
                                           ("--perf", 0, "-e HS_TIME_BUDGETS -v"), ("--all", 1, "-e HS_TIME_BUDGETS -v")):
                with self.subTest(suite=suite, mode=mode):
                    result = run(mode)
                    self.assertEqual(browser, result.stdout.count(f"tests/{suite}/browser.mjs"))
                    perf, = [line for line in result.stdout.splitlines() if f"tests/{suite}/perf.mjs" in line]
                    self.assertIn(budgets, perf)
                    # Where time is judged the measurement has a container of its own, otherwise it runs beside the rest.
                    self.assertEqual(mode == "--functional", "run-parts.mjs" in perf)
                    # The database check and the way to the SEO audit stay in every mode.
                    self.assertEqual(1, result.stdout.count(f"{suite}-verify.php"))
                    self.assertEqual("end", result.stdout.splitlines()[-1])
            # Which of them go on to the SEO audit. Half of the library measures and audits for both.
            finish = re.match(r"if .+?\nfi\n", source[end:], re.S)[0]
            for mode, shard, frames, audits in (("--functional", "", True, True), ("--perf", "", True, False),
                                                *((("--functional", "1/2", True, True), ("--functional", "2/2", False, False))
                                                  if parts else ())):
                with self.subTest(suite=suite, mode=mode, shard=shard):
                    said = run(mode, shard).stdout
                    self.assertEqual(1, said.count(f"{suite}-verify.php"))
                    self.assertEqual((frames, audits), (f"tests/{suite}/perf.mjs" in said, said.endswith("\nend\n")))
            self.assertIn(f"{suite}-verify.php", source[alone:end])
            self.assertIn("audit_port_page.py", source[end:])
            self.assertIn('mode=${1:---all}', source)
            self.assertIn('trap ', source[:start])

    def test_visual_suite_builds_only_the_fixtures_it_screenshots(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        behaviour = workflow_step(quality, "Run isolated WordPress behaviour tests")
        visual = workflow_step(quality, "Run isolated WordPress visual regression tests")
        for stage, name in (("behaviour", "Run isolated WordPress behaviour tests"),
                            ("admin-perf", "Measure admin screens and SQL"),
                            ("editor-media", "Check editor saves and media uploads"),
                            ("frontend-perf", "Measure mobile frontend and layout")):
            step = workflow_step(quality, name)
            self.assertIn(f"HS_INTEGRATION_STAGE: '{stage}'", step)
            self.assertIn("run: ops/integration/run.sh", step)
        self.assertIn("HS_ADMIN_PERF_SAMPLES: '7'", workflow_step(quality, "Measure admin screens and SQL"))
        self.assertIn("--env HS_ADMIN_PERF_SAMPLES", (ROOT / "ops/integration/run.sh").read_text())
        self.assertNotIn("RUN_VISUAL", behaviour)
        self.assertIn("RUN_VISUAL: '1'", visual)
        self.assertIn("HS_INTEGRATION_FIXTURES_ONLY: '1'", visual)
        # Fixtures (integration article/category) are created before the early
        # exit; uploads and editor checks after it stay in the behaviour suite.
        script = (ROOT / "ops/integration/test.sh").read_text(encoding="utf-8")
        early_exit = script.index('if [[ "${HS_INTEGRATION_FIXTURES_ONLY:-0}" == "1" ]]')
        self.assertLess(script.index("wordpress-tests.php"), early_exit)
        self.assertLess(script.index("Search fixtures removed"), early_exit)
        self.assertLess(early_exit, script.rindex("    run_media_upload"))
        self.assertLess(early_exit, script.index("tests/editor-ai/run.sh"))

    def test_visual_suite_is_split_across_two_machines(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        self.assertTrue({"visual-1", "visual-2"}.issubset(SUITES))
        visual = workflow_step(quality, "Run isolated WordPress visual regression tests")
        self.assertIn("VISUAL_SHARD: ${{ matrix.suite == 'visual-1' && '1/2' || '2/2' }}", visual)
        runner = (ROOT / "ops/integration/run.sh").read_text(encoding="utf-8")
        self.assertIn('visual_command+=("--shard=$VISUAL_SHARD")', runner)
        self.assertLess(runner.index("^[1-9][0-9]*/[1-9][0-9]*$"), runner.index("--shard=$VISUAL_SHARD"))

    def test_check_runs_prerequisites_in_parallel_beside_code_quality(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        check = quality.split("\n  check:\n", 1)[1].split("\n  mutation:\n", 1)[0]
        code_quality = quality.split("\n  code-quality:\n", 1)[1].split("\n  check:\n", 1)[0]
        self.assertIn("MAKEFLAGS: --jobs=4 --output-sync=target", check)
        script = textwrap.dedent(workflow_step(check.split("\n  reader-package:", 1)[0], "Check repository").split("run: |\n", 1)[1])
        php = textwrap.dedent(workflow_step(code_quality, "Check first-party WordPress code quality").split("run: |\n", 1)[1])
        for focused, skip, command in (
            ("true", "", "python3 -B ops/ci/quick-check.py --pr"), ("false", "", "make --old-file=php-lint check"),
            ("", "", "make --old-file=php-lint check"),
            ("false", "web-v2-check articles-mcp-test",
             "make --old-file=php-lint --old-file=web-v2-check --old-file=articles-mcp-test check"),
        ):
            harness = 'make() { echo make "$@"; }; python3() { echo python3 "$@"; return 19; }\n'
            result = subprocess.run(["bash", "-ec", harness + script], env={"FOCUSED": focused, "SKIP": skip},
                                    capture_output=True, text=True)
            self.assertEqual(command, result.stdout.strip())
            self.assertEqual(19 if focused == "true" else 0, result.returncode)
        for scope, command in (("full", "make code-quality php-lint"), ("", "make code-quality php-lint"),
                               ("changed", "make code-quality php-lint PHP_LINT_BASE=HEAD^1"),
                               ("none", "No file read by the PHP tools has changed.")):
            result = subprocess.run(["bash", "-ec", harness + php], env={"PHP_SCOPE": scope},
                                    capture_output=True, text=True, check=True)
            self.assertEqual(command, result.stdout.strip())
        self.assertNotIn("make code-quality", check)
        self.assertIn("MAKEFLAGS: --jobs=4 --output-sync=target",
                      workflow_step(code_quality, "Check first-party WordPress code quality"))
        for target in ("make code-quality", "make quality-audit", "make change-impact"):
            self.assertIn(target, code_quality)

    def test_php_analysis_shrinks_only_for_pull_requests_and_fails_open_to_full(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  code-quality:\n", 1)[1].split("\n  check:\n", 1)[0]
        select = textwrap.dedent(workflow_step(job, "Select PHP checks for this change").split("run: |\n", 1)[1])
        for event, base, helper, expected in (
            ("pull_request", "main", "echo none", "none"), ("pull_request", "main", "echo changed", "changed"),
            ("pull_request", "main", "echo none; return 1", "full"), ("pull_request", "feature", "echo none", "full"),
            ("push", "", "echo none", "full"), ("merge_group", "main", "echo none", "full"),
            ("schedule", "", "echo none", "full"), ("workflow_dispatch", "", "echo none", "full"),
        ):
            with self.subTest(event=event, base=base, helper=helper), tempfile.NamedTemporaryFile("r") as output:
                subprocess.run(["bash", "-ec", f"python3() {{ {helper}; }}\n{select}"], check=True, capture_output=True,
                               env={"GITHUB_EVENT_NAME": event, "GITHUB_BASE_REF": base, "GITHUB_OUTPUT": output.name})
                self.assertEqual(f"scope={expected}\n", output.read())
        self.assertIn("python3 ops/ci/php-scope.py HEAD^1)", select)
        self.assertIn("\n          PHP_SCOPE: ${{ steps.php-scope.outputs.scope }}\n",
                      workflow_step(job, "Check first-party WordPress code quality"))
        self.assertIn("steps.php-scope.outputs.scope != 'none'", workflow_step(job, "Install locked PHP quality tools"))
        # The planner accepts this job as evidence only when the step itself ran.
        self.assertNotIn("php-scope", workflow_step(job, "Check first-party WordPress code quality").split("env:")[0])
        for name in ("code-quality", "check"):
            header = quality.split(f"\n  {name}:\n", 1)[1].split("    steps:", 1)[0]
            self.assertRegex(header, r"timeout-minutes: \d+")

    def test_php_scope_treats_unknown_files_as_a_full_analysis(self) -> None:
        source = runpy.run_path(str(ROOT / "ops/ci/php-scope.py"))
        scope = source["scope"]
        plugin = "wordpress/mu-plugins/"
        for expected, paths in (
            ("none", ["tests/test_about.py", "docs/a.md", plugin + "x/style.css", "tests/reader-ui/mock.js"]),
            ("changed", [plugin + "x/app.js"]), ("changed", ["services/reader/session.js"]),
            ("changed", ["services/articles-mcp/sync.js", "wordpress/plugins/one/card.js"]),
            ("none", [plugin + "hs-expansions/patches/36.2.json", "ops/nginx/a.conf", "ops/ci/release_queue.py"]),
            ("changed", [plugin + "x.php", plugin + "x/style.css", "config/wordpress-contracts.json"]),
            ("changed", ["tests/phpunit/MetaKeyCacheTest.php"]),
            ("full", []), ("full", ["composer.lock"]), ("full", ["phpstan-baseline.neon"]), ("full", ["Makefile"]),
            ("full", ["config/rector-quality.php"]),
            ("full", ["config/deptrac-quality.yaml", plugin + "x.php"]), ("full", ["phpcs.xml.dist"]),
            ("full", ["composer.json"]), ("full", ["config/phpunit.xml"]), ("full", ["tests/phpunit/cases.json"]),
            ("full", ["ops/ci/php-scope.py"]), ("full", ["ops/ci/tool.php"]),
            ("full", ["ops/contracts/wordpress_sources.py"]),
            ("full", ["tests/test_project_architecture.py"]),
            ("full", ["ops/code-quality/rector-ratchet.py"]), ("full", [".github/workflows/quality.yml"]),
        ):
            with self.subTest(paths=paths):
                self.assertEqual(expected, scope([("M", path) for path in paths]))
        for status in ("D", "T", "R100"):
            self.assertEqual("full", scope([("A", "docs/a.md"), (status, plugin + "x/style.css")]))

    def test_php_scope_and_changed_lint_read_the_real_diff(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            env = {**{k: v for k, v in os.environ.items() if not k.startswith(("GIT_", "MAKE"))},
                   "GITHUB_ACTIONS": "true", "GIT_CONFIG_GLOBAL": os.devnull}

            def git(*args):
                subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@example.test", *args], cwd=root,
                               env=env, check=True, capture_output=True)

            def commit(path, text):
                (root / path).parent.mkdir(parents=True, exist_ok=True)
                (root / path).write_text(text)
                git("add", "-A")
                git("commit", "-qm", path)
                return subprocess.check_output([sys.executable, str(ROOT / "ops/ci/php-scope.py"), "HEAD^1"],
                                               cwd=root, env=env, text=True).strip() if path != ".gitignore" else ""

            def lint(base):
                return subprocess.run(["make", "php-lint", f"PHP_LINT_BASE={base}"], cwd=root, env=env,
                                      capture_output=True, text=True).returncode

            git("init", "-q")
            for path in (".gitignore", "ops/code-quality/php-lint.py", "Makefile"):
                commit(path, (ROOT / path).read_text())
            self.assertEqual("none", commit("wordpress/mu-plugins/имя файла.css", "a{}"))
            self.assertEqual(0, lint("HEAD^1"))
            self.assertEqual("changed", commit("wordpress/mu-plugins/deep/имя файла.php", "<?php if (\n"))
            self.assertNotEqual(0, lint("HEAD^1"))
            self.assertEqual("changed", commit("wordpress/mu-plugins/deep/имя файла.php", "<?php\n"))
            self.assertEqual(0, lint("HEAD^1"))
            for area in ("plugins/x/x.php", "themes/x/x.php"):
                commit(f"wordpress/{area}", "<?php\n")
                self.assertEqual("changed", commit(f"wordpress/{area}", "<?php if (\n"))
                self.assertNotEqual(0, lint("HEAD^1"), area)
            self.assertNotEqual(0, lint("missing"), "an unreadable base must not pass as an empty diff")
            # Git may also fail later, while it downloads what a partial clone lacks.
            git_shim = root / "bin/git"
            git_shim.parent.mkdir()
            git_shim.write_text(f'#!/bin/sh\n[ "$1" != diff ] || exit 128\nexec {shutil.which("git")} "$@"\n')
            git_shim.chmod(0o755)
            env["PATH"] = f"{git_shim.parent}:{env['PATH']}"
            self.assertNotEqual(0, lint("HEAD^1"), "a failed search must not pass as an empty diff")

    def test_parallel_runner_reports_failures_and_modules_without_tests(self) -> None:
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "ops/ci").mkdir(parents=True)
            (root / "tests").mkdir()
            runner = root / "ops/ci/run-tests.py"
            runner.write_bytes((ROOT / "ops/ci/run-tests.py").read_bytes())
            case = "import unittest\nclass T(unittest.TestCase):\n    def test_a(self): self.assertTrue({})\n"

            def run(**modules):
                for old in (root / "tests").glob("test_*.py"):
                    old.unlink()
                for name, text in modules.items():
                    (root / "tests" / f"test_{name}.py").write_text(text)
                return subprocess.run([sys.executable, str(runner)], capture_output=True, text=True)

            passed = run(a=case.format(True), b=case.format(True))
            self.assertEqual(0, passed.returncode)
            self.assertIn("Ran 2 tests in 2 modules", passed.stdout)
            skipped = run(a="import unittest\n@unittest.skip('no nginx')\n" + case.format(True).split("\n", 1)[1])
            self.assertIn("skipped 'no nginx'", skipped.stdout)
            runner.write_text(runner.read_text().replace("TIMEOUT = 600", "TIMEOUT = 1"))
            hung = run(a="import time\nprint('last step', flush=True)\ntime.sleep(5)\n")
            self.assertIn("last step", hung.stdout)
            self.assertEqual(1, hung.returncode)
            self.assertIn("test_a.py did not finish", hung.stdout)
            runner.write_bytes((ROOT / "ops/ci/run-tests.py").read_bytes())
            for broken in (case.format(False), "import missing_module\n", "", "raise SystemExit(0)\n"):
                failed = run(a=case.format(True), b=broken)
                self.assertEqual(1, failed.returncode, broken)
                self.assertIn("FAILED: test_b.py", failed.stdout)
            self.assertEqual(1, run().returncode)

    def test_release_uses_ci_package_and_never_rebuilds_on_production(self):
        production = (WORKFLOWS / "promote-production.yml").read_text()
        self.assertNotIn("run: make check", production)
        self.assertNotIn("npm ci", production)
        self.assertIn("needs.verify-quality.outputs.run_id", production)
        self.assertIn("reader_digest", production)
        quality = (WORKFLOWS / "quality.yml").read_text()
        self.assertIn("./ops/smoke-check.sh ci", quality)
        package = quality.split("  reader-package:\n")[1].split("  mutation:\n")[0]
        self.assertNotIn("needs:", package.split("    steps:")[0])
        self.assertLess(package.index("npm ci --prefix services/reader"), package.index("node --test services/reader/test/*.test.js"))
        self.assertLess(package.index("node --test"), package.index("tar --sort=name"))
        self.assertNotIn("make reader-test", package)  # needs the check job's nginx and PHP
        self.assertIn("umami-pageview-smoke.cjs", (ROOT / "ops/smoke-check.sh").read_text())

    def run_retry(self, attempt=1, current=None, main=SHA):
        """Execute the retry step with a scripted `gh`."""
        retry = (WORKFLOWS / "quality-retry.yml").read_text(encoding="utf-8")
        script = textwrap.dedent(retry.split("        run: |\n", 1)[1])
        scenario = {
            "sha": SHA,
            "main": main,
            "attempt": attempt,
            "current": attempt if current is None else current,
        }
        fake_gh = textwrap.dedent(
            r'''
            #!/usr/bin/env python3
            import json, os, subprocess, sys
            state = os.environ["FAKE_STATE"]
            scenario = json.load(open(os.path.join(state, "scenario.json")))
            args = sys.argv[1:]
            def jq(data):
                expr = args[args.index("--jq") + 1]
                out = subprocess.run(["jq", "-r", "-c", expr], input=json.dumps(data),
                                     capture_output=True, text=True, check=True).stdout
                sys.stdout.write(out)
            attempt_file = os.path.join(state, "attempt")
            current = int(open(attempt_file).read()) if os.path.exists(attempt_file) else scenario["current"]
            if args[:2] == ["run", "rerun"]:
                open(attempt_file, "w").write(str(current + 1))
                with open(os.path.join(state, "reruns"), "a") as handle:
                    handle.write("rerun\n")
            elif args[0] == "api" and args[1].endswith("/commits/main"):
                if scenario["main"] is None:
                    sys.exit(22)
                jq({"sha": scenario["main"]})
            elif args[0] == "api" and "/actions/runs/" in args[1]:
                jq({"run_attempt": current, "status": "completed"})
            else:
                sys.exit(f"unexpected gh call: {args}")
            '''
        ).lstrip()
        with tempfile.TemporaryDirectory() as directory:
            state = Path(directory)
            (state / "scenario.json").write_text(json.dumps(scenario), encoding="utf-8")
            (state / "gh").write_text(fake_gh, encoding="utf-8")
            (state / "sleep").write_text("#!/bin/sh\nexit 0\n", encoding="utf-8")
            for tool in ("gh", "sleep"):
                (state / tool).chmod(0o755)
            env = {
                "PATH": f"{state}:/usr/bin:/bin",
                "FAKE_STATE": str(state),
                "GH_REPO": "Manacost-Labs/hs-manacost.ru",
                "RUN_ID": "1",
                "ATTEMPT": str(attempt),
                "SHA": SHA,
            }
            result = subprocess.run(
                ["bash", "-e", "-c", script], env=env, capture_output=True, text=True
            )
            dispatches = state / "dispatches"
            sent = dispatches.read_text().splitlines() if dispatches.exists() else []
            reruns = state / "reruns"
            self.reruns = len(reruns.read_text().splitlines()) if reruns.exists() else 0
            return result.returncode, sent, result.stdout + result.stderr

    def test_successful_retry_hands_off_to_quality_event_without_waiting(self):
        self.assertEqual((0, []), self.run_retry()[:2])
        self.assertNotIn("/deployments?", (WORKFLOWS / "quality-retry.yml").read_text())

    def test_retry_does_not_spend_a_runner_watching_or_retry_superseded_main(self):
        for attempt in (1, 2):
            self.assertEqual(0, self.run_retry(attempt=attempt)[0])
            self.assertEqual(1, self.reruns)
            self.assertEqual(0, self.run_retry(attempt=attempt, main=NEWER)[0])
            self.assertEqual(0, self.reruns)

    def test_retry_reports_failed_or_invalid_main_lookup(self):
        for main in (None, "", "incomplete", "z" * 40):
            with self.subTest(main=main):
                code, _, output = self.run_retry(main=main)
                self.assertNotEqual(0, code)
                self.assertNotIn("Main has moved on", output)
                self.assertEqual(0, self.reruns)

    def test_retry_reruns_exactly_once_per_event_and_skips_stale_events(self) -> None:
        self.run_retry(attempt=1)
        self.assertEqual(1, self.reruns)
        # A human already re-ran (attempt 3) while the attempt-2 event waited.
        code, sent, output = self.run_retry(attempt=2, current=3)
        self.assertEqual((0, [], 0), (code, sent, self.reruns))
        self.assertIn("nothing to retry", output)

    def test_main_quality_failure_is_retried_twice_without_dispatch(self) -> None:
        retry = (WORKFLOWS / "quality-retry.yml").read_text(encoding="utf-8")
        for condition in (
            "github.event.workflow_run.conclusion == 'failure'",
            "github.event.workflow_run.event == 'push'",
            "github.event.workflow_run.head_branch == 'main'",
            "github.event.workflow_run.run_attempt <= 2",
        ):
            self.assertIn(condition, retry)
        self.assertIn("  actions: write\n", retry)
        self.assertIn('gh run rerun "$RUN_ID" --failed', retry)
        self.assertNotIn("gh run watch", retry)
        # It re-runs Quality only; deploying stays with the production queue.
        self.assertNotIn("gh workflow run", retry)

    def test_suites_take_their_downloads_from_the_kit_that_main_packs(self) -> None:
        quality, prepare = ((WORKFLOWS / name).read_text(encoding="utf-8") for name in ("quality.yml", "prepare-ci.yml"))
        job = quality.split("\n  wordpress-integration:\n", 1)[1]
        stand = prepare.split("\n  stand:\n", 1)[1].split("\n  reader:\n", 1)[0]
        restore, use = workflow_step(job, "Restore the stand kit"), workflow_step(job, "Put the stand kit in place")
        # A difference here breaks nothing. Every machine just downloads everything again, and nobody notices.
        for line in ("          path: ${{ runner.temp }}/stand-kit\n", "          key: stand-kit-v1-${{ runner.arch }}-"):
            self.assertIn(line, restore)
            self.assertIn(line, stand)
        self.assertIn("if: github.ref == 'refs/heads/main' &&", stand)
        self.assertLess(stand.index("stand-kit.sh build"), stand.index("actions/cache/save@"))
        files = [re.sub(r"\$\{\{ .+ && '(.+)' \|\| '' \}\}", r"\1", block) for text in (job, stand)
                 for block in re.findall(r"          sparse-checkout: \|\n((?: {12}.+\n)+)", text)]
        self.assertGreater(files[0].count("\n"), 8)
        self.assertEqual(*files)
        pins = [re.findall(r"^  WP_CLI_\w+: .+$", text, re.M) for text in (quality, prepare)]
        self.assertEqual(2, len(pins[0]))
        self.assertEqual(*pins)
        # A fork could save a prepared entry in one commit and use it in the next.
        own = "github.event_name != 'pull_request' || github.event.pull_request.head.repo.full_name == github.repository"
        shared = [step for step in job.split("\n      - ") if "actions/cache" in step]
        self.assertEqual([True, True], [own in step for step in shared])
        # Without the kit, or with a part of it, the job goes on and downloads what is missing.
        self.assertIn("continue-on-error: true", restore)
        self.assertIn("timeout-minutes: 1\n", restore)
        self.assertIn("steps.kit.outputs.cache-matched-key && format('{0}/stand-kit/objects', runner.temp) || ''", job)
        self.assertIn("KIT: ${{ steps.kit.outputs.cache-matched-key }}\n        run: bash ops/ci/stand-kit.sh use", use)
        order = ["Restore the stand kit", "actions/checkout@", "Put the stand kit in place", "ops/integration/run.sh"]
        self.assertEqual(sorted(map(job.index, order)), list(map(job.index, order)))

    def test_a_checkout_that_crawls_is_cut_short_and_started_again(self):
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        jobs = re.split(r"\n(?=  [a-z-]+:\n)", quality.split("\njobs:\n", 1)[1])
        guarded = []
        for job in jobs:
            name, uses = job.split(":", 1)[0].strip(), "      - uses: actions/checkout@"
            first, *again = job.split(uses)[1:] or [""]
            if not again:
                # The mutation run is manual and may wait.
                self.assertIn(name, ("mutation", "reader-pr", "quality-ready"))
                continue
            guarded.append(name)
            step = re.split(r"\n      [-#] ", again[0])[0]
            self.assertIn("        id: checkout\n        continue-on-error: true\n", first, name)
            self.assertRegex(first, r"env: (&|\*)impatient\n|GIT_HTTP_LOW_SPEED_TIME: '20'\n", name)
            # The second try downloads the same files and may wait as long as it takes.
            self.assertIn("        if: steps.checkout.outcome == 'failure'\n", step, name)
            files = re.search(r"\n        with: &([a-z-]+)\n", first)[1]
            self.assertTrue(step.rstrip().endswith(f"with: *{files}"), name)
            self.assertNotRegex(step, "LOW_SPEED|impatient|continue-on-error|stand-kit", name)
        self.assertEqual(["plan", "npm-advisories", "code-quality", "check", "reader-package", "wordpress-integration"], guarded)
        # The third place is the early download of the patch cards. Its second try is a step of its own too.
        self.assertIn("LOW_SPEED", workflow_step(quality, "Start fetching the patch cards"))
        self.assertNotIn("LOW_SPEED", workflow_step(quality, "Finish fetching the patch cards"))
        self.assertEqual([3, 3], [quality.count(f"GIT_HTTP_LOW_SPEED_{name}\n") for name in ("LIMIT: '5000000'", "TIME: '20'")])
        # A step that may fail looks passed when main reuses the checks. The last one is the stand kit.
        self.assertEqual(len(guarded) + 1, quality.count("continue-on-error:"))

    def test_integration_prefetch_uses_the_actual_pinned_images_before_checkout(self):
        matrix = (WORKFLOWS / "quality.yml").read_text().split("\n  wordpress-integration:\n")[1]
        step = matrix.split("actions/checkout@", 1)[0]
        self.assertIn("if: matrix.suite != 'reader-shell'", step)
        inputs = (ROOT / "ops/integration/compose.yml").read_text() + (ROOT / "ops/integration/start.sh").read_text()
        pins = r"[a-z0-9./:-]+@sha256:[0-9a-f]{64}"
        self.assertEqual(4, len(re.findall(pins, inputs)))
        self.assertCountEqual(re.findall(pins, inputs), re.findall(pins, step))

    def test_docker_data_moves_to_memory_only_on_a_disposable_runner(self):
        quality = (WORKFLOWS / "quality.yml").read_text()
        step = workflow_step(quality, "Keep Docker data in memory")
        # On our own server the same commands would stop every container.
        self.assertIn("        if: runner.environment == 'github-hosted'\n", step)
        self.assertEqual(1, quality.count("systemctl stop docker"))
        # Restarting Docker later would drop the downloads.
        self.assertLess(quality.index("Keep Docker data in memory"), quality.index("Prefetch pinned integration images"))

    def test_only_the_host_browser_suite_installs_host_browsers(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        step = workflow_step(quality, "Install reader regression browser")
        self.assertIn("if: matrix.suite == 'reader-shell'", step)
        self.assertIn("npx playwright install chromium", step)
        self.assertNotIn("--with-deps", step)
        self.assertNotIn("sudo apt-get update &&", quality)
        self.assertIn("Dir::Etc::sourceparts=-", quality)
        # Every other suite starts its browser inside the pinned Playwright image.
        for script in ("ops/integration/api-gallery.sh", "ops/integration/article-cards.sh",
                       "ops/integration/card-changes.sh", "tests/editor-ai/run.sh"):
            text = (ROOT / script).read_text(encoding="utf-8")
            self.assertIn("mcr.microsoft.com/playwright@sha256:", text, script)

    def test_php_quality_runs_every_tool_and_all_cores(self) -> None:
        # A local gate passes its own worker limit down. CI has none.
        env = {k: v for k, v in os.environ.items() if not k.startswith(("MAKE", "HS_LOCAL"))}
        plan = subprocess.check_output(["make", "-n", "code-quality", "php-lint"], cwd=ROOT, text=True,
                                       env={**env, "GITHUB_ACTIONS": "true"})
        for command in ("composer validate --strict", "vendor/bin/phpunit -c config/phpunit.xml",
                        "python3 ops/code-quality/rector-ratchet.py", "vendor/bin/deptrac analyse",
                        "ops/code-quality/run.sh changed", "ops/code-quality/run.sh full",
                        "find wordpress config -type f -name '*.php' -print0 >.artifacts/php-files\npython3 ops/code-quality/php-lint.py --jobs"):
            self.assertEqual(1, plan.count(command), command)
        self.assertIn('--jobs "$(getconf _NPROCESSORS_ONLN', plan)

    def test_code_quality_checks_out_everything_except_pictures(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  code-quality:\n", 1)[1].split("\n  check:\n", 1)[0]
        self.assertIn("          sparse-checkout-cone-mode: false\n", job)
        lines = re.search(r"          sparse-checkout: \|\n((?: {12}\S.*\n)+)", job)[1].splitlines()
        choice = re.compile(r"\$\{\{ needs\.plan\.outputs\.reuse == 'true' && '([^']+)' \|\| '([^']+)' \}\}")
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)

            def git(*args):
                subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@t", *args], cwd=root, check=True,
                               capture_output=True)

            code = {"Makefile", "composer.lock", "ops/ci/plan.py", "ops/code-quality/run.sh", "tests/phpunit/A.php",
                    "wordpress/mu-plugins/a.php", "wordpress/mu-plugins/a.json", ".agents/skills/a/SKILL.md"}
            git("init", "-q")
            for name in code | {"wordpress/uploads/a.webp", "tests/visual/b.png"}:
                (root / name).parent.mkdir(parents=True, exist_ok=True)
                (root / name).write_text(name)
            git("add", "."), git("commit", "-qm", "all"), git("config", "core.sparseCheckout", "true")
            for group, expected in ((1, {"Makefile", "composer.lock", "ops/ci/plan.py"}), (2, code)):
                patterns = [choice.sub(lambda match: match[group], line.strip()) for line in lines]
                self.assertFalse([line for line in patterns if "$" in line], patterns)
                (root / ".git/info/sparse-checkout").write_text("\n".join(patterns) + "\n")
                git("read-tree", "-mu", "HEAD")
                self.assertEqual(expected, {str(path.relative_to(root)) for path in root.rglob("*")
                                            if path.is_file() and ".git" not in path.parts})

    def test_only_php_results_computed_from_scratch_are_shared(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  code-quality:\n", 1)[1].split("\n  check:\n", 1)[0]
        restore = workflow_step(job, "Restore PHP analysis of main")
        save = workflow_step(job, "Keep PHP analysis of main for pull requests")
        check = job.index("- name: Check first-party WordPress code quality")
        self.assertIn("          coverage: none\n", job)
        self.assertLess(job.index(restore), check)
        self.assertGreater(job.index(save), check)
        # The nightly and manual runs analyse everything from scratch. The first one that passes replaces a wrong result.
        # A fork could save a prepared result in one commit and use it in the next.
        reads = restore.split("if: >-\n", 1)[1].split("        id: php-analysis\n", 1)[0]
        self.assertEqual("needs.plan.outputs.reuse != 'true' && steps.php-scope.outputs.scope != 'none' && "
                         "(github.event.pull_request.head.repo.full_name == github.repository || "
                         "github.event_name == 'merge_group' || github.event_name == 'push')", " ".join(reads.split()))
        self.assertIn("actions/cache/restore@", restore)
        self.assertIn("if: needs.plan.outputs.reuse != 'true' && github.ref == 'refs/heads/main' && "
                      "steps.php-analysis.outputs.cache-matched-key == ''\n", save)
        self.assertIn("actions/cache/save@", save)
        self.assertNotIn("always()", save)
        self.assertEqual(1, job.count("actions/cache@"), "only the Composer archives may be read and written at once")
        # Rector keeps its results after some changes of its settings or of PHP. The key must not.
        settings = ("php-analysis-v1-${{ runner.os }}-${{ runner.arch }}-${{ steps.php-cache.outputs.php }}-"
                    "${{ hashFiles('composer.json', 'composer.lock', 'config/rector-quality.php', 'config/deptrac-quality.yaml') }}-")
        for step in (restore, save):
            self.assertIn(f"          key: {settings}${{{{ github.run_id }}}}\n", step + "\n")
        self.assertIn(f"          restore-keys: {settings}\n", restore + "\n")
        # A download that broke off may leave some files. None of them may reach the tools.
        clean = workflow_step(job, "Remove a half restored PHP analysis")
        self.assertIn("        id: php-analysis\n", restore)
        self.assertIn("if: steps.php-analysis.outcome != 'skipped' && steps.php-analysis.outputs.cache-matched-key == ''\n", clean)
        self.assertTrue(job.index(restore) < job.index(clean) < check)
        owners = {".artifacts/deptrac.cache": "Makefile", ".artifacts/php-lint": "ops/code-quality/php-lint.py",
                  ".artifacts/rector": "config/rector-quality.php"}
        # PHPStan does not re-check an unchanged file whose hook names a changed
        # callback. Its saved results would let a fatal error through.
        self.assertEqual(list(owners), restore.split("path: &php-analysis |\n", 1)[1].split("          key:", 1)[0].split())
        self.assertEqual(list(owners), clean.split("run: rm -rf ", 1)[1].split())
        self.assertIn("path: *php-analysis\n", save)
        for path, owner in owners.items():
            self.assertIn(path, (ROOT / owner).read_text(encoding="utf-8"))


class QueueTests(unittest.TestCase):
    def test_release_signal_can_run_while_the_production_runner_is_busy(self):
        def destinations(workflow):
            labels = re.findall(r"runs-on: \[([^\]]+)\]", (WORKFLOWS / workflow).read_text())
            return [{item.strip().lower() for item in row.split(",")} for row in labels]

        shared = {"self-hosted", "linux", "x64"}
        production = shared | {"hs-manacost-production"}
        available = shared | {"hs-manacost-admin-perf"}
        signal, = destinations("release-signal.yml")
        self.assertTrue(signal <= available)
        self.assertFalse(signal <= production)
        verify, deploy = destinations("promote-production.yml")
        for job in (verify, deploy):
            self.assertTrue(job <= production)
            self.assertFalse(job <= available)

    def test_release_signal_follows_green_pull_requests_and_finished_releases(self) -> None:
        signal = (WORKFLOWS / "release-signal.yml").read_text(encoding="utf-8")
        followed = re.search(r"^    workflows: \[(.+)\]\n    types: \[completed\]\n", signal, re.M).group(1).split(", ")
        paths = [f".github/workflows/{name}" for name in ("quality.yml", "promote-production.yml")]
        # GitHub finds the workflows by name. A new name would silently leave the next PR to the timer.
        self.assertEqual(followed, [re.search(r"^name: (.+)$", (ROOT / path).read_text(encoding="utf-8"), re.M).group(1) for path in paths])
        # Nothing but the signal: no token, no checkout, no text of the event in the shell.
        self.assertIn("\npermissions: {}\njobs:\n", signal)
        steps = [line.strip() for line in signal.split("    steps:\n", 1)[1].splitlines()]
        self.assertEqual(["- run: printf x > /var/lib/hs-manacost-release-ready"], [line for line in steps if line[:1] != "#"])
        # && and || work in JavaScript as they do in workflow expressions, where a missing item is empty.
        # GitHub also ignores case when it compares strings. Nothing here depends on that.
        condition = re.search(r"    if: >-\n((?:      .*\n)+)", signal).group(1).strip().replace("[0].", "[0]?.")
        checks = {"path": paths[0], "event": "pull_request", "conclusion": "success", "head_branch": "feat",
                  "head_repository": {"full_name": "owner/site"}, "pull_requests": [{"base": {"ref": "main"}}]}
        release = {**checks, "path": paths[1], "event": "workflow_run", "head_branch": "main", "pull_requests": []}
        cases = {"green PR": (checks, True), "release": (release, True), "manual release": ({**release, "event": "workflow_dispatch"}, True)}
        for name, run in (("PR", checks), ("release", release)):
            cases |= {f"{name} {result}": ({**run, "conclusion": result}, False) for result in ("failure", "cancelled", "skipped")}
            cases[f"{name} of a fork"] = {**run, "head_repository": {"full_name": "stranger/site"}}, False
            cases[f"{name} under a borrowed name"] = {**run, "path": ".github/workflows/other.yml"}, False
        cases["checks of main"] = {**checks, "event": "push", "head_branch": "main", "pull_requests": []}, False
        cases["manual checks of a PR branch"] = {**checks, "event": "workflow_dispatch"}, False
        cases["PR into another branch"] = {**checks, "pull_requests": [{"base": {"ref": "drill"}}]}, False
        cases["release workflow of a branch"] = {**release, "head_branch": "feat"}, False
        script = f"""const pick = (run) => {{ const github = {{repository: 'owner/site', event: {{workflow_run: run}}}}; return {condition}; }};
console.log(JSON.stringify(JSON.parse(process.argv[1]).map(pick)));"""
        result = subprocess.run(["node", "-e", script, json.dumps([run for run, _ in cases.values()])],
                                capture_output=True, text=True, check=True, timeout=10)
        self.assertEqual({name: wanted for name, (_, wanted) in cases.items()}, dict(zip(cases, json.loads(result.stdout))))

    def test_a_paid_cloud_is_opt_in_and_pull_requests_never_reach_our_servers(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        runners = dict(re.findall(r"^  ([a-z-]+):\n(?:(?:    .*)?\n)*?    runs-on: (.+)$", quality, re.M))
        self.assertCountEqual(re.findall(r"^  ([a-z-]+):$", quality.split("\njobs:\n", 1)[1], re.M), runners)
        light, heavy = runners.pop("plan").removeprefix("&arm "), runners.pop("code-quality").removeprefix("&heavy ")
        self.assertEqual(["*arm", "*heavy"], [runners.pop(job) for job in ("quality-ready", "check")])
        stands = runners.pop("wordpress-integration")
        # The rest is quick or builds the production package.
        self.assertEqual({"ubuntu-latest"}, set(runners.values()))
        prepare = re.findall(r"^    runs-on: (.+)$", (WORKFLOWS / "prepare-ci.yml").read_text(encoding="utf-8"), re.M)
        self.assertEqual([f"&runner {stands}", "*runner"], prepare)
        ignored = ["", "self-hosted", "hs-manacost-production", "hs-manacost-admin-perf"]
        clouds = ["blacksmith-4vcpu-ubuntu-2404", "depot-ubuntu-24.04-4"]
        # Strings, && and || work in JavaScript as they do in workflow expressions.
        script = """const startsWith = (text, start) => (text ?? '').startsWith(start);
const pick = (vars) => [""" + ", ".join(re.fullmatch(r"\$\{\{ (.+) \}\}", text).group(1) for text in (light, heavy, stands)) + """];
console.log(JSON.stringify([{}, ...JSON.parse(process.argv[1]).map((CI_RUNNER) => ({CI_RUNNER}))].map(pick)));"""
        result = subprocess.run(["node", "-e", script, json.dumps([*ignored, "ubuntu-latest", *clouds])],
                                capture_output=True, text=True, check=True, timeout=10)
        arm, usual = "ubuntu-26.04-arm", "ubuntu-latest"
        self.assertEqual([[arm, arm, usual]] * (1 + len(ignored)) + [[usual] * 3] + [[arm, cloud, cloud] for cloud in clouds],
                         json.loads(result.stdout))

    def test_first_wave_includes_long_suites(self):
        matrix = (WORKFLOWS / "quality.yml").read_text().split("\n  wordpress-integration:\n", 1)[1]
        cap = int(re.search(r"max-parallel: (\d+)", matrix).group(1))
        # A wide pull request fits in one wave with check, code-quality and Reader. The nightly
        # run has a job for every suite, and nobody waits for its second wave.
        # The Team plan allows 60 jobs, so the rest of the queue keeps almost half of them.
        self.assertLessEqual(len(batches(SUITES)), cap)
        self.assertLessEqual(cap, 28)
        self.assertEqual(len(set(SUITES)), len(SUITES))
        first = list(batches(SUITES))[:cap]
        self.assertTrue({"card-library", "arena-legendaries", "expansions",
                         "archetypes", "frontend-perf", "reader-shell"}.issubset(first), first)

    def test_time_budgets_judge_only_nightly_and_manual_runs(self):
        job = (WORKFLOWS / "quality.yml").read_text().split("\n  wordpress-integration:\n", 1)[1].split("    steps:", 1)[0]
        self.assertIn("HS_TIME_BUDGETS: ${{ (github.event_name == 'schedule' || github.event_name == 'workflow_dispatch')"
                      " && 'enforce' || 'report' }}", job)
        # Every container that judges time must receive the mode, else a pull request is judged again.
        for path in sorted((ROOT / "ops/integration").glob("*.sh")):
            lines = re.sub(r"\\\n\s*", " ", path.read_text()).splitlines()
            for line in lines:
                # The shell opens tests/<suite>/{a,b}.mjs, the way a suite lists its parts.
                words = re.findall(r"tests/[\w./{},-]+\.mjs", line.split("# ")[0])
                scripts = subprocess.run(["bash", "-c", "echo " + " ".join(words)], capture_output=True, text=True).stdout.split()
                # A unit test of the budget rules measures nothing and wants them in force.
                if any(re.search(r"frameBudget|judgesTime", (ROOT / script).read_text())
                       for script in scripts if not script.endswith(".test.mjs")):
                    # A list of parts gets the mode where its container starts.
                    listed = re.search(r"\bparts\+?=\(", line)
                    starts = [row for row in lines if 'run-parts.mjs "${parts[@]}"' in row] if listed else [line]
                    self.assertEqual(1, len(starts), path.name)
                    self.assertRegex(starts[0], r"-e HS_TIME_BUDGETS(=report)? ", path.name)
        self.assertIn("--env HS_TIME_BUDGETS ", (ROOT / "ops/integration/run.sh").read_text())

    def test_nightly_failure_opens_one_issue_and_a_green_night_closes_it(self):
        workflow = (WORKFLOWS / "nightly-alert.yml").read_text()
        self.assertIn("workflows: [Quality]", workflow)
        self.assertIn("github.event.workflow_run.event == 'schedule'", workflow)
        # Other Quality runs must not evict a pending nightly notice.
        self.assertNotIn("concurrency:", workflow.split("\njobs:")[0])
        script = textwrap.dedent(workflow.split("        run: |\n", 1)[1])
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "gh").write_text('#!/bin/bash\n[[ "$1 $2" == "issue list" ]] && { printf %s "$OPEN"; exit; }\n'
                                     'echo "$1 $2 $3" >>"$LOG"\n')
            (root / "gh").chmod(0o755)
            for conclusion, opened, expected in (
                ("failure", "", ["label create nightly-quality", "issue create --title"]),
                ("timed_out", "7", ["issue comment 7"]),
                ("success", "7", ["issue close 7"]),
                ("success", "", []),
            ):
                with self.subTest(conclusion=conclusion, opened=opened):
                    log = root / "log"
                    log.write_text("")
                    result = subprocess.run(["bash", "-c", script], capture_output=True, text=True, env={
                        "PATH": f"{root}:/usr/bin:/bin", "LOG": str(log), "OPEN": opened,
                        "CONCLUSION": conclusion, "RUN_URL": "https://example.invalid/1", "SHA": "a" * 40})
                    self.assertEqual(0, result.returncode, result.stderr)
                    self.assertEqual(expected, log.read_text().splitlines())

    def test_only_updates_of_one_pr_share_a_cancellation_group(self):
        workflow = (WORKFLOWS / "quality.yml").read_text()
        header = workflow.split("\njobs:")[0]
        self.assertIn("merge_group:\n    types: [checks_requested]", header)
        self.assertIn("group: quality-${{ github.event_name }}-${{ github.event.pull_request.number || github.run_id }}", header)
        self.assertIn("cancel-in-progress: ${{ github.event_name == 'pull_request' }}", header)
        self.assertEqual(2, workflow.count("github.event.merge_group.base_sha || github.event.before"))
        self.assertIn("if: needs.plan.outputs.integration == 'true'", workflow)
        self.assertIn("if: matrix.suite == 'reader-shell'", workflow_step(
            workflow, "Install Reader server dependencies for OAuth browser fixture"))

    def test_merge_queue_check_fails_on_any_skipped_cancelled_or_failed_prerequisite(self):
        workflow = (WORKFLOWS / "quality.yml").read_text()
        gate = workflow.split("\n  quality-ready:\n", 1)[1]
        self.assertIn("needs: [plan, code-quality, check, reader-package, reader-pr, wordpress-integration]", gate)
        self.assertIn("if: always() && (github.event_name == 'pull_request' || github.event_name == 'merge_group')", gate)
        self.assertIn("RESULTS: ${{ toJSON(needs) }}", gate)
        script = textwrap.dedent(gate.split("        run: |\n", 1)[1])
        names = ["plan", "code-quality", "check", "reader-package", "reader-pr", "wordpress-integration"]
        for event, docs, reuse, integration in (
            ("pull_request", True, False, False), ("pull_request", False, False, True),
            ("merge_group", False, False, True), ("merge_group", False, True, False),
            ("merge_group", False, True, True),
        ):
            jobs = {k: {"result": "skipped" if docs and k != "plan" else "success"} for k in names}
            jobs["reader-package" if event == "pull_request" else "reader-pr"]["result"] = "skipped"
            if reuse:
                jobs["check"]["result"] = "skipped"
                if not integration:
                    jobs["wordpress-integration"]["result"] = "skipped"
            jobs["plan"]["outputs"] = {"docs": str(docs).lower(), "reuse": str(reuse).lower(),
                                       "integration": str(integration).lower()}
            def allowed(event="pull_request"):
                return subprocess.run(["bash", "-ec", script], env={"RESULTS": json.dumps(jobs),
                    "GITHUB_EVENT_NAME": event}, capture_output=True).returncode == 0
            self.assertTrue(allowed(event))
            self.assertFalse(allowed("merge_group" if event == "pull_request" else "pull_request"))
            for key in names:
                expected = jobs[key]["result"]
                for state in ("failure", "cancelled", "skipped", "success", ""):
                    jobs[key]["result"] = state
                    self.assertEqual(expected == state, allowed(event), (docs, key, state))
                jobs[key]["result"] = expected

if __name__ == "__main__":
    unittest.main()
