#!/usr/bin/env bash
# New site header (hs-manacost-site-header) on a disposable integration WordPress with the Newspaper theme.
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
mkdir -p .artifacts/site-header/screenshots "$site/.integration"
cp tests/site-header/setup.php "$site/.integration/site-header-setup.php"
cp tests/site-header/verify.php "$site/.integration/site-header-verify.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/site-header-setup.php > .artifacts/site-header/fixture.json
integration_browsers 1 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/site-header/browser.mjs
# The trailer under the new header (hs-site-trailer): without its videos the pages above had none of it.
mkdir -p .artifacts/site-trailer
cp tests/site-trailer/film.webm "$site/.integration/site-trailer-film.webm"
cp tests/site-trailer/setup.php "$site/.integration/site-trailer-setup.php"
cp tests/site-trailer/ends.php "$site/wp-content/mu-plugins/integration-site-trailer.php"
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/site-trailer-setup.php > .artifacts/site-trailer/fixture.json
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/site-trailer/browser.mjs
"${compose[@]}" run --rm -T cli option update hs_site_trailer_disabled 1
"${docker_command[@]}" run --rm --network host -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/site-trailer/browser.mjs off
# Rollback path: the same page with the option off.
"${compose[@]}" run --rm -T cli option update hs_manacost_site_header 0
"${docker_command[@]}" run --rm --network host -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/site-header/off.mjs
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/site-header-verify.php
