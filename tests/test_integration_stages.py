"""Run the integration dispatcher without Docker or external services."""
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]


class IntegrationStages(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        integration = self.root / "ops/integration"
        integration.mkdir(parents=True)
        for name in ("run.sh", "test.sh", "scope.sh"):
            shutil.copy(ROOT / "ops/integration" / name, integration)
        for name in ("media-upload-check.php", "performance-fixture.php"):
            (integration / name).touch()
        for name in ("tests/fixtures", "tests/card-library", "wordpress/plugins"):
            (self.root / name).parent.mkdir(exist_ok=True, parents=True)
            (self.root / name).symlink_to(ROOT / name)
        self.stub("ops/integration/start.sh", """
echo start
mkdir -p .artifacts/integration/site/{.integration,wp-content/{mu-plugins,plugins}}
touch .artifacts/integration/runtime.env
""")
        self.stub("ops/integration/stop.sh", "echo stop")
        self.stub("docker", """
case "$*" in
  *wordpress-tests.php*) echo functional; exit 23 ;;
  *performance-fixture.php*|*'option get hs_integration_post_id'*) echo 17 ;;
  *integration/media-upload.mjs*) echo uploader; touch .artifacts/integration/media-upload-report.json ;;
  *media-upload-check.php*) echo verify-upload ;;
  *collect-admin-performance.mjs*)
    echo admin
    touch .artifacts/admin-performance/raw/diagnostic-{plugins,users,settings,sql-callers}.json ;;
  *diagnose-article-save.mjs*) echo "save:$HS_INTEGRATION_EDITOR_MEDIA:$HS_INTEGRATION_EDITOR_BATCH_ONLY" ;;
  *diagnose-media-upload.mjs*) echo media ;;
  *collect-frontend-performance.mjs*) echo frontend ;;
  *'playwright test'*) echo visual ;;
esac
""")
        self.stub("ops/performance/build-admin-performance-report.py", "echo report")
        self.stub(".agents/skills/wordpress-admin-performance/scripts/evaluate_admin_performance.py",
                  'echo "budget:${1##*/}"; exit "${BUDGET_EXIT:-0}"')

    def stub(self, name, body):
        path = self.root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("#!/bin/bash\nset -e\n" + body + "\n")
        path.chmod(0o755)

    def invoke(self, stage="", expected=0, **env):
        result = subprocess.run(
            ["ops/integration/run.sh"], cwd=self.root, capture_output=True, text=True,
            env=dict(PATH=f"{self.root}:/usr/bin:/bin", HS_INTEGRATION_STAGE=stage, **env),
        )
        self.assertEqual(expected, result.returncode, result.stderr)
        return result.stdout.splitlines()

    def test_bad_stage_or_mixed_mode_cannot_start_or_stop_a_stack(self):
        self.assertEqual([], self.invoke("typo", 2))
        self.assertEqual([], self.invoke("behaviour", 2, HS_INTEGRATION_FIXTURES_ONLY="1"))
        self.assertEqual([], self.invoke("frontend-perf", 2, RUN_VISUAL="1"))

    def test_seed_rejects_nonlocal_or_reused_wordpress_before_writes(self):
        script = """
define('WP_CLI', true);
function wp_get_environment_type() { return $GLOBALS['env']; }
function home_url() { return 'http://' . $GLOBALS['host']; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function get_option($name) { return $GLOBALS['existing']; }
function get_user_by($field, $name) { return false; }
foreach ([['production', '127.0.0.1', false], ['local', 'example.invalid', false],
          ['local', '127.0.0.1', 17], ['local', '127.0.0.1', false]] as [$env, $host, $existing]) {
    try {
        require 'ops/integration/performance-fixture.php';
        exit(1);
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Fresh disposable WordPress fixture required.') exit(2);
    }
}
"""
        subprocess.run(["php", "-r", script], cwd=ROOT, check=True)

    def test_behaviour_failure_propagates_and_tears_down(self):
        self.assertEqual(["start", "functional", "stop"], self.invoke("behaviour", 23))

    def test_admin_only_runs_four_budgets_and_propagates_failure(self):
        expected = ["start", "admin", "budget:dashboard.json", "budget:posts-list.json",
                    "budget:media-library.json", "budget:post-editor.json", "stop"]
        self.assertEqual(expected, self.invoke("admin-perf"))
        self.assertEqual(expected, self.invoke("admin-perf", 1, BUDGET_EXIT="1"))

    def test_editor_owns_uploads_and_both_series_modes(self):
        for batch in ("true", "false"):
            self.assertEqual(
                ["start", "uploader", "verify-upload", f"save:true:{batch}", "media", "stop"],
                self.invoke("editor-media", HS_INTEGRATION_EDITOR_BATCH_ONLY=batch),
            )

    def test_frontend_does_not_run_admin_or_editor(self):
        self.assertEqual(["start", "frontend", "stop"], self.invoke("frontend-perf"))

    def test_local_combined_and_visual_dispatch_remain_available(self):
        self.stub("ops/integration/test.sh", 'echo "tests:${HS_INTEGRATION_FIXTURES_ONLY:-0}"')
        self.assertEqual(["start", "tests:0", "stop"], self.invoke())
        self.assertEqual(["start", "tests:1", "visual", "stop"],
                         self.invoke(RUN_VISUAL="1", HS_INTEGRATION_FIXTURES_ONLY="1"))
        result = self.invoke(RUN_PERFORMANCE="1")
        self.assertEqual(["start", "tests:0", "admin"], result[:3])
        self.assertEqual(["save::", "media", "frontend", "stop"], result[-4:])
