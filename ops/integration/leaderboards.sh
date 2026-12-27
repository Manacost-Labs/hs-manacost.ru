#!/usr/bin/env bash
# Leaderboards (/leaderboards/) on a disposable integration WordPress with the Newspaper theme.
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
integration_refresh_tool_modules "$site/wp-content/mu-plugins"
out=.artifacts/leaderboards
mkdir -p "$out" "$site/.integration"
cp tests/leaderboards/setup.php "$site/.integration/leaderboards-setup.php"
cp tests/leaderboards/provider.php "$site/.integration/leaderboards-provider.php"
head_fixture="$site/wp-content/mu-plugins/aa-leaderboards-head-fixture.php"
http_fixture="$site/wp-content/mu-plugins/aa-leaderboards-http-fixture.php"
cp tests/archetypes/head-plugin.php "$head_fixture"
cp tests/leaderboards/http.php "$http_fixture"
if [[ "${1:-}" == --reuse ]]; then
    trap 'rm -f "$head_fixture" "$http_fixture"' EXIT
fi
cp -a wordpress/mu-plugins/hs-leaderboards{,.php} "$site/wp-content/mu-plugins/"
cp wordpress/mu-plugins/manacost-koloda-api.php "$site/wp-content/mu-plugins/"
chmod -R a+rX "$site/wp-content/mu-plugins/hs-leaderboards" "$head_fixture" "$http_fixture" "$site"/.integration/leaderboards-*.php
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
url="http://127.0.0.1:$port/leaderboards/"
cli=("${compose[@]}" run --rm -T cli)
"${cli[@]}" eval-file /var/www/html/.integration/leaderboards-setup.php reset
curl -fsS "$url" > "$out/initial.html"
grep -q 'пока нет данных' "$out/initial.html"
grep -q 'noindex' "$out/initial.html"
"${cli[@]}" eval-file /var/www/html/.integration/leaderboards-setup.php
curl -fsS "$url" > "$out/board.html"
curl -fsS "${url}?region=AP" > "$out/filtered.html"
grep -q 'Alpha' "$out/board.html"
"${docker_command[@]}" run --rm --network host --ipc=host "$(integration_perf_cpus 2)" --tmpfs /tmp:rw,exec,nosuid,size=256m --memory=1g --pids-limit=256 \
    -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/leaderboards/browser.mjs
audit=.agents/skills/hearthpulse-page-port/scripts/audit_port_page.py
python3 "$audit" --file "$out/board.html" --host primary --expect-canonical https://hs-manacost.ru/leaderboards/
python3 "$audit" --file "$out/filtered.html" --host primary --expect-noindex --expect-canonical https://hs-manacost.ru/leaderboards/
"${cli[@]}" option update hs_leaderboards_disabled 1 --quiet
status=$(curl -sS -o "$out/off.html" -w '%{http_code}' "$url")
"${cli[@]}" option delete hs_leaderboards_disabled --quiet
[[ "$status" == 404 ]]
echo 'Leaderboards integration OK'
