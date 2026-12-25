#!/usr/bin/env bash
# Disposable WordPress and Newspaper, including the IndexPilot timing fixture.
set -euo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$root"
# shellcheck source=ops/integration/scope.sh
source "$root/ops/integration/scope.sh"
project=$(integration_project_name "$root")
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
if [[ -n $("${docker_command[@]}" ps --filter "label=com.docker.compose.project=$project" --format '{{.ID}}') ]]; then
    echo 'This checkout already has an active integration stack.' >&2
    exit 2
fi
trap '"$root/ops/integration/stop.sh"' EXIT
ops/integration/start.sh
install -m 644 tests/bg-games/head-plugin.php .artifacts/integration/site/wp-content/mu-plugins/zz-strategies-head.php
install -m 644 tests/bg-strategies/article.php .artifacts/integration/site/.integration/bg-strategy-article.php
compose=("${docker_command[@]}" compose --project-name "$project" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/bg-strategy-article.php
# The browser of this suite fills 1 GB. With Docker data in memory the kernel has nothing to drop and would kill it.
integration_browsers 1 2
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -e "WP_TEST_PORT=${WP_TEST_PORT:-8888}" -v "$root:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/bg-strategies/browser.mjs
