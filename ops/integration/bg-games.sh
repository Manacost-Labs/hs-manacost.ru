#!/usr/bin/env bash
# Battlegrounds games feed on a disposable integration WordPress with the Newspaper theme.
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
mkdir -p .artifacts/bg-games/screenshots "$site/.integration/bg-games"
cp tests/fixtures/bg-games/match.json tests/fixtures/bg-games/replay.json tests/fixtures/bg-games/catalog.json "$site/.integration/bg-games/"
cp tests/bg-games/setup.php "$site/.integration/bg-games-setup.php"
cp tests/bg-games/verify.php "$site/.integration/bg-games-verify.php"
# IndexPilot's head timing: output hooked on template_redirect (default priority) must reach the feed pages.
cp tests/bg-games/head-plugin.php "$site/wp-content/mu-plugins/zz-bg-games-head-fixture.php"
chmod 0644 "$site/wp-content/mu-plugins/zz-bg-games-head-fixture.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/bg-games-setup.php > .artifacts/bg-games/fixture.json
integration_browsers 1 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/bg-games/browser.mjs
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/bg-games-verify.php
