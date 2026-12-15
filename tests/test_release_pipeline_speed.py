import json
import re
import subprocess
import tempfile
import textwrap
import unittest
from pathlib import Path

from ops.ci.quality_plan import SUITES


ROOT = Path(__file__).resolve().parents[1]
WORKFLOWS = ROOT / ".github/workflows"
SHA = "a" * 40
NEWER = "b" * 40
OLDER = "c" * 40

# Runs an inline `actions/github-script` body against a recorded GitHub API.
HARNESS = r"""
const scenario = JSON.parse(process.argv[1]);
const calls = { compare: [], dispatch: [], cancelled: [], notice: [], failed: [], outputs: {} };
const list = ({ environment, ref }) => (scenario.deployments[environment] || [])
  .filter((deployment) => ref === undefined || deployment.ref === ref);
const listDeployments = async (params) => ({ data: list(params) });
const github = { rest: {
  repos: {
    getCommit: async () => ({ data: {} }),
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
    createWorkflowDispatch: async (request) => { calls.dispatch.push(request); },
    listWorkflowRuns: async ({ workflow_id, status }) => ({ data: { workflow_runs:
      (scenario.workflowRuns || []).filter((run) => run.workflow === workflow_id
        && (run.listedAs || [run.status]).includes(status)) } }),
    cancelWorkflowRun: async ({ run_id }) => {
      calls.cancelled.push(run_id);
      const run = (scenario.workflowRuns || []).find((item) => item.id === run_id);
      if (run.onCancel === 'finished-meanwhile') { run.status = 'completed'; throw new Error('409 conflict'); }
      if (run.onCancel === 'rejected') { throw new Error('500 server error'); }
      if (run.onCancel !== 'stuck') run.status = 'completed';
    },
    getWorkflowRun: async ({ run_id }) => ({
      data: (scenario.workflowRuns || []).find((item) => item.id === run_id),
    }),
  },
} };
global.setTimeout = (resolve) => resolve();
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
    staged_at="2026-12-01T10:00:00Z",
    statuses=None,
    auto_promote="",
):
    staging = [record(1, SHA, staged_at)]
    all_statuses = {"1": ["success"]}
    all_statuses.update({str(item["id"]): ["success"] for item in production})
    all_statuses.update(statuses or {})
    return run_script(
        step_script("promote-production.yml", "Require an exact commit and successful staging deployment"),
        {
            "REQUESTED_SHA": SHA,
            "AUTOMATIC": "true" if automatic else "false",
            "AUTO_PROMOTE": auto_promote,
        },
        deployments={"staging": staging, "production": production},
        compare=compare,
        statuses=all_statuses,
    )


class StagingQueuesPromotionTests(unittest.TestCase):
    def test_verified_staging_revision_is_queued_as_an_automatic_promotion(self) -> None:
        calls = run_script(
            step_script("deploy-staging.yml", "Queue production promotion of the verified revision"),
            {"DEPLOY_SHA": SHA, "SKIP_NOVOSIBIRSK": "true"},
        )

        self.assertEqual(1, len(calls["dispatch"]))
        dispatch = calls["dispatch"][0]
        self.assertEqual("promote-production.yml", dispatch["workflow_id"])
        self.assertEqual("main", dispatch["ref"])
        self.assertEqual(
            {"commit_sha": SHA, "skip_novosibirsk": "true", "automatic": "true"},
            dispatch["inputs"],
        )

    def test_queueing_follows_the_recorded_staging_deployment_and_can_be_switched_off(self) -> None:
        staging = (WORKFLOWS / "deploy-staging.yml").read_text(encoding="utf-8")
        record_step = staging.index("      - name: Record successful staging deployment")
        queue_step = staging.index("      - name: Queue production promotion of the verified revision")
        self.assertLess(record_step, queue_step)
        self.assertIn("  actions: write\n", staging.split("\njobs:", 1)[0])
        step = workflow_step(staging, "Queue production promotion of the verified revision")
        self.assertIn("if: vars.MANACOST_AUTO_PROMOTE != 'false'", step)
        self.assertIn("vars.MANACOST_NSK_MAINTENANCE == 'true'", step)


class StagingQueueTests(unittest.TestCase):
    def test_skipped_pull_request_runs_cannot_replace_a_pending_main_deployment(self) -> None:
        staging = (WORKFLOWS / "deploy-staging.yml").read_text(encoding="utf-8")
        header, jobs = staging.split("\njobs:\n", 1)
        self.assertNotIn("concurrency:", header)
        deploy = jobs.split("    steps:\n", 1)[0]
        # Only these runs may enter the group; everything else is skipped first.
        self.assertIn("github.event.workflow_run.event == 'push'", deploy)
        self.assertIn("github.event.workflow_run.head_branch == 'main'", deploy)
        self.assertIn(
            "    concurrency:\n      group: hs-manacost-staging\n      cancel-in-progress: false\n",
            deploy,
        )


class AutomaticPromotionGateTests(unittest.TestCase):
    def test_unverified_revision_is_rejected(self) -> None:
        calls = promote([], statuses={"1": ["failure"]})

        self.assertTrue(calls["failed"])
        self.assertNotIn("deploy", calls["outputs"])

    def test_manual_promotion_keeps_the_existing_staging_gate_only(self) -> None:
        production = [record(9, NEWER, "2026-12-01T11:00:00Z", automatic=False)]
        calls = promote(production, automatic=False)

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
        self.assertIn("    if: needs.verify-staging.outputs.deploy == 'true'\n", deploy_job)
        self.assertIn("cancel-in-progress: false", production)
        start = deploy_job.index("      - name: Record production deployment start")
        runtime_change = deploy_job.index("      - name: Deploy the verified revision")
        smoke = deploy_job.index("run: ./ops/smoke-check.sh production")
        outcome = deploy_job.index("      - name: Record production deployment outcome")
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
            workflow_step(production, "Require an exact commit and successful staging deployment"),
        )


class PipelineCapacityTests(unittest.TestCase):
    def test_admin_measurement_does_not_occupy_the_deployment_runner(self) -> None:
        admin = (WORKFLOWS / "admin-performance-staging.yml").read_text(encoding="utf-8")
        runners = re.findall(r"runs-on: (.+)", admin)
        self.assertTrue(runners)
        for runner in runners:
            self.assertEqual("[self-hosted, linux, x64, hs-manacost-admin-perf]", runner)
        for name in ("deploy-staging.yml", "promote-production.yml"):
            workflow = (WORKFLOWS / name).read_text(encoding="utf-8")
            self.assertNotIn("hs-manacost-admin-perf", workflow)

    def test_workflow_and_planner_have_identical_suite_names(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        conditions = set(re.findall(r"matrix\.suite\s*==\s*'([^']+)'", quality))
        self.assertCountEqual(SUITES, conditions)

    def test_dependency_audit_runs_even_when_reusing_pr_quality(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  code-quality:\n", 1)[1].split("\n  check:\n", 1)[0]
        self.assertNotIn("if:", job.split("    steps:", 1)[0])
        audit = workflow_step(job, "Audit locked PHP dependencies")
        self.assertIn("run: make quality-audit", audit)
        self.assertNotIn("if:", audit)
        self.assertNotIn("continue-on-error", job)
        for name in ("Install locked PHP quality tools", "Check first-party WordPress code quality",
                     "Build WordPress change impact report"):
            self.assertIn("if: needs.plan.outputs.reuse != 'true'", workflow_step(job, name))

    def test_every_integration_suite_runs_in_its_own_parallel_job(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  wordpress-integration:\n", 1)[1]
        self.assertIn("suite: ${{ fromJSON(needs.plan.outputs.suites) }}", job)
        suites = SUITES
        self.assertIn("fail-fast: false", job)
        commands = {
            "behaviour": "Run isolated WordPress behaviour tests",
            "visual-1": "Run isolated WordPress visual regression tests",
            "visual-2": "Run isolated WordPress visual regression tests",
            "reader-shell": "make reader-browser-test",
            "api-gallery": "ops/integration/api-gallery.sh",
            "article-cards": "ops/integration/article-cards.sh",
            "card-changes": "ops/integration/card-changes.sh",
            "bg-games": "ops/integration/bg-games.sh",
            "bg-video": "ops/integration/bg-video.sh",
            "assemble": "ops/integration/assemble.sh",
            "bg-strategies": "ops/integration/bg-strategies.sh",
            "ad-slots": "ops/integration/ad-slots.sh",
            "editor-toolbar": "ops/integration/editor-toolbar.sh",
            "bg-timewarp": "ops/integration/bg-timewarp.sh",
            "bg-heroes": "ops/integration/bg-heroes.sh",
            "card-library": "ops/integration/card-library.sh",
            "archetypes": "ops/integration/archetypes.sh",
            "meta": "ops/integration/meta.sh",
            "matchups": "ops/integration/matchups.sh",
            "arena-legendaries": "ops/integration/arena-legendaries.sh",
            "arena-class-tiers": "ops/integration/arena-class-tiers.sh",
            "arena-card-tiers": "ops/integration/arena-card-tiers.sh",
            "expansions": "ops/integration/expansions.sh",
            "nav-menu": "ops/integration/nav-menu.sh",
            "site-header": "ops/integration/site-header.sh",
            "page-promos": "ops/integration/page-promos.sh",
            "article-images": "ops/integration/article-images.sh",
            "shortcodes-gallery": "ops/integration/shortcodes-gallery.sh",
            "hs-roles": "ops/integration/hs-roles.sh",
            "hearthpulse-users": "ops/integration/hearthpulse-users.sh",
            "image-frame": "ops/integration/image-frame.sh",
        }
        self.assertEqual(sorted(commands), sorted(suites))
        steps = job.split("\n      - ")
        for suite, command in commands.items():
            owners = [step for step in steps if command in step]
            self.assertEqual(1, len(owners), command)
            condition = (
                "if: matrix.suite == 'visual-1' || matrix.suite == 'visual-2'"
                if suite.startswith("visual-")
                else f"if: matrix.suite == '{suite}'"
            )
            self.assertIn(condition, owners[0])
        self.assertIn("name: playwright-report-${{ matrix.suite }}", job)

    def test_visual_suite_builds_only_the_fixtures_it_screenshots(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        behaviour = workflow_step(quality, "Run isolated WordPress behaviour tests")
        visual = workflow_step(quality, "Run isolated WordPress visual regression tests")
        self.assertIn("RUN_PERFORMANCE: '1'", behaviour)
        self.assertIn("HS_ADMIN_PERF_SAMPLES: '7'", behaviour)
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
        self.assertLess(early_exit, script.index("media-upload.mjs"))
        self.assertLess(early_exit, script.index("tests/editor-ai/run.sh"))

    def test_visual_suite_is_split_across_two_machines(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        self.assertTrue({"visual-1", "visual-2"}.issubset(SUITES))
        visual = workflow_step(quality, "Run isolated WordPress visual regression tests")
        self.assertIn("VISUAL_SHARD: ${{ matrix.suite == 'visual-1' && '1/2' || '2/2' }}", visual)
        runner = (ROOT / "ops/integration/run.sh").read_text(encoding="utf-8")
        self.assertIn('visual_command+=("--shard=$VISUAL_SHARD")', runner)
        self.assertLess(runner.index("^[1-9][0-9]*/[1-9][0-9]*$"), runner.index("--shard=$VISUAL_SHARD"))

    def test_staging_stops_stale_automatic_measurements_before_replacing_the_site(self) -> None:
        staging = (WORKFLOWS / "deploy-staging.yml").read_text(encoding="utf-8")
        name = "Stop automatic measurements of the outgoing revision"
        self.assertLess(
            staging.index(f"      - name: {name}"),
            staging.index("      - name: Deploy isolated staging"),
        )
        runs = [
            {"id": 1, "workflow": "admin-performance-staging.yml", "status": "in_progress", "event": "workflow_run"},
            {"id": 2, "workflow": "admin-performance-staging.yml", "status": "queued", "event": "workflow_run"},
            {"id": 3, "workflow": "admin-performance-staging.yml", "status": "in_progress", "event": "workflow_dispatch"},
            {"id": 4, "workflow": "quality.yml", "status": "in_progress", "event": "push"},
        ]
        calls = run_script(step_script("deploy-staging.yml", name), {}, workflow_runs=runs)
        # Only automatic measurements are stopped; manual runs and other workflows stay.
        self.assertEqual([1, 2], sorted(calls["cancelled"]))
        self.assertIn("Stopped admin performance runs", calls["notice"][0])
        self.assertEqual([], run_script(step_script("deploy-staging.yml", name), {})["cancelled"])

    def stop_measurements(self, runs):
        name = "Stop automatic measurements of the outgoing revision"
        return run_script(step_script("deploy-staging.yml", name), {}, workflow_runs=runs)

    def test_measurement_listed_twice_is_cancelled_once(self) -> None:
        run = {"id": 5, "workflow": "admin-performance-staging.yml", "status": "in_progress",
               "listedAs": ["queued", "in_progress"], "event": "workflow_run"}
        calls = self.stop_measurements([run])
        self.assertEqual(([5], []), (calls["cancelled"], calls["failed"]))

    def test_measurement_that_finished_meanwhile_does_not_block_staging(self) -> None:
        run = {"id": 6, "workflow": "admin-performance-staging.yml", "status": "in_progress",
               "event": "workflow_run", "onCancel": "finished-meanwhile"}
        self.assertEqual([], self.stop_measurements([run])["failed"])

    def test_staging_is_not_replaced_under_a_measurement_that_keeps_running(self) -> None:
        stuck = {"id": 7, "workflow": "admin-performance-staging.yml", "status": "in_progress",
                 "event": "workflow_run", "onCancel": "stuck"}
        failed = self.stop_measurements([stuck])["failed"]
        self.assertEqual(1, len(failed))
        self.assertIn("still measure staging after 90 s", failed[0])
        rejected = dict(stuck, id=8, onCancel="rejected")
        self.assertIn("500 server error", self.stop_measurements([rejected])["failed"][0])

    def test_measurements_stop_on_cancellation(self) -> None:
        admin = (WORKFLOWS / "admin-performance-staging.yml").read_text(encoding="utf-8")
        measure = admin.split("\n  restored-media:\n", 1)[0]
        measurements = [
            step for step in measure.split("\n      - ")[1:]
            if "node ops/performance/" in step
        ]
        self.assertGreaterEqual(len(measurements), 4)
        for step in measurements:
            self.assertNotIn("if: always()", step, step.splitlines()[0])

    def test_check_runs_prerequisites_in_parallel_beside_code_quality(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        check = quality.split("\n  check:\n", 1)[1].split("\n  mutation:\n", 1)[0]
        code_quality = quality.split("\n  code-quality:\n", 1)[1].split("\n  check:\n", 1)[0]
        self.assertIn("MAKEFLAGS: --jobs=4 --output-sync=target", check)
        self.assertIn("run: make check", check)
        self.assertNotIn("make code-quality", check)
        for target in ("make code-quality", "make quality-audit", "make change-impact"):
            self.assertIn(target, code_quality)

    def test_deployments_do_not_repeat_checks_quality_already_passed(self) -> None:
        staging = (WORKFLOWS / "deploy-staging.yml").read_text(encoding="utf-8")
        gate = workflow_step(staging, "Run quality gate")
        self.assertIn("if: github.event_name == 'workflow_dispatch'", gate)
        self.assertIn("run: make check", gate)
        # workflow_run deployments only start after a successful Quality run.
        self.assertIn("github.event.workflow_run.conclusion == 'success'", staging)
        production = (WORKFLOWS / "promote-production.yml").read_text(encoding="utf-8")
        self.assertNotIn("run: make check", production)
        self.assertIn("has no successful staging deployment", production)

    def run_retry(self, watch_ok=True, staged_at=None, main_moves_at=None, runs=None, attempt=1, current=None):
        """Execute the retry step with a scripted `gh`; one tick per deployments call."""
        retry = (WORKFLOWS / "quality-retry.yml").read_text(encoding="utf-8")
        script = textwrap.dedent(retry.split("        run: |\n", 1)[1])
        scenario = {
            "sha": SHA,
            "watch_ok": watch_ok,
            "staged_at": staged_at,
            "main_moves_at": main_moves_at,
            "runs": runs or [],
            "attempt": attempt,
            "current": attempt if current is None else current,
        }
        fake_gh = textwrap.dedent(
            r'''
            #!/usr/bin/env python3
            import json, os, subprocess, sys
            state = os.environ["FAKE_STATE"]
            scenario = json.load(open(os.path.join(state, "scenario.json")))
            tick_file = os.path.join(state, "tick")
            tick = int(open(tick_file).read()) if os.path.exists(tick_file) else 0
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
            elif args[:2] == ["run", "watch"]:
                sys.exit(0 if scenario["watch_ok"] else 1)
            elif args[:2] == ["workflow", "run"]:
                with open(os.path.join(state, "dispatches"), "a") as handle:
                    handle.write(f"{tick} {' '.join(args)}\n")
            elif args[:2] == ["run", "list"]:
                jq([dict({"headSha": scenario["sha"]}, **run) for run in scenario["runs"]
                    if run.get("from", 0) <= tick])
            elif args[0] == "api" and "/actions/runs/" in args[1]:
                jq({"run_attempt": current, "status": "completed"})
            elif args[0] == "api" and "/deployments?" in args[1]:
                tick += 1
                open(tick_file, "w").write(str(tick))
                staged = scenario["staged_at"] is not None and tick >= scenario["staged_at"]
                # Admin performance jobs leave `ref: main` records for the same SHA.
                records = [{"ref": "main", "sha": scenario["sha"]}]
                if staged:
                    records.append({"ref": scenario["sha"], "sha": scenario["sha"]})
                jq(records)
            elif args[0] == "api" and args[1].endswith("/commits/main"):
                moved = scenario["main_moves_at"] is not None and tick >= scenario["main_moves_at"]
                jq({"sha": "f" * 40 if moved else scenario["sha"]})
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

    def test_retry_confirms_the_normal_staging_deployment(self) -> None:
        code, sent, _ = self.run_retry(staged_at=8)
        self.assertEqual((0, []), (code, sent))

    def test_retry_never_deploys_and_reports_when_staging_does_not_follow(self) -> None:
        code, sent, output = self.run_retry(staged_at=None)
        self.assertEqual((1, []), (code, sent))
        self.assertIn("was not staged within 10 minutes", output)
        # A staging record that appears only after the bound is still reported.
        self.assertEqual((1, []), self.run_retry(staged_at=21)[:2])

    def test_retry_stops_when_main_moves_on(self) -> None:
        self.assertEqual((0, []), self.run_retry(main_moves_at=2)[:2])

    def test_retry_hands_over_after_attempt_two_and_reports_after_three(self) -> None:
        code, sent, output = self.run_retry(watch_ok=False, attempt=1)
        self.assertEqual((0, []), (code, sent))
        self.assertIn("the next retry takes over", output)
        code, sent, output = self.run_retry(watch_ok=False, attempt=2)
        self.assertEqual((1, []), (code, sent))
        self.assertIn("Quality failed three times", output)
        # The second retry confirms staging as well when its attempt passes.
        self.assertEqual((0, []), self.run_retry(staged_at=1, attempt=2)[:2])

    def test_retry_reruns_exactly_once_per_event_and_skips_stale_events(self) -> None:
        self.run_retry(staged_at=1, attempt=1)
        self.assertEqual(1, self.reruns)
        # A human already re-ran (attempt 3) while the attempt-2 event waited.
        code, sent, output = self.run_retry(attempt=2, current=3)
        self.assertEqual((0, [], 0), (code, sent, self.reruns))
        self.assertIn("nothing to retry", output)

    def test_main_quality_failure_is_retried_twice_and_staging_follows(self) -> None:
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
        self.assertIn("gh run watch \"$RUN_ID\" --exit-status", retry)
        # It re-runs Quality only; deploying stays with Deploy staging's own queue.
        self.assertNotIn("gh workflow run", retry)

    def test_parallel_suites_install_the_pinned_wp_cli_with_retries(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  wordpress-integration:\n", 1)[1]
        step = workflow_step(job, "Install pinned WP-CLI")
        self.assertIn(
            "WP_CLI_SHA256: ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c",
            quality,
        )
        self.assertIn("actions/cache/restore@", job)
        self.assertIn("wp-cli-${{ env.WP_CLI_VERSION }}-${{ env.WP_CLI_SHA256 }}", job)
        self.assertIn("bash ops/ci/prepare-wp-cli.sh", step)
        self.assertNotIn("tools: wp-cli", job)
        self.assertLess(job.index("Install pinned WP-CLI"), job.index("ops/integration/run.sh"))

    def test_only_the_host_browser_suite_installs_host_browsers(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        step = workflow_step(quality, "Install reader regression browser")
        self.assertIn("if: matrix.suite == 'reader-shell'", step)
        # Every other suite starts its browser inside the pinned Playwright image.
        for script in ("ops/integration/api-gallery.sh", "ops/integration/article-cards.sh",
                       "ops/integration/card-changes.sh", "tests/editor-ai/run.sh"):
            text = (ROOT / script).read_text(encoding="utf-8")
            self.assertIn("mcr.microsoft.com/playwright@sha256:", text, script)

    def test_php_syntax_check_uses_every_core_one_file_per_process(self) -> None:
        makefile = (ROOT / "Makefile").read_text(encoding="utf-8")
        lint = makefile.split("\nphp-lint:\n", 1)[1].split("\n\n", 1)[0]
        # PHP before 8.3 lints only the first file given to `php -l`.
        self.assertIn("xargs -0 -n 1 -P", lint)
        self.assertIn("php -l", lint)


if __name__ == "__main__":
    unittest.main()
