#!/usr/bin/env bash
set -euo pipefail
task_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
task_env="$task_root/.artifacts/integration/runtime.env"
[[ -f "$task_env" ]] || { echo 'Start the disposable integration stack first' >&2; exit 2; }
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
# shellcheck source=ops/integration/scope.sh
source "$task_root/ops/integration/scope.sh"
compose=("${docker_command[@]}" compose --project-name "$(integration_project_name "$task_root")" --env-file "$task_env" -f "$task_root/ops/integration/compose.yml")
test_site="$task_root/.artifacts/integration/site"
test_fixture="$test_site/wp-content/mu-plugins/zz-editor-ai-test-fixture.php"
trap 'rm -f "$test_fixture"' EXIT
cp "$task_root/tests/editor-ai/fixture.php" "$test_fixture"
cp "$task_root/tests/editor-ai/integration.php" "$test_site/.integration/editor-ai.php"
"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/editor-ai.php
# Every WP-CLI container costs a second: each step below sets and reads all its options in one.
# The provider answers the browser parts after a realistic pause, two dozen times in a row. Runs that do not judge
# time wait less: the checks of a running request hold that request back themselves.
pause=1200 samples=5
if [[ "${HS_TIME_BUDGETS:-enforce}" == report ]]; then pause=200 samples=2; fi
post_id=$("${compose[@]}" run --rm -T cli eval "update_option( 'hs_editor_ai_test_delay_ms', $pause ); echo get_option( 'hs_editor_ai_test_post' );")
# The author fixture uses the existing disposable browser password without putting it in argv.
cp "$task_root/tests/editor-ai/draft-preview-fixture.php" "$test_site/.integration/draft-preview-fixture.php"
draft_post=$(
    set -a
    # shellcheck disable=SC1090
    source "$task_env"
    "${compose[@]}" run --rm -e WP_TEST_ADMIN_PASSWORD cli eval-file /var/www/html/.integration/draft-preview-fixture.php
)
# The administrator's editor and the author's preview link use different users and articles.
integration_browsers 2 2
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" --env-file "$task_env" \
    -e HS_EDITOR_AI_TEST_DISPOSABLE=1 -e "HS_EDITOR_AI_TEST_POST=$post_id" -e "HS_DRAFT_PREVIEW_TEST_POST=$draft_post" \
    -v "$task_root:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/support/run-parts.mjs tests/editor-ai/{browser,draft-preview}.mjs
# Queue samples with polling unable to run the worker: exercise real dispatch.
"${compose[@]}" run --rm cli eval 'delete_option( "hs_editor_ai_test_delay_ms" ); update_option( "hs_editor_ai_test_performance", 1 ); delete_option( "hs_editor_ai_budget_1" );'
"${docker_command[@]}" run --rm --network host --ipc=host --env-file "$task_env" \
    -e HS_EDITOR_AI_TEST_DISPOSABLE=1 -e HS_EDITOR_AI_PERF_PHASE=after -e "HS_EDITOR_AI_PERF_SAMPLES=$samples" -e "HS_EDITOR_AI_TEST_POST=$post_id" \
    -v "$task_root:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/editor-ai/performance.mjs
"${compose[@]}" run --rm cli eval 'delete_option( "hs_editor_ai_test_performance" ); delete_option( "hs_editor_ai_budget_1" );'
cp "$task_root/tests/editor-ai/revisions.php" "$test_site/.integration/editor-ai-revisions.php"
"${compose[@]}" run --rm cli eval-file /var/www/html/.integration/editor-ai-revisions.php
cp -a "$task_root/wordpress/plugins/hs-tooltip" "$test_site/wp-content/plugins/hs-tooltip"
cp "$task_root/tests/editor-ai/tooltip.php" "$test_site/.integration/editor-ai-tooltip.php"
"${compose[@]}" run --rm -e HS_EDITOR_AI_REAL_TOOLTIP=1 cli eval-file /var/www/html/.integration/editor-ai-tooltip.php
