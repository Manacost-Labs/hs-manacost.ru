#!/usr/bin/env bash
# Arena legendary groups page on a disposable integration WordPress with the Newspaper theme.
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
if [[ "${1:-}" != --reuse ]]; then
    if [[ -n $("${docker_command[@]}" ps --filter "label=com.docker.compose.project=$PROJECT_NAME" --format '{{.ID}}') ]]; then
        echo 'This worktree already has an active integration stack; use --reuse only for an owned fixture.' >&2
        exit 2
    fi
    trap '"$ROOT_DIR/ops/integration/stop.sh"' EXIT
    "$ROOT_DIR/ops/integration/start.sh"
fi
site="$ROOT_DIR/.artifacts/integration/site"
mkdir -p .artifacts/arena-legendaries/screenshots "$site/.integration/arena-legendaries"
cp tests/fixtures/arena-legendaries/dataset.json "$site/.integration/arena-legendaries/"
cp tests/arena-legendaries/setup.php "$site/.integration/arena-legendaries-setup.php"
cp tests/arena-legendaries/verify.php "$site/.integration/arena-legendaries-verify.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
cp tests/arena-legendaries/portions-setup.php "$site/.integration/arena-legendaries-portions-setup.php"
integration_browsers 1 1
run_browser() {
    "${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
        -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node "$1"
}
# The dataset has seven groups, one portion; the portions are checked on a longer list first.
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/arena-legendaries-setup.php > .artifacts/arena-legendaries/fixture.json
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/arena-legendaries-portions-setup.php > .artifacts/arena-legendaries/portions.json
run_browser tests/arena-legendaries/portions.mjs
# The same reading again, from the client cache, brings the seven groups back.
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/arena-legendaries-setup.php > /dev/null
run_browser tests/arena-legendaries/browser.mjs
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/arena-legendaries-verify.php
