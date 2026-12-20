"""Execute the trusted cleanup script against replaceable GitHub responses."""
import json
from pathlib import Path
import subprocess
import textwrap
import unittest


WORKFLOW = Path(__file__).resolve().parents[1] / ".github/workflows/quality-cleanup.yml"


def run(number, pr=17, **changes):
    record = dict(id=number, workflow_id=88, run_number=number, run_attempt=1,
                  event="merge_group", path=".github/workflows/quality.yml",
                  head_repository={"full_name": "org/site"}, status="queued",
                  head_branch=f"gh-readonly-queue/main/pr-{pr}-{number:040x}",
                  head_sha=f"{number+1000:040x}")
    return dict(record, **changes)


def execute(runs, current=None, live=None, changed=None, error=404):
    current = current or run(100)
    script = textwrap.dedent(WORKFLOW.read_text().split("script: |\n", 1)[1])
    harness = """
const {runs, current, live, changed, error} = JSON.parse(process.argv[1]);
const context = {repo: {owner:'org',repo:'site'}, payload:{workflow_run:current}};
const core = {info:()=>{}, warning:()=>{}};
const cancelled = [];
const github = {rest:{
  actions:{
    listWorkflowRuns: async () => ({data:{workflow_runs:runs}}),
    getWorkflowRun: async ({run_id}) => ({data:changed || runs.find(r=>r.id===run_id)}),
    cancelWorkflowRun: async ({run_id}) => cancelled.push(run_id)
  },
  git:{getRef:async ({ref}) => {
    const found = live.find(r=>'heads/'+r.head_branch === ref);
    if (!found) throw Object.assign(new Error('ref unavailable'),{status:error});
    return {data:{object:{sha:found.head_sha}}};
  }}
}};
(async () => {
""" + script + "\n})().then(()=>console.log(JSON.stringify(cancelled)));"
    data = dict(runs=runs, current=current, live=[current] if live is None else live,
                changed=changed, error=error)
    return json.loads(subprocess.check_output(["node", "-e", harness, json.dumps(data)], timeout=5))


class QueueCleanupTests(unittest.TestCase):
    def test_only_trusted_workflow_requests_can_write(self):
        source = WORKFLOW.read_text()
        for value in ("workflow_run:", "workflows: [Quality]", "types: [requested]",
                      "actions: write", "contents: read", "workflow_run.event == 'merge_group'",
                      "workflow_run.head_repository.full_name == github.repository"):
            self.assertIn(value, source)
        self.assertNotIn("checkout", source)
        self.assertNotIn("$" + "{{", source.split("script: |")[1])

    def test_twenty_groups_only_cancel_the_replaced_one(self):
        groups = [run(i, pr=i) for i in range(1, 21)]
        self.assertEqual([17], execute(groups))
        self.assertEqual([], execute(groups, live=[*groups, run(100)]))
        self.assertEqual([17], execute([run(17, head_branch=run(100)["head_branch"], status="in_progress")]))

    def test_preserve_newer_unrelated_and_retried_runs(self):
        self.assertEqual([], execute([run(1, head_sha=run(100)["head_sha"])]))
        for change in (dict(event="push"), dict(event="pull_request"), dict(head_branch="main"),
                       dict(head_repository=None), dict(head_repository=dict(full_name="org/other")),
                       dict(workflow_id=22), dict(path=".github/workflows/other.yml"),
                       dict(run_attempt=2), dict(head_sha="bad"),
                       dict(head_branch=run(1)["head_branch"].replace("main/", "other/"))):
            with self.subTest(change=change):
                self.assertEqual([], execute([run(1, **change), run(101), run(2, status="completed")]))
                self.assertEqual([], execute([run(1)], current=run(100, **change)))

    def test_races_and_unknown_ref_state_are_safe(self):
        for kwargs in (dict(live=[]), dict(live=[run(100, head_sha="0"*40)]),
                       dict(error=403), dict(changed=run(1, status="completed")),
                       dict(changed=run(1, run_attempt=2))):
            self.assertEqual([], execute([run(1)], **kwargs))
