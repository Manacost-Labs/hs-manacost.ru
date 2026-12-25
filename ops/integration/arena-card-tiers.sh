#!/usr/bin/env bash
# Arena card tier list pages on a disposable integration WordPress with the Newspaper theme.
# WP_TEST_PORT=<free port> avoids collisions with other worktrees' stacks.
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
mode=${1:---all}
case "$mode" in
    --all|--reuse|--functional|--perf) ;;
    *) echo 'Expected --all, --reuse, --functional or --perf' >&2; exit 2 ;;
esac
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
mkdir -p .artifacts/arena-card-tiers/screenshots "$site/.integration/arena-card-tiers"
cp tests/fixtures/arena-card-tiers/view.json "$site/.integration/arena-card-tiers/"
cp tests/arena-card-tiers/setup.php "$site/.integration/arena-card-tiers-setup.php"
cp tests/arena-card-tiers/verify.php "$site/.integration/arena-card-tiers-verify.php"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/arena-card-tiers-setup.php > .artifacts/arena-card-tiers/fixture.json
if [[ "$mode" != --perf ]]; then
    parts=(tests/arena-card-tiers/browser.mjs)
    # The page checks of the measured swaps belong to every run. Functional runs do one round of them beside the
    # other checks and leave the time to the nightly budgets.
    if [[ "$mode" == --functional ]]; then parts+=(tests/arena-card-tiers/perf.mjs); fi
    integration_browsers 1 "${#parts[@]}"
    "${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
        -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS=report -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node tests/support/run-parts.mjs "${parts[@]}"
fi
# The frame budget of production-size swaps, in a container of its own: under a one-CPU quota the browser's other
# threads stall the page's main thread at random (tests/arena-card-tiers/perf.mjs); CPU throttling models the slow phone.
if [[ "$mode" != --functional ]]; then
    "${docker_command[@]}" run --rm --network host --ipc=host "$(integration_perf_cpus 2)" --memory=1g --pids-limit=256 \
        -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
        'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
        node tests/arena-card-tiers/perf.mjs
fi
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/arena-card-tiers-verify.php
if [[ "$mode" == --perf ]]; then
    exit 0
fi
# Clean-port and SEO gate on the HTML a reader gets with an SEO plugin, as on production (IndexPilot);
# the plugin is switched off again so a reused stack stays as the other suites expect it.
port=${WP_TEST_PORT:-8888}
if [[ ! -d "$site/wp-content/plugins/indexpilot" ]]; then
    cp -a wordpress/plugins/indexpilot "$site/wp-content/plugins/"
fi
"${compose[@]}" run --rm -T cli plugin activate indexpilot --quiet
audit_status=0
# The audit holds a page to the production origin: the test host is mapped to it, as home_url() is there.
audit() {
    local name=$1 path=$2
    echo "audit $name"
    shift 2
    curl --fail --silent --show-error "http://127.0.0.1:$port$path" \
        | sed "s#http://127.0.0.1:$port#https://hs-manacost.ru#g" \
        | python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py \
        --file /dev/stdin --host primary "$@" || audit_status=1
}
audit overview /arena/card-tier-list/ --expect-canonical https://hs-manacost.ru/arena/card-tier-list/
audit mage /arena/card-tier-list/mage/ --expect-canonical https://hs-manacost.ru/arena/card-tier-list/mage/
audit filtered '/arena/card-tier-list/mage/?tier=S' --expect-noindex --expect-canonical https://hs-manacost.ru/arena/card-tier-list/mage/
"${compose[@]}" run --rm -T cli plugin deactivate indexpilot --quiet
exit "$audit_status"
