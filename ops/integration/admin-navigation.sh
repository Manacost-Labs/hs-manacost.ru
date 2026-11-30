#!/usr/bin/env bash
# Faster wp-admin switches in a disposable WordPress: the PWA worker stays out of wp-admin (readers keep the
# offline fallback) and safe admin screens are prefetched on hover (hs-admin-instant-nav).
# HS_SW_BASELINE=<path to another service-worker.js> also measures that version for comparison.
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
cp wordpress/mu-plugins/hs-admin-instant-nav.php "$site/wp-content/mu-plugins/"
chmod 0644 "$site/wp-content/mu-plugins/hs-admin-instant-nav.php"
# ops/deploy.sh publishes public/* at the site root; the stack does not, so copy what the worker needs.
cp public/offline.html "$site/offline.html"
cp -a public/pwa-icons "$site/"
cp public/service-worker.js "$site/service-worker.js"
chmod -R a+rX "$site/offline.html" "$site/pwa-icons" "$site/service-worker.js"
chmod a+w "$site/service-worker.js"
baseline_env=()
[[ -n ${HS_SW_BASELINE:-} ]] && baseline_env=(--env "HS_SW_BASELINE=$HS_SW_BASELINE" --env "HS_SW_SAMPLES=${HS_SW_SAMPLES:-8}")
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
    "${baseline_env[@]}" -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/admin-navigation/browser.mjs
echo 'Admin navigation integration: PASS'
