#!/usr/bin/env bash
# VIP lock ([vip_locker]): reader-facing lock for every theme, no locked text in anonymous responses,
# unlock end to end, and the editor preview that fits the whole lock. Disposable WordPress with Newspaper.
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
mkdir -p .artifacts/vip-locker "$site/.integration"
# A fresh copy of the plugin under test, also when reusing a stack.
rm -rf "$site/wp-content/plugins/koloda-vip-locker"
cp -a wordpress/plugins/koloda-vip-locker "$site/wp-content/plugins/koloda-vip-locker"
find "$site/wp-content/plugins/koloda-vip-locker" -type d -exec chmod 0755 {} +
find "$site/wp-content/plugins/koloda-vip-locker" -type f -exec chmod 0644 {} +
cp tests/vip-locker/setup.php "$site/.integration/vip-locker-setup.php"
chmod 0644 "$site/.integration/vip-locker-setup.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm cli plugin activate koloda-vip-locker --quiet
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/vip-locker-setup.php > .artifacts/vip-locker/fixture.json
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/vip-locker/browser.mjs
echo 'VIP locker integration: PASS (every theme renders the 4.1 lock, nothing locked reaches anonymous responses, unlock works, the editor preview fits)'
