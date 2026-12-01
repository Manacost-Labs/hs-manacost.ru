import json
import re
import subprocess
import textwrap
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
WORKFLOWS = ROOT / ".github/workflows"
SHA = "a" * 40
NEWER = "b" * 40
OLDER = "c" * 40

# Runs the inline `actions/github-script` body against a recorded GitHub API.
HARNESS = r"""
const scenario = JSON.parse(process.argv[1]);
const calls = { compare: [], dispatch: [], notice: [] };
const github = { rest: {
  repos: {
    listDeployments: async () => ({ data: scenario.deployments }),
    compareCommitsWithBasehead: async ({ basehead }) => {
      calls.compare.push(basehead);
      return { data: { status: scenario.compare[basehead] || 'diverged' } };
    },
    listDeploymentStatuses: async ({ deployment_id }) => ({
      data: (scenario.statuses[deployment_id] || []).map((state) => ({ state })),
    }),
  },
  actions: {
    createWorkflowDispatch: async (request) => { calls.dispatch.push(request); },
  },
} };
const context = { repo: { owner: 'Manacost-Labs', repo: 'hs-manacost.ru' } };
const core = { notice: (message) => calls.notice.push(message) };
process.env.DEPLOY_SHA = scenario.sha;
process.env.SKIP_NOVOSIBIRSK = scenario.skip;
const body = require('fs').readFileSync(0, 'utf8');
const AsyncFunction = Object.getPrototypeOf(async () => {}).constructor;
new AsyncFunction('github', 'context', 'core', body)(github, context, core)
  .then(() => process.stdout.write(JSON.stringify(calls)));
"""


def workflow_step(workflow: str, name: str) -> str:
    return workflow.split(f"      - name: {name}\n", 1)[1].split("\n      - ", 1)[0]


def promotion_script() -> str:
    staging = (WORKFLOWS / "deploy-staging.yml").read_text(encoding="utf-8")
    step = workflow_step(staging, "Queue production promotion of the verified revision")
    return textwrap.dedent(step.split("          script: |\n", 1)[1])


def run_promotion(deployments, compare=None, statuses=None, skip="false"):
    scenario = {
        "sha": SHA,
        "skip": skip,
        "deployments": deployments,
        "compare": compare or {},
        "statuses": statuses or {},
    }
    result = subprocess.run(
        ["node", "-e", HARNESS, json.dumps(scenario)],
        input=promotion_script(),
        capture_output=True,
        text=True,
        check=True,
        cwd=ROOT,
    )
    return json.loads(result.stdout)


class AutomaticPromotionTests(unittest.TestCase):
    def test_verified_staging_revision_is_queued_for_production(self) -> None:
        calls = run_promotion([{"id": 1, "ref": SHA, "sha": SHA}], skip="true")

        self.assertEqual(1, len(calls["dispatch"]))
        dispatch = calls["dispatch"][0]
        self.assertEqual("promote-production.yml", dispatch["workflow_id"])
        self.assertEqual("main", dispatch["ref"])
        self.assertEqual({"commit_sha": SHA, "skip_novosibirsk": "true"}, dispatch["inputs"])

    def test_production_is_never_sent_back_behind_a_newer_verified_revision(self) -> None:
        calls = run_promotion(
            [{"id": 2, "ref": NEWER, "sha": NEWER}],
            compare={f"{SHA}...{NEWER}": "ahead"},
            statuses={"2": ["in_progress", "success"]},
        )

        self.assertEqual([], calls["dispatch"])
        self.assertIn(NEWER, calls["notice"][0])

    def test_unverified_or_older_revisions_do_not_block_promotion(self) -> None:
        calls = run_promotion(
            [
                {"id": 2, "ref": NEWER, "sha": NEWER},
                {"id": 3, "ref": OLDER, "sha": OLDER},
            ],
            compare={f"{SHA}...{NEWER}": "ahead", f"{SHA}...{OLDER}": "behind"},
            statuses={"2": ["failure"], "3": ["success"]},
        )

        self.assertEqual(1, len(calls["dispatch"]))

    def test_branch_ref_job_records_do_not_count_as_staging_verification(self) -> None:
        # `environment: staging` jobs create records with ref `main`, not an exact SHA.
        calls = run_promotion(
            [{"id": 4, "ref": "main", "sha": NEWER}],
            compare={f"{SHA}...{NEWER}": "ahead"},
            statuses={"4": ["success"]},
        )

        self.assertEqual([], calls["compare"])
        self.assertEqual(1, len(calls["dispatch"]))

    def test_promotion_follows_the_recorded_staging_deployment_and_can_be_switched_off(self) -> None:
        staging = (WORKFLOWS / "deploy-staging.yml").read_text(encoding="utf-8")
        record = staging.index("      - name: Record successful staging deployment")
        queue = staging.index("      - name: Queue production promotion of the verified revision")
        self.assertLess(record, queue)
        self.assertIn("  actions: write\n", staging.split("\njobs:", 1)[0])
        step = workflow_step(staging, "Queue production promotion of the verified revision")
        self.assertIn("if: vars.MANACOST_AUTO_PROMOTE != 'false'", step)
        self.assertIn("vars.MANACOST_NSK_MAINTENANCE == 'true'", step)

        production = (WORKFLOWS / "promote-production.yml").read_text(encoding="utf-8")
        self.assertIn("successful staging deployment", production)
        self.assertIn("cancel-in-progress: false", production)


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

    def test_every_integration_suite_runs_in_its_own_parallel_job(self) -> None:
        quality = (WORKFLOWS / "quality.yml").read_text(encoding="utf-8")
        job = quality.split("\n  wordpress-integration:\n", 1)[1]
        suites = re.search(r"suite: \[(.+)\]", job).group(1).split(", ")
        self.assertIn("fail-fast: false", job)
        commands = {
            "behaviour": "ops/integration/run.sh",
            "reader-shell": "make reader-browser-test",
            "api-gallery": "ops/integration/api-gallery.sh",
            "article-cards": "ops/integration/article-cards.sh",
            "card-changes": "ops/integration/card-changes.sh",
        }
        self.assertEqual(sorted(commands), sorted(suites))
        steps = job.split("\n      - ")
        for suite, command in commands.items():
            owners = [step for step in steps if command in step]
            self.assertEqual(1, len(owners), command)
            self.assertIn(f"if: matrix.suite == '{suite}'", owners[0])
        self.assertIn("name: playwright-report-${{ matrix.suite }}", job)

    def test_php_syntax_check_uses_every_core_one_file_per_process(self) -> None:
        makefile = (ROOT / "Makefile").read_text(encoding="utf-8")
        lint = makefile.split("\nphp-lint:\n", 1)[1].split("\n\n", 1)[0]
        # PHP before 8.3 lints only the first file given to `php -l`.
        self.assertIn("xargs -0 -n 1 -P", lint)
        self.assertIn("php -l", lint)


if __name__ == "__main__":
    unittest.main()
