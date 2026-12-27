#!/usr/bin/env bash
# Matchup matrix (/matchups/) on a disposable integration WordPress with the Newspaper theme.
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
out=.artifacts/matchups
mkdir -p "$out" "$site/.integration"
cp tests/matchups/setup.php "$site/.integration/matchups-setup.php"
head_fixture="$site/wp-content/mu-plugins/aa-matchups-head-fixture.php"
cp tests/archetypes/head-plugin.php "$head_fixture"
# Load before the header registers, keeping the switch local to this suite.
echo "define( 'HS_MANACOST_SITE_HEADER', true );" >> "$head_fixture"
if [[ "${1:-}" == --reuse ]]; then
    trap 'rm -f "$head_fixture"' EXIT
fi
cp -a wordpress/mu-plugins/hs-matchups{,.php} "$site/wp-content/mu-plugins/"
cp wordpress/mu-plugins/hs-soft-nav/soft-nav.js "$site/wp-content/mu-plugins/hs-soft-nav/"
cp wordpress/mu-plugins/manacost-koloda-api.php "$site/wp-content/mu-plugins/"
cp wordpress/mu-plugins/hs-manacost-site-header/tree.php "$site/wp-content/mu-plugins/hs-manacost-site-header/"
cp wordpress/mu-plugins/manacost-color-scheme/toggle.js "$site/wp-content/mu-plugins/manacost-color-scheme/"
chmod -R a+rX "$site/wp-content/mu-plugins/hs-matchups" "$head_fixture"
compose=("${docker_command[@]}" compose --project-name "$PROJECT_NAME" --env-file .artifacts/integration/runtime.env -f ops/integration/compose.yml)
port=$(sed -n 's/^WP_TEST_PORT=//p' .artifacts/integration/runtime.env)
url="http://127.0.0.1:$port/matchups/"
cli=("${compose[@]}" run --rm -T cli)
"${cli[@]}" eval-file /var/www/html/.integration/matchups-setup.php reset
curl -fsS "$url" > "$out/initial.html"
grep -q 'Нет данных' "$out/initial.html"
grep -q 'noindex' "$out/initial.html"
"${cli[@]}" eval-file /var/www/html/.integration/matchups-setup.php
"${docker_command[@]}" run --rm --network host --ipc=host "$(integration_perf_cpus 2)" --tmpfs /tmp:rw,exec,nosuid,size=256m --memory=1g --pids-limit=256 \
    -e HS_PERF_CPU="${HS_PERF_CPU:-4}" -e HS_TIME_BUDGETS -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/matchups/browser.mjs
audit=.agents/skills/hearthpulse-page-port/scripts/audit_port_page.py
python3 "$audit" --file "$out/standard.html" --host primary --expect-canonical https://hs-manacost.ru/matchups/
python3 "$audit" --file "$out/wild.html" --host primary --expect-canonical https://hs-manacost.ru/matchups/wild/
python3 "$audit" --file "$out/filtered.html" --host primary --expect-noindex --expect-canonical https://hs-manacost.ru/matchups/
"${cli[@]}" option update hs_archetypes_disabled 1 --quiet
curl -fsS "$url" > "$out/catalogue-off.html"
"${cli[@]}" option delete hs_archetypes_disabled --quiet
grep -q 'Нет данных' "$out/catalogue-off.html"
menu_link="class=\"hs-hdr__link\" href=\"$url\""
grep -Fq "$menu_link" "$out/standard.html"
if grep -Fq "$menu_link" "$out/catalogue-off.html"; then
    echo 'Menu item still available without the catalogue' >&2
    exit 1
fi
"${cli[@]}" option update hs_matchups_disabled 1 --quiet
status=$(curl -sS -o "$out/off.html" -w '%{http_code}' "$url")
"${cli[@]}" option delete hs_matchups_disabled --quiet
[[ "$status" == 404 ]]
echo 'Matchups integration OK'
