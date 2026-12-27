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
out=.artifacts/fun-decks
mkdir -p "$out" "$site/.integration"
mu="$site/wp-content/mu-plugins"
integration_refresh_tool_modules "$mu"
cp -a wordpress/mu-plugins/hs-fun-decks{,.php} wordpress/mu-plugins/manacost-koloda-api.php "$mu/"
cp tests/fun-decks/setup.php "$site/.integration/fun-setup.php"
cp tests/archetypes/head-plugin.php "$mu/zz-fun-head.php"
if [[ "${1:-}" == --reuse ]]; then trap 'rm -f "$mu/zz-fun-head.php"' EXIT; fi
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
"${compose[@]}" run --rm -T cli eval-file /var/www/html/.integration/fun-setup.php
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
url="http://127.0.0.1:$port/fun-decks/"
curl -fsS "$url" > "$out/default.html"
curl -fsS "${url}?format=wild&hero=mage" > "$out/wild.html"
curl -fsS "${url}?hero=warrior" > "$out/empty-warrior.html"
grep -q 'Милл Паладин' "$out/default.html"
grep -q 'data-hs-swap="fun-decks"' "$out/default.html"
grep -q 'Чудесный Чудастер — Маг' "$out/wild.html"
grep -q 'hs-fun-empty' "$out/empty-warrior.html"
grep -q 'Показать все классы' "$out/empty-warrior.html"
python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py --file "$out/default.html" --expect-canonical https://hs-manacost.ru/fun-decks/ --host primary
python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py --file "$out/wild.html" --expect-canonical https://hs-manacost.ru/fun-decks/ --host primary --expect-noindex
python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py --file "$out/empty-warrior.html" --expect-canonical https://hs-manacost.ru/fun-decks/ --host primary --expect-noindex
curl -fsS -H "Host: hs-manacost.com:$port" "$url" > "$out/mirror.html"
python3 .agents/skills/hearthpulse-page-port/scripts/audit_port_page.py --file "$out/mirror.html" --expect-canonical https://hs-manacost.ru/fun-decks/ --host mirror
integration_browsers 2 1
"${docker_command[@]}" run --rm --network host --ipc=host "${browser_limits[@]}" \
    -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/fun-decks/browser.mjs
