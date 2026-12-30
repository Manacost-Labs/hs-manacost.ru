#!/usr/bin/env bash
# Real WordPress, Newspaper, shared archetype importer and local HTTP fixtures.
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
        echo 'Integration stack already active in this worktree.' >&2
        exit 2
    fi
    trap '"$ROOT_DIR/ops/integration/stop.sh"' EXIT
    "$ROOT_DIR/ops/integration/start.sh"
fi
site="$ROOT_DIR/.artifacts/integration/site"
out=.artifacts/meta
mkdir -p "$out" "$site/.integration/archetypes"
cp tests/fixtures/archetypes/*.json "$site/.integration/archetypes/"
cp tests/archetypes/setup.php "$site/.integration/meta-setup.php"
cp tests/meta/verify.php "$site/.integration/meta-verify.php"
plugins="$site/wp-content/mu-plugins"
cp -a wordpress/mu-plugins/hs-meta{,.php} "$plugins/"
cp wordpress/mu-plugins/hs-manacost-site-header/tree.php "$plugins/hs-manacost-site-header/"
cp tests/archetypes/head-plugin.php "$plugins/zz-meta-head-fixture.php"
cp tests/meta/api-fixture.php "$plugins/zz-meta-api-fixture.php"
chmod -R a+rX "$plugins/hs-meta" "$plugins/hs-meta.php" "$plugins/zz-meta-head-fixture.php" "$plugins/zz-meta-api-fixture.php" "$plugins/hs-manacost-site-header/tree.php" "$site/.integration"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
cli() { "${compose[@]}" run --rm -T cli "$@"; }
cli option update hs_manacost_site_header 1 --quiet
cli eval-file /var/www/html/.integration/meta-setup.php > "$out/fixture.json"
cli eval-file /var/www/html/.integration/meta-verify.php
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
audit() {
    local headers=()
    if [[ $3 == mirror ]]; then
        headers=(-H "Host: hs-manacost.com:$port" -D "$out/$2.headers")
    fi
    curl -fsS "${headers[@]}" "http://127.0.0.1:$port$1" > "$out/$2.html"
    if [[ $3 == mirror ]]; then
        grep -Eiq '^X-Manacost-Mirror: active[[:space:]]*$' "$out/$2.headers"
        grep -Eiq '^X-Robots-Tag: noindex, follow[[:space:]]*$' "$out/$2.headers"
    fi
    python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py --file "$out/$2.html" \
        --host "$3" --expect-canonical "https://hs-manacost.ru${1%%\?*}" "${@:4}"
}
audit /meta/ standard primary
audit /meta/wild/ wild primary
audit /meta/brawl/ brawl primary
audit /meta/ standard-mirror mirror
audit /meta/wild/ wild-mirror mirror
audit '/meta/?rank=legend' filtered primary --expect-noindex
audit '/meta/?vs=mage' opponent primary --expect-noindex
cli option update blog_public 0 --quiet
audit /meta/ hidden staging
cli option update blog_public 1 --quiet
# On a busy many-core host Chromium can spend the quota across many threads and stall until its next period.
# Optionally bind the same two-CPU budget to two local CPUs. Keep CI portable across different host CPU IDs.
affinity=("$(integration_perf_cpus 2)")
if [[ -n ${HS_META_CPUSET:-} ]]; then
    [[ "$HS_META_CPUSET" =~ ^[0-9]+,[0-9]+$ ]] || exit 2
    affinity=(--cpus=2 "--cpuset-cpus=$HS_META_CPUSET")
fi
"${docker_command[@]}" run --rm --network host --ipc=host "${affinity[@]}" --memory=1g --pids-limit=256 \
    -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/meta/browser.mjs
